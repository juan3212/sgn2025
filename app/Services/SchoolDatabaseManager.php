<?php

namespace App\Services;

use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\ConfigurationUrlParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

class SchoolDatabaseManager
{
    public const SCHEMA_CACHE_PREFIX = 'school_database:schema_exists:';

    public const DEFAULT_SCHEMA_CACHE_TTL_SECONDS = 300;

    /**
     * Resolve the MySQL-compatible connection name from config.
     */
    public function resolveConnectionName(): string
    {
        $default = (string) Config::get('database.default', 'mysql');
        $driver = Config::get("database.connections.{$default}.driver");

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            return $default;
        }

        return 'mysql';
    }

    /**
     * Indica si la aplicacion opera en modo multi-ciclo (una BD por ano escolar `sgnYYYY`).
     *
     * Solo es cierto cuando la base escolar configurada sigue el patron `sgnYYYY`. Asi, entornos con
     * una BD fija (por ejemplo `sgn_test` en los tests) nunca cambian de esquema hacia una base real
     * de un ciclo escolar.
     */
    public function usesSchoolCycles(): bool
    {
        return preg_match('/^sgn\d{4}$/', $this->resolveDefaultDatabase()) === 1;
    }

    /**
     * Resolve the immutable default school database name from config (compatible with config:cache).
     */
    public function resolveDefaultDatabase(?string $connection = null): string
    {
        $configured = Config::get('database.default_school_database');

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $defaultUrl = Config::get('database.default_school_url');

        if (is_string($defaultUrl) && $defaultUrl !== '') {
            $parsedUrl = (new ConfigurationUrlParser)->parseConfiguration(['url' => $defaultUrl]);

            if (! empty($parsedUrl['database']) && is_string($parsedUrl['database'])) {
                return $parsedUrl['database'];
            }
        }

        return 'sgn'.((int) date('Y') + 1);
    }

    /**
     * Extract the default 4-digit school year from the immutable default database name.
     */
    public function resolveDefaultYear(?string $connection = null): string
    {
        $defaultDatabase = $this->resolveDefaultDatabase($connection);

        if (preg_match('/sgn(\d{4})/', $defaultDatabase, $matches)) {
            return $matches[1];
        }

        return date('Y');
    }

    /**
     * Resolve normalized connection parameters (supporting DB_URL as well as discrete keys).
     *
     * @return array{host: string, port: string, username: string, password: string, database: string, unix_socket: string}
     */
    public function resolveConnectionParameters(?string $connection = null): array
    {
        $connection ??= $this->resolveConnectionName();
        $rawConfig = (array) Config::get("database.connections.{$connection}", []);
        $parsed = (new ConfigurationUrlParser)->parseConfiguration($rawConfig);

        $hostConfig = $parsed['host'] ?? '127.0.0.1';
        $host = is_array($hostConfig) ? (string) ($hostConfig[0] ?? '127.0.0.1') : (string) $hostConfig;

        return [
            'host' => $host !== '' ? $host : '127.0.0.1',
            'port' => (string) ($parsed['port'] ?? '3306'),
            'username' => (string) ($parsed['username'] ?? ''),
            'password' => (string) ($parsed['password'] ?? ''),
            'database' => (string) ($parsed['database'] ?? ''),
            'unix_socket' => (string) ($parsed['unix_socket'] ?? ''),
        ];
    }

    /**
     * Check whether a schema exists, caching only positive results with TTL
     * in a store decoupled from the switchable MySQL connection.
     */
    public function schemaExists(string $databaseName, ?string $connection = null): bool
    {
        $connection ??= $this->resolveConnectionName();
        $cache = $this->schemaCacheRepository($connection);
        $key = $this->schemaCacheKey($databaseName, $connection);

        if ($cache->get($key) === true) {
            return true;
        }

        $exists = ! empty(
            DB::connection($connection)->select(
                'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                [$databaseName]
            )
        );

        if ($exists) {
            $ttl = max(1, (int) Config::get('database.schema_cache_ttl', self::DEFAULT_SCHEMA_CACHE_TTL_SECONDS));
            $cache->put($key, true, $ttl);
        }

        return $exists;
    }

    /**
     * Invalidate cached schema existence for the given database.
     */
    public function forgetSchemaCache(string $databaseName, ?string $connection = null): void
    {
        $connection ??= $this->resolveConnectionName();

        $this->schemaCacheRepository($connection)->forget(
            $this->schemaCacheKey($databaseName, $connection)
        );
    }

    /**
     * Build the cache key for schema existence.
     */
    public function schemaCacheKey(string $databaseName, ?string $connection = null): string
    {
        $connection ??= $this->resolveConnectionName();

        return self::SCHEMA_CACHE_PREFIX."{$connection}:{$databaseName}";
    }

    /**
     * Resolve a cache store that does not rely on the mutable MySQL connection.
     */
    public function schemaCacheRepository(?string $connection = null): CacheRepository
    {
        $connection ??= $this->resolveConnectionName();
        $configuredStore = Config::get('database.schema_cache_store');

        if (is_string($configuredStore) && $configuredStore !== '') {
            return Cache::store($configuredStore);
        }

        $defaultStore = (string) Config::get('cache.default', 'file');
        $storeConfig = (array) Config::get("cache.stores.{$defaultStore}", []);

        if ($this->storeUsesConnection($storeConfig, $connection)) {
            return Cache::store('file');
        }

        return Cache::store($defaultStore);
    }

    /**
     * Determine whether the given (or default) connection uses a MySQL/MariaDB school driver.
     */
    public function isSchoolConnection(?string $connection = null): bool
    {
        $targetConnection = ($connection !== null && $connection !== '')
            ? $connection
            : (string) Config::get('database.default', 'mysql');

        $driver = Config::get("database.connections.{$targetConnection}.driver");

        return in_array($driver, ['mysql', 'mariadb'], true);
    }

    /**
     * Resolve the currently active or configured database name for the given connection.
     */
    public function resolveCurrentDatabase(?string $connection = null): string
    {
        $connection ??= $this->resolveConnectionName();
        $activeConnections = DB::getConnections();

        if (isset($activeConnections[$connection])) {
            $activeDatabase = (string) $activeConnections[$connection]->getDatabaseName();
            if ($activeDatabase !== '') {
                return $activeDatabase;
            }
        }

        $configured = $this->resolveConnectionParameters($connection)['database'];

        if ($configured !== '') {
            return $configured;
        }

        return $this->resolveDefaultDatabase($connection);
    }

    /**
     * Resolve the queue connection and queue name for heavy/long-running jobs so retry_after > timeout.
     *
     * @return array{connection: string, queue: ?string}
     */
    public function resolveHeavyQueueTarget(): array
    {
        $configuredHeavy = Config::get('queue.heavy_connection');
        if (is_string($configuredHeavy) && $configuredHeavy !== '') {
            $queueName = Config::get("queue.connections.{$configuredHeavy}.queue");

            return [
                'connection' => $configuredHeavy,
                'queue' => is_string($queueName) && $queueName !== '' ? $queueName : null,
            ];
        }

        $defaultConnection = (string) Config::get('queue.default', 'sync');

        if ($defaultConnection === 'database' && is_array(Config::get('queue.connections.database_long'))) {
            $queueName = Config::get('queue.connections.database_long.queue', 'heavy');

            return [
                'connection' => 'database_long',
                'queue' => is_string($queueName) && $queueName !== '' ? $queueName : 'heavy',
            ];
        }

        if ($defaultConnection === 'redis' && is_array(Config::get('queue.connections.redis_long'))) {
            $queueName = Config::get('queue.connections.redis_long.queue', 'heavy');

            return [
                'connection' => 'redis_long',
                'queue' => is_string($queueName) && $queueName !== '' ? $queueName : 'heavy',
            ];
        }

        return [
            'connection' => $defaultConnection,
            'queue' => null,
        ];
    }

    /**
     * Execute a callback within the target school database and always restore the previous database.
     */
    public function runOnDatabase(
        string $targetDatabase,
        callable $callback,
        ?string $connection = null,
        bool $verifySchema = true,
        bool $isolatePermissionsCache = true,
    ): mixed {
        $this->assertValidDatabaseName($targetDatabase);

        $connection ??= $this->resolveConnectionName();
        $previousDatabase = $this->resolveCurrentDatabase($connection);
        $switched = false;
        $previousPermissionCacheKey = null;

        try {
            if ($targetDatabase !== $previousDatabase) {
                if ($verifySchema && ! $this->schemaExists($targetDatabase, $connection)) {
                    throw new RuntimeException("La base de datos escolar {$targetDatabase} no existe.");
                }

                $switched = true;
                $this->switchDatabase($connection, $targetDatabase);

                if ($isolatePermissionsCache) {
                    $previousPermissionCacheKey = $this->scopeSpatiePermissionCacheKey($targetDatabase);
                }
            }

            return $callback();
        } finally {
            if ($switched && $previousDatabase !== '') {
                $this->switchDatabase($connection, $previousDatabase);
            }

            if ($previousPermissionCacheKey !== null) {
                $this->restoreSpatiePermissionCacheKey($previousPermissionCacheKey);
            }
        }
    }

    /**
     * Ensure jobs dispatched onto a database-backed queue using the switchable school connection
     * are enqueued into the immutable default school database where queue:work polls.
     */
    public function dispatchOnQueueDatabase(
        callable $dispatcher,
        ?string $connection = null,
        ?string $queueConnection = null,
    ): mixed {
        $queueConnectionName = ($queueConnection !== null && $queueConnection !== '')
            ? $queueConnection
            : (string) Config::get('queue.default', 'sync');
        $queueConfig = (array) Config::get("queue.connections.{$queueConnectionName}", []);

        if (($queueConfig['driver'] ?? null) !== 'database') {
            return $dispatcher();
        }

        $schoolConnection = $connection ?? $this->resolveConnectionName();
        if (! $this->isSchoolConnection($schoolConnection)) {
            return $dispatcher();
        }

        $queueDbConnection = $queueConfig['connection'] ?? null;
        $effectiveQueueDbConnection = ($queueDbConnection === null || $queueDbConnection === '')
            ? (string) Config::get('database.default', 'mysql')
            : (string) $queueDbConnection;

        if ($effectiveQueueDbConnection !== $schoolConnection) {
            return $dispatcher();
        }

        $queueDatabase = $this->resolveQueueDatabase($schoolConnection);
        $currentDatabase = $this->resolveCurrentDatabase($schoolConnection);

        if ($queueDatabase === '' || $queueDatabase === $currentDatabase) {
            return $dispatcher();
        }

        if (! $this->schemaExists($queueDatabase, $schoolConnection)) {
            return $dispatcher();
        }

        return $this->runOnDatabase(
            $queueDatabase,
            $dispatcher,
            $schoolConnection,
            verifySchema: false,
            isolatePermissionsCache: false,
        );
    }

    /**
     * Resolve the configured base database for queue storage without falling back to a speculative future year.
     */
    private function resolveQueueDatabase(string $connection): string
    {
        $configured = Config::get('database.default_school_database');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $defaultUrl = Config::get('database.default_school_url');
        if (is_string($defaultUrl) && $defaultUrl !== '') {
            $parsedUrl = (new ConfigurationUrlParser)->parseConfiguration(['url' => $defaultUrl]);

            if (! empty($parsedUrl['database']) && is_string($parsedUrl['database'])) {
                return $parsedUrl['database'];
            }
        }

        return $this->resolveConnectionParameters($connection)['database'];
    }

    /**
     * Validate that a database schema name only contains safe identifier characters.
     */
    private function assertValidDatabaseName(string $databaseName): void
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/', $databaseName)) {
            throw new InvalidArgumentException("Nombre de base de datos escolar inválido: {$databaseName}");
        }
    }

    /**
     * Isolate Spatie PermissionRegistrar cache key per school database without purging the global shared cache.
     */
    private function scopeSpatiePermissionCacheKey(string $targetDatabase): ?string
    {
        if (! class_exists(PermissionRegistrar::class) || ! app()->bound(PermissionRegistrar::class)) {
            return null;
        }

        try {
            /** @var PermissionRegistrar $registrar */
            $registrar = app(PermissionRegistrar::class);
            $previousKey = $registrar->cacheKey;
            $baseKey = (string) Config::get('permission.cache.key', 'spatie.permission.cache');
            $registrar->cacheKey = "{$baseKey}:{$targetDatabase}";
            $registrar->clearPermissionsCollection();

            return $previousKey;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Restore the previous Spatie PermissionRegistrar cache key and clear only in-memory permissions.
     */
    private function restoreSpatiePermissionCacheKey(string $previousKey): void
    {
        if (! class_exists(PermissionRegistrar::class) || ! app()->bound(PermissionRegistrar::class)) {
            return;
        }

        try {
            /** @var PermissionRegistrar $registrar */
            $registrar = app(PermissionRegistrar::class);
            $registrar->cacheKey = $previousKey;
            $registrar->clearPermissionsCollection();
        } catch (Throwable) {
            // Do not mask database operations if permission registrar cleanup fails
        }
    }

    /**
     * Switch the target database only if it differs from the configured or active database.
     * Reconnects only when a connection instance is already active.
     */
    public function switchDatabase(string $connection, string $targetDatabase): bool
    {
        $configuredDatabase = $this->resolveConnectionParameters($connection)['database'];
        $activeConnections = DB::getConnections();
        $hasActiveConnection = isset($activeConnections[$connection]);
        $activeDatabase = $hasActiveConnection
            ? $activeConnections[$connection]->getDatabaseName()
            : null;

        if ($configuredDatabase === $targetDatabase && (! $hasActiveConnection || $activeDatabase === $targetDatabase)) {
            return false;
        }

        $this->applyDatabaseConfig($connection, $targetDatabase);

        if ($hasActiveConnection) {
            DB::purge($connection);
            DB::reconnect($connection);
            $this->purgeAffectedDatabaseCacheStores($connection);
        }

        return true;
    }

    /**
     * Update the connection configuration for the target database, hydrating DB_URL if present.
     */
    private function applyDatabaseConfig(string $connection, string $targetDatabase): void
    {
        $rawConfig = (array) Config::get("database.connections.{$connection}", []);

        if (! empty($rawConfig['url'])) {
            $parsed = (new ConfigurationUrlParser)->parseConfiguration($rawConfig);
            $parsed['url'] = null;
            $parsed['database'] = $targetDatabase;
            Config::set("database.connections.{$connection}", $parsed);

            return;
        }

        Config::set("database.connections.{$connection}.database", $targetDatabase);
    }

    /**
     * Purge any resolved database cache stores backed by the switched connection
     * so they do not hold references to a purged/disconnected PDO connection.
     */
    private function purgeAffectedDatabaseCacheStores(string $connection): void
    {
        $stores = (array) Config::get('cache.stores', []);

        foreach ($stores as $storeName => $storeConfig) {
            if (is_array($storeConfig) && $this->storeUsesConnection($storeConfig, $connection)) {
                Cache::purge((string) $storeName);
            }
        }
    }

    /**
     * Determine whether a cache store configuration depends on the given DB connection.
     *
     * @param  array<string, mixed>  $storeConfig
     */
    private function storeUsesConnection(array $storeConfig, string $connection): bool
    {
        if (($storeConfig['driver'] ?? null) !== 'database') {
            return false;
        }

        $storeConnection = $storeConfig['connection'] ?? null;

        if ($storeConnection === null || $storeConnection === '') {
            return (string) Config::get('database.default', 'mysql') === $connection;
        }

        return $storeConnection === $connection;
    }
}
