<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

class DocumentoStorageService
{
    public const DEFAULT_DISK = 'documentos';

    /**
     * MIME types seguros para visualización inline en el navegador.
     *
     * @var array<int, string>
     */
    public const SAFE_INLINE_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Resuelve el nombre del disco configurado para almacenar y servir documentos.
     *
     * Siempre hace fallback seguro al disco privado 'documentos' (nunca a filesystems.default).
     */
    public function resolveDiskName(?string $disk = null): string
    {
        if ($disk !== null && trim($disk) !== '') {
            return trim($disk);
        }

        $configured = config('filesystems.documentos_disk');
        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        return self::DEFAULT_DISK;
    }

    /**
     * Obtiene la instancia del disco de documentos configurado.
     */
    public function disk(?string $disk = null): Filesystem
    {
        return Storage::disk($this->resolveDiskName($disk));
    }

    /**
     * Sanitiza y normaliza una ruta relativa de documento.
     *
     * Retorna null si la ruta contiene traversal, caracteres de control, barras vacías,
     * segmentos '.', esquemas URI o prefijos absolutos inválidos.
     */
    public function normalizePath(string $path): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        $clean = str_replace('\\', '/', $path);

        if (str_contains($clean, '://') || preg_match('/^[a-zA-Z]:\//', ltrim($clean, '/')) === 1) {
            return null;
        }

        if (str_ends_with($clean, '/')) {
            return null;
        }

        $clean = ltrim($clean, '/');

        if ($clean === '' || str_contains($clean, '..')) {
            return null;
        }

        foreach (explode('/', $clean) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $clean;
    }

