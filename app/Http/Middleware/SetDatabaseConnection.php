<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class SetDatabaseConnection
{
    public const SCHEMA_CACHE_PREFIX = 'set_database_connection:schema_exists:';

    public const SCHEMA_CACHE_TTL_SECONDS = 300;

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $connectionName = 'mysql';

        // 1. Obtener el año deseado a partir de config() (compatible con config:cache, CLI y colas)
        $configuredDatabase = Config::get("database.connections.{$connectionName}.database");
        $defaultDatabase = is_string($configuredDatabase) && $configuredDatabase !== ''
            ? $configuredDatabase
            : 'sgn'.((int) date('Y') + 1);
        $defaultYear = date('Y');

        if (preg_match('/sgn(\d{4})/', $defaultDatabase, $matches)) {
            $defaultYear = $matches[1];
        }

        $anio = $request->hasSession()
            ? $request->session()->get('school_year', $defaultYear)
            : Session::get('school_year', $defaultYear);

        $anioString = is_scalar($anio) ? (string) $anio : '';

        // Validar que el año sea numérico de 4 dígitos para evitar inyecciones
        if (! preg_match('/^\d{4}$/', $anioString)) {
            abort(400, 'Año escolar inválido');
        }

        $nombreBaseDatos = 'sgn'.$anioString;

        // 2. Verificación dinámica cacheada con TTL
        $dbExists = $this->schemaExists($nombreBaseDatos, $connectionName);

        if ($dbExists) {
            // 3. Reconectar solo si realmente cambia la base de datos
            $this->switchConnectionIfNeeded($connectionName, $nombreBaseDatos);
        } else {
            // Si intentan entrar a un año que no existe (ej: 2028), forzar regreso al año por defecto
            if ($anioString !== $defaultYear) {
                if ($request->hasSession()) {
                    $request->session()->put('school_year', $defaultYear);
                } else {
                    Session::put('school_year', $defaultYear);
                }

                return redirect()->route('dashboard')->with('error', "El ciclo $anioString no está creado todavía.");
            }
        }

        return $next($request);
    }

    public static function schemaCacheKey(string $databaseName, string $connection = 'mysql'): string
    {
        return self::SCHEMA_CACHE_PREFIX."{$connection}:{$databaseName}";
    }

    public static function forgetSchemaCache(string $databaseName, string $connection = 'mysql'): void
    {
        Cache::forget(self::schemaCacheKey($databaseName, $connection));
    }

    private function schemaExists(string $databaseName, string $connection = 'mysql'): bool
    {
        return (bool) Cache::remember(
            self::schemaCacheKey($databaseName, $connection),
            self::SCHEMA_CACHE_TTL_SECONDS,
            static fn (): bool => ! empty(
                DB::connection($connection)->select(
                    'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                    [$databaseName]
                )
            )
        );
    }

    private function switchConnectionIfNeeded(string $connection, string $targetDatabase): void
    {
        $configuredDatabase = Config::get("database.connections.{$connection}.database");
        $activeConnections = DB::getConnections();
        $activeDatabase = isset($activeConnections[$connection])
            ? $activeConnections[$connection]->getDatabaseName()
            : null;

        if ($configuredDatabase === $targetDatabase && ($activeDatabase === null || $activeDatabase === $targetDatabase)) {
            return;
        }

        Config::set("database.connections.{$connection}.database", $targetDatabase);
        DB::purge($connection);
        DB::reconnect($connection);
    }
}
