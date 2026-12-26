<?php

namespace App\Services;

use App\Models\Usuario;
use App\Policies\RolePolicy;
use App\Policies\UsuarioPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesyPermisosService
{
    public function __construct() {}

    public function createRoles(array $request)
    {
        Gate::authorize('create', Role::class);

        if (isset($request['name']) && is_string($request['name'])) {
            $this->assertRoleNameAllowed($request['name']);
        }

        $validated = validator($request, [
            'name' => 'required|string|max:255|unique:roles,name',
            'permissions' => 'required|array|min:1|max:200',
            'permissions.*' => 'string|exists:permissions,name',
        ])->validate();

        try {
            DB::transaction(function () use ($validated): void {
                Role::create([
                    'name' => $validated['name'],
                    'guard_name' => 'web',
                ])->syncPermissions($validated['permissions']);
            });

            return response()->json([
                'success' => true,
                'message' => 'Role created successfully',
            ]);
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Role not created',
            ], 500);
        }
    }

    public function createPermissions(array $request)
    {
        Gate::authorize('create', Permission::class);

        $guardName = ! empty($request['guard_name']) ? $request['guard_name'] : 'web';

        $validated = validator([
            'name' => $request['name'] ?? null,
            'guard_name' => $guardName,
        ], [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('permissions', 'name')->where('guard_name', $guardName),
            ],
            'guard_name' => 'required|string|in:web,api',
        ])->validate();

        Permission::create([
            'name' => $validated['name'],
            'guard_name' => $validated['guard_name'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Permission created successfully',
        ]);
    }

    public function updateRole(array $request)
    {
        $role = isset($request['role_id'])
            ? Role::findOrFail((int) $request['role_id'])
            : Role::where('name', $request['role'] ?? '')->firstOrFail();

        Gate::authorize('update', $role);

        $validated = validator($request, [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'name')->ignore($role->id),
            ],
            'permissions' => 'required|array|min:1|max:200',
            'permissions.*' => 'string|exists:permissions,name',
        ])->validate();

        $this->assertRoleNameAllowed($validated['name']);

        DB::transaction(function () use ($role, $validated): void {
            $role->name = $validated['name'];
            $role->syncPermissions($validated['permissions']);
            $role->save();
        });

        return response()->json([
            'success' => true,
            'message' => 'Permissions updated successfully',
        ]);
    }

    public function deleteRole($id)
    {
        $role = Role::findOrFail($id);
        Gate::authorize('delete', $role);
        $role->delete();

        return response()->json([
            'success' => true,
            'message' => 'Role deleted successfully',
        ]);
    }

    public function deletePermission($id)
    {
        $permission = Permission::findOrFail($id);
        Gate::authorize('delete', $permission);
        $permission->delete();

        return response()->json([
            'success' => true,
            'message' => 'Permission deleted successfully',
        ]);
    }

    private function assertRoleNameAllowed(string $roleName): void
    {
        if (RolePolicy::isProtectedSystemRoleName($roleName)) {
            throw new AuthorizationException('No autorizado para crear o renombrar el rol Super-Admin.');
        }

        $actor = Auth::user();
        if (RolePolicy::isAdminRoleName($roleName) && (! $actor instanceof Usuario || ! UsuarioPolicy::isSuperAdmin($actor))) {
            throw new AuthorizationException('Solo Super-Admin puede gestionar el rol administrador.');
        }
    }
}