    /**
     * Sanitiza y normaliza un directorio relativo (permite '/' final y raíz vacía '').
     */
    public function normalizeDirectory(string $directory): ?string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $directory) === 1) {
            return null;
        }

        $clean = str_replace('\\', '/', $directory);

        if (str_contains($clean, '://') || preg_match('/^[a-zA-Z]:\//', ltrim($clean, '/')) === 1) {
            return null;
        }

        $clean = trim($clean, '/');

        if ($clean === '') {
            return '';
        }

        if (str_contains($clean, '..')) {
            return null;
        }

        foreach (explode('/', $clean) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }

        return $clean;
    }

    /**
     * Verifica de forma segura que el documento exista como archivo regular en el disco configurado.
     */
    public function exists(string $path, ?string $disk = null): bool
    {
        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === null) {
            return false;
        }

        $storage = $this->disk($disk);

        if ($this->isLocalAdapter($storage)) {
            /** @var FilesystemAdapter $storage */
            return $this->resolveLocalRealPath($storage, $cleanPath) !== null;
        }

        try {
            if ($storage instanceof FilesystemAdapter) {
                return $storage->fileExists($cleanPath);
            }

            return $storage->exists($cleanPath);
        } catch (FilesystemException) {
            return false;
        }
    }

    /**
     * Genera una respuesta HTTP para visualizar (inline) o descargar un documento.
     *
     * - En discos locales retorna BinaryFileResponse (soporte nativo para Range/206 y Last-Modified).
     * - En discos remotos retorna StreamedResponse con apertura perezosa y mínimas llamadas de red.
     * - Aplica cabeceras de seguridad (Cache-Control privado, nosniff, CSP) y fuerza attachment para
     *   MIME types fuera de la lista blanca segura cuando se solicita inline.
     *
     * @param  array<string, string>  $headers
     */
    public function response(
        string $path,
        ?string $name = null,
        array $headers = [],
        string $disposition = 'inline',
        ?string $disk = null,
    ): ?Response {
        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === null) {
            return null;
        }

        $storage = $this->disk($disk);

        if ($this->isLocalAdapter($storage)) {
            /** @var FilesystemAdapter $storage */
            return $this->buildLocalResponse($storage, $cleanPath, $name, $headers, $disposition);
        }

        return $this->buildRemoteResponse($storage, $cleanPath, $name, $headers, $disposition);
    }

    /**
     * Genera una respuesta HTTP de descarga (Content-Disposition: attachment) para un documento.
     *
     * @param  array<string, string>  $headers
     */
    public function download(
        string $path,
        ?string $name = null,
        array $headers = [],
        ?string $disk = null,
    ): ?Response {
        return $this->response($path, $name, $headers, 'attachment', $disk);
    }

    /**
     * Almacena un archivo subido en el directorio y nombre indicados dentro del disco configurado.
     */
    public function putFileAs(
        string $directory,
        UploadedFile|File $file,
        string $name,
        ?string $disk = null,
    ): string {
        $cleanDirectory = $this->normalizeDirectory($directory);

        if (str_contains($name, '/') || str_contains($name, '\\')) {
            throw new InvalidArgumentException('Ruta o nombre de documento no válido.');
        }

        $cleanName = $this->normalizePath($name);

        if ($cleanDirectory === null || $cleanName === null) {
            throw new InvalidArgumentException('Ruta o nombre de documento no válido.');
        }

        $storage = $this->disk($disk);
        $storedPath = $storage->putFileAs($cleanDirectory, $file, $cleanName);

        if (! is_string($storedPath) || $storedPath === '') {
            throw new RuntimeException('No se pudo almacenar el documento en el disco configurado.');
        }

        return $storedPath;
    }

    /**
     * Escribe contenido binario o textual en una ruta normalizada del disco configurado.
     */
    public function put(string $path, string $contents, ?string $disk = null): bool
    {
        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === null) {
            throw new InvalidArgumentException('Ruta de documento no válida.');
        }

        return (bool) $this->disk($disk)->put($cleanPath, $contents);
    }

    /**
     * Lee el contenido completo de un documento si existe y es válido.
     */
    public function get(string $path, ?string $disk = null): ?string
    {
        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === null || ! $this->exists($cleanPath, $disk)) {
            return null;
        }

        return $this->disk($disk)->get($cleanPath);
    }

    /**
     * Elimina un documento existente del disco configurado.
     */
    public function delete(string $path, ?string $disk = null): bool
    {
        $cleanPath = $this->normalizePath($path);
        if ($cleanPath === null || ! $this->exists($cleanPath, $disk)) {
            return false;
        }

        return (bool) $this->disk($disk)->delete($cleanPath);
    }

    private function isLocalAdapter(Filesystem $storage): bool
    {
        return $storage instanceof FilesystemAdapter
            && $storage->getAdapter() instanceof LocalFilesystemAdapter;
    }

    private function resolveLocalRealPath(FilesystemAdapter $storage, string $cleanPath): ?string
    {
        $realRoot = realpath($storage->path(''));
        if ($realRoot === false) {
            return null;
        }

        $realTarget = realpath($storage->path($cleanPath));
        if ($realTarget === false || ! is_file($realTarget)) {
            return null;
        }

        $normalizedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if (! str_starts_with($realTarget, $normalizedRoot)) {
            return null;
        }

        try {
            if (! $storage->fileExists($cleanPath)) {
                return null;
            }
        } catch (FilesystemException) {
            return null;
        }

        return $realTarget;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function buildLocalResponse(
        FilesystemAdapter $storage,
        string $cleanPath,
        ?string $name,
        array $headers,
        string $disposition,
    ): ?Response {
        $realTarget = $this->resolveLocalRealPath($storage, $cleanPath);
        if ($realTarget === null) {
            return null;
        }

        $resolvedHeaders = $this->buildResponseHeaders($storage, $cleanPath, $headers, preferExtensionMime: false);
        $effectiveDisposition = $this->resolveSafeDisposition($disposition, $resolvedHeaders['Content-Type']);

        try {
            // $public = false preserva Cache-Control: private, no-store en BinaryFileResponse
            $response = new BinaryFileResponse($realTarget, 200, $resolvedHeaders, false);
        } catch (FileException) {
            return null;
        }

        if (! array_key_exists('Content-Disposition', $resolvedHeaders)) {
            $filename = $name ?? basename($cleanPath);
            $response->setContentDisposition(
                $effectiveDisposition,
                $filename,
                str_replace('%', '', Str::ascii($filename)),
            );
        }

        return $response;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function buildRemoteResponse(
        Filesystem $storage,
        string $cleanPath,
        ?string $name,
        array $headers,
        string $disposition,
    ): ?Response {
        $probe = $this->probeRemoteFile($storage, $cleanPath);
        if (! $probe['exists']) {
            return null;
        }

        $resolvedHeaders = $this->buildResponseHeaders($storage, $cleanPath, $headers, preferExtensionMime: true);

        if ($probe['size'] !== null && ! array_key_exists('Content-Length', $resolvedHeaders)) {
            $resolvedHeaders['Content-Length'] = (string) $probe['size'];
        }

        $effectiveDisposition = $this->resolveSafeDisposition($disposition, $resolvedHeaders['Content-Type']);
        $filename = $name ?? basename($cleanPath);

        $response = new StreamedResponse(static function () use ($storage, $cleanPath): void {
            try {
                $stream = $storage->readStream($cleanPath);
            } catch (Throwable) {
                return;
            }

            if (! is_resource($stream)) {
                return;
            }

            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        }, 200, $resolvedHeaders);

        if (! array_key_exists('Content-Disposition', $resolvedHeaders)) {
            $response->headers->set(
                'Content-Disposition',
                $response->headers->makeDisposition(
                    $effectiveDisposition,
                    $filename,
                    str_replace('%', '', Str::ascii($filename)),
                ),
            );
        }

        return $response;
    }

    /**
     * Comprueba existencia y tamaño de un documento remoto minimizando llamadas HeadObject.
     *
     * @return array{exists: bool, size: ?int}
     */
    private function probeRemoteFile(Filesystem $storage, string $cleanPath): array
    {
        if ($storage instanceof FilesystemAdapter) {
            try {
                $size = $storage->size($cleanPath);
                if (is_int($size) && $size >= 0) {
                    return ['exists' => true, 'size' => $size];
                }
            } catch (Throwable) {
                // El archivo puede no existir o el adaptador puede no reportar tamaño
            }

            try {
                return ['exists' => $storage->fileExists($cleanPath), 'size' => null];
            } catch (FilesystemException) {
                return ['exists' => false, 'size' => null];
            }
        }

        try {
            if (! $storage->exists($cleanPath)) {
                return ['exists' => false, 'size' => null];
            }
        } catch (Throwable) {
            return ['exists' => false, 'size' => null];
        }

        $size = null;
        try {
            $candidate = $storage->size($cleanPath);
            if (is_int($candidate) && $candidate >= 0) {
                $size = $candidate;
            }
        } catch (Throwable) {
            // Omitir Content-Length si el adaptador no soporta size()
        }

        return ['exists' => true, 'size' => $size];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function buildResponseHeaders(
        Filesystem $storage,
        string $cleanPath,
        array $headers,
        bool $preferExtensionMime,
    ): array {
        $canonicalMap = [
            'content-type' => 'Content-Type',
            'content-disposition' => 'Content-Disposition',
            'content-length' => 'Content-Length',
            'cache-control' => 'Cache-Control',
            'content-security-policy' => 'Content-Security-Policy',
            'x-content-type-options' => 'X-Content-Type-Options',
        ];

        $normalized = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower((string) $key);
            $canonicalKey = $canonicalMap[$lower] ?? (string) $key;
            $normalized[$canonicalKey] = $value;
        }

        if (! array_key_exists('Content-Type', $normalized)) {
            $normalized['Content-Type'] = $this->resolveMimeType($storage, $cleanPath, $preferExtensionMime);
        }

        if (! array_key_exists('X-Content-Type-Options', $normalized)) {
            $normalized['X-Content-Type-Options'] = 'nosniff';
        }

        if (! array_key_exists('Cache-Control', $normalized)) {
            $normalized['Cache-Control'] = 'private, no-store, max-age=0';
        }

        if (! array_key_exists('Content-Security-Policy', $normalized)) {
            $baseMime = $this->extractBaseMimeType($normalized['Content-Type']);
            $normalized['Content-Security-Policy'] = $baseMime === 'application/pdf'
                ? "default-src 'none'; frame-ancestors 'self'"
                : "default-src 'none'; sandbox";
        }

        return $normalized;
    }

    private function resolveSafeDisposition(string $requestedDisposition, string $contentType): string
    {
        if (strtolower($requestedDisposition) !== 'inline') {
            return $requestedDisposition;
        }

        $baseMime = $this->extractBaseMimeType($contentType);

        return in_array($baseMime, self::SAFE_INLINE_MIME_TYPES, true) ? 'inline' : 'attachment';
    }

    private function extractBaseMimeType(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType)[0]));
    }

    private function resolveMimeType(Filesystem $storage, string $cleanPath, bool $preferExtensionMime): string
    {
        if ($preferExtensionMime) {
            $extensionMime = $this->guessMimeTypeFromExtension($cleanPath);
            if ($extensionMime !== null) {
                return $extensionMime;
            }
        }

        if ($storage instanceof FilesystemAdapter) {
            try {
                $mimeType = $storage->mimeType($cleanPath);
                if (is_string($mimeType) && $mimeType !== '') {
                    return $mimeType;
                }
            } catch (Throwable) {
                // Fallback seguro cuando el adaptador no puede determinar el MIME type
            }
        }

        if (! $preferExtensionMime) {
            $extensionMime = $this->guessMimeTypeFromExtension($cleanPath);
            if ($extensionMime !== null) {
                return $extensionMime;
            }
        }

        return 'application/octet-stream';
    }

    private function guessMimeTypeFromExtension(string $cleanPath): ?string
    {
        $extension = strtolower((string) pathinfo($cleanPath, PATHINFO_EXTENSION));
        if ($extension === '') {
            return null;
        }

        $mimeTypes = MimeTypes::getDefault()->getMimeTypes($extension);

        return $mimeTypes[0] ?? null;
    }
}
