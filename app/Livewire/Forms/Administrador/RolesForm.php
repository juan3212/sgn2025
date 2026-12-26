<?php

namespace App\Livewire\Forms\Administrador;

use App\Models\Usuario;
use App\Policies\RolePolicy;
use App\Services\RolesyPermisosService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesForm extends Component
{
    #[Locked]
    public $role;

    public $name;

    public $permissions;

    public $permissionSelected = [];

    public function mount($role = null)
    {
        $guardName = 'web';

        if ($role !== null) {
            $roleModel = Role::with('permissions')->findOrFail((int) $role);
            Gate::authorize('update', $roleModel);
            $this->role = $roleModel;
            $this->name = $roleModel->name;
            $this->permissionSelected = $roleModel->permissions
                ->pluck('name')
                ->toArray();
            $guardName = $roleModel->guard_name ?: 'web';
        } else {
            Gate::authorize('create', Role::class);
        }

        $actor = Auth::user();
        $this->permissions = Permission::where('guard_name', $guardName)
            ->get()
            ->filter(static fn (Permission $permission): bool => $actor instanceof Usuario
                && RolePolicy::canAssignPermissions($actor, [$permission->name]))
            ->values();
    }

    public function save()
    {
        if ($this->role) {
            $roleModel = Role::with('permissions')->findOrFail($this->role->id);
            Gate::authorize('update', $roleModel);
            $guardName = $roleModel->guard_name ?: 'web';
        } else {
            Gate::authorize('create', Role::class);
            $guardName = 'web';
        }

        $this->validate([
            'name' => 'required|string|max:255',
            'permissionSelected' => 'required|array|min:1|max:200',
            'permissionSelected.*' => [
                'string',
                Rule::exists('permissions', 'name')->where('guard_name', $guardName),
            ],
        ]);

        $rolesyPermisosService = app(RolesyPermisosService::class);

        try {
            $payload = [
                'name' => $this->name,
                'permissions' => $this->permissionSelected,
                'guard_name' => $guardName,
            ];

            if ($this->role) {
                $payload['role_id'] = $this->role->id;
                $payload['role'] = $this->role->name;
                $response = $rolesyPermisosService->updateRole($payload);
            } else {
                $response = $rolesyPermisosService->createRoles($payload);
            }

            $responseData = $response->getData(true);
            if (! ($responseData['success'] ?? false)) {
                session()->flash('error', 'Error al guardar el rol.');

                return;
            }

            if ($this->role) {
                $this->role = Role::with('permissions')->findOrFail($this->role->id);
            } else {
                $this->reset('name', 'permissionSelected');
            }

            session()->flash('message', 'Role saved successfully');
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error al guardar rol', ['error' => $e->getMessage()]);
            session()->flash('error', 'Error al guardar el rol.');
        }
    }

    public function render()
    {
        return view('livewire.forms.administrador.roles-form');
    }
}
