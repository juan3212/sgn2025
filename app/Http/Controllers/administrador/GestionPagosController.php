<?php

namespace App\Http\Controllers\administrador;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class GestionPagosController extends Controller
{
    public function cambiarEstadoPago($id, $tipo)
    {
        $this->authorizePagos();

        if (! in_array($tipo, ['pension', 'matricula'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Tipo de pago inválido.',
            ], 422);
        }

        if ($tipo === 'pension') {
            $db = 'usuario_estado_pago';
            $column = 'usuario_id';
        } else {
            $db = 'pago_matricula';
            $column = 'user_id';
        }

        try {
            $estudiante = DB::table($db)->where($column, $id)->first();
            if (! $estudiante) {
                return response()->json([
                    'success' => false,
                    'message' => 'Registro de pago no encontrado.',
                ], 404);
            }

            $estado_pago = $estudiante->estado_pago === 'si' ? 'no' : 'si';

            DB::table($db)->where($column, $id)->update([
                'estado_pago' => $estado_pago,
            ]);

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            Log::error('Error al actualizar el estado de pago', [
                'id' => $id,
                'tipo' => $tipo,
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar el estado de pago.',
            ], 500);
        }
    }

    public function data()
    {
        $this->authorizePagos();

        $estudiantes = Usuario::select('usuarios.id', 'usuarios.nombre', 'usuarios.apellido', 'usuarios.nuip', 'usuario_estado_pago.estado_pago as pension', 'pago_matricula.estado_pago as matricula')
            ->join('model_has_roles', 'model_has_roles.model_id', '=', 'usuarios.id')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('usuario_estado_pago', 'usuarios.id', '=', 'usuario_estado_pago.usuario_id')
            ->join('pago_matricula', 'usuarios.id', '=', 'pago_matricula.user_id')
            ->where('roles.name', 'estudiante');

        return datatables()->of($estudiantes)
            ->addColumn('pension', function ($estudiante) {
                if ($estudiante->pension == 'si') {
                    return '<button type="button" data-id="'.$estudiante->id.'" data-tipo="pension" class="change-state bg-green-500 hover:bg-green-700 text-white font-bold py-2 px-4 rounded">Desactivar</button>';
                } else {
                    return '<button type="button" data-id="'.$estudiante->id.'" data-tipo="pension" class="change-state bg-red-500 hover:bg-red-700 text-white font-bold py-2 px-4 rounded">Activar</button>';
                }
            })
            ->addColumn('matricula', function ($estudiante) {
                if ($estudiante->matricula == 'si') {
                    return '<button type="button" data-id="'.$estudiante->id.'" data-tipo="matricula" class="change-state bg-green-500 hover:bg-green-700 text-white font-bold py-2 px-4 rounded">Desactivar</button>';
                } else {
                    return '<button type="button" data-id="'.$estudiante->id.'" data-tipo="matricula" class="change-state bg-red-500 hover:bg-red-700 text-white font-bold py-2 px-4 rounded">Activar</button>';
                }
            })
            ->rawColumns(['pension', 'matricula'])
            ->make(true);
    }

    private function authorizePagos(): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        if (! $user->can('administrar pagos')) {
            abort(403, 'No tiene permisos para administrar pagos.');
        }
    }
}
