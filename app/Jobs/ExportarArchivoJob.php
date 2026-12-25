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
use Throwable;

class ExportarArchivoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    /**
     * @param  array<string, mixed>  $filters
     */
    public function __construct(
        public string $tipo,
        public array $filters,
        public string $outputPath,
        public string $formato = 'xlsx',
        public string $disk = ImportExportQueueService::DEFAULT_DISK,
        public ?string $schoolDatabase = null,
        public ?string $databaseConnection = null,
        public ?int $requestedBy = null,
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
        $storedPath = $service->ejecutarExportacion(
            $this->tipo,
            $this->filters,
            $this->outputPath,
            $this->formato,
            $this->disk,
        );

        Log::info('ExportarArchivoJob completed', [
            'tipo' => $this->tipo,
            'path' => $storedPath,
            'formato' => $this->formato,
            'disk' => $this->disk,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('ExportarArchivoJob failed', [
            'tipo' => $this->tipo,
            'path' => $this->outputPath,
            'formato' => $this->formato,
            'disk' => $this->disk,
            'school_database' => $this->schoolDatabase,
            'requested_by' => $this->requestedBy,
            'error' => $exception->getMessage(),
        ]);
    }
}
