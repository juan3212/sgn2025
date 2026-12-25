<?php

namespace App\Http\Controllers\Notas;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ComentarioEstudiantePeriodo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ComentariosController extends Controller
{
    public function saveComentarios(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        $validator = Validator::make($request->all(), [
            "comentarios" => "required|array",
            "comentarios.*.estudiante_id" => "required",
            "comentarios.*.comentario" => "required|string|max:500",
            "comentarios.*.periodo_id" => "required",
        ]);

        if($validator->fails()){
            return response()->json([
                "success" => false,
                "message" => "Error al guardar el comentario",
                "errors" => $validator->errors()
            ]);
        }

        if (! $user->hasRole(['Super-Admin', 'administrador'])) {
            $estudianteIds = collect($request->comentarios)
                ->pluck('estudiante_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $autorizadosCount = DB::table('usuario_grado')
                ->join('materias', function ($join) use ($user) {
                    $join->on('materias.grado_id', '=', 'usuario_grado.grado_id')
                        ->on('materias.grupo_id', '=', 'usuario_grado.grupo_id')
                        ->where('materias.profesor_id', '=', $user->id);
                })
                ->whereIn('usuario_grado.usuario_id', $estudianteIds)
                ->distinct()
                ->count('usuario_grado.usuario_id');

            if ($autorizadosCount !== $estudianteIds->count()) {
                abort(403, 'No autorizado para comentar sobre este estudiante');
            }
        }

        foreach($request->comentarios as $comentario){
            $comentario = ComentarioEstudiantePeriodo::updateOrCreate(
                [
                    "estudiante_id" => $comentario["estudiante_id"],
                    "periodo_id" => $comentario["periodo_id"],
                ],
            [
                "comentario" => $comentario["comentario"],
            ]
        );

        $comentario->save();
        }

        return response()->json([
            "success" => true,
            "message" => "Comentario guardado correctamente"
        ]);
    }
}
