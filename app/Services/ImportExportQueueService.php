<?php

namespace App\Services;

use App\Exports\FacturacionExport;
use App\Exports\InformeMateriasReprobadasExport;
use App\Exports\UsersExport;
use App\Imports\ChangeGradeImport;
use App\Imports\ChangePasswordImport;
use App\Imports\UsersImport;
use App\Imports\UsersImportTeachers;
use App\Jobs\ExportarArchivoJob;
use App\Jobs\ImportarArchivoJob;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Throwable;

class ImportExportQueueService
{
    public const IMPORT_USUARIOS = 'usuarios';

    public const IMPORT_DOCENTES = 'docentes';

    public const IMPORT_GRADOS = 'grados';

    public const IMPORT_CONTRASENAS = 'contrasenas';

    public const EXPORT_USUARIOS = 'usuarios';

    public const EXPORT_FACTURACION = 'facturacion';

    public const EXPORT_INFORME_MATERIAS = 'informe_materias';

    public const DEFAULT_DISK = 'local';

    public const IMPORTS_QUEUED_PREFIX = 'imports/queued/';

    public const IMPORTS_FAILED_PREFIX = 'imports/failed/';

    public const EXPORTS_QUEUED_PREFIX = 'exports/queued/';

    public const TRANSFER_CACHE_PREFIX = 'transfer_status:';

    public const DEFAULT_TRANSFER_TTL_SECONDS = 3600;

    private SchoolDatabaseManager $databaseManager;

    private ExportDataService $exportDataService;

    public function __construct(
        ?SchoolDatabaseManager $databaseManager = null,
        ?ExportDataService $exportDataService = null,
    ) {
        $this->databaseManager = $databaseManager ?? app(SchoolDatabaseManager::class);
        $this->exportDataService = $exportDataService ?? app(ExportDataService::class);
    }

    /**
     * Stage uploaded file (if needed) and enqueue an Excel/CSV import job with school DB context.
     *
     * @return array{queued: bool, id: string, tipo: string, path: string, disk: string, school_database: ?string}
     */
    public function encolarImportacion(
        string $tipo,
        UploadedFile|string $file,
        ?string $disk = null,
        ?int $requestedBy = null,
        ?bool $deleteAfterProcess = null,
    ): array {
        $this->assertValidImportType($tipo);

        $targetDisk = ($disk !== null && $disk !== '') ? $disk : self::DEFAULT_DISK;

        if ($file instanceof UploadedFile) {
            $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: ''));
            if (! in_array($extension, ['xlsx', 'csv'], true)) {
                throw new InvalidArgumentException("Extensión de archivo no permitida para importación: {$extension}");
            }

            $filename = Str::uuid()->toString().'.'.$extension;
            $storedPath = Storage::disk($targetDisk)->putFileAs(rtrim(self::IMPORTS_QUEUED_PREFIX, '/'), $file, $filename);

            if (! is_string($storedPath) || $storedPath === '') {
                throw new RuntimeException('No se pudo almacenar el archivo temporal para la importación en cola.');
            }

