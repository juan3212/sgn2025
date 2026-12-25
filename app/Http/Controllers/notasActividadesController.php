<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Actividad;
use App\Models\Usuario;
use App\Models\Nota;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Models\Materia;
use App\Services\NotaFinalService;

class notasActividadesController extends Controller
{
    //
    private const MAX_BATCH_SIZE = 2000;

    private const UPSERT_CHUNK_SIZE = 500;

    public $materia_id;
    public $competencia_id;
    public $grado;
    public $grupo;
    public $actividades;
    public $materia;

    public function getNotasEstudiantes()
    {
        $this->getActividades();

        $actividades = Actividad::whereIn(
            "id",
            $this->actividades["actividades_id"],
        )->get();

        $estudiantes = Usuario::select(
            "usuarios.id",
            "usuarios.nombre",
            "usuarios.apellido",
        )
            ->join("usuario_grado", function ($join) {
                $join->on("usuarios.id", "=", "usuario_grado.usuario_id");
            })
            ->join("model_has_roles", function ($join) {
                $join->on("usuarios.id", "=", "model_has_roles.model_id");
            })
            ->where("usuario_grado.grado_id", $this->grado)
            ->where("usuario_grado.grupo_id", $this->grupo)
            ->where("model_has_roles.role_id", 2)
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
            foreach ($actividades as $actividad) {
                $nota = $notas->get($estudiante->id.'-'.$actividad->id);
                $actividadesEstudiante->push([
                    'actividad_id' => $actividad->id,
                    'actividad' => $actividad->nombre,
                    'valor' => $nota->valor ?? 0,
                    'comment' => $nota->observacion ?? null,
                ]);
            }
            $promedio = $actividadesEstudiante->avg('valor');
            $resultados->push([
                'estudiante_id' => $estudiante->id,
                'nombre' => $estudiante->nombre,
                'apellido' => $estudiante->apellido,
                'actividades' => $actividadesEstudiante,
                'promedio' => round($promedio ?? 0, 2),
            ]);
        }

