<?php

namespace App\Jobs;

use App\Jobs\Middleware\SetSchoolDatabaseConnection;
use App\Jobs\Middleware\WithoutSchoolCycleOverlapping;
use App\Services\CrearNuevoCicloService;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class CrearNuevoCicloJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const LOCK_EXPIRES_AFTER = 1900;

    public int $tries = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $year,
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
            new WithoutSchoolCycleOverlapping($this->year, self::LOCK_EXPIRES_AFTER, $this->databaseConnection),
            new SetSchoolDatabaseConnection($this->schoolDatabase, $this->databaseConnection),
        ];
    }

    public function handle(CrearNuevoCicloService $service): void
    {
        $result = $service->ejecutar(
            $this->year,
            $this->schoolDatabase,
            $this->databaseConnection,
            requestedBy: $this->requestedBy,
            acquireLock: false,
        );

        if (! $result['success']) {
            $error = $result['error'] ?? "No se pudo crear el ciclo escolar {$this->year}.";

            Log::error('CrearNuevoCicloJob failed', [
                'year' => $this->year,
                'origen' => $result['origen'] ?? $this->schoolDatabase,
                'destino' => $result['destino'] ?? $service->targetDatabaseName($this->year),
                'requested_by' => $this->requestedBy,
                'error' => $error,
            ]);

            throw new DomainException($error);
        }

        Log::info('CrearNuevoCicloJob completed', [
            'year' => $this->year,
            'origen' => $result['origen'] ?? $this->schoolDatabase,
            'destino' => $result['destino'] ?? $service->targetDatabaseName($this->year),
            'promocion' => $result['promocion'] ?? [],
            'requested_by' => $this->requestedBy,
        ]);
    }

    public function failed(Throwable $exception): void
    {
        Log::error('CrearNuevoCicloJob failed permanently', [
            'year' => $this->year,
            'origen' => $this->schoolDatabase,
            'destino' => 'sgn'.$this->year,
            'requested_by' => $this->requestedBy,
            'exception' => $exception::class,
            'error' => $exception->getMessage(),
        ]);
    }
}