            $shouldDelete = $deleteAfterProcess ?? true;
        } else {
            $storedPath = $this->sanitizeRelativePath($file, self::IMPORTS_QUEUED_PREFIX, ['xlsx', 'csv']);
            $shouldDelete = $deleteAfterProcess ?? false;
        }

        $context = $this->resolveDatabaseContext();
        $transferId = Str::uuid()->toString();
        $queueTarget = $this->databaseManager->resolveHeavyQueueTarget();

        $this->registrarEstadoTransferencia(
            $transferId,
            'import',
            $tipo,
            $requestedBy,
            $context['database'],
            $targetDisk,
            $storedPath,
        );

        $stagedNewFile = $file instanceof UploadedFile;

        try {
            $this->databaseManager->dispatchOnQueueDatabase(
                static function () use ($tipo, $storedPath, $targetDisk, $context, $requestedBy, $shouldDelete, $transferId, $queueTarget): void {
                    $pending = ImportarArchivoJob::dispatch(
                        $tipo,
                        $storedPath,
                        $targetDisk,
                        $context['database'],
                        $context['connection'],
                        $requestedBy,
                        $shouldDelete,
                        $transferId,
                    );
                    $pending->onConnection($queueTarget['connection']);

                    if ($queueTarget['queue'] !== null) {
                        $pending->onQueue($queueTarget['queue']);
                    }
                },
                $context['connection'],
                $queueTarget['connection'],
            );
        } catch (Throwable $e) {
            if ($stagedNewFile) {
                try {
                    Storage::disk($targetDisk)->delete($storedPath);
                } catch (Throwable) {
                    // Do not mask original dispatch failure during staged file cleanup
                }
            }

            $this->actualizarEstadoTransferencia($transferId, 'failed', $e->getMessage());

            throw $e;
        }

        return [
            'queued' => true,
            'id' => $transferId,
            'tipo' => $tipo,
            'path' => $storedPath,
            'disk' => $targetDisk,
            'school_database' => $context['database'],
        ];
    }

    /**
     * Enqueue an Excel/CSV export job using only serializable filter payloads and school DB context.
     *
     * @param  array<string, mixed>  $filters
     * @return array{queued: bool, id: string, tipo: string, path: string, formato: string, disk: string, school_database: ?string}
     */
    public function encolarExportacion(
        string $tipo,
        array $filters = [],
        string $formato = 'xlsx',
        ?string $disk = null,
        ?int $requestedBy = null,
        ?string $outputPath = null,
    ): array {
        $this->assertValidExportType($tipo);

        $normalizedFormat = strtolower($formato) === 'csv' ? 'csv' : 'xlsx';
        $targetDisk = ($disk !== null && $disk !== '') ? $disk : self::DEFAULT_DISK;
        $path = ($outputPath !== null && $outputPath !== '')
            ? $this->sanitizeRelativePath($outputPath, self::EXPORTS_QUEUED_PREFIX, ['xlsx', 'csv'])
            : sprintf(
                '%s%s_%s_%s.%s',
                self::EXPORTS_QUEUED_PREFIX,
                $tipo,
                date('Ymd_His'),
                substr(Str::uuid()->toString(), 0, 8),
                $normalizedFormat
            );

        $context = $this->resolveDatabaseContext();
        $transferId = Str::uuid()->toString();
        $queueTarget = $this->databaseManager->resolveHeavyQueueTarget();

        $this->registrarEstadoTransferencia(
            $transferId,
            'export',
            $tipo,
            $requestedBy,
            $context['database'],
            $targetDisk,
            $path,
            $normalizedFormat,
        );

        try {
            $this->databaseManager->dispatchOnQueueDatabase(
                static function () use ($tipo, $filters, $path, $normalizedFormat, $targetDisk, $context, $requestedBy, $transferId, $queueTarget): void {
                    $pending = ExportarArchivoJob::dispatch(
                        $tipo,
                        $filters,
                        $path,
                        $normalizedFormat,
                        $targetDisk,
                        $context['database'],
                        $context['connection'],
                        $requestedBy,
                        $transferId,
                    );
                    $pending->onConnection($queueTarget['connection']);

                    if ($queueTarget['queue'] !== null) {
                        $pending->onQueue($queueTarget['queue']);
                    }
                },
                $context['connection'],
                $queueTarget['connection'],
            );
        } catch (Throwable $e) {
            $this->actualizarEstadoTransferencia($transferId, 'failed', $e->getMessage());

            throw $e;
        }

        return [
            'queued' => true,
            'id' => $transferId,
            'tipo' => $tipo,
            'path' => $path,
            'formato' => $normalizedFormat,
            'disk' => $targetDisk,
            'school_database' => $context['database'],
        ];
    }

    public function ejecutarImportacion(string $tipo, string $filePath, string $disk = self::DEFAULT_DISK): void
    {
        $this->assertValidImportType($tipo);
        $safePath = $this->sanitizeRelativePath($filePath, self::IMPORTS_QUEUED_PREFIX, ['xlsx', 'csv']);

        if (! Storage::disk($disk)->exists($safePath)) {
            throw new RuntimeException("El archivo de importación no existe en el disco {$disk}: {$safePath}");
        }

        $import = $this->buildImport($tipo);
        Excel::import($import, $safePath, $disk);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function ejecutarExportacion(
        string $tipo,
        array $filters,
        string $outputPath,
        string $formato = 'xlsx',
        string $disk = self::DEFAULT_DISK,
    ): string {
        $this->assertValidExportType($tipo);
        $safePath = $this->sanitizeRelativePath($outputPath, self::EXPORTS_QUEUED_PREFIX, ['xlsx', 'csv']);

        $writerType = strtolower($formato) === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;
        $export = $this->buildExport($tipo, $filters);

        $stored = Excel::store($export, $safePath, $disk, $writerType);

        if ($stored === false) {
            throw new RuntimeException("No se pudo guardar el archivo de exportación en {$disk}:{$safePath}");
        }

        return $safePath;
    }

    public function buildImport(string $tipo): object
    {
        return match ($tipo) {
            self::IMPORT_USUARIOS => new UsersImport,
            self::IMPORT_DOCENTES => new UsersImportTeachers,
            self::IMPORT_GRADOS => new ChangeGradeImport(
                app(CambiarGradoUsuarioService::class),
                app(getPeriodoService::class),
            ),
            self::IMPORT_CONTRASENAS => new ChangePasswordImport,
            default => throw new InvalidArgumentException("Tipo de importación no soportado: {$tipo}"),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildExport(string $tipo, array $filters = []): object
    {
        return match ($tipo) {
            self::EXPORT_USUARIOS => new UsersExport($this->exportDataService->buildUsuariosQuery($filters)),
            self::EXPORT_FACTURACION => new FacturacionExport($this->exportDataService->buildFacturacionQuery()),
            self::EXPORT_INFORME_MATERIAS => $this->buildInformeMateriasExport($filters),
            default => throw new InvalidArgumentException("Tipo de exportación no soportado: {$tipo}"),
        };
    }

    public function actualizarEstadoTransferencia(
        ?string $transferId,
        string $status,
        ?string $error = null,
        ?string $failedPath = null,
    ): void {
        if ($transferId === null || $transferId === '') {
            return;
        }

        $cache = $this->databaseManager->schemaCacheRepository();
        $key = self::TRANSFER_CACHE_PREFIX.$transferId;
        $record = $cache->get($key);

        if (! is_array($record)) {
            return;
        }

        $record['status'] = $status;
        $record['error'] = $error;
        $record['updated_at'] = now()->toIso8601String();

        if ($failedPath !== null) {
            $record['failed_path'] = $failedPath;
        }

        $cache->put($key, $record, self::DEFAULT_TRANSFER_TTL_SECONDS);
    }

    /**
     * Retrieve public transfer status without exposing internal filesystem paths.
     *
     * @return array{id: string, operation: string, tipo: string, status: string, school_database: ?string, formato: ?string, error: ?string, created_at: string, expires_at: string}|null
     */
    public function obtenerEstadoTransferencia(string $transferId, ?int $requestedBy = null): ?array
    {
        $record = $this->databaseManager->schemaCacheRepository()->get(self::TRANSFER_CACHE_PREFIX.$transferId);

        if (! is_array($record)) {
            return null;
        }

        if ($requestedBy !== null && ($record['requested_by'] ?? null) !== $requestedBy) {
            return null;
        }

        return [
            'id' => (string) $record['id'],
            'operation' => (string) $record['operation'],
            'tipo' => (string) $record['tipo'],
            'status' => (string) $record['status'],
            'school_database' => $record['school_database'] ?? null,
            'formato' => $record['formato'] ?? null,
            'error' => $record['error'] ?? null,
            'created_at' => (string) $record['created_at'],
            'expires_at' => (string) $record['expires_at'],
        ];
    }

    /**
     * Remove expired queued export, failed import, and orphaned queued import files from disk.
     */
    public function limpiarArchivosExpirados(
        string $disk = self::DEFAULT_DISK,
        int $ttlSeconds = self::DEFAULT_TRANSFER_TTL_SECONDS,
    ): int {
        $storage = Storage::disk($disk);
        $cutoff = time() - max(1, $ttlSeconds);
        $orphanImportCutoff = time() - max(self::DEFAULT_TRANSFER_TTL_SECONDS, $ttlSeconds);
        $deleted = 0;

        $directories = [
            rtrim(self::EXPORTS_QUEUED_PREFIX, '/') => $cutoff,
            rtrim(self::IMPORTS_FAILED_PREFIX, '/') => $cutoff,
            rtrim(self::IMPORTS_QUEUED_PREFIX, '/') => $orphanImportCutoff,
        ];

        foreach ($directories as $directory => $directoryCutoff) {
            if (! $storage->exists($directory)) {
                continue;
            }

            foreach ($storage->files($directory) as $file) {
                if ($storage->lastModified($file) <= $directoryCutoff && $storage->delete($file)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Validate a storage path against traversal, absolute paths, prefix, and extension allowlists.
     *
     * @param  array<int, string>  $allowedExtensions
     */
    public function sanitizeRelativePath(string $path, string $allowedPrefix, array $allowedExtensions): string
    {
        $normalized = str_replace('\\', '/', trim($path));

        if (
            $normalized === ''
            || str_contains($normalized, "\0")
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:\//', $normalized) === 1
            || str_contains($normalized, '..')
            || ! str_starts_with($normalized, $allowedPrefix)
        ) {
            throw new InvalidArgumentException("Ruta de archivo no permitida: {$path}");
        }

        $relativeName = substr($normalized, strlen($allowedPrefix));
        if ($relativeName === '' || str_contains($relativeName, '/') || ! preg_match('/^[A-Za-z0-9._-]+$/', $relativeName)) {
            throw new InvalidArgumentException("Nombre de archivo no permitido: {$path}");
        }

        $extension = strtolower(pathinfo($relativeName, PATHINFO_EXTENSION));
        if (! in_array($extension, $allowedExtensions, true)) {
            throw new InvalidArgumentException("Extensión de archivo no permitida: {$extension}");
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildInformeMateriasExport(array $filters): InformeMateriasReprobadasExport
    {
        if (isset($filters['informe']) && is_array($filters['informe'])) {
            return new InformeMateriasReprobadasExport($filters['informe']);
        }

        $informe = $this->exportDataService->generarInformeMaterias(
            $filters['grado'] ?? null,
            $filters['grupo'] ?? null,
            $filters['materia'] ?? null,
            $filters['periodo_id'] ?? null,
            (string) ($filters['tipo_informe'] ?? 'materia'),
            (bool) ($filters['incluir_periodo_actual'] ?? true),
        );

        return new InformeMateriasReprobadasExport($informe);
    }

    private function registrarEstadoTransferencia(
        string $transferId,
        string $operation,
        string $tipo,
        ?int $requestedBy,
        ?string $schoolDatabase,
        string $disk,
        string $path,
        ?string $formato = null,
    ): void {
        $now = now();
        $record = [
            'id' => $transferId,
            'operation' => $operation,
            'tipo' => $tipo,
            'status' => 'queued',
            'requested_by' => $requestedBy,
            'school_database' => $schoolDatabase,
            'disk' => $disk,
            'path' => $path,
            'formato' => $formato,
            'error' => null,
            'created_at' => $now->toIso8601String(),
            'updated_at' => $now->toIso8601String(),
            'expires_at' => $now->copy()->addSeconds(self::DEFAULT_TRANSFER_TTL_SECONDS)->toIso8601String(),
        ];

        $this->databaseManager->schemaCacheRepository()->put(
            self::TRANSFER_CACHE_PREFIX.$transferId,
            $record,
            self::DEFAULT_TRANSFER_TTL_SECONDS,
        );
    }

    /**
     * @return array{connection: ?string, database: ?string}
     */
    private function resolveDatabaseContext(): array
    {
        if (! $this->databaseManager->isSchoolConnection()) {
            return [
                'connection' => null,
                'database' => null,
            ];
        }

        $connection = $this->databaseManager->resolveConnectionName();

        return [
            'connection' => $connection,
            'database' => $this->databaseManager->resolveCurrentDatabase($connection),
        ];
    }

    private function assertValidImportType(string $tipo): void
    {
        if (! in_array($tipo, [
            self::IMPORT_USUARIOS,
            self::IMPORT_DOCENTES,
            self::IMPORT_GRADOS,
            self::IMPORT_CONTRASENAS,
        ], true)) {
            throw new InvalidArgumentException("Tipo de importación no soportado: {$tipo}");
        }
    }

    private function assertValidExportType(string $tipo): void
    {
        if (! in_array($tipo, [
            self::EXPORT_USUARIOS,
            self::EXPORT_FACTURACION,
            self::EXPORT_INFORME_MATERIAS,
        ], true)) {
            throw new InvalidArgumentException("Tipo de exportación no soportado: {$tipo}");
        }
    }
}