        return $resultados;
    }
    public function getMateria()
    {
        $materia = Materia::select(
            "base_materia.nombre_materia as nombre",
            "grados.grado",
            "grupos.grupo",
        )
            ->join("base_materia", "materias.materia_id", "base_materia.id")
            ->join("grados", "materias.grado_id", "grados.id")
            ->join("grupos", "materias.grupo_id", "grupos.id")
            ->where("materias.id", $this->materia_id)
            ->first();

        $this->materia =
            $materia->nombre . " " . $materia->grado . " " . $materia->grupo;
    }
    public function getActividades()
    {
        $actividades = Actividad::select(
            "actividades.*",
            "materias.grado_id",
            "materias.grupo_id",
        )
            ->join("materias", "actividades.materia_id", "materias.id")
            ->where("actividades.materia_id", $this->materia_id)
            ->where("actividades.competencia_id", $this->competencia_id)
            ->get();

        $this->grado = $actividades->first()->grado_id;
        $this->grupo = $actividades->first()->grupo_id;
        $this->actividades = [
            "actividades_nombre" => $actividades
                ->unique("id")
                ->pluck("nombre")
                ->toArray(),
            "actividades_id" => $actividades
                ->unique("id")
                ->pluck("id")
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
            abort(401, "No autenticado");
        }

        $validator = Validator::make($request->all(), [
            "notas" => "required|array|max:" . self::MAX_BATCH_SIZE,
            "notas.*.estudiante_id" => "required|integer",
            "notas.*.actividad_id" => "required|integer",
            "notas.*.valor" => "required|numeric|between:0,10",
            "notas.*.observacion" => "nullable|string",
        ]);

        if ($validator->fails()) {
            return response()->json(
                [
                    "success" => false,
                    "message" =>
                        "Error de validación en los datos proporcionados",
                    "error_type" => "validation",
                    "errors" => $validator->errors(),
                    "data" => $request->all(),
                ],
                422,
            );
        }

        $notasPorClave = [];
        foreach ($request->notas as $nota) {
            $estudianteId = (int) $nota["estudiante_id"];
            $actividadId = (int) $nota["actividad_id"];
            $key = "{$estudianteId}:{$actividadId}";
            $hasObservacion = array_key_exists("observacion", $nota);

            if (isset($notasPorClave[$key])) {
                $notasPorClave[$key]["valor"] = $nota["valor"];
                if ($hasObservacion) {
                    $notasPorClave[$key]["has_observacion"] = true;
                    $notasPorClave[$key]["observacion"] = $nota["observacion"];
                }
            } else {
                $notasPorClave[$key] = [
                    "estudiante_id" => $estudianteId,
                    "actividad_id" => $actividadId,
                    "valor" => $nota["valor"],
                    "has_observacion" => $hasObservacion,
                    "observacion" => $hasObservacion ? $nota["observacion"] : null,
                ];
            }
        }

        $notasRows = array_values($notasPorClave);
        usort($notasRows, static function (array $a, array $b): int {
            return ($a["estudiante_id"] <=> $b["estudiante_id"])
                ?: ($a["actividad_id"] <=> $b["actividad_id"]);
        });

        $this->authorizeSaveNotasActividades($user, $notasRows);

        try {
            DB::transaction(function () use ($notasRows): void {
                if ($notasRows === []) {
                    return;
                }

                $rowsConObservacion = [];
                $rowsSinObservacion = [];
                foreach ($notasRows as $row) {
                    if ($row["has_observacion"]) {
                        $rowsConObservacion[] = [
                            "estudiante_id" => $row["estudiante_id"],
                            "actividad_id" => $row["actividad_id"],
                            "valor" => $row["valor"],
                            "observacion" => $row["observacion"],
                        ];
                    } else {
                        $rowsSinObservacion[] = [
                            "estudiante_id" => $row["estudiante_id"],
                            "actividad_id" => $row["actividad_id"],
                            "valor" => $row["valor"],
                        ];
                    }
                }

                foreach (array_chunk($rowsConObservacion, self::UPSERT_CHUNK_SIZE) as $chunk) {
                    DB::table("notas")->upsert(
                        $chunk,
                        ["estudiante_id", "actividad_id"],
                        ["valor", "observacion"],
                    );
                }

                foreach (array_chunk($rowsSinObservacion, self::UPSERT_CHUNK_SIZE) as $chunk) {
                    DB::table("notas")->upsert(
                        $chunk,
                        ["estudiante_id", "actividad_id"],
                        ["valor"],
                    );
                }

                NotaFinalService::updateNotasFinalesBatch($notasRows);
            });

            return response()->json([
                "success" => true,
                "message" => "Notas guardadas exitosamente",
                "count" => count($request->notas),
            ]);
        } catch (\Throwable $e) {
            report($e);

            $response = [
                "success" => false,
                "message" => "Error al guardar las notas",
                "error_type" => "server",
            ];
            if (config("app.debug")) {
                $response["errors"] = $e->getMessage();
                $response["data"] = $request->all();
            }

            return response()->json($response, 500);
        }
    }

    /**
     * Verifica existencia de todas las actividades del lote y, para usuarios sin rol
     * administrativo, titularidad sobre cada materia y pertenencia de cada estudiante
     * al grado/grupo correspondiente.
     *
     * @param  array<int, array{estudiante_id: int, actividad_id: int}>  $notasRows
     */
    private function authorizeSaveNotasActividades($user, array $notasRows): void
    {
        if ($notasRows === []) {
            return;
        }

        $actividadIds = array_values(array_unique(array_column($notasRows, "actividad_id")));
        $actividades = [];

        foreach (array_chunk($actividadIds, self::UPSERT_CHUNK_SIZE) as $chunkIds) {
            $rows = DB::table("actividades")
                ->join("materias", "actividades.materia_id", "=", "materias.id")
                ->whereIn("actividades.id", $chunkIds)
                ->select(
                    "actividades.id",
                    "materias.profesor_id",
                    "materias.grado_id",
                    "materias.grupo_id",
                )
                ->get();

            foreach ($rows as $row) {
                $actividades[(int) $row->id] = $row;
            }
        }

        if (count($actividades) !== count($actividadIds)) {
            abort(404, "Actividad no encontrada");
        }

        if ($user->hasRole(["Super-Admin", "administrador"])) {
            return;
        }

        foreach ($actividades as $actividad) {
            if ((int) $actividad->profesor_id !== (int) $user->id) {
                abort(403, "No autorizado para modificar notas de estas actividades");
            }
        }

        $estudiantesPorGrupo = [];
        foreach ($notasRows as $row) {
            $actividad = $actividades[$row["actividad_id"]];
            $grupoKey = ((int) $actividad->grado_id) . ":" . ((int) $actividad->grupo_id);
            if (! isset($estudiantesPorGrupo[$grupoKey])) {
                $estudiantesPorGrupo[$grupoKey] = [
                    "grado_id" => (int) $actividad->grado_id,
                    "grupo_id" => (int) $actividad->grupo_id,
                    "estudiantes" => [],
                ];
            }
            $estudiantesPorGrupo[$grupoKey]["estudiantes"][$row["estudiante_id"]] = true;
        }

        foreach ($estudiantesPorGrupo as $grupo) {
            $estudianteIds = array_keys($grupo["estudiantes"]);
            $autorizados = 0;

            foreach (array_chunk($estudianteIds, self::UPSERT_CHUNK_SIZE) as $chunkIds) {
                $autorizados += DB::table("usuario_grado")
                    ->where("grado_id", $grupo["grado_id"])
                    ->where("grupo_id", $grupo["grupo_id"])
                    ->whereIn("usuario_id", $chunkIds)
                    ->distinct()
                    ->count("usuario_id");
            }

            if ($autorizados !== count($estudianteIds)) {
                abort(403, "No autorizado para modificar notas de estudiantes fuera de este grupo");
            }
        }
    }

    public function render($materia_id, $competencia_id)
    {
        $this->materia_id = $materia_id;
        $this->competencia_id = $competencia_id;
        $this->getMateria();
        $estudiantesNotas = $this->getNotasEstudiantes();
        return view("notasActividades", [
            "estudiantesNotas" => $estudiantesNotas,
            "actividades" => $this->actividades,
            "materia" => $this->materia,
        ]);
    }
}
