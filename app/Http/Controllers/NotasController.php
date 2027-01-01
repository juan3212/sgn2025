<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\NotaFinalService;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class NotasController extends Controller
{
    use ValidatesRequests;
    //

    private const MAX_BATCH_SIZE = 2000;

    private const UPSERT_CHUNK_SIZE = 500;

    public $actividad_id;

    public $grupo_id;

    public $grado_id;

    public function getDataWithActivities($actividad_id)
    {
        $data = DB::table('actividades')
            ->join('materias', 'actividades.materia_id', '=', 'materias.id')
            ->select(
                'actividades.id as actividad_id',
                'actividades.descripcion',
                'materias.id as materia_id',
                'materias.grado_id',
                'materias.grupo_id',
                'materias.profesor_id',
            )
            ->where('actividades.id', $actividad_id)
            ->first();

        return $data;
    }

    private function authorizeActividadAccess(int $actividadId): object
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        $data = $this->getDataWithActivities($actividadId);
        if (! $data) {
            abort(404, 'Actividad no encontrada');
        }

        $isAdmin = MateriaPolicy::isAdminUser($user);
        $isOwner = $data->profesor_id !== null && (int) $data->profesor_id === (int) $user->id;
        $hasPermission = $user->can('administrar notas') || $user->can('administrar materias');

        if (! $isAdmin && ! ($isOwner && $hasPermission)) {
            abort(403, 'No autorizado para acceder a esta actividad');
        }

        return $data;
    }

    public function getStudents(Request $request, ?object $data = null)
    {
        $data ??= $this->getDataWithActivities($request->actividad_id);
        if (! $data) {
            return collect();
        }

        $this->grupo_id = $data->grupo_id;
        $this->grado_id = $data->grado_id;
        $this->actividad_id = $data->actividad_id;

        $students = Usuario::leftJoin('usuario_grado', function ($join) {
            $join->on('usuarios.id', '=', 'usuario_grado.usuario_id');
        })
            ->leftJoin('notas', function ($join) {
                $join
                    ->on('usuarios.id', '=', 'notas.estudiante_id')
                    ->where('notas.actividad_id', '=', $this->actividad_id);
            })
            ->join('model_has_roles', function ($join) {
                $join->on('usuarios.id', '=', 'model_has_roles.model_id');
            })
            ->where(function ($query) {
                $query->where('usuario_grado.grado_id', $this->grado_id);
            })
            ->where(function ($query) {
                $query->where('usuario_grado.grupo_id', $this->grupo_id);
            })
            ->where(function ($query) {
                $query->where('model_has_roles.role_id', 2);
            })
            ->select(
                'usuarios.id',
                'usuarios.nombre',
                'usuarios.apellido',
                'usuarios.nuip',
                'notas.valor',
                'notas.observacion',
            ) // Selecciona solo los campos necesarios de usuarios y notas
            ->distinct() // Evita duplicados si hay múltiples coincidencias en las tablas relacionadas
            ->get();

        return $students;
    }

    public function table(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'actividad_id' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parámetro actividad_id inválido',
                'errors' => $validator->errors(),
            ], 422);
        }

        $actividad = $this->authorizeActividadAccess((int) $request->input('actividad_id'));
        $students = $this->getStudents($request, $actividad);

        return DataTables()
            ->of($students)
            ->addColumn('rates', function ($student) {
                $observacion = $student->observacion !== null ? trim((string) $student->observacion) : '';
                $display = $observacion !== '' ? $observacion : ($student->valor !== null ? trim((string) $student->valor) : '');

                return '<span contenteditable="true" class="editable-cell" data-id="'
                    .$student->id
                    .'" data-initial-value="'
                    .e($display)
                    .'" data-initial-observacion="'
                    .e($observacion)
                    .'">'
                    .e($display)
                    .'</span>';
            })
            ->rawColumns(['rates'])
            ->make(true);
    }

    public function save(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'No autenticado',
                    'error_type' => 'auth',
                ],
                401,
            );
        }

        $applyToAll = $request->boolean('apply_to_all');

        if ($applyToAll) {
            $applyAllValidator = Validator::make(
                $request->only(['actividad_id', 'apply_to_all', 'valor_para_todos']),
                [
                    'actividad_id' => 'required|integer',
                    'apply_to_all' => 'required|boolean',
                    'valor_para_todos' => 'required|numeric|between:0.1,10',
                ],
            );

            if ($applyAllValidator->fails()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error de validación en los datos proporcionados',
                        'error_type' => 'validation',
                        'errors' => $applyAllValidator->errors(),
                    ],
                    422,
                );
            }

            $actividadId = (int) $request->input('actividad_id');
            $valorParaTodos = (float) $request->input('valor_para_todos');

            $actividadAuthError = NotaFinalService::authorizeNotasPayload(
                $user,
                [$actividadId],
                [],
            );
            if ($actividadAuthError !== null) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => $actividadAuthError['message'],
                        'error_type' => $actividadAuthError['error_type'],
                    ],
                    $actividadAuthError['status'],
                );
            }

            $students = $this->getStudents($request);
            $preparedNotas = [];
            foreach ($students as $student) {
                $row = [
                    'estudiante_id' => (int) $student->id,
                    'actividad_id' => $actividadId,
                    'valor' => $valorParaTodos,
                ];

                if (
                    $student->observacion !== null
                    && strtoupper(trim((string) $student->observacion)) === 'NA'
                ) {
                    $row['observacion'] = null;
                }

                $preparedNotas[] = $row;
            }

            $notasRows = NotaFinalService::normalizeNotasBatch($preparedNotas);
            $responseCount = count($notasRows);
        } else {
            if (! $request->has('notas') || ! $request->has('actividad_id')) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'No se proporcionaron datos de notas',
                        'error_type' => 'validation',
                    ],
                    400,
                );
            }

            $batchValidator = Validator::make(
                $request->only(['actividad_id', 'notas']),
                [
                    'actividad_id' => 'required|integer',
                    'notas' => 'array|max:'.self::MAX_BATCH_SIZE,
                ],
            );

            if ($batchValidator->fails()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error de validación en los datos proporcionados',
                        'error_type' => 'validation',
                        'errors' => $batchValidator->errors(),
                    ],
                    422,
                );
            }

            $actividadId = (int) $request->actividad_id;
            $notasData = $request->notas;

            // Validación de todas las notas antes de procesar
            $preparedNotas = [];
            foreach ($notasData as $nota) {
                $hasObservacion = is_array($nota) && array_key_exists('observacion', $nota);
                $isNa = $hasObservacion
                    && is_string($nota['observacion'])
                    && strtoupper(trim($nota['observacion'])) === 'NA';

                $validator = Validator::make(
                    ['nota' => $nota],
                    rules: [
                        'nota' => 'array',
                        'nota.id' => 'required|integer',
                        'nota.valor' => $isNa ? 'nullable|numeric' : 'required|numeric|between:0.1,10',
                        'nota.observacion' => 'nullable|string',
                    ],
                );

                if ($validator->fails()) {
                    return response()->json(
                        [
                            'success' => false,
                            'message' => 'Error de validación en los datos proporcionados',
                            'error_type' => 'validation',
                            'errors' => $validator->errors(),
                            'data' => $nota,
                        ],
                        422,
                    );
                }

                $row = [
                    'estudiante_id' => (int) $nota['id'],
                    'actividad_id' => $actividadId,
                    'valor' => $isNa ? 0 : $nota['valor'],
                ];

                if ($hasObservacion) {
                    $row['observacion'] = $isNa ? 'NA' : $nota['observacion'];
                }

                $preparedNotas[] = $row;
            }

            $notasRows = NotaFinalService::normalizeNotasBatch($preparedNotas);
            $responseCount = count($notasData);
        }

        $authError = NotaFinalService::authorizeNotasPayload(
            $user,
            [$actividadId],
            $notasRows,
        );
        if ($authError !== null) {
            return response()->json(
                [
                    'success' => false,
                    'message' => $authError['message'],
                    'error_type' => $authError['error_type'],
                ],
                $authError['status'],
            );
        }

        try {
            NotaFinalService::persistNotasBatch($notasRows);

            return response()->json([
                'success' => true,
                'message' => 'Notas guardadas exitosamente',
                'count' => $responseCount,
            ]);
        } catch (ValidationException $e) {
            return response()->json(
                [
                    'success' => false,
                    'message' => $e->getMessage(),
                    'error_type' => 'validation',
                    'errors' => $e->errors(),
                ],
                422,
            );
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);

            $response = [
                'success' => false,
                'message' => 'Error al guardar las notas en la base de datos',
                'error_type' => 'database',
            ];
            if (config('app.debug')) {
                $response['error_details'] = $e->getMessage();
            }

            return response()->json($response, 500);
        } catch (\Throwable $e) {
            report($e);

            $response = [
                'success' => false,
                'message' => 'Error interno del servidor',
                'error_type' => 'server',
            ];
            if (config('app.debug')) {
                $response['error_details'] = $e->getMessage();
            }

            return response()->json($response, 500);
        }
    }

    public function render($actividad_id)
    {
        $actividadId = filter_var($actividad_id, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($actividadId === false) {
            abort(404, 'Actividad no encontrada');
        }

        $this->authorizeActividadAccess((int) $actividadId);

        return view('notas', ['actividad_id' => (int) $actividadId]);
    }
}
