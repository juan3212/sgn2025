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
    protected $signature = 'app:crear-nuevo-ciclo {year : Año del nuevo ciclo} {--sync : Ejecutar de forma síncrona sin encolar}';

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
        $cicloService = $this->cicloService ?? new CrearNuevoCicloService($databaseManager);

        if ($this->option('sync')) {
            $result = $cicloService->ejecutar(
                $newYear,
                logger: function (string $level, string $message): void {
                    match ($level) {
                        'error' => $this->error($message),
                        'line' => $this->line($message),
                        default => $this->info($message),
                    };
                },
            );

            return $result['success'] ? self::SUCCESS : self::FAILURE;
        }

        try {
            $queued = $cicloService->encolar($newYear);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (! $queued['queued']) {
            $this->error($queued['error'] ?? 'No se pudo encolar la creación del nuevo ciclo.');

            return self::FAILURE;
        }

        $queueConnection = (string) Config::get('queue.default', 'sync');
        $queueDriver = Config::get("queue.connections.{$queueConnection}.driver");

        if ($queueDriver === 'sync') {
            $this->info("Proceso completado para el ciclo {$queued['destino']} desde {$queued['origen']}.");
        } else {
            $this->info("Creación del ciclo {$queued['destino']} encolada correctamente (origen: {$queued['origen']}).");
            $this->line('Ejecute php artisan queue:work para procesar el trabajo en segundo plano.');
        }

        return self::SUCCESS;
    }
}
