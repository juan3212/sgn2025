<?php

namespace Tests\Unit\Database;

use App\Http\Middleware\SetDatabaseConnection;
use App\Services\SchoolDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use ReflectionProperty;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SetDatabaseConnectionTest extends TestCase
{
    private FakeSchoolDbManager $fakeDb;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('cache.default', 'array');
        Config::set('session.driver', 'array');
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.default_school_url', null);
        Config::set('database.schema_cache_store', 'array');
        Config::set('database.schema_cache_ttl', 300);
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);

        Cache::store('array')->flush();
        Session::flush();

        $this->fakeDb = new FakeSchoolDbManager(['sgn2026', 'sgn2025', 'sgn2024']);
        DB::swap($this->fakeDb);
    }

    public function test_caches_positive_schema_existence_and_avoids_redundant_reconnects(): void
    {
        $middleware = new SetDatabaseConnection(new SchoolDatabaseManager);
        $next = static fn (Request $req): Response => new Response('ok', 200);

        // First request: cache miss -> 1 INFORMATION_SCHEMA query, 0 purge/reconnect because DB matches
        $response1 = $middleware->handle(Request::create('/dashboard'), $next);
        $this->assertSame(200, $response1->getStatusCode());
        $this->assertSame(1, $this->fakeDb->selectCalls);
        $this->assertSame(0, $this->fakeDb->purgeCalls);
        $this->assertSame(0, $this->fakeDb->reconnectCalls);

        // Second request: cache hit -> 0 extra queries, 0 purge/reconnect
        $response2 = $middleware->handle(Request::create('/dashboard'), $next);
        $this->assertSame(200, $response2->getStatusCode());
        $this->assertSame(1, $this->fakeDb->selectCalls);
        $this->assertSame(0, $this->fakeDb->purgeCalls);
        $this->assertSame(0, $this->fakeDb->reconnectCalls);
    }

    public function test_does_not_cache_negative_schema_results(): void
    {
        $manager = new SchoolDatabaseManager;

        $this->assertFalse($manager->schemaExists('sgn2099', 'mysql'));
        $this->assertSame(1, $this->fakeDb->selectCalls);

        // Once the schema is created (even manually outside Artisan), it is recognized immediately
        $this->fakeDb->addSchema('sgn2099');
        $this->assertTrue($manager->schemaExists('sgn2099', 'mysql'));
        $this->assertSame(2, $this->fakeDb->selectCalls);

        // Positive result is now cached
        $this->assertTrue($manager->schemaExists('sgn2099', 'mysql'));
        $this->assertSame(2, $this->fakeDb->selectCalls);
    }

    public function test_consecutive_requests_preserve_immutable_default_year(): void
    {
        $middleware = new SetDatabaseConnection(new SchoolDatabaseManager);
        $next = static fn (Request $req): Response => new Response('ok', 200);

        // Request 1 switches to 2024 (mutating database.connections.mysql.database)
        Session::put('school_year', '2024');
        $response1 = $middleware->handle(Request::create('/dashboard'), $next);
        $this->assertSame(200, $response1->getStatusCode());
        $this->assertSame('sgn2024', Config::get('database.connections.mysql.database'));

        // Request 2 has no school_year in session -> must return to immutable default sgn2026, NOT sgn2024
        Session::forget('school_year');
        $response2 = $middleware->handle(Request::create('/dashboard'), $next);
        $this->assertSame(200, $response2->getStatusCode());
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
    }

    public function test_lazy_config_update_without_eager_reconnect_when_no_active_connection_exists(): void
    {
        $manager = new SchoolDatabaseManager;

        // Pre-warm schema cache so DB::connection() is never opened
        Cache::store('array')->put($manager->schemaCacheKey('sgn2025', 'mysql'), true, 300);

        $middleware = new SetDatabaseConnection($manager);
        Session::put('school_year', '2025');

        $response = $middleware->handle(
            Request::create('/dashboard'),
            static fn (): Response => new Response('ok', 200)
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
        $this->assertSame(0, $this->fakeDb->purgeCalls);
        $this->assertSame(0, $this->fakeDb->reconnectCalls);
    }

    public function test_purges_and_reconnects_once_when_active_connection_changes_database(): void
    {
        $manager = new SchoolDatabaseManager;
        $middleware = new SetDatabaseConnection($manager);
        $next = static fn (): Response => new Response('ok', 200);

        // Simulate an already-active connection on sgn2026
        $this->fakeDb->connection('mysql');

        Session::put('school_year', '2025');
        $middleware->handle(Request::create('/dashboard'), $next);

        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2025', $this->fakeDb->connection('mysql')->getDatabaseName());
        $this->assertSame(1, $this->fakeDb->purgeCalls);
        $this->assertSame(1, $this->fakeDb->reconnectCalls);

        // Subsequent request on same DB triggers no additional purge/reconnect
        $middleware->handle(Request::create('/dashboard'), $next);
        $this->assertSame(1, $this->fakeDb->purgeCalls);
        $this->assertSame(1, $this->fakeDb->reconnectCalls);
    }

    public function test_decouples_schema_cache_store_from_mysql_database_store_and_purges_stale_database_store(): void
    {
        Config::set('database.schema_cache_store', null);
        Config::set('cache.default', 'database');
        Config::set('cache.stores.database.connection', null);

        $manager = new SchoolDatabaseManager;

        // Must NOT use DatabaseStore when cache.default=database uses the same mysql connection
        $repo = $manager->schemaCacheRepository('mysql');
        $this->assertNotInstanceOf(\Illuminate\Cache\DatabaseStore::class, $repo->getStore());

        // Simulate a resolved 'database' cache store present in CacheManager before switching DB
        $cacheManager = Cache::getFacadeRoot();
        $storesProp = new ReflectionProperty($cacheManager, 'stores');
        $storesProp->setAccessible(true);
        $stores = $storesProp->getValue($cacheManager);
        $stores['database'] = Cache::store('array');
        $storesProp->setValue($cacheManager, $stores);

        $this->fakeDb->connection('mysql');
        $manager->switchDatabase('mysql', 'sgn2025');

        $storesAfter = $storesProp->getValue($cacheManager);
        $this->assertArrayNotHasKey('database', $storesAfter);
    }

    public function test_invalid_school_year_aborts_with_400(): void
    {
        $middleware = new SetDatabaseConnection(new SchoolDatabaseManager);
        Session::put('school_year', '20.5');

        $this->expectException(HttpException::class);
        try {
            $middleware->handle(Request::create('/dashboard'), static fn (): Response => new Response('ok'));
        } catch (HttpException $e) {
            $this->assertSame(400, $e->getStatusCode());
            throw $e;
        }
    }

    public function test_non_existent_year_resets_session_and_redirects_appropriately_for_auth_and_guest(): void
    {
        $middleware = new SetDatabaseConnection(new SchoolDatabaseManager);
        $next = static fn (): Response => new Response('ok', 200);

        // Authenticated user -> redirect to dashboard
        Auth::shouldReceive('check')->once()->andReturn(true);
        Session::put('school_year', '2099');
        $authResponse = $middleware->handle(Request::create('/materias', 'GET'), $next);
        $this->assertSame(302, $authResponse->getStatusCode());
        $this->assertSame(route('dashboard'), $authResponse->headers->get('Location'));
        $this->assertSame('2026', Session::get('school_year'));

        // Guest on public GET route -> redirect to current URL (avoiding dashboard -> login double hop)
        Auth::shouldReceive('check')->once()->andReturn(false);
        Session::put('school_year', '2099');
        $guestGetResponse = $middleware->handle(Request::create('http://localhost/login', 'GET'), $next);
        $this->assertSame(302, $guestGetResponse->getStatusCode());
        $this->assertSame('http://localhost/login', $guestGetResponse->headers->get('Location'));
        $this->assertSame('2026', Session::get('school_year'));

        // Guest on public POST route -> redirect to login
        Auth::shouldReceive('check')->once()->andReturn(false);
        Session::put('school_year', '2099');
        $guestPostResponse = $middleware->handle(Request::create('http://localhost/login', 'POST'), $next);
        $this->assertSame(302, $guestPostResponse->getStatusCode());
        $this->assertSame(route('login'), $guestPostResponse->headers->get('Location'));
        $this->assertSame('2026', Session::get('school_year'));
    }

    public function test_supports_db_url_mariadb_and_next_year_fallback_without_env_calls(): void
    {
        // Fallback when default_school_database and default_school_url are unset (must NOT fall back to 'laravel')
        Config::set('database.default_school_database', null);
        Config::set('database.default_school_url', null);
        $manager = new SchoolDatabaseManager;
        $expectedFallbackYear = (string) ((int) date('Y') + 1);
        $this->assertSame('sgn'.$expectedFallbackYear, $manager->resolveDefaultDatabase());
        $this->assertSame($expectedFallbackYear, $manager->resolveDefaultYear());

        // DB_URL support for default year and switching DB (hydrates credentials & clears url)
        Config::set('database.default_school_url', 'mysql://dbuser:s3cr3t@10.0.0.5:3307/sgn2026');
        Config::set('database.connections.mysql.url', 'mysql://dbuser:s3cr3t@10.0.0.5:3307/sgn2026');
        $this->assertSame('sgn2026', $manager->resolveDefaultDatabase());
        $this->assertSame('2026', $manager->resolveDefaultYear());

        $manager->switchDatabase('mysql', 'sgn2025');
        $this->assertNull(Config::get('database.connections.mysql.url'));
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
        $this->assertSame('10.0.0.5', Config::get('database.connections.mysql.host'));
        $this->assertSame(3307, Config::get('database.connections.mysql.port'));
        $this->assertSame('dbuser', Config::get('database.connections.mysql.username'));
        $this->assertSame('s3cr3t', Config::get('database.connections.mysql.password'));

        // mariadb connection support
        Config::set('database.default', 'mariadb');
        $this->assertSame('mariadb', $manager->resolveConnectionName());

        // Verify zero global env() calls in middleware, service, and command (config:cache compatibility)
        foreach ([
            app_path('Http/Middleware/SetDatabaseConnection.php'),
            app_path('Services/SchoolDatabaseManager.php'),
            app_path('Console/Commands/CrearNuevoCiclo.php'),
        ] as $path) {
            $this->assertSame(0, preg_match('/(?<!->|::)\benv\s*\(/', (string) file_get_contents($path)), "Unexpected env() in {$path}");
        }
    }
}

