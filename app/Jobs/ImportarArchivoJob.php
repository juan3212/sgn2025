<?php

namespace App\Jobs;

use App\Jobs\Middleware\SetSchoolDatabaseConnection;
use App\Services\ImportExportQueueService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImportarArchivoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $tipo,
        public string $filePath,
        public string $disk = ImportExportQueueService::DEFAULT_DISK,
        public ?string $schoolDatabase = null,
        public ?string $databaseConnection = null,
        public ?int $requestedBy = null,
        public bool $deleteAfterProcess = true,
        public ?string $transferId = null,
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            new SetSchoolDatabaseConnection($this->schoolDatabase, $this->databaseConnection),
        ];
    }

    public function handle(ImportExportQueueService $service): void
    {
        $service->ejecutarImportacion($this->tipo, $this->filePath, $this->disk);
        $service->actualizarEstadoTransferencia($this->transferId, 'completed');

        Log::info('ImportarArchivoJob completed', [
            'transfer_id' => $this->transferId,
            'tipo' => $this->tipo,
            'disk' => $this->disk,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
        ]);

        $this->cleanupStagedFile();
    }

    public function failed(Throwable $exception): void
    {
        $failedPath = $this->preserveFailedFile();

        app(ImportExportQueueService::class)->actualizarEstadoTransferencia(
            $this->transferId,
            'failed',
            $exception->getMessage(),
            $failedPath,
        );

        Log::error('ImportarArchivoJob failed', [
            'transfer_id' => $this->transferId,
            'tipo' => $this->tipo,
            'disk' => $this->disk,
            'failed_path' => $failedPath,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
            'error' => $exception->getMessage(),
        ]);
    }

    private function cleanupStagedFile(): void
    {
        if (! $this->deleteAfterProcess) {
            return;
        }

        try {
            Storage::disk($this->disk)->delete($this->filePath);
        } catch (Throwable) {
            // Do not fail job completion on temp file cleanup
        }
    }

    private function preserveFailedFile(): ?string
    {
        try {
            $storage = Storage::disk($this->disk);
            if (! $storage->exists($this->filePath)) {
                return null;
            }

            $targetPath = ImportExportQueueService::IMPORTS_FAILED_PREFIX.basename($this->filePath);
            if ($targetPath === $this->filePath) {
                return $this->filePath;
            }

            if ($storage->move($this->filePath, $targetPath)) {
                return $targetPath;
            }

            return $this->filePath;
        } catch (Throwable) {
            return null;
        }
    }
}
