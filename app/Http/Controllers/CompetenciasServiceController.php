<?php

namespace App\Http\Controllers;

use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Periodo;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\getUserDataService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class CompetenciasServiceController extends Controller
{
    public $getUserData;

    public $userId;

    public function __construct()
    {
        $this->getUserData = new getUserDataService;
        $this->syncAuthenticatedUserId();
    }

    public function getSubjects($search, $teacher_id = null)
    {
        $user = Auth::user();
        if (! $user instanceof Usuario) {
            return collect();
        }

        $isAdmin = MateriaPolicy::isAdminUser($user);
        if (! $isAdmin) {
            $teacher_id = $user->id;
        }

        $query = Materia::select(
            'materias.id as id',
            'base_materia.nombre_materia',
            'grados.grado',
            'grupos.grupo'
        )
            ->join('base_materia', 'materias.materia_id', '=', 'base_materia.id')
            ->join('grados', 'materias.grado_id', '=', 'grados.id')
            ->join('grupos', 'materias.grupo_id', '=', 'grupos.id');

        if ($teacher_id) {
            $query->where('materias.profesor_id', $teacher_id);
        }

        return $query->where('base_materia.nombre_materia', 'like', '%'.$search.'%')
            ->get()
            ->map(static function (Materia $materia): Materia {
                $materia->nombre = $materia->nombre_materia.' - '.$materia->grado.' - '.$materia->grupo;

                return $materia;
            });
    }

    public function getPeriodo()
    {
        return Periodo::all();
    }

    public function detachMateria(array $request)
    {
        $validator = Validator::make($request, [
            'competencia_id' => 'required|integer|min:1',
            'materia_id' => 'required|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors(),
            ], 422);
        }

        $competencia = Competencia::findOrFail((int) $request['competencia_id']);
        Gate::authorize('update', $competencia);

        $materia = Materia::findOrFail((int) $request['materia_id']);
        $user = Auth::user();
        if ($user instanceof Usuario && ! MateriaPolicy::isAdminUser($user) && (int) $materia->profesor_id !== (int) $user->id) {
            throw new AuthorizationException('No autorizado para desvincular esta materia.');
        }

        $competencia->materias()->detach($materia->id);

        return response()->json([
            'success' => true,
            'message' => 'Materias eliminadas con éxito',
        ]);
    }

    public function update($requestData)
    {
        $validator = Validator::make($requestData, [
            'id' => 'required|integer|min:1',
            'nombre' => 'required|string',
            'descripcion' => 'required|string',
            'porcentaje' => 'required|numeric|min:0|max:100',
            'periodo_id' => 'required|integer|min:1',
            'materias' => 'nullable|array|max:200',
            'materias.*' => 'integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Error de validación',
                'errors' => $validator->errors(),
            ], 422);
        }

        $competencia = Competencia::findOrFail((int) $requestData['id']);
        Gate::authorize('update', $competencia);

        $materiaIds = array_values(array_unique(array_map('intval', $requestData['materias'] ?? [])));
        if ($materiaIds !== []) {
            $materias = Materia::whereIn('id', $materiaIds)->get();
            if ($materias->count() !== count($materiaIds)) {
                throw (new ModelNotFoundException)->setModel(Materia::class, $materiaIds);
            }

            $user = Auth::user();
            if ($user instanceof Usuario && ! MateriaPolicy::isAdminUser($user)) {
                foreach ($materias as $materia) {
                    if ((int) $materia->profesor_id !== (int) $user->id) {
                        throw new AuthorizationException('No autorizado para asociar materias de otro profesor.');
                    }
                }
            }
        }

        try {
            DB::beginTransaction();

            $competencia->nombre = $requestData['nombre'];
            $competencia->descripcion = $requestData['descripcion'];
            $competencia->porcentaje = $requestData['porcentaje'];
            $competencia->periodo_id = $requestData['periodo_id'];
            $competencia->save();

            if ($materiaIds !== []) {
                $competencia->materias()->syncWithoutDetaching($materiaIds);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Competencia actualizada con éxito',
                'data' => $competencia,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al actualizar la competencia', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar la competencia',
            ], 500);
        }
    }

    private function syncAuthenticatedUserId(): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario) {
            $this->userId = null;

            return;
        }

        $this->userId = MateriaPolicy::isAdminUser($user) ? null : $user->id;
    }
}
