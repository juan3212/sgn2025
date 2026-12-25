<?php

namespace Tests\Unit\Console;

use App\Jobs\CrearNuevoCicloJob;
use App\Services\CrearNuevoCicloService;
use App\Services\SchoolDatabaseManager;
use DomainException;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyProcessTimedOutException;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

class CrearNuevoCicloTest extends TestCase
{
    private FakeCicloDbManager $fakeDb;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('cache.default', 'array');
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.schema_cache_store', 'array');
        Config::set('database.connections.mysql.host', '127.0.0.1');
        Config::set('database.connections.mysql.port', '3306');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.username', 'root');
        Config::set('database.connections.mysql.password', 'p@ss%"word$1');
        Config::set('database.connections.mysql.url', null);

        Cache::store('array')->flush();

        $this->fakeDb = new FakeCicloDbManager(['sgn2026']);
        DB::swap($this->fakeDb);
    }

    public function test_rejects_invalid_year_and_existing_schema(): void
    {
        Process::fake();

        $this->assertSame(1, Artisan::call('app:crear-nuevo-ciclo', ['year' => 'abc']));
        $this->assertSame(1, Artisan::call('app:crear-nuevo-ciclo', ['year' => '2026']));

        Process::assertNothingRan();
        $this->assertEmpty($this->fakeDb->statements);
    }

    public function test_drops_database_and_aborts_when_mysqldump_fails(): void
    {
        Process::fake(function (PendingProcess $process) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysqldump') {
                return Process::result(output: '', errorOutput: 'mysqldump failed', exitCode: 2);
            }

            return Process::result(output: '', exitCode: 0);
        });

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);

        $this->assertSame(1, $exitCode);
        $this->assertContains('CREATE DATABASE `sgn2027` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $this->fakeDb->statements);
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));

        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'mysqldump');
        Process::assertNotRan(fn (PendingProcess $process): bool => is_array($process->command) && $process->command[0] === 'mysql');
    }

    public function test_drops_database_and_aborts_when_mysql_import_fails(): void
    {
        Process::fake(function (PendingProcess $process) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysql') {
                return Process::result(output: '', errorOutput: 'import failed', exitCode: 1);
            }

            return Process::result(output: '', exitCode: 0);
        });

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);

        $this->assertSame(1, $exitCode);
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
    }

    public function test_clones_with_mysql_pwd_env_restores_connection_and_invalidates_cache_only_after_completion(): void
    {
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $this->fakeDb->existingTables = ['notas', 'jobs', 'failed_jobs', 'job_batches', 'sessions'];

        $manager = new SchoolDatabaseManager;
        $cacheKey = $manager->schemaCacheKey('sgn2027', 'mysql');
        Cache::store('array')->put($cacheKey, true, 300);

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        // In sync mode (without --sync), detailed table cleanup and promotion output is preserved
        $this->assertStringContainsString('Tabla notas limpiada.', $output);
        $this->assertStringContainsString('Resumen de Promoción:', $output);
        $this->assertStringContainsString('=== PROCESO COMPLETADO ===', $output);

        // Password passed via MYSQL_PWD env, never exposed in command argv
        Process::assertRan(function (PendingProcess $process): bool {
            if (! is_array($process->command) || $process->command[0] !== 'mysqldump') {
                return false;
            }
            $joined = implode(' ', $process->command);
            $windowsEnvOk = PHP_OS_FAMILY !== 'Windows'
                || (! empty($process->environment['SystemRoot']) && ! empty($process->environment['WINDIR']));

            return ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1'
                && $windowsEnvOk
                && ! str_contains($joined, 'p@ss')
                && ! str_contains($joined, '--password');
        });

        Process::assertRan(function (PendingProcess $process): bool {
            if (! is_array($process->command) || $process->command[0] !== 'mysql') {
                return false;
            }
            $joined = implode(' ', $process->command);
            $windowsEnvOk = PHP_OS_FAMILY !== 'Windows'
                || (! empty($process->environment['SystemRoot']) && ! empty($process->environment['WINDIR']));

            return ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1'
                && $windowsEnvOk
                && ! str_contains($joined, 'p@ss')
                && ! str_contains($joined, '--password');
        });

        // Connection restored back to origin and FK checks re-enabled
        $this->assertSame(['notas', 'jobs', 'failed_jobs', 'job_batches', 'sessions'], $this->fakeDb->truncatedTables);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());
        $this->assertContains('SET FOREIGN_KEY_CHECKS=0;', $this->fakeDb->statements);
        $this->assertContains('SET FOREIGN_KEY_CHECKS=1;', $this->fakeDb->statements);

        // Schema cache invalidated after full completion
        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_restores_origin_connection_and_drops_partial_db_in_finally_when_cleanup_and_fk_restore_throw(): void
    {
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $this->fakeDb->existingTables = ['notas'];
        $this->fakeDb->throwOnTruncate = true;
        $this->fakeDb->throwOnFkEnable = true;

        $manager = new SchoolDatabaseManager;
        $cacheKey = $manager->schemaCacheKey('sgn2027', 'mysql');
        Cache::store('array')->put($cacheKey, true, 300);

        $caught = false;
        try {
            Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);
        } catch (RuntimeException $e) {
            $caught = ($e->getMessage() === 'truncate failed');
        }

        $this->assertTrue($caught, 'Original truncate exception must propagate without being masked by FK restore error');
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        // Cache must NOT have been invalidated because the process did not finish cleanly
        $this->assertTrue(Cache::store('array')->get($cacheKey));
    }

    public function test_restores_origin_config_and_drops_partial_db_when_reconnect_to_destination_fails(): void
    {
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $this->fakeDb->failReconnectTo = 'sgn2027';

        $caught = false;
        try {
            Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);
        } catch (RuntimeException $e) {
            $caught = ($e->getMessage() === 'reconnect failed');
        }

        $this->assertTrue($caught);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
    }

    public function test_enqueues_crear_nuevo_ciclo_job_on_heavy_queue_with_requested_by_and_without_credentials(): void
    {
        Config::set('queue.default', 'database');
        Queue::fake();
        Process::fake();

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', [
            'year' => '2027',
            '--requested-by' => 77,
        ]);

        $this->assertSame(0, $exitCode);
        Process::assertNothingRan();

        Queue::assertPushedOn('heavy', CrearNuevoCicloJob::class, function (CrearNuevoCicloJob $job): bool {
            $serialized = serialize($job);

            return $job->year === '2027'
                && $job->schoolDatabase === 'sgn2026'
                && $job->databaseConnection === 'mysql'
                && $job->requestedBy === 77
                && $job->connection === 'database_long'
                && $job->tries === 1
                && $job->timeout === 1800
                && ! str_contains($serialized, 'p@ss')
                && ! str_contains($serialized, 'MYSQL_PWD');
        });

        $retryAfter = (int) Config::get('queue.connections.database_long.retry_after');
        $this->assertGreaterThan(1800, $retryAfter);
        $this->assertGreaterThan(CrearNuevoCicloService::PROCESS_TIMEOUT_SECONDS, 1800);
    }

    public function test_sync_option_runs_immediately_even_when_queue_is_database(): void
    {
        Config::set('queue.default', 'database');
        Queue::fake();
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027', '--sync' => true]);

        $this->assertSame(0, $exitCode);
        Queue::assertNothingPushed();

        Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
            && $process->command[0] === 'mysqldump'
            && ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1');
    }

    public function test_job_switches_worker_to_origin_school_database_clones_and_restores_worker_database(): void
    {
        $this->fakeDb->existingSchemas = ['sgn2026', 'sgn2025'];
        $this->fakeDb->connection('mysql');

        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $job = new CrearNuevoCicloJob('2027', 'sgn2025', 'mysql', 42);
        $service = new CrearNuevoCicloService(new SchoolDatabaseManager);

        $this->assertCount(2, $job->middleware());
        $this->runJobThroughMiddleware($job, static function (CrearNuevoCicloJob $queuedJob) use ($service): void {
            $queuedJob->handle($service);
        });

        Process::assertRan(function (PendingProcess $process): bool {
            return is_array($process->command)
                && $process->command[0] === 'mysqldump'
                && in_array('sgn2025', $process->command, true)
                && ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1';
        });

        Process::assertRan(function (PendingProcess $process): bool {
            return is_array($process->command)
                && $process->command[0] === 'mysql'
                && in_array('sgn2027', $process->command, true)
                && ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1';
        });

        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());
    }

    public function test_without_school_cycle_overlapping_skips_duplicate_concurrent_year_execution(): void
    {
        $this->fakeDb->existingSchemas = ['sgn2026', 'sgn2025'];
        Process::fake();

        $lock = Cache::store('array')->lock('school-cycle-overlap:2027', 60);
        $this->assertTrue($lock->get());

        try {
            $job = new CrearNuevoCicloJob('2027', 'sgn2025', 'mysql', 42);
            $service = new CrearNuevoCicloService(new SchoolDatabaseManager);

            $this->runJobThroughMiddleware($job, static function (CrearNuevoCicloJob $queuedJob) use ($service): void {
                $queuedJob->handle($service);
            });

            Process::assertNothingRan();
            $this->assertEmpty($this->fakeDb->statements);
        } finally {
            $lock->release();
        }
    }

    public function test_job_throws_domain_exception_scrubs_password_restores_worker_db_and_logs_failed(): void
    {
        $this->fakeDb->existingSchemas = ['sgn2026', 'sgn2025'];
        $this->fakeDb->connection('mysql');

        Process::fake(function (PendingProcess $process) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysqldump') {
                return Process::result(
                    output: '',
                    errorOutput: 'Access denied using password p@ss%"word$1',
                    exitCode: 2
                );
            }

            return Process::result(output: '', exitCode: 0);
        });

        $loggedContexts = [];
        Log::shouldReceive('error')->atLeast()->once()->andReturnUsing(function ($message, $context = []) use (&$loggedContexts) {
            $loggedContexts[] = [$message, $context];
        });

        $job = new CrearNuevoCicloJob('2027', 'sgn2025', 'mysql', 7);
        $service = new CrearNuevoCicloService(new SchoolDatabaseManager);

        $caughtException = null;
        try {
            $this->runJobThroughMiddleware($job, static function (CrearNuevoCicloJob $queuedJob) use ($service): void {
                $queuedJob->handle($service);
            });
        } catch (DomainException $e) {
            $caughtException = $e;
        }

        $this->assertInstanceOf(DomainException::class, $caughtException);
        $job->failed($caughtException);

        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());

        $serializedLogs = (string) json_encode($loggedContexts);
        $this->assertStringNotContainsString('p@ss%"word$1', $serializedLogs);
        $this->assertStringContainsString('[REDACTED]', $serializedLogs);
        $this->assertStringContainsString('CrearNuevoCicloJob failed permanently', $serializedLogs);
    }

    public function test_dispatch_from_non_default_school_year_routes_database_queue_without_purging_spatie_or_switching_to_missing_fallback(): void
    {
        $this->fakeDb->existingSchemas = ['sgn2026', 'sgn2025'];
        Config::set('queue.default', 'database');
        Config::set('queue.connections.database_long.connection', null);

        $registrar = app(PermissionRegistrar::class);
        $globalKey = $registrar->cacheKey;
        Cache::store('array')->put($globalKey, ['sentinel' => 'sgn2026'], 300);

        $manager = new SchoolDatabaseManager;
        $this->fakeDb->connection('mysql');
        $manager->switchDatabase('mysql', 'sgn2025');
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));

        $dbDuringDispatch = null;
        $manager->dispatchOnQueueDatabase(function () use (&$dbDuringDispatch): void {
            $dbDuringDispatch = Config::get('database.connections.mysql.database');
        }, 'mysql', 'database_long');

        $this->assertSame('sgn2026', $dbDuringDispatch);
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
        // Global Spatie cache entry MUST remain untouched during queue dispatch
        $this->assertSame(['sentinel' => 'sgn2026'], Cache::store('array')->get($globalKey));

        // When default_school_database and default_school_url are unset, stay safely on current DB instead of failing on speculative sgn(Y+1)
        Config::set('database.default_school_database', null);
        Config::set('database.default_school_url', null);

        $dbDuringFallbackDispatch = null;
        $manager->dispatchOnQueueDatabase(function () use (&$dbDuringFallbackDispatch): void {
            $dbDuringFallbackDispatch = Config::get('database.connections.mysql.database');
        }, 'mysql', 'database_long');

        $this->assertSame('sgn2025', $dbDuringFallbackDispatch);
    }

    public function test_drops_database_and_deletes_temp_file_when_mysqldump_throws_process_timed_out_exception(): void
    {
        $capturedDumpFile = null;

        Process::fake(function (PendingProcess $process) use (&$capturedDumpFile) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysqldump') {
                foreach ($process->command as $arg) {
                    if (is_string($arg) && str_starts_with($arg, '--result-file=')) {
                        $capturedDumpFile = substr($arg, strlen('--result-file='));
                    }
                }

                throw new ProcessTimedOutException(
                    new SymfonyProcessTimedOutException(new SymfonyProcess(['mysqldump']), SymfonyProcessTimedOutException::TYPE_GENERAL),
                    Process::result(output: '', errorOutput: 'mysqldump timed out', exitCode: 124),
                );
            }

            return Process::result(output: '', exitCode: 0);
        });

        $caught = false;
        try {
            Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);
        } catch (ProcessTimedOutException) {
            $caught = true;
        }

        $this->assertTrue($caught);
        $this->assertContains('CREATE DATABASE `sgn2027` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci', $this->fakeDb->statements);
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertNotNull($capturedDumpFile);
        $this->assertFalse(is_file($capturedDumpFile));
    }

    public function test_drops_database_and_deletes_temp_file_when_mysql_import_throws_process_timed_out_exception(): void
    {
        $capturedDumpFile = null;

        Process::fake(function (PendingProcess $process) use (&$capturedDumpFile) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysqldump') {
                foreach ($process->command as $arg) {
                    if (is_string($arg) && str_starts_with($arg, '--result-file=')) {
                        $capturedDumpFile = substr($arg, strlen('--result-file='));
                    }
                }

                return Process::result(output: '', exitCode: 0);
            }

            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysql') {
                throw new ProcessTimedOutException(
                    new SymfonyProcessTimedOutException(new SymfonyProcess(['mysql']), SymfonyProcessTimedOutException::TYPE_GENERAL),
                    Process::result(output: '', errorOutput: 'mysql timed out', exitCode: 124),
                );
            }

            return Process::result(output: '', exitCode: 0);
        });

        $caught = false;
        try {
            Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);
        } catch (ProcessTimedOutException) {
            $caught = true;
        }

        $this->assertTrue($caught);
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertNotNull($capturedDumpFile);
        $this->assertFalse(is_file($capturedDumpFile));
    }

    public function test_shares_total_timeout_budget_and_aborts_before_mysql_when_budget_is_exhausted(): void
    {
        $capturedDumpFile = null;

        Process::fake(function (PendingProcess $process) use (&$capturedDumpFile) {
            if (is_array($process->command) && ($process->command[0] ?? null) === 'mysqldump') {
                foreach ($process->command as $arg) {
                    if (is_string($arg) && str_starts_with($arg, '--result-file=')) {
                        $capturedDumpFile = substr($arg, strlen('--result-file='));
                    }
                }

                // Exhaust the 1-second shared budget during mysqldump
                usleep(1_050_000);

                return Process::result(output: '', exitCode: 0);
            }

            return Process::result(output: '', exitCode: 0);
        });

        $service = new CrearNuevoCicloService(new SchoolDatabaseManager, processTimeoutSeconds: 1);
        $result = $service->ejecutar('2027');

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('presupuesto de tiempo', (string) ($result['error'] ?? ''));
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertNotNull($capturedDumpFile);
        $this->assertFalse(is_file($capturedDumpFile));

        Process::assertNotRan(fn (PendingProcess $process): bool => is_array($process->command) && ($process->command[0] ?? null) === 'mysql');
    }

    public function test_sync_execution_rejects_concurrent_run_when_cycle_lock_is_held_and_logs_requested_by_on_success(): void
    {
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $lock = Cache::store('array')->lock(CrearNuevoCicloService::lockKey('2027'), 60);
        $this->assertTrue($lock->get());

        try {
            $exitCode = Artisan::call('app:crear-nuevo-ciclo', [
                'year' => '2027',
                '--sync' => true,
                '--requested-by' => 55,
            ]);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Ya existe una creación en curso', Artisan::output());
            Process::assertNothingRan();
            $this->assertEmpty($this->fakeDb->statements);
            // Lock must still be owned by the active holder (not released by rejected attempt)
            $this->assertFalse(Cache::store('array')->lock(CrearNuevoCicloService::lockKey('2027'), 60)->get());
        } finally {
            $lock->release();
        }

        // Once lock is released, --sync succeeds and logs requested_by
        $loggedInfo = [];
        Log::shouldReceive('info')->atLeast()->once()->andReturnUsing(function ($message, $context = []) use (&$loggedInfo): void {
            $loggedInfo[] = [$message, $context];
        });

        $exitCodeAfter = Artisan::call('app:crear-nuevo-ciclo', [
            'year' => '2027',
            '--sync' => true,
            '--requested-by' => 55,
        ]);

        $this->assertSame(0, $exitCodeAfter);
        $matched = collect($loggedInfo)->contains(fn (array $entry): bool => $entry[0] === 'CrearNuevoCiclo completed'
            && ($entry[1]['requested_by'] ?? null) === 55
            && ($entry[1]['destino'] ?? null) === 'sgn2027');
        $this->assertTrue($matched);
    }

    private function runJobThroughMiddleware(object $job, callable $handler): void
    {
        (new Pipeline($this->app))
            ->send($job)
            ->through($job->middleware())
            ->then(static function (object $passedJob) use ($handler): void {
                $handler($passedJob);
            });
    }
}

