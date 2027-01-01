<?php

namespace App\Http\Controllers\Notas;

use App\Http\Controllers\Controller;
use App\Livewire\Pages\Profesores\NotasPeriodo;
use App\Models\ComentarioEstudiantePeriodo;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ComentariosController extends Controller
{
    public function saveComentarios(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'No autenticado',
                'error_type' => 'auth',
            ], 401);
        }

        $validator = Validator::make($request->all(), [
            'comentarios' => ['required', 'array', 'list', 'max:200'],
            'comentarios.*.estudiante_id' => ['required', 'integer', 'min:1'],
            'comentarios.*.periodo_id' => ['required', 'integer', 'min:1'],
            'comentarios.*.comentario' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error al guardar el comentario',
                'error_type' => 'validation',
                'errors' => $validator->errors(),
            ], 422);
        }

        $comentarios = $request->input('comentarios');

        $estudianteIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['estudiante_id'],
            $comentarios
        )));

        $periodoIds = array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['periodo_id'],
            $comentarios
        )));

        $isAdmin = MateriaPolicy::isAdminUser($user);

        if (! $isAdmin) {
            $materiasProfesor = DB::table('materias')
                ->join('base_materia', 'materias.materia_id', '=', 'base_materia.id')
                ->where('materias.profesor_id', $user->id)
                ->select(
                    'materias.grado_id',
                    'materias.grupo_id',
                    'base_materia.nombre_materia',
                )
                ->get();

            $cursosAutorizados = [];
            foreach ($materiasProfesor as $materia) {
                if (NotasPeriodo::esNombreMateriaComentarios($materia->nombre_materia)) {
                    $key = ((int) $materia->grado_id).':'.((int) $materia->grupo_id);
                    $cursosAutorizados[$key] = [
                        'grado_id' => (int) $materia->grado_id,
                        'grupo_id' => (int) $materia->grupo_id,
                    ];
                }
            }

            if ($cursosAutorizados === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'No autorizado para registrar comentarios de comportamiento',
                    'error_type' => 'auth',
                ], 403);
            }

            $autorizadosCount = Usuario::query()
                ->join('usuario_grado', 'usuarios.id', '=', 'usuario_grado.usuario_id')
                ->whereIn('usuarios.id', $estudianteIds)
                ->whereHas('roles', static function ($query) {
                    $query->where('name', 'estudiante');
                })
                ->where(function ($query) use ($cursosAutorizados) {
                    foreach ($cursosAutorizados as $curso) {
                        $query->orWhere(function ($q) use ($curso) {
                            $q->where('usuario_grado.grado_id', $curso['grado_id'])
                                ->where('usuario_grado.grupo_id', $curso['grupo_id']);
                        });
                    }
                })
                ->distinct()
                ->count('usuarios.id');

            if ($autorizadosCount !== count($estudianteIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No autorizado para registrar comentarios de estos estudiantes',
                    'error_type' => 'auth',
                ], 403);
            }
        } else {
            $estudiantesExistentes = DB::table('usuarios')
                ->whereIn('id', $estudianteIds)
                ->count();

            if ($estudiantesExistentes !== count($estudianteIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Uno o más estudiantes especificados no existen',
                    'error_type' => 'validation',
                ], 422);
            }
        }

        $periodosExistentes = DB::table('periodos')
            ->whereIn('id', $periodoIds)
            ->count();

        if ($periodosExistentes !== count($periodoIds)) {
            return response()->json([
                'success' => false,
                'message' => 'Uno o más periodos especificados no existen',
                'error_type' => 'validation',
            ], 422);
        }

        DB::transaction(function () use ($comentarios): void {
            foreach ($comentarios as $item) {
                $estudianteId = (int) $item['estudiante_id'];
                $periodoId = (int) $item['periodo_id'];
                $texto = isset($item['comentario']) ? trim((string) $item['comentario']) : '';

                if ($texto === '') {
                    ComentarioEstudiantePeriodo::where('estudiante_id', $estudianteId)
                        ->where('periodo_id', $periodoId)
                        ->delete();
                } else {
                    ComentarioEstudiantePeriodo::updateOrCreate(
                        [
                            'estudiante_id' => $estudianteId,
                            'periodo_id' => $periodoId,
                        ],
                        [
                            'comentario' => $texto,
                        ]
                    );
                }
            }
        });

        return response()->json([
            'success' => true,
            'message' => 'Comentario guardado correctamente',
        ]);
    }
}
