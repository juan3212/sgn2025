<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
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
                'materias.grado_id',
                'materias.grupo_id',
            )
            ->where('actividades.id', $actividad_id)
            ->first();

        return $data;
    }

    public function getStudents(Request $request)
    {
        $data = $this->getDataWithActivities($request->actividad_id);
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
            ) // Selecciona solo los campos de la tabla usuarios
            ->distinct() // Evita duplicados si hay múltiples coincidencias en las tablas relacionadas
            ->get();

        return $students;
    }

    public function table(Request $request)
    {
        $students = $this->getStudents($request);

        return DataTables()
            ->of($students)
            ->addColumn('rates', function ($student) {
                return '<span contenteditable="true" class="editable-cell" data-id="'.
                    $student->id.
                    '">'.
                    $student->valor.
                    '</span>';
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
                'count' => count($notasData),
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
        return view('notas', ['actividad_id' => $actividad_id]);
    }
}
