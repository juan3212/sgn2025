<?php

namespace App\Http\Middleware;

use App\Services\SchoolDatabaseManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class SetDatabaseConnection
{
    private SchoolDatabaseManager $databaseManager;

    public function __construct(?SchoolDatabaseManager $databaseManager = null)
    {
        $this->databaseManager = $databaseManager ?? app(SchoolDatabaseManager::class);
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Sin modo multi-ciclo (BD fija, p. ej. entorno de pruebas) no hay nada que conmutar.
        if (! $this->databaseManager->usesSchoolCycles()) {
            return $next($request);
        }

        $connectionName = $this->databaseManager->resolveConnectionName();

        // 1. Obtener el año base desde configuración inmutable (compatible con config:cache, CLI, colas y multi-request)
        $defaultYear = $this->databaseManager->resolveDefaultYear($connectionName);

        $anio = $request->hasSession()
            ? $request->session()->get('school_year', $defaultYear)
            : Session::get('school_year', $defaultYear);

        $anioString = is_scalar($anio) ? (string) $anio : '';

        // Validar que el año sea numérico de 4 dígitos para evitar inyecciones
        if (! preg_match('/^\d{4}$/', $anioString)) {
            abort(400, 'Año escolar inválido');
        }

        $nombreBaseDatos = 'sgn'.$anioString;

        // 2. Verificación dinámica cacheada con TTL (solo positivos, en store desacoplado de mysql)
        $dbExists = $this->databaseManager->schemaExists($nombreBaseDatos, $connectionName);

        if ($dbExists) {
            // 3. Reconectar solo si realmente cambia la BD (y solo reconectar si ya existía conexión activa)
            $this->databaseManager->switchDatabase($connectionName, $nombreBaseDatos);
        } elseif ($anioString !== $defaultYear) {
            // Si intentan entrar a un año que no existe (ej: 2028), forzar regreso al año por defecto
            if ($request->hasSession()) {
                $request->session()->put('school_year', $defaultYear);
            } else {
                Session::put('school_year', $defaultYear);
            }

            $targetUrl = Auth::check()
                ? route('dashboard')
                : ($request->isMethod('GET') ? $request->fullUrl() : route('login'));

            return redirect()->to($targetUrl)->with('error', "El ciclo $anioString no está creado todavía.");
        }

        return $next($request);
    }
}
