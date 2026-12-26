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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class DocumentoStorageService
{
    public const DEFAULT_DISK = 'documentos';

    /**
     * Resuelve el nombre del disco configurado para almacenar y servir documentos.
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

        $default = config('filesystems.default', self::DEFAULT_DISK);

        return (is_string($default) && trim($default) !== '') ? trim($default) : self::DEFAULT_DISK;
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
     * Retorna null si la ruta contiene traversal, caracteres de control, esquemas URI o prefijos absolutos inválidos.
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
            $realRoot = realpath($storage->path(''));
            if ($realRoot === false) {
                return false;
            }

            $realTarget = realpath($storage->path($cleanPath));
            if ($realTarget === false || ! is_file($realTarget)) {
                return false;
            }

            $normalizedRoot = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
            if (! str_starts_with($realTarget, $normalizedRoot)) {
                return false;
            }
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
     * Genera una respuesta HTTP en streaming para visualizar (inline) o descargar un documento.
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
        if ($cleanPath === null || ! $this->exists($cleanPath, $disk)) {
            return null;
        }

        $storage = $this->disk($disk);
        $resolvedHeaders = $this->buildResponseHeaders($storage, $cleanPath, $headers);

        if ($storage instanceof FilesystemAdapter) {
            return $storage->response($cleanPath, $name, $resolvedHeaders, $disposition);
        }

        $stream = $storage->readStream($cleanPath);
        if (! is_resource($stream)) {
            return null;
        }

        $filename = $name ?? basename($cleanPath);
        $response = new StreamedResponse(static function () use ($stream): void {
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
                    $disposition,
                    $filename,
                    str_replace('%', '', Str::ascii($filename)),
                ),
            );
        }

        return $response;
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
        $cleanDirectory = $this->normalizePath($directory);
        $cleanName = $this->normalizePath($name);

        if ($cleanDirectory === null || $cleanName === null || str_contains($cleanName, '/')) {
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

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function buildResponseHeaders(Filesystem $storage, string $cleanPath, array $headers): array
    {
        $canonicalMap = [
            'content-type' => 'Content-Type',
            'content-disposition' => 'Content-Disposition',
            'content-length' => 'Content-Length',
            'x-content-type-options' => 'X-Content-Type-Options',
        ];

        $normalized = [];
        foreach ($headers as $key => $value) {
            $lower = strtolower((string) $key);
            $canonicalKey = $canonicalMap[$lower] ?? (string) $key;
            $normalized[$canonicalKey] = $value;
        }

        if (! array_key_exists('Content-Type', $normalized)) {
            $normalized['Content-Type'] = $this->resolveMimeType($storage, $cleanPath);
        }

        if (! array_key_exists('X-Content-Type-Options', $normalized)) {
            $normalized['X-Content-Type-Options'] = 'nosniff';
        }

        return $normalized;
    }

    private function resolveMimeType(Filesystem $storage, string $cleanPath): string
    {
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

        return 'application/octet-stream';
    }
}