class FakeSchoolConnection
{
    public function __construct(
        private string $database,
        private array &$existingSchemas,
        private int &$selectCalls
    ) {}

    public function getDatabaseName(): string
    {
        return $this->database;
    }

    public function select(string $query, array $bindings = []): array
    {
        $this->selectCalls++;
        $schema = $bindings[0] ?? '';

        return in_array($schema, $this->existingSchemas, true)
            ? [(object) ['SCHEMA_NAME' => $schema]]
            : [];
    }
}

class FakeSchoolDbManager
{
    public int $selectCalls = 0;

    public int $purgeCalls = 0;

    public int $reconnectCalls = 0;

    /** @var array<string, FakeSchoolConnection> */
    private array $connections = [];

    public function __construct(
        private array $existingSchemas
    ) {}

    public function connection(?string $name = null): FakeSchoolConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');

        if (! isset($this->connections[$name])) {
            $db = (string) Config::get("database.connections.{$name}.database", '');
            $this->connections[$name] = new FakeSchoolConnection($db, $this->existingSchemas, $this->selectCalls);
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
        $this->purgeCalls++;
        unset($this->connections[$name]);
    }

    public function reconnect(?string $name = null): FakeSchoolConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');
        $this->reconnectCalls++;
        unset($this->connections[$name]);

        return $this->connection($name);
    }

    public function addSchema(string $schema): void
    {
        $this->existingSchemas[] = $schema;
    }
}
