<?php

namespace App\Console\Commands;

use App\Http\Middleware\SetDatabaseConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CrearNuevoCiclo extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:crear-nuevo-ciclo {year : Año del nuevo ciclo}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Clona la base de datos actual, crea la del nuevo año y limpia las tablas transaccionales';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $newYear = (string) $this->argument('year');

        if (! preg_match('/^\d{4}$/', $newYear)) {
            $this->error('Año escolar inválido. Debe ser un año numérico de 4 dígitos.');

            return self::FAILURE;
        }

        $connectionName = 'mysql';
        $dbOrigen = DB::connection($connectionName)->getDatabaseName()
            ?: (string) Config::get("database.connections.{$connectionName}.database", '');

        if ($dbOrigen === '') {
            $this->error('No se pudo determinar la base de datos de origen desde la configuración.');

            return self::FAILURE;
        }

        $dbDestino = 'sgn'.$newYear;

        $this->info("Iniciando proceso: $dbOrigen -> $dbDestino");

        // 1. Verificar si ya existe
        $exists = DB::connection($connectionName)->select(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$dbDestino]
        );
        if (! empty($exists)) {
            $this->error("¡La base de datos $dbDestino ya existe! Proceso abortado para evitar borrar datos.");

            return self::FAILURE;
        }

        // 2. Crear la nueva Base de Datos
        $this->info("Creando base de datos $dbDestino...");
        DB::connection($connectionName)->statement("CREATE DATABASE `{$dbDestino}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        // 3. Clonar Estructura y Datos usando config() (compatible con config:cache, CLI y colas)
        // Nota: Esto requiere que 'mysqldump' y 'mysql' estén en las variables de entorno de tu servidor/PC
        $usuario = (string) Config::get("database.connections.{$connectionName}.username", '');
        $password = (string) Config::get("database.connections.{$connectionName}.password", '');
        $hostConfig = Config::get("database.connections.{$connectionName}.host", '127.0.0.1');
        $host = is_array($hostConfig) ? (string) ($hostConfig[0] ?? '127.0.0.1') : (string) $hostConfig;
        $port = (string) Config::get("database.connections.{$connectionName}.port", '3306');

        $hostArg = escapeshellarg($host);
        $userArg = escapeshellarg($usuario);
        $portArg = $port !== '' ? ' -P '.escapeshellarg($port) : '';
        $passwordArg = $password !== '' ? ' '.escapeshellarg('--password='.$password) : '';
        $dbOrigenArg = escapeshellarg($dbOrigen);
        $dbDestinoArg = escapeshellarg($dbDestino);

        // Comando para clonar (Exportar | Importar en una sola línea)
        // Usamos --routines para copiar procedimientos almacenados si tienes
        $cmd = "mysqldump -h {$hostArg}{$portArg} -u {$userArg}{$passwordArg} --routines {$dbOrigenArg} | mysql -h {$hostArg}{$portArg} -u {$userArg}{$passwordArg} {$dbDestinoArg}";

        $this->info('Clonando tablas y datos (esto puede tardar unos segundos)...');
        // Ejecutar comando en terminal del sistema
        exec($cmd, $output, $returnVar);

        if ($returnVar !== 0) {
            $this->error('Error al clonar la base de datos. Verifica que mysqldump esté instalado.');
            // Opcional: Borrar la DB vacía creada
            DB::connection($connectionName)->statement("DROP DATABASE `{$dbDestino}`");

            return self::FAILURE;
        }

        // Invalidar caché de existencia de esquema para el nuevo ciclo (en la BD de origen / store actual)
        SetDatabaseConnection::forgetSchemaCache($dbDestino, $connectionName);

        // 4. Conectarse a la NUEVA base de datos para limpiar
        $this->info("Limpiando datos antiguos en $dbDestino...");

        $switchedToDestino = false;
        $foreignKeyChecksDisabled = false;

        try {
            // Cambiar conexión en caliente solo si cambia la BD
            $this->switchDatabase($connectionName, $dbDestino);
            $switchedToDestino = true;

            // 5. Ejecutar Limpieza (Truncate)
            // Desactivar FK checks
            DB::connection($connectionName)->statement('SET FOREIGN_KEY_CHECKS=0;');
            $foreignKeyChecksDisabled = true;

            $tablasParaLimpiar = [
                'notas',
                'notas_finales_materias',
                'notas_finales_competencias',
                'notas_recuperaciones',
                'actividades',
                'competencias',
                'materias',
                'materia_has_competencia',
                'pago_matricula',
                'usuario_estado_pago',
                'usuarios_promovidos',
                'usuario_bloqueado',
                'matricula_completada_info',
                'comentarios_estudiante_periodo',
                'usuario_facturacion',
                // Agrega aquí cualquier otra tabla que deba empezar vacía
            ];

            foreach ($tablasParaLimpiar as $tabla) {
                if (Schema::connection($connectionName)->hasTable($tabla)) {
                    DB::connection($connectionName)->table($tabla)->truncate();
                    $this->line(" - Tabla $tabla limpiada.");
                }
            }

            $this->info('4. Ejecutando promoción de estudiantes...');
            $resultados = $this->promoverEstudiantes($connectionName);
        } finally {
            if ($foreignKeyChecksDisabled) {
                // Reactivar FK checks
                DB::connection($connectionName)->statement('SET FOREIGN_KEY_CHECKS=1;');
            }

            if ($switchedToDestino) {
                // Restaurar la conexión original (crítico para colas, CLI encadenado y Artisan::call desde HTTP)
                $this->switchDatabase($connectionName, $dbOrigen);
            }
        }

        $this->info('=== PROCESO COMPLETADO ===');
        $this->info('Resumen de Promoción:');
        $this->info('- Promovidos por regla especial: '.$resultados['excepcion']);
        $this->info('- Promovidos al siguiente grado: '.$resultados['regular']);
        $this->info('- Sin cambios (Grado Máximo): '.$resultados['sin_cambios']);

        return self::SUCCESS;
    }

    private function switchDatabase(string $connectionName, string $targetDatabase): void
    {
        $configuredDatabase = Config::get("database.connections.{$connectionName}.database");
        $activeConnections = DB::getConnections();
        $activeDatabase = isset($activeConnections[$connectionName])
            ? $activeConnections[$connectionName]->getDatabaseName()
            : null;

        if ($configuredDatabase === $targetDatabase && ($activeDatabase === null || $activeDatabase === $targetDatabase)) {
            return;
        }

        Config::set("database.connections.{$connectionName}.database", $targetDatabase);
        DB::purge($connectionName);
        DB::reconnect($connectionName);
    }

    private function promoverEstudiantes(string $connectionName = 'mysql')
    {
        $countExcepcion = 0;
        $countGeneral = 0;
        $countGraduados = 0; // Contador para los que salen del colegio

        // 1. Obtener ID del grado máximo (Asumimos que el ID más alto es el grado 11)
        $maxGradoId = DB::connection($connectionName)->table('grados')->max('id');

        // 2. Listado de excepciones (Repitentes o Promoción Anticipada)
        // Clave: usuario_id, Valor: grado_destino
        $excepciones = DB::connection($connectionName)->table('usuarios_promovidos')->pluck('grado_destino', 'usuario_id');

        // 3. Todos los estudiantes matriculados (Copia exacta del 2025)
        $matriculas = DB::connection($connectionName)->table('usuario_grado')->get();

        foreach ($matriculas as $matricula) {
            $nuevoGrado = null;
            $esGraduado = false;

            // --- CASO A: REGLA ESPECIAL (Prioridad Máxima) ---
            // Si está en la lista (ej. Repitente de 11 o Sobresaliente de 8 a 10)
            if (isset($excepciones[$matricula->usuario_id])) {
                $nuevoGrado = $excepciones[$matricula->usuario_id];
                $countExcepcion++;
            }
            // --- CASO B: PROMOCIÓN NORMAL ---
            // Si NO es el último grado, pasa al siguiente
            elseif ($matricula->grado_id < $maxGradoId) {
                $nuevoGrado = $matricula->grado_id + 1;
                $countGeneral++;
            }
            // --- CASO C: GRADUADOS (Grado 11 que NO repite) ---
            else {
                $esGraduado = true;
                $countGraduados++;
            }

            // --- APLICAR CAMBIOS ---
            if ($nuevoGrado) {
                // Actualizamos el grado
                DB::connection($connectionName)->table('usuario_grado')
                    ->where('id', $matricula->id)
                    ->update([
                        'grado_id' => $nuevoGrado,
                        'updated_at' => now(),
                    ]);
            } elseif ($esGraduado) {
                // ¡AQUÍ ESTÁ LA CORRECCIÓN!
                // Si se gradúa, lo sacamos de la tabla de matrículas del 2026
                DB::connection($connectionName)->table('usuario_grado')->delete($matricula->id);
            }
        }

        return [
            'excepcion' => $countExcepcion,
            'regular' => $countGeneral,
            'sin_cambios' => $countGraduados, // Ahora representa a los eliminados/graduados
        ];
    }
}
