<?php

namespace App\Services;

use App\Jobs\CrearNuevoCicloJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Throwable;

class CrearNuevoCicloService
{
    public const PROCESS_TIMEOUT_SECONDS = 1700;

    public const LOCK_KEY_PREFIX = 'school-cycle-overlap:';

    public const LOCK_EXPIRES_AFTER = 1900;

    /**
     * @var array<int, string>
     */
    public const TABLAS_PARA_LIMPIAR = [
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
        'jobs',
        'failed_jobs',
        'job_batches',
        'sessions',
    ];

    private SchoolDatabaseManager $databaseManager;

    private int $processTimeoutSeconds;

    public function __construct(
        ?SchoolDatabaseManager $databaseManager = null,
        int $processTimeoutSeconds = self::PROCESS_TIMEOUT_SECONDS,
    ) {
        $this->databaseManager = $databaseManager ?? app(SchoolDatabaseManager::class);
        $this->processTimeoutSeconds = max(1, $processTimeoutSeconds);
    }

    public function isValidYear(string $year): bool
    {
        return (bool) preg_match('/^\d{4}$/', $year);
    }

    public function targetDatabaseName(string $year): string
    {
        return 'sgn'.$year;
    }

    public static function lockKey(string $year): string
    {
        return self::LOCK_KEY_PREFIX.$year;
    }

    /**
     * Resolve connection name and origin database for cycle creation.
     *
     * @return array{connection: string, origin: string}
     */
    public function resolveOriginContext(?string $originDatabase = null, ?string $connectionName = null): array
    {
        $connection = ($connectionName !== null && $connectionName !== '')
            ? $connectionName
            : $this->databaseManager->resolveConnectionName();

        $origin = ($originDatabase !== null && $originDatabase !== '')
            ? $originDatabase
            : (DB::connection($connection)->getDatabaseName()
                ?: $this->databaseManager->resolveConnectionParameters($connection)['database']);

        return [
            'connection' => $connection,
            'origin' => (string) $origin,
        ];
    }

    public function schemaExists(string $databaseName, string $connectionName): bool
    {
        $exists = DB::connection($connectionName)->select(
            'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
            [$databaseName]
        );

        return ! empty($exists);
    }

    /**
     * Validate parameters and enqueue CrearNuevoCicloJob with worker-safe school database context.
     *
     * @return array{queued: bool, error?: string, origen?: string, destino?: string, connection?: string}
     */
    public function encolar(
        string $newYear,
        ?string $originDatabase = null,
        ?string $connectionName = null,
        ?int $requestedBy = null,
    ): array {
        if (! $this->isValidYear($newYear)) {
            return [
                'queued' => false,
                'error' => 'Año escolar inválido. Debe ser un año numérico de 4 dígitos.',
            ];
        }

        $context = $this->resolveOriginContext($originDatabase, $connectionName);
        $connection = $context['connection'];
        $dbOrigen = $context['origin'];

        if ($dbOrigen === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $dbOrigen)) {
            return [
                'queued' => false,
                'error' => 'No se pudo determinar la base de datos de origen desde la configuración.',
            ];
        }

        $dbDestino = $this->targetDatabaseName($newYear);

        if ($this->schemaExists($dbDestino, $connection)) {
            return [
                'queued' => false,
                'error' => "¡La base de datos {$dbDestino} ya existe! Proceso abortado para evitar borrar datos.",
            ];
        }

        $queueTarget = $this->databaseManager->resolveHeavyQueueTarget();

        $this->databaseManager->dispatchOnQueueDatabase(
            static function () use ($newYear, $dbOrigen, $connection, $requestedBy, $queueTarget): void {
                $pending = CrearNuevoCicloJob::dispatch($newYear, $dbOrigen, $connection, $requestedBy);
                $pending->onConnection($queueTarget['connection']);

                if ($queueTarget['queue'] !== null) {
                    $pending->onQueue($queueTarget['queue']);
                }
            },
            $connection,
            $queueTarget['connection'],
        );