class FakeCicloSchemaBuilder
{
    public function __construct(
        private FakeCicloDbManager $manager
    ) {}

    public function hasTable(string $table): bool
    {
        return in_array($table, $this->manager->existingTables, true);
    }
}

class FakeCicloQueryBuilder
{
    public function __construct(
        private string $table,
        private FakeCicloDbManager $manager
    ) {}

    public function truncate(): void
    {
        if ($this->manager->throwOnTruncate) {
            throw new RuntimeException('truncate failed');
        }
        $this->manager->truncatedTables[] = $this->table;
    }

    public function max(string $column): int
    {
        return 11;
    }

    public function pluck(string $column, ?string $key = null): Collection
    {
        return collect([]);
    }

    public function get(): Collection
    {
        return collect([]);
    }
}

class FakeCicloConnection
{
    public function __construct(
        private string $database,
        private FakeCicloDbManager $manager
    ) {}

    public function getDatabaseName(): string
    {
        return $this->database;
    }

    public function getSchemaBuilder(): FakeCicloSchemaBuilder
    {
        return new FakeCicloSchemaBuilder($this->manager);
    }

    public function select(string $query, array $bindings = []): array
    {
        $schema = $bindings[0] ?? '';

        return in_array($schema, $this->manager->existingSchemas, true)
            ? [(object) ['SCHEMA_NAME' => $schema]]
            : [];
    }

