<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Auth\Access\AuthorizationException;
use Exception;

class DeleteController extends Controller
{
    //
    public function delete(Request $request)
    {
        $request->validate([
            'controller' => 'required|string|regex:/^[A-Za-z0-9]+$/',  // Solo permite caracteres alfanuméricos
            'functionName' => 'required|string|regex:/^[A-Za-z0-9]+$/',
            'id' => 'required',
        ]);
        
        $controllerName = $request->controller;
        $functionName = $request->functionName;
        $id = $request->id;
        $isService = $request->isService;
        
        // Lista blanca de controladores permitidos para mayor seguridad
        $allowedControllers = [
            'Materias', 'Grados', 'Usuarios', 'Competencias', 'CompetenciasService', 'Actividades', 'RolesyPermisos'
            // Añade otros controladores permitidos
        ];
        
        if (!in_array($controllerName, $allowedControllers)) {
            return response()->json(['error' => 'Controlador no autorizado'], 403);
        }

        // Lista blanca de funciones de eliminación permitidas
        $allowedFunctions = [
            'delete',
            'destroy',
            'deleteRole',
            'deletePermission',
            'eliminar',
        ];

        if (!in_array($functionName, $allowedFunctions, true)) {
            return response()->json(['error' => 'Función no autorizada'], 403);
        }

        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'No autenticado'], 401);
        }

        $controllerPermissions = [
            'Materias' => 'administrar materias',
            'Grados' => 'administrar grados',
            'Usuarios' => 'administrar usuarios',
            'Competencias' => 'administrar competencias',
            'CompetenciasService' => 'administrar competencias',
            'Actividades' => 'administrar actividades',
            'RolesyPermisos' => $functionName === 'deletePermission' ? 'administrar permisos' : 'administrar roles',
        ];

        $requiredPermission = $controllerPermissions[$controllerName] ?? null;
        if (! $requiredPermission || ! $user->can($requiredPermission)) {
            return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
        }

        if (! $this->authorizeOwnership($controllerName, [(int) $id], $user)) {
            return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
        }
        
        if($isService){
            $controllerClass = 'App\\Services\\' . $controllerName . 'Service';
        }else{
            $controllerClass = 'App\\Http\\Controllers\\' . $controllerName . 'Controller';
        }
        
        try {
            if (!class_exists($controllerClass)) {
                return response()->json(['error' => 'Controlador no encontrado'], 404);
            }
            
            $controllerInstance = app()->make($controllerClass); // Usa el contenedor de servicios
            
            if (!method_exists($controllerInstance, $functionName)) {
                return response()->json(['error' => 'Método no encontrado'], 404);
            }
            
            // Registrar la acción de eliminación
           // Log::info("Eliminación: {$controllerName}.{$functionName} ID:{$id} por Usuario:" . auth()->id());
            
            $result = $controllerInstance->$functionName($id);
            return response()->json(['success' => 'Eliminado correctamente', 'data' => $result]);
            
        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Recurso no encontrado'], 404);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
        } catch (Exception $e) {
            Log::error("Error en eliminación genérica: " . $e->getMessage());
            return response()->json(['error' => 'Ha ocurrido un error al eliminar'], 500);
        }
    }

    public function bulkDelete(Request $request){
        $request->validate([
            'model' => 'required|string|regex:/^[A-Za-z0-9]+$/',
            'functionName' => 'required|string|regex:/^[A-Za-z0-9]+$/',
            'ids' => 'required|array',
            'ids.*' => 'integer|min:1',
        ]);
        $modelName = $request->model;
        $functionName = $request->functionName;
        $ids = $request->ids;

        $allowedModels = ['Materia', 'Usuario', 'Competencia', 'Grado', 'Actividad', 'CompetenciaService'];
        
        if (!in_array($modelName, $allowedModels)) {
            return response()->json(['error' => 'Modelo no autorizado'], 403);
        }

        $user = Auth::user();
        if (! $user) {
            return response()->json(['error' => 'No autenticado'], 401);
        }

        $modelPermissions = [
            'Materia' => 'administrar materias',
            'Usuario' => 'administrar usuarios',
            'Competencia' => 'administrar competencias',
            'CompetenciaService' => 'administrar competencias',
            'Grado' => 'administrar grados',
            'Actividad' => 'administrar actividades',
        ];

        $requiredPermission = $modelPermissions[$modelName] ?? null;
        if (! $requiredPermission || ! $user->can($requiredPermission)) {
            return response()->json(['error' => 'No autorizado para eliminar estos recursos'], 403);
        }

        if (! $this->authorizeOwnership($modelName, array_map('intval', $ids), $user)) {
            return response()->json(['error' => 'No autorizado para eliminar estos recursos'], 403);
        }
        
        try {
            $modelClass = 'App\\Models\\' . $modelName;
            
            if (!class_exists($modelClass)) {
                return response()->json(['error' => 'Modelo no encontrado'], 404);
            }
            
            // Registrar la acción de eliminación masiva
            //Log::info("Eliminación masiva: {$controllerName} IDs:" . implode(',', $ids) . " por Usuario:" . auth()->id());
            
            // Realizar eliminación masiva
            $count = $modelClass::whereIn('id', $ids)->delete();
            
            return response()->json([
                'success' => "Se han eliminado {$count} elementos correctamente.",
                'count' => $count
            ]);
            
        } catch (\Exception $e) {
            Log::error("Error en eliminación masiva: " . $e->getMessage());
            return response()->json(['error' => 'Ha ocurrido un error al eliminar los elementos'], 500);
        }
    }

    private function authorizeOwnership(string $resource, array $ids, $user): bool
    {
        if ($user->hasRole(['Super-Admin', 'administrador'])) {
            return true;
        }

        $ids = array_values(array_unique(array_filter($ids, fn ($id) => $id > 0)));
        if (empty($ids)) {
            return true;
        }

        return match ($resource) {
            'Materias', 'Materia' => ! DB::table('materias')
                ->whereIn('id', $ids)
                ->where('profesor_id', '!=', $user->id)
                ->exists(),
            'Actividades', 'Actividad' => ! DB::table('actividades')
                ->join('materias', 'actividades.materia_id', '=', 'materias.id')
                ->whereIn('actividades.id', $ids)
                ->where('materias.profesor_id', '!=', $user->id)
                ->exists(),
            'Competencias', 'Competencia', 'CompetenciasService', 'CompetenciaService' => ! DB::table('competencias')
                ->whereIn('id', $ids)
                ->where('profesor_id', '!=', $user->id)
                ->exists(),
            default => true,
        };
    }
}
