<?php

namespace App\Http\Controllers\administrador;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesyPermisosController extends Controller
{
    public function rolesTable()
    {
        Gate::authorize('viewAny', Role::class);

        $roles = Role::with('permissions')
            ->where('name', '!=', 'Super-Admin')
            ->get();

        return datatables()->of($roles)
            ->addColumn('permissions', function ($role) {
                return $role->permissions->pluck('name')->implode(', ');
            })
            ->addColumn('action', function ($role) {
                if (! Gate::allows('update', $role)) {
                    return '';
                }

                return '<a href="'.route('create-role', $role).'" class="change-state bg-blue-500 hover:bg-blue-700 text-white font-bold py-2 px-4 rounded">Editar</a>';
            })
            ->addColumn('delete', function ($role) {
                if (! Gate::allows('delete', $role)) {
                    return '';
                }

                return '<button class="delete bg-red-500 hover:bg-red-700 text-white font-bold py-2 px-4 rounded" data-id="'.$role->id.'">Eliminar</button>';
            })
            ->rawColumns(['action', 'delete'])
            ->make(true);
    }

    public function permissionTable()
    {
        Gate::authorize('viewAny', Permission::class);

        $permissions = Permission::all();

        return datatables()->of($permissions)
            ->addColumn('delete', function ($permission) {
                if (! Gate::allows('delete', $permission)) {
                    return '';
                }

                return '
            <div class="flex justify-center">
            <button class="delete bg-red-500 hover:bg-red-700 text-white font-bold py-2 px-4 rounded" data-id="'.$permission->id.'">Eliminar</button>
            </div>';
            })
            ->rawColumns(['delete'])
            ->make(true);
    }

    public function createRole($role = null)
    {
        if ($role !== null) {
            $roleModel = Role::findOrFail((int) $role);
            Gate::authorize('update', $roleModel);
        } else {
            Gate::authorize('create', Role::class);
        }

        return view('form-template', [
            'formComponent' => 'forms.administrador.roles-form',
            'formTitle' => 'Agregar roles',
            'params' => [
                'role' => $role !== null ? (int) $role : null,
            ],
        ]);
    }

    public function destroyRole(Role $role)
    {
        Gate::authorize('delete', $role);
        $role->delete();

        return response()->json(['success' => 'Rol eliminado exitosamente.']);
    }

    public function destroyPermission(Permission $permission)
    {
        Gate::authorize('delete', $permission);
        $permission->delete();

        return response()->json(['success' => 'Permiso eliminado exitosamente.']);
    }
}
