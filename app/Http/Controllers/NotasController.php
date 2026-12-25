<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Usuario;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Support\Facades\Validator;
use App\Services\NotaFinalService;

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
        $data = DB::table("actividades")
            ->join("materias", "actividades.materia_id", "=", "materias.id")
            ->select(
                "actividades.id as actividad_id",
                "actividades.descripcion",
                "materias.grado_id",
                "materias.grupo_id",
            )
            ->where("actividades.id", $actividad_id)
            ->first();

        return $data;
    }

    public function getStudents(Request $request)
    {
        $data = $this->getDataWithActivities($request->actividad_id);
        $this->grupo_id = $data->grupo_id;
        $this->grado_id = $data->grado_id;
        $this->actividad_id = $data->actividad_id;

        $students = Usuario::leftJoin("usuario_grado", function ($join) {
            $join->on("usuarios.id", "=", "usuario_grado.usuario_id");
        })
            ->leftJoin("notas", function ($join) {
                $join
                    ->on("usuarios.id", "=", "notas.estudiante_id")
                    ->where("notas.actividad_id", "=", $this->actividad_id);
            })
            ->join("model_has_roles", function ($join) {
                $join->on("usuarios.id", "=", "model_has_roles.model_id");
            })
            ->where(function ($query) {
                $query->where("usuario_grado.grado_id", $this->grado_id);
            })
            ->where(function ($query) {
                $query->where("usuario_grado.grupo_id", $this->grupo_id);
            })
            ->where(function ($query) {
                $query->where("model_has_roles.role_id", 2);
            })
            ->select(
                "usuarios.id",
                "usuarios.nombre",
                "usuarios.apellido",
                "usuarios.nuip",
                "notas.valor",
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
            ->addColumn("rates", function ($student) {
                return '<span contenteditable="true" class="editable-cell" data-id="' .
                    $student->id .
                    '">' .
                    $student->valor .
                    "</span>";
            })
            ->rawColumns(["rates"])
            ->make(true);
    }

    public function save(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, "No autenticado");
        }

        if (!$request->has("notas") || !$request->has("actividad_id")) {
            return response()->json(
                [
                    "success" => false,
                    "message" => "No se proporcionaron datos de notas",
                    "error_type" => "validation",
                ],
                400,
            );
        }

        $batchValidator = Validator::make(
            $request->only(["actividad_id", "notas"]),
            [
                "actividad_id" => "required|integer",
                "notas" => "array|max:" . self::MAX_BATCH_SIZE,
            ],
        );

        if ($batchValidator->fails()) {
            return response()->json(
                [
                    "success" => false,
                    "message" =>
                        "Error de validación en los datos proporcionados",
                    "error_type" => "validation",
                    "errors" => $batchValidator->errors(),
                ],
                422,
            );
        }

        $actividadId = (int) $request->actividad_id;
        $notasData = $request->notas;

        // Validación de todas las notas antes de procesar
        foreach ($notasData as $nota) {
            $validator = Validator::make(
                ["nota" => $nota],
                rules: [
                    "nota.id" => "required|integer",
                    "nota.valor" => "required|numeric|between:0,10",
                ],
            );

            if ($validator->fails()) {
                return response()->json(
                    [
                        "success" => false,
                        "message" =>
                            "Error de validación en los datos proporcionados",
                        "error_type" => "validation",
                        "errors" => $validator->errors(),
                        "data" => $nota,
                    ],
                    422,
                );
            }
        }

        $notasPorClave = [];
        foreach ($notasData as $nota) {
            $estudianteId = (int) $nota["id"];
            $key = "{$estudianteId}:{$actividadId}";
            $notasPorClave[$key] = [
                "estudiante_id" => $estudianteId,
                "actividad_id" => $actividadId,
                "valor" => $nota["valor"],
            ];
        }

        $notasRows = array_values($notasPorClave);
        usort($notasRows, static function (array $a, array $b): int {
            return ($a["estudiante_id"] <=> $b["estudiante_id"])
                ?: ($a["actividad_id"] <=> $b["actividad_id"]);
        });

        $this->authorizeSaveActividad(
            $user,
            $actividadId,
            array_column($notasRows, "estudiante_id"),
        );

        try {
            DB::transaction(function () use ($notasRows): void {
                if ($notasRows === []) {
                    return;
                }

                foreach (array_chunk($notasRows, self::UPSERT_CHUNK_SIZE) as $chunk) {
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
                "count" => count($notasData),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);

            $response = [
                "success" => false,
                "message" =>
                    "Error al guardar las notas en la base de datos",
                "error_type" => "database",
            ];
            if (config("app.debug")) {
                $response["error_details"] = $e->getMessage();
            }

            return response()->json($response, 500);
        } catch (\Throwable $e) {
            report($e);

            $response = [
                "success" => false,
                "message" => "Error interno del servidor",
                "error_type" => "server",
            ];
            if (config("app.debug")) {
                $response["error_details"] = $e->getMessage();
            }

            return response()->json($response, 500);
        }
    }

    /**
     * Verifica existencia de la actividad y, para usuarios sin rol administrativo,
     * titularidad sobre la materia y pertenencia de todos los estudiantes al grado/grupo.
     *
     * @param  array<int, int>  $estudianteIds
     */
    private function authorizeSaveActividad($user, int $actividadId, array $estudianteIds): void
    {
        $actividad = DB::table("actividades")
            ->join("materias", "actividades.materia_id", "=", "materias.id")
            ->where("actividades.id", $actividadId)
            ->select(
                "actividades.id",
                "materias.profesor_id",
                "materias.grado_id",
                "materias.grupo_id",
            )
            ->first();

        if (! $actividad) {
            abort(404, "Actividad no encontrada");
        }

        if ($user->hasRole(["Super-Admin", "administrador"])) {
            return;
        }

        if ((int) $actividad->profesor_id !== (int) $user->id) {
            abort(403, "No autorizado para modificar notas de esta actividad");
        }

        if ($estudianteIds === []) {
            return;
        }

        $estudiantesUnicos = array_values(array_unique($estudianteIds));
        $autorizados = 0;

        foreach (array_chunk($estudiantesUnicos, self::UPSERT_CHUNK_SIZE) as $chunkIds) {
            $autorizados += DB::table("usuario_grado")
                ->where("grado_id", $actividad->grado_id)
                ->where("grupo_id", $actividad->grupo_id)
                ->whereIn("usuario_id", $chunkIds)
                ->distinct()
                ->count("usuario_id");
        }

        if ($autorizados !== count($estudiantesUnicos)) {
            abort(403, "No autorizado para modificar notas de estudiantes fuera de este grupo");
        }
    }

    public function render($actividad_id)
    {
        return view("notas", ["actividad_id" => $actividad_id]);
    }
}
