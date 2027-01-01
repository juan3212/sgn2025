<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\Materia;
use App\Models\Nota;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\NotaFinalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class notasActividadesController extends Controller
{
    //
    private const MAX_BATCH_SIZE = 2000;

    public $materia_id;

    public $competencia_id;

    public $grado;

    public $grupo;

    public $actividades;

    public $materia;

    public function getNotasEstudiantes()
    {
        $this->getActividades();

        if ($this->grado === null || $this->grupo === null || empty($this->actividades['actividades_id'])) {
            return collect();
        }

        $actividades = Actividad::whereIn(
            'id',
            $this->actividades['actividades_id'],
        )->get();

        $estudiantes = Usuario::select(
            'usuarios.id',
            'usuarios.nombre',
            'usuarios.apellido',
        )
            ->join('usuario_grado', function ($join) {
                $join->on('usuarios.id', '=', 'usuario_grado.usuario_id');
            })
            ->join('model_has_roles', function ($join) {
                $join->on('usuarios.id', '=', 'model_has_roles.model_id');
            })
            ->where('usuario_grado.grado_id', $this->grado)
            ->where('usuario_grado.grupo_id', $this->grupo)
            ->where('model_has_roles.role_id', 2)
            ->get();

        $estudianteIds = $estudiantes->pluck('id')->unique()->values()->all();
        $actividadIds = $actividades->pluck('id')->unique()->values()->all();

        $notas = ($estudianteIds !== [] && $actividadIds !== [])
            ? Nota::select('estudiante_id', 'actividad_id', 'valor', 'observacion')
                ->whereIn('estudiante_id', $estudianteIds)
                ->whereIn('actividad_id', $actividadIds)
                ->orderBy('id', 'asc')
                ->get()
                ->unique(fn ($nota) => $nota->estudiante_id.'-'.$nota->actividad_id)
                ->keyBy(fn ($nota) => $nota->estudiante_id.'-'.$nota->actividad_id)
            : collect();

        $resultados = collect();
        foreach ($estudiantes as $estudiante) {
            $actividadesEstudiante = collect();
            $notasNumericasValidas = [];
            foreach ($actividades as $actividad) {
                $nota = $notas->get($estudiante->id.'-'.$actividad->id);
                $actividadesEstudiante->push([
                    'actividad_id' => $actividad->id,
                    'actividad' => $actividad->nombre,
                    'valor' => $nota !== null ? $nota->valor : '',
                    'comment' => $nota->observacion ?? null,
                ]);

                if ($nota !== null && $nota->observacion === null) {
                    $notasNumericasValidas[] = (float) $nota->valor;
                }
            }
            $promedio = $notasNumericasValidas !== []
                ? round(array_sum($notasNumericasValidas) / count($notasNumericasValidas), 2)
                : '—';
            $resultados->push([
                'estudiante_id' => $estudiante->id,
                'nombre' => $estudiante->nombre,
                'apellido' => $estudiante->apellido,
                'actividades' => $actividadesEstudiante,
                'promedio' => $promedio,
            ]);
        }

        return $resultados;
    }

    public function getMateria()
    {
        $materia = Materia::select(
            'base_materia.nombre_materia as nombre',
            'grados.grado',
            'grupos.grupo',
        )
            ->join('base_materia', 'materias.materia_id', 'base_materia.id')
            ->join('grados', 'materias.grado_id', 'grados.id')
            ->join('grupos', 'materias.grupo_id', 'grupos.id')
            ->where('materias.id', $this->materia_id)
            ->first();

        if (! $materia) {
            abort(404, 'Materia no encontrada');
        }

        $this->materia =
            $materia->nombre.' '.$materia->grado.' '.$materia->grupo;
    }

    public function getActividades()
    {
        $actividades = Actividad::select(
            'actividades.*',
            'materias.grado_id',
            'materias.grupo_id',
        )
            ->join('materias', 'actividades.materia_id', 'materias.id')
            ->where('actividades.materia_id', $this->materia_id)
            ->where('actividades.competencia_id', $this->competencia_id)
            ->get();

        if ($actividades->isEmpty()) {
            $this->grado = null;
            $this->grupo = null;
            $this->actividades = [
                'actividades_nombre' => [],
                'actividades_id' => [],
            ];

            return;
        }

        $this->grado = $actividades->first()->grado_id;
        $this->grupo = $actividades->first()->grupo_id;
        $this->actividades = [
            'actividades_nombre' => $actividades
                ->unique('id')
                ->pluck('nombre')
                ->toArray(),
            'actividades_id' => $actividades
                ->unique('id')
                ->pluck('id')
                ->toArray(),
        ];
    }

    /**
     * Guarda en lote las notas de varias actividades y recalcula notas finales una sola vez
     * por combinación afectada.
     *
     * Contrato de `observacion`:
     * - Si la clave `observacion` está presente (string o `null`), se actualiza `valor` y `observacion`.
     * - Si la clave `observacion` se omite, se actualiza únicamente `valor` preservando cualquier
     *   observación preexistente en BD (e insertando `NULL` en filas nuevas).
     */
    public function saveNotasActividades(Request $request)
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

        $batchValidator = Validator::make($request->all(), [
            'notas' => 'required|array|list|max:'.self::MAX_BATCH_SIZE,
        ]);

        if ($batchValidator->fails()) {
            return response()->json(
                [
                    'success' => false,
                    'message' => 'Error de validación en los datos proporcionados',
                    'error_type' => 'validation',
                    'errors' => $batchValidator->errors(),
                    'data' => $request->all(),
                ],
                422,
            );
        }

        $preparedNotas = [];
        foreach ($request->input('notas') as $nota) {
            $hasObservacion = is_array($nota) && array_key_exists('observacion', $nota);
            $isNa = $hasObservacion
                && is_string($nota['observacion'])
                && strtoupper(trim($nota['observacion'])) === 'NA';

            $itemValidator = Validator::make(
                ['nota' => $nota],
                [
                    'nota' => 'array',
                    'nota.estudiante_id' => 'required|integer',
                    'nota.actividad_id' => 'required|integer',
                    'nota.valor' => $isNa ? 'nullable|numeric' : 'required|numeric|between:0.1,10',
                    'nota.observacion' => 'nullable|string',
                ],
            );

            if ($itemValidator->fails()) {
                return response()->json(
                    [
                        'success' => false,
                        'message' => 'Error de validación en los datos proporcionados',
                        'error_type' => 'validation',
                        'errors' => $itemValidator->errors(),
                        'data' => $request->all(),
                    ],
                    422,
                );
            }

            if ($isNa) {
                $nota['observacion'] = 'NA';
                $nota['valor'] = 0;
            }

            $preparedNotas[] = $nota;
        }

        $notasRows = NotaFinalService::normalizeNotasBatch($preparedNotas);

        $authError = NotaFinalService::authorizeNotasPayload(
            $user,
            array_column($notasRows, 'actividad_id'),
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
                'count' => count($request->notas),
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
        } catch (\Throwable $e) {
            report($e);

            $response = [
                'success' => false,
                'message' => 'Error al guardar las notas',
                'error_type' => 'server',
            ];
            if (config('app.debug')) {
                $response['errors'] = $e->getMessage();
                $response['data'] = $request->all();
            }

            return response()->json($response, 500);
        }
    }

    public function render($materia_id, $competencia_id)
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        $materiaId = filter_var($materia_id, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);
        if ($materiaId === false) {
            abort(404, 'Materia no encontrada');
        }

        $materia = Materia::find((int) $materiaId);
        if (! $materia) {
            abort(404, 'Materia no encontrada');
        }

        $isAuthorized = MateriaPolicy::isAdminUser($user)
            || ($materia->profesor_id !== null && (int) $materia->profesor_id === (int) $user->id);

        if (! $isAuthorized) {
            abort(403, 'No autorizado para acceder a esta materia');
        }

        $this->materia_id = (int) $materiaId;
        $this->competencia_id = $competencia_id;
        $this->getMateria();
        $estudiantesNotas = $this->getNotasEstudiantes();

        return view('notasActividades', [
            'estudiantesNotas' => $estudiantesNotas,
            'actividades' => $this->actividades,
            'materia' => $this->materia,
        ]);
    }
}
