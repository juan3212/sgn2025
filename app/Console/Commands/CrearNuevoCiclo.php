<?php

namespace App\Console\Commands;

use App\Services\SchoolDatabaseManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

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

    public function __construct(
        private ?SchoolDatabaseManager $databaseManager = null
    ) {
        parent::__construct();
    }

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

        $databaseManager = $this->databaseManager ?? app(SchoolDatabaseManager::class);
        $connectionName = $databaseManager->resolveConnectionName();
        $dbOrigen = DB::connection($connectionName)->getDatabaseName()
            ?: $databaseManager->resolveConnectionParameters($connectionName)['database'];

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

        // 3. Clonar Estructura y Datos con Process (sin pipe de shell ni contraseña en argv)
        $this->info('Clonando tablas y datos (esto puede tardar unos segundos)...');

        if (! $this->cloneDatabase($databaseManager, $connectionName, $dbOrigen, $dbDestino)) {
            DB::connection($connectionName)->statement("DROP DATABASE `{$dbDestino}`");

            return self::FAILURE;
        }

        // 4. Conectarse a la NUEVA base de datos para limpiar
        $this->info("Limpiando datos antiguos en $dbDestino...");

        $switchedToDestino = false;
        $foreignKeyChecksDisabled = false;

        try {
            // Marcar antes de mutar configuración para garantizar restauración en finally si falla la reconexión
            $switchedToDestino = true;
            $databaseManager->switchDatabase($connectionName, $dbDestino);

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
                try {
                    // Reactivar FK checks
                    DB::connection($connectionName)->statement('SET FOREIGN_KEY_CHECKS=1;');
                } catch (Throwable) {
                    // No impedir la restauración de la conexión original si la sesión actual falló
                }
            }

            if ($switchedToDestino) {
                // Restaurar la conexión original (crítico para colas, CLI encadenado y Artisan::call desde HTTP)
                $databaseManager->switchDatabase($connectionName, $dbOrigen);
            }
        }

        // Invalidar caché solo cuando el nuevo ciclo quedó limpio, promovido y la conexión restaurada
        $databaseManager->forgetSchemaCache($dbDestino, $connectionName);

        $this->info('=== PROCESO COMPLETADO ===');
        $this->info('Resumen de Promoción:');
        $this->info('- Promovidos por regla especial: '.$resultados['excepcion']);
        $this->info('- Promovidos al siguiente grado: '.$resultados['regular']);
        $this->info('- Sin cambios (Grado Máximo): '.$resultados['sin_cambios']);

        return self::SUCCESS;
    }

    private function cloneDatabase(
        SchoolDatabaseManager $databaseManager,
        string $connectionName,
        string $dbOrigen,
        string $dbDestino
    ): bool {
        $params = $databaseManager->resolveConnectionParameters($connectionName);

        $connectionArgs = ['-h', $params['host']];
        if ($params['port'] !== '') {
            $connectionArgs[] = '-P';
            $connectionArgs[] = $params['port'];
        }
        if ($params['unix_socket'] !== '') {
            $connectionArgs[] = '-S';
            $connectionArgs[] = $params['unix_socket'];
        }
        if ($params['username'] !== '') {
            $connectionArgs[] = '-u';
            $connectionArgs[] = $params['username'];
        }

        $env = $params['password'] !== '' ? ['MYSQL_PWD' => $params['password']] : [];

        $dumpFile = tempnam(sys_get_temp_dir(), 'sgn_ciclo_');
        if ($dumpFile === false) {
            $this->error('No se pudo crear el archivo temporal para clonar la base de datos.');

            return false;
        }

        $stream = null;

        try {
            $dumpCommand = array_merge(
                ['mysqldump'],
                $connectionArgs,
                ['--routines', '--result-file='.$dumpFile, $dbOrigen]
            );

            $dumpResult = Process::forever()->env($env)->run($dumpCommand);

            if ($dumpResult->failed()) {
                $this->error('Error al exportar la base de datos origen con mysqldump. Verifica que mysqldump esté instalado y las credenciales sean correctas.');
                if (trim($dumpResult->errorOutput()) !== '') {
                    $this->line(trim($dumpResult->errorOutput()));
                }

                return false;
            }

            $stream = fopen($dumpFile, 'rb');
            if ($stream === false) {
                $this->error('No se pudo leer el archivo temporal de respaldo.');

                return false;
            }

            $importCommand = array_merge(['mysql'], $connectionArgs, [$dbDestino]);

            $importResult = Process::forever()->env($env)->input($stream)->run($importCommand);

            if ($importResult->failed()) {
                $this->error('Error al importar el respaldo en la nueva base de datos con mysql.');
                if (trim($importResult->errorOutput()) !== '') {
                    $this->line(trim($importResult->errorOutput()));
                }

                return false;
            }

            return true;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (is_file($dumpFile)) {
                @unlink($dumpFile);
            }
        }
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
