<?php

namespace App\Jobs\Middleware;

use App\Services\CrearNuevoCicloService;
use App\Services\SchoolDatabaseManager;
use Closure;
use Illuminate\Support\Facades\Log;

class WithoutSchoolCycleOverlapping
{
    public function __construct(
        private readonly string $year,
        private readonly int $expiresAfter = CrearNuevoCicloService::LOCK_EXPIRES_AFTER,
        private readonly ?string $connection = null,
    ) {}

    public function handle(object $job, Closure $next): void
    {
        $store = app(SchoolDatabaseManager::class)->schemaCacheRepository($this->connection);
        $lockKey = CrearNuevoCicloService::lockKey($this->year);

        if (! method_exists($store->getStore(), 'lock')) {
            $next($job);

            return;
        }

        $lock = $store->lock($lockKey, $this->expiresAfter);

        if (! $lock->get()) {
            Log::warning('CrearNuevoCicloJob omitido por ejecución concurrente activa para el mismo año', [
                'year' => $this->year,
                'lock_key' => $lockKey,
            ]);

            return;
        }

        try {
            $next($job);
        } finally {
            $lock->release();
        }
    }
}
