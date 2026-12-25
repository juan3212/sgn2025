<?php

namespace App\Http\Controllers\administrador;

use App\Http\Controllers\Controller;
use App\Services\CrearNuevoCicloService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class SistemaController extends Controller
{
    public function crearNuevoCiclo(Request $request)
    {
        // 1. Validación de seguridad extra (aunque ya tengas middleware)
        if (! auth()->user()->hasRole('Super-Admin')) {
            abort(403, 'Acceso denegado. Solo Super-Admin.');
        }

        // 2. Validación de datos
        $request->validate([
            'anio_destino' => 'required|numeric|digits:4|min:2026',
        ]);

        $anio = (string) $request->anio_destino;

        $previousIgnoreUserAbort = (bool) ignore_user_abort(true);

        try {
            // Ampliar el límite de ejecución PHP para el clonado síncrono (acotado al presupuesto del servicio)
            @set_time_limit(CrearNuevoCicloService::PROCESS_TIMEOUT_SECONDS + 100);

            // Log para auditoría
            Log::warning('El usuario '.auth()->user()->id." inició la creación del ciclo {$anio}");

            // 3. Ejecutar inmediatamente de forma síncrona con Process (array de argumentos y MYSQL_PWD)
            $exitCode = Artisan::call('app:crear-nuevo-ciclo', [
                'year' => $anio,
                '--sync' => true,
                '--requested-by' => auth()->id(),
            ]);
            $output = Artisan::output();

            if ($exitCode !== 0) {
                return redirect()->back()
                    ->with('error', trim($output) !== '' ? trim($output) : "No se pudo crear el ciclo escolar {$anio}.")
                    ->with('console_output', nl2br(e($output)));
            }

            return redirect()->back()
                ->with('success', "¡Ciclo escolar {$anio} creado exitosamente!")
                ->with('console_output', nl2br(e($output)));
        } catch (\Throwable $e) {
            Log::error("Error creando ciclo {$anio}: ".$e->getMessage());

            return redirect()->back()
                ->with('error', 'Ocurrió un error crítico: '.$e->getMessage());
        } finally {
            ignore_user_abort($previousIgnoreUserAbort);
        }
    }
}
