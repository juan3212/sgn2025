<?php

namespace App\Http\Controllers\administrador;

use App\Http\Controllers\Controller;
use App\Services\SchoolDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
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

        try {
            // Log para auditoría
            Log::warning('El usuario '.auth()->user()->id." inició la creación del ciclo {$anio}");

            // 3. Encolar (o ejecutar en modo sync) mediante el comando Artisan preservando requested-by
            $exitCode = Artisan::call('app:crear-nuevo-ciclo', [
                'year' => $anio,
                '--requested-by' => auth()->id(),
            ]);
            $output = Artisan::output();

            if ($exitCode !== 0) {
                return redirect()->back()
                    ->with('error', trim($output) !== '' ? trim($output) : "No se pudo iniciar la creación del ciclo escolar {$anio}.")
                    ->with('console_output', nl2br(e($output)));
            }

            $queueTarget = app(SchoolDatabaseManager::class)->resolveHeavyQueueTarget();
            $isSync = Config::get("queue.connections.{$queueTarget['connection']}.driver") === 'sync';
            $message = $isSync
                ? "¡Ciclo escolar {$anio} creado exitosamente!"
                : "¡Creación del ciclo escolar {$anio} encolada correctamente!";

            return redirect()->back()
                ->with('success', $message)
                ->with('console_output', nl2br(e($output)));
        } catch (\Throwable $e) {
            Log::error("Error creando ciclo {$anio}: ".$e->getMessage());

            return redirect()->back()
                ->with('error', 'Ocurrió un error crítico: '.$e->getMessage());
        }
    }
}
