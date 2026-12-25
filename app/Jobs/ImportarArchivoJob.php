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

    public int $tries = 3;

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

        Log::info('ImportarArchivoJob completed', [
            'tipo' => $this->tipo,
            'disk' => $this->disk,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
        ]);

        $this->cleanupStagedFile();
    }

    public function failed(Throwable $exception): void
    {
        Log::error('ImportarArchivoJob failed', [
            'tipo' => $this->tipo,
            'disk' => $this->disk,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
            'error' => $exception->getMessage(),
        ]);

        $this->cleanupStagedFile();
    }

    private function cleanupStagedFile(): void
    {
        if (! $this->deleteAfterProcess) {
            return;
        }

        try {
            Storage::disk($this->disk)->delete($this->filePath);
        } catch (Throwable) {
            // Do not fail job completion or failure handling on temp file cleanup
        }
    }
}