    public function statement(string $sql): bool
    {
        $this->manager->statements[] = $sql;

        if ($sql === 'SET FOREIGN_KEY_CHECKS=1;' && $this->manager->throwOnFkEnable) {
            throw new RuntimeException('lost connection during FK restore');
        }

        return true;
    }

    public function table(string $table): FakeCicloQueryBuilder
    {
        return new FakeCicloQueryBuilder($table, $this->manager);
    }
}

class FakeCicloDbManager
{
    /** @var array<int, string> */
    public array $statements = [];

    /** @var array<int, string> */
    public array $truncatedTables = [];

    /** @var array<int, string> */
    public array $existingTables = [];

    public bool $throwOnTruncate = false;

    public bool $throwOnFkEnable = false;

    public ?string $failReconnectTo = null;

    /** @var array<string, FakeCicloConnection> */
    private array $connections = [];

    /**
     * @param  array<int, string>  $existingSchemas
     */
    public function __construct(
        public array $existingSchemas
    ) {}

    public function connection(?string $name = null): FakeCicloConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');

        if (! isset($this->connections[$name])) {
            $db = (string) Config::get("database.connections.{$name}.database", '');
            $this->connections[$name] = new FakeCicloConnection($db, $this);
        }

        return $this->connections[$name];
    }

    public function getConnections(): array
    {
        return $this->connections;
    }

    public function purge(?string $name = null): void
    {
        $name ??= (string) Config::get('database.default', 'mysql');
        unset($this->connections[$name]);
    }

    public function reconnect(?string $name = null): FakeCicloConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');
        unset($this->connections[$name]);

        $targetDb = (string) Config::get("database.connections.{$name}.database", '');
        if ($this->failReconnectTo !== null && $targetDb === $this->failReconnectTo) {
            throw new RuntimeException('reconnect failed');
        }

        return $this->connection($name);
    }
}
