<?php

namespace App\Console\Commands;

use App\Services\CrearNuevoCicloService;
use App\Services\SchoolDatabaseManager;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

class CrearNuevoCiclo extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:crear-nuevo-ciclo {year : Año del nuevo ciclo} {--sync : Ejecutar de forma síncrona sin encolar} {--requested-by= : ID del usuario solicitante}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clona la base de datos actual, crea la del nuevo año y limpia las tablas transaccionales';

    public function __construct(
        private ?SchoolDatabaseManager $databaseManager = null,
        private ?CrearNuevoCicloService $cicloService = null,
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $newYear = (string) $this->argument('year');
        $databaseManager = $this->databaseManager ?? app(SchoolDatabaseManager::class);
        $cicloService = $this->cicloService ?? app(CrearNuevoCicloService::class, [
            'databaseManager' => $databaseManager,
        ]);

        $requestedByOption = $this->option('requested-by');
        $requestedBy = is_numeric($requestedByOption)
            ? (int) $requestedByOption
            : (is_numeric(auth()->id()) ? (int) auth()->id() : null);

        $queueTarget = $databaseManager->resolveHeavyQueueTarget();
        $queueDriver = Config::get("queue.connections.{$queueTarget['connection']}.driver");

        if ($this->option('sync') || $queueDriver === 'sync') {
            $result = $cicloService->ejecutar(
                $newYear,
                logger: function (string $level, string $message): void {
                    match ($level) {
                        'error' => $this->error($message),
                        'line' => $this->line($message),
                        default => $this->info($message),
                    };
                },
                requestedBy: $requestedBy,
            );

            return $result['success'] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $queued = $cicloService->encolar($newYear, requestedBy: $requestedBy);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $queued['queued']) {
            $this->error($queued['error'] ?? 'No se pudo encolar la creación del nuevo ciclo.');

            return self::FAILURE;
        }

        $workerCommand = $queued['queue'] !== null
            ? "php artisan queue:work {$queued['queue_connection']} --queue={$queued['queue']} --tries=1"
            : "php artisan queue:work {$queued['queue_connection']} --tries=1";

        $this->info("Creación del ciclo {$queued['destino']} encolada correctamente (origen: {$queued['origen']}).");
        $this->line("Ejecute {$workerCommand} para procesar el trabajo en segundo plano.");

        return self::SUCCESS;
    }
}
