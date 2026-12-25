<?php

namespace Tests\Unit\Console;

use App\Jobs\CrearNuevoCicloJob;
use App\Services\CrearNuevoCicloService;
use App\Services\SchoolDatabaseManager;
use DomainException;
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

        $this->fakeDb->existingTables = ['notas'];

        $manager = new SchoolDatabaseManager;
        $cacheKey = $manager->schemaCacheKey('sgn2027', 'mysql');
        Cache::store('array')->put($cacheKey, true, 300);

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);

        $this->assertSame(0, $exitCode);

        // Password passed via MYSQL_PWD env, never exposed in command argv
        Process::assertRan(function (PendingProcess $process): bool {
            if (! is_array($process->command) || $process->command[0] !== 'mysqldump') {
                return false;
            }
            $joined = implode(' ', $process->command);

            return ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1'
                && ! str_contains($joined, 'p@ss')
                && ! str_contains($joined, '--password');
        });

        Process::assertRan(function (PendingProcess $process): bool {
            if (! is_array($process->command) || $process->command[0] !== 'mysql') {
                return false;
            }
            $joined = implode(' ', $process->command);

            return ($process->environment['MYSQL_PWD'] ?? null) === 'p@ss%"word$1'
                && ! str_contains($joined, 'p@ss')
                && ! str_contains($joined, '--password');
        });

        // Connection restored back to origin and FK checks re-enabled
        $this->assertSame(['notas'], $this->fakeDb->truncatedTables);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());
        $this->assertContains('SET FOREIGN_KEY_CHECKS=0;', $this->fakeDb->statements);
        $this->assertContains('SET FOREIGN_KEY_CHECKS=1;', $this->fakeDb->statements);

        // Schema cache invalidated after full completion
        $this->assertNull(Cache::store('array')->get($cacheKey));
    }

    public function test_restores_origin_connection_in_finally_even_when_cleanup_and_fk_restore_throw(): void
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
        // Cache must NOT have been invalidated because the process did not finish cleanly
        $this->assertTrue(Cache::store('array')->get($cacheKey));
    }

    public function test_restores_origin_config_when_reconnect_to_destination_fails(): void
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
    }

    public function test_enqueues_crear_nuevo_ciclo_job_when_queue_is_async_without_exposing_credentials(): void
    {
        Config::set('queue.default', 'database');
        Queue::fake();
        Process::fake();

        $exitCode = Artisan::call('app:crear-nuevo-ciclo', ['year' => '2027']);

        $this->assertSame(0, $exitCode);
        Process::assertNothingRan();

        Queue::assertPushed(CrearNuevoCicloJob::class, function (CrearNuevoCicloJob $job): bool {
            $serialized = serialize($job);

            return $job->year === '2027'
                && $job->schoolDatabase === 'sgn2026'
                && $job->databaseConnection === 'mysql'
                && ! str_contains($serialized, 'p@ss')
                && ! str_contains($serialized, 'MYSQL_PWD');
        });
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
        // Simulate a long-running worker currently connected to default sgn2026
        $this->fakeDb->connection('mysql');

        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        $job = new CrearNuevoCicloJob('2027', 'sgn2025', 'mysql', 42);
        $service = new CrearNuevoCicloService(new SchoolDatabaseManager);

        $middleware = $job->middleware();
        $this->assertCount(1, $middleware);

        $middleware[0]->handle($job, static function (CrearNuevoCicloJob $queuedJob) use ($service): void {
            $queuedJob->handle($service);
        });

        // Must have dumped from sgn2025 (the job's school database), not the worker's default sgn2026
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

        // Worker MUST be restored back to sgn2026 after job completes
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());
    }

    public function test_job_throws_domain_exception_scrubs_password_and_restores_worker_db_on_failure(): void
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

        $caught = false;
        try {
            $job->middleware()[0]->handle($job, static function (CrearNuevoCicloJob $queuedJob) use ($service): void {
                $queuedJob->handle($service);
            });
        } catch (DomainException) {
            $caught = true;
        }

        $this->assertTrue($caught);
        $this->assertContains('DROP DATABASE `sgn2027`', $this->fakeDb->statements);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $this->fakeDb->connection('mysql')->getDatabaseName());

        $serializedLogs = json_encode($loggedContexts);
        $this->assertStringNotContainsString('p@ss%"word$1', (string) $serializedLogs);
        $this->assertStringContainsString('[REDACTED]', (string) $serializedLogs);
    }

    public function test_dispatch_from_non_default_school_year_routes_database_queue_to_default_schema(): void
    {
        $this->fakeDb->existingSchemas = ['sgn2026', 'sgn2025'];
        Config::set('queue.default', 'database');
        Config::set('queue.connections.database.connection', null);

        $manager = new SchoolDatabaseManager;
        $this->fakeDb->connection('mysql');
        $manager->switchDatabase('mysql', 'sgn2025');
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));

        $dbDuringDispatch = null;
        $manager->dispatchOnQueueDatabase(function () use (&$dbDuringDispatch): void {
            $dbDuringDispatch = Config::get('database.connections.mysql.database');
        }, 'mysql');

        $this->assertSame('sgn2026', $dbDuringDispatch);
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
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