        return [
            'queued' => true,
            'origen' => $dbOrigen,
            'destino' => $dbDestino,
            'connection' => $connection,
            'queue_connection' => $queueTarget['connection'],
            'queue' => $queueTarget['queue'],
        ];
    }

    /**
     * Execute full cycle creation: clone via Process (array args + MYSQL_PWD), truncate tables, promote students.
     *
     * @param  callable(string, string): void|null  $logger
     * @return array{success: bool, error?: string, origen?: string, destino?: string, promocion?: array{excepcion: int, regular: int, sin_cambios: int}}
     */
    public function ejecutar(
        string $newYear,
        ?string $originDatabase = null,
        ?string $connectionName = null,
        ?callable $logger = null,
        ?int $requestedBy = null,
        bool $acquireLock = true,
    ): array {
        $emit = static function (string $level, string $message) use ($logger): void {
            if ($logger !== null) {
                $logger($level, $message);
            }
        };

        if (! $this->isValidYear($newYear)) {
            $error = 'Año escolar inválido. Debe ser un año numérico de 4 dígitos.';
            $emit('error', $error);

            return ['success' => false, 'error' => $error];
        }

        $context = $this->resolveOriginContext($originDatabase, $connectionName);
        $connection = $context['connection'];
        $dbOrigen = $context['origin'];

        if ($dbOrigen === '' || ! preg_match('/^[A-Za-z0-9_]+$/', $dbOrigen)) {
            $error = 'No se pudo determinar la base de datos de origen desde la configuración.';
            $emit('error', $error);

            return ['success' => false, 'error' => $error];
        }

        $lock = null;
        if ($acquireLock) {
            $store = $this->databaseManager->schemaCacheRepository($connection);
            if (method_exists($store->getStore(), 'lock')) {
                $lockKey = self::lockKey($newYear);
                $candidateLock = $store->lock($lockKey, self::LOCK_EXPIRES_AFTER);

                if (! $candidateLock->get()) {
                    $error = "Ya existe una creación en curso para el ciclo escolar {$newYear}. Intenta nuevamente cuando finalice.";
                    $emit('error', $error);
                    Log::warning('CrearNuevoCiclo omitido por ejecución concurrente activa para el mismo año', [
                        'year' => $newYear,
                        'lock_key' => $lockKey,
                        'requested_by' => $requestedBy,
                    ]);

                    return ['success' => false, 'error' => $error, 'origen' => $dbOrigen, 'destino' => $this->targetDatabaseName($newYear)];
                }

                $lock = $candidateLock;
            }
        }

        try {
            $dbDestino = $this->targetDatabaseName($newYear);

            $emit('info', "Iniciando proceso: {$dbOrigen} -> {$dbDestino}");

            // 1. Verificar si ya existe
            if ($this->schemaExists($dbDestino, $connection)) {
                $error = "¡La base de datos {$dbDestino} ya existe! Proceso abortado para evitar borrar datos.";
                $emit('error', $error);

                return ['success' => false, 'error' => $error, 'origen' => $dbOrigen, 'destino' => $dbDestino];
            }

            // 2. Crear la nueva Base de Datos
            $emit('info', "Creando base de datos {$dbDestino}...");
            DB::connection($connection)->statement("CREATE DATABASE `{$dbDestino}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $databaseCreated = true;

            $switchedToDestino = false;
            $foreignKeyChecksDisabled = false;
            $cleanupCompleted = false;

            try {
                // 3. Clonar Estructura y Datos con Process (sin pipe de shell ni contraseña en argv)
                $emit('info', 'Clonando tablas y datos (esto puede tardar unos segundos)...');

                $cloneError = $this->cloneDatabase($connection, $dbOrigen, $dbDestino, $emit);
                if ($cloneError !== null) {
                    return ['success' => false, 'error' => $cloneError, 'origen' => $dbOrigen, 'destino' => $dbDestino];
                }

                // 4. Conectarse a la NUEVA base de datos para limpiar
                $emit('info', "Limpiando datos antiguos en {$dbDestino}...");

                // Marcar antes de mutar configuración para garantizar restauración en finally si falla la reconexión
                $switchedToDestino = true;
                $this->databaseManager->switchDatabase($connection, $dbDestino);

                // 5. Ejecutar Limpieza (Truncate)
                DB::connection($connection)->statement('SET FOREIGN_KEY_CHECKS=0;');
                $foreignKeyChecksDisabled = true;

                foreach (self::TABLAS_PARA_LIMPIAR as $tabla) {
                    if (Schema::connection($connection)->hasTable($tabla)) {
                        DB::connection($connection)->table($tabla)->truncate();
                        $emit('line', " - Tabla {$tabla} limpiada.");
                    }
                }

                $emit('info', '4. Ejecutando promoción de estudiantes...');
                $resultados = $this->promoverEstudiantes($connection);
                $cleanupCompleted = true;
            } finally {
                if ($foreignKeyChecksDisabled) {
                    try {
                        DB::connection($connection)->statement('SET FOREIGN_KEY_CHECKS=1;');
                    } catch (Throwable) {
                        // No impedir la restauración de la conexión original si la sesión actual falló
                    }
                }

                if ($switchedToDestino) {
                    // Restaurar la conexión original (crítico para colas, CLI encadenado y Artisan::call desde HTTP)
                    $this->databaseManager->switchDatabase($connection, $dbOrigen);
                }

                if ($databaseCreated && ! $cleanupCompleted) {
                    try {
                        DB::connection($connection)->statement("DROP DATABASE `{$dbDestino}`");
                    } catch (Throwable) {
                        // No enmascarar la excepción original si falla el rollback del esquema parcial
                    }
                }
            }

            // Invalidar caché solo cuando el nuevo ciclo quedó limpio, promovido y la conexión restaurada
            $this->databaseManager->forgetSchemaCache($dbDestino, $connection);

            $emit('info', '=== PROCESO COMPLETADO ===');
            $emit('info', 'Resumen de Promoción:');
            $emit('info', '- Promovidos por regla especial: '.$resultados['excepcion']);
            $emit('info', '- Promovidos al siguiente grado: '.$resultados['regular']);
            $emit('info', '- Sin cambios (Grado Máximo): '.$resultados['sin_cambios']);

            Log::info('CrearNuevoCiclo completed', [
                'year' => $newYear,
                'origen' => $dbOrigen,
                'destino' => $dbDestino,
                'promocion' => $resultados,
                'requested_by' => $requestedBy,
            ]);

            return [
                'success' => true,
                'origen' => $dbOrigen,
                'destino' => $dbDestino,
                'promocion' => $resultados,
            ];
        } finally {
            if ($lock !== null) {
                $lock->release();
            }
        }
    }

    /**
     * @param  callable(string, string): void  $emit
     */
    private function cloneDatabase(
        string $connectionName,
        string $dbOrigen,
        string $dbDestino,
        callable $emit,
    ): ?string {
        $params = $this->databaseManager->resolveConnectionParameters($connectionName);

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

        $env = $this->buildProcessEnvironment($params['password']);

        $dumpFile = tempnam(sys_get_temp_dir(), 'sgn_ciclo_');
        if ($dumpFile === false) {
            $error = 'No se pudo crear el archivo temporal para clonar la base de datos.';
            $emit('error', $error);

            return $error;
        }

        $stream = null;
        $deadline = microtime(true) + $this->processTimeoutSeconds;

        try {
            $dumpCommand = array_merge(
                ['mysqldump'],
                $connectionArgs,
                ['--routines', '--result-file='.$dumpFile, $dbOrigen]
            );

            $dumpResult = Process::timeout($this->processTimeoutSeconds)->env($env)->run($dumpCommand);

            if ($dumpResult->failed()) {
                $error = 'Error al exportar la base de datos origen con mysqldump. Verifica que mysqldump esté instalado y las credenciales sean correctas.';
                $emit('error', $error);
                $sanitizedError = $this->sanitizeProcessError($dumpResult->errorOutput(), $params['password']);
                if ($sanitizedError !== '') {
                    $emit('line', $sanitizedError);
                    Log::error('CrearNuevoCiclo mysqldump failed', [
                        'origen' => $dbOrigen,
                        'destino' => $dbDestino,
                        'exit_code' => $dumpResult->exitCode(),
                        'stderr' => $sanitizedError,
                    ]);
                }

                return $error;
            }

            $remainingSeconds = (int) floor($deadline - microtime(true));
            if ($remainingSeconds < 1) {
                $error = 'Se agotó el presupuesto de tiempo al clonar la base de datos antes de iniciar la importación con mysql.';
                $emit('error', $error);
                Log::error('CrearNuevoCiclo timeout budget exhausted before mysql import', [
                    'origen' => $dbOrigen,
                    'destino' => $dbDestino,
                    'timeout_budget_seconds' => $this->processTimeoutSeconds,
                ]);

                return $error;
            }

            $stream = fopen($dumpFile, 'rb');
            if ($stream === false) {
                $error = 'No se pudo leer el archivo temporal de respaldo.';
                $emit('error', $error);

                return $error;
            }

            $importCommand = array_merge(['mysql'], $connectionArgs, [$dbDestino]);

            $importResult = Process::timeout($remainingSeconds)->env($env)->input($stream)->run($importCommand);

            if ($importResult->failed()) {
                $error = 'Error al importar el respaldo en la nueva base de datos con mysql.';
                $emit('error', $error);
                $sanitizedError = $this->sanitizeProcessError($importResult->errorOutput(), $params['password']);
                if ($sanitizedError !== '') {
                    $emit('line', $sanitizedError);
                    Log::error('CrearNuevoCiclo mysql import failed', [
                        'origen' => $dbOrigen,
                        'destino' => $dbDestino,
                        'exit_code' => $importResult->exitCode(),
                        'stderr' => $sanitizedError,
                    ]);
                }

                return $error;
            }

            return null;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            if (is_file($dumpFile)) {
                @unlink($dumpFile);
            }
        }
    }

    /**
     * Build child process environment preserving Windows WinSock/runtime variables
     * that Symfony Process may drop under Apache/HTTP SAPIs (preventing WinSock 10106).
     *
     * @return array<string, string>
     */
    private function buildProcessEnvironment(string $password): array
    {
        $env = [];

        if (PHP_OS_FAMILY === 'Windows') {
            $systemRoot = getenv('SystemRoot') ?: (getenv('WINDIR') ?: 'C:\\Windows');
            $env['SystemRoot'] = (string) $systemRoot;
            $env['WINDIR'] = (string) (getenv('WINDIR') ?: $systemRoot);

            foreach (['PATH', 'PATHEXT', 'COMSPEC', 'TEMP', 'TMP'] as $var) {
                $value = getenv($var);
                if (is_string($value) && $value !== '') {
                    $env[$var] = $value;
                }
            }
        }

        if ($password !== '') {
            $env['MYSQL_PWD'] = $password;
        }

        return $env;
    }

    private function sanitizeProcessError(string $errorOutput, string $password): string
    {
        $trimmed = trim($errorOutput);
        if ($trimmed === '' || $password === '') {
            return $trimmed;
        }

        return str_replace($password, '[REDACTED]', $trimmed);
    }

    /**
     * @return array{excepcion: int, regular: int, sin_cambios: int}
     */
    private function promoverEstudiantes(string $connectionName = 'mysql'): array
    {
        $countExcepcion = 0;
        $countGeneral = 0;
        $countGraduados = 0;

        // 1. Obtener ID del grado máximo (Asumimos que el ID más alto es el grado 11)
        $maxGradoId = DB::connection($connectionName)->table('grados')->max('id');

        // 2. Listado de excepciones (Repitentes o Promoción Anticipada)
        $excepciones = DB::connection($connectionName)->table('usuarios_promovidos')->pluck('grado_destino', 'usuario_id');

        // 3. Todos los estudiantes matriculados
        $matriculas = DB::connection($connectionName)->table('usuario_grado')->get();

        foreach ($matriculas as $matricula) {
            $nuevoGrado = null;
            $esGraduado = false;

            if (isset($excepciones[$matricula->usuario_id])) {
                $nuevoGrado = $excepciones[$matricula->usuario_id];
                $countExcepcion++;
            } elseif ($matricula->grado_id < $maxGradoId) {
                $nuevoGrado = $matricula->grado_id + 1;
                $countGeneral++;
            } else {
                $esGraduado = true;
                $countGraduados++;
            }

            if ($nuevoGrado) {
                DB::connection($connectionName)->table('usuario_grado')
                    ->where('id', $matricula->id)
                    ->update([
                        'grado_id' => $nuevoGrado,
                        'updated_at' => now(),
                    ]);
            } elseif ($esGraduado) {
                DB::connection($connectionName)->table('usuario_grado')->delete($matricula->id);
            }
        }

        return [
            'excepcion' => $countExcepcion,
            'regular' => $countGeneral,
            'sin_cambios' => $countGraduados,
        ];
    }
}
