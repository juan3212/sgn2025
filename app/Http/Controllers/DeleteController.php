<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Usuario;
use Exception;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class DeleteController extends Controller
{
    public function delete(Request $request)
    {
        $request->validate([
            'controller' => 'required|string|regex:/^[A-Za-z0-9]+$/',  // Solo permite caracteres alfanuméricos
        ]);

        $controllerName = $request->controller;

        // Lista blanca de controladores permitidos para mayor seguridad
        $allowedControllers = [
            'Materias', 'Grados', 'Usuarios', 'Competencias', 'CompetenciasService', 'Actividades', 'RolesyPermisos',
            // Añade otros controladores permitidos
        ];

        if (! in_array($controllerName, $allowedControllers)) {
            return response()->json(['error' => 'Controlador no autorizado'], 403);
        }

        try {
            $this->authorizeLegacyController($controllerName);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
        }

        $request->validate([
            'functionName' => 'required|string|regex:/^[A-Za-z0-9]+$/',
        ]);

        $functionName = $request->functionName;

        // Lista blanca de funciones de eliminación permitidas
        $allowedFunctions = [
            'delete',
            'destroy',
            'deleteRole',
            'deletePermission',
            'eliminar',
        ];

        if (! in_array($functionName, $allowedFunctions, true)) {
            return response()->json(['error' => 'Función no autorizada'], 403);
        }

        if ($controllerName === 'RolesyPermisos') {
            try {
                if ($functionName === 'deleteRole') {
                    Gate::authorize('deleteAny', Role::class);
                } elseif ($functionName === 'deletePermission') {
                    Gate::authorize('deleteAny', Permission::class);
                }
            } catch (AuthorizationException $e) {
                return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
            }
        }

        $request->validate([
            'id' => in_array($controllerName, ['Materias', 'Actividades', 'Competencias', 'Usuarios', 'RolesyPermisos'], true)
                ? 'required|integer|min:1'
                : 'required',
        ]);

        $id = in_array($controllerName, ['Materias', 'Actividades', 'Competencias', 'Usuarios', 'RolesyPermisos'], true)
            ? (int) $request->id
            : $request->id;
        $isService = $request->isService;

        if ($isService) {
            $controllerClass = 'App\\Services\\'.$controllerName.'Service';
        } else {
            $controllerClass = 'App\\Http\\Controllers\\'.$controllerName.'Controller';
        }

        try {
            if (! class_exists($controllerClass)) {
                return response()->json(['error' => 'Controlador no encontrado'], 404);
            }

            $controllerInstance = app()->make($controllerClass); // Usa el contenedor de servicios

            if (! method_exists($controllerInstance, $functionName)) {
                return response()->json(['error' => 'Método no encontrado'], 404);
            }

            // Registrar la acción de eliminación
            // Log::info("Eliminación: {$controllerName}.{$functionName} ID:{$id} por Usuario:" . auth()->id());

            if (! $isService && $controllerName === 'Materias' && $functionName === 'destroy') {
                $result = $controllerInstance->destroy(Materia::findOrFail($id));
            } elseif (! $isService && $controllerName === 'Actividades' && $functionName === 'destroy') {
                $result = $controllerInstance->destroy(Actividad::findOrFail($id));
            } elseif (! $isService && $controllerName === 'Competencias' && $functionName === 'destroy') {
                $result = $controllerInstance->destroy(Competencia::findOrFail($id));
            } elseif (! $isService && $controllerName === 'Usuarios' && $functionName === 'destroy') {
                $result = $controllerInstance->destroy(Usuario::withoutGlobalScope('usuarioRetirado')->findOrFail($id));
            } else {
                $result = $controllerInstance->$functionName($id);
            }

            return response()->json(['success' => 'Eliminado correctamente', 'data' => $result]);

        } catch (ModelNotFoundException $e) {
            return response()->json(['error' => 'Recurso no encontrado'], 404);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'No autorizado para eliminar este recurso'], 403);
        } catch (Exception $e) {
            Log::error('Error en eliminación genérica: '.$e->getMessage());

            return response()->json(['error' => 'Ha ocurrido un error al eliminar'], 500);
        }
    }

    public function bulkDelete(Request $request)
    {
        $request->validate([
            'model' => 'required|string|regex:/^[A-Za-z0-9]+$/',
        ]);
        $modelName = $request->model;

        $allowedModels = ['Materia', 'Usuario', 'Competencia', 'Grado', 'Actividad', 'CompetenciaService'];

        if (! in_array($modelName, $allowedModels)) {
            return response()->json(['error' => 'Modelo no autorizado'], 403);
        }

        try {
            $this->authorizeLegacyModel($modelName);
        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
        }

        $request->validate([
            'functionName' => 'required|string|regex:/^[A-Za-z0-9]+$/',
            'ids' => 'required|array',
            'ids.*' => 'integer|min:1',
        ]);
        $ids = $request->ids;

        if ($modelName === 'Materia') {
            try {
                return app()->make(MateriasController::class)->bulkDestroy($request);
            } catch (AuthorizationException $e) {
                return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
            }
        }

        if ($modelName === 'Actividad') {
            try {
                return app()->make(ActividadesController::class)->bulkDestroy($request);
            } catch (AuthorizationException $e) {
                return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
            }
        }

        if ($modelName === 'Competencia') {
            try {
                return app()->make(CompetenciasController::class)->bulkDestroy($request);
            } catch (AuthorizationException $e) {
                return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
            }
        }

        if ($modelName === 'Usuario') {
            try {
                return app()->make(UsuariosController::class)->bulkDestroy($request);
            } catch (AuthorizationException $e) {
                return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
            }
        }

        try {
            $modelClass = 'App\\Models\\'.$modelName;

            if (! class_exists($modelClass)) {
                return response()->json(['error' => 'Modelo no encontrado'], 404);
            }

            // Registrar la acción de eliminación masiva
            // Log::info("Eliminación masiva: {$controllerName} IDs:" . implode(',', $ids) . " por Usuario:" . auth()->id());

            // Realizar eliminación masiva
            $count = $modelClass::whereIn('id', $ids)->delete();

            return response()->json([
                'success' => "Se han eliminado {$count} elementos correctamente.",
                'count' => $count,
            ]);

        } catch (AuthorizationException $e) {
            return response()->json(['error' => 'No autorizado para eliminar estos elementos'], 403);
        } catch (\Exception $e) {
            Log::error('Error en eliminación masiva: '.$e->getMessage());

            return response()->json(['error' => 'Ha ocurrido un error al eliminar los elementos'], 500);
        }
    }

    private function authorizeLegacyController(string $controllerName): void
    {
        if ($controllerName === 'Actividades') {
            Gate::authorize('deleteAny', Actividad::class);

            return;
        }

        if (in_array($controllerName, ['Competencias', 'CompetenciasService'], true)) {
            Gate::authorize('deleteAny', Competencia::class);

            return;
        }

        if ($controllerName === 'Usuarios') {
            Gate::authorize('deleteAny', Usuario::class);

            return;
        }

        if ($controllerName === 'RolesyPermisos') {
            if (! Gate::allows('deleteAny', Role::class) && ! Gate::allows('deleteAny', Permission::class)) {
                throw new AuthorizationException('No autorizado para eliminar este recurso');
            }

            return;
        }

        Gate::authorize('deleteAny', Materia::class);
    }

    private function authorizeLegacyModel(string $modelName): void
    {
        if ($modelName === 'Actividad') {
            Gate::authorize('deleteAny', Actividad::class);

            return;
        }

        if (in_array($modelName, ['Competencia', 'CompetenciaService'], true)) {
            Gate::authorize('deleteAny', Competencia::class);

            return;
        }

        if ($modelName === 'Usuario') {
            Gate::authorize('deleteAny', Usuario::class);

            return;
        }

        Gate::authorize('deleteAny', Materia::class);
    }
}
