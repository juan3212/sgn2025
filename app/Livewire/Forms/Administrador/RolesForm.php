<?php

namespace App\Livewire\Forms\Administrador;

use App\Services\RolesyPermisosService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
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
        if ($role !== null) {
            $roleModel = Role::with('permissions')->findOrFail((int) $role);
            Gate::authorize('update', $roleModel);
            $this->role = $roleModel;
            $this->name = $roleModel->name;
            $this->permissionSelected = $roleModel->permissions
                ->pluck('name')
                ->toArray();
        } else {
            Gate::authorize('create', Role::class);
        }

        $this->permissions = Permission::all();
    }

    public function save()
    {
        if ($this->role) {
            $roleModel = Role::findOrFail($this->role->id);
            Gate::authorize('update', $roleModel);
        } else {
            Gate::authorize('create', Role::class);
        }

        $this->validate([
            'name' => 'required|string|max:255',
            'permissionSelected' => 'required|array|min:1|max:200',
            'permissionSelected.*' => 'string|exists:permissions,name',
        ]);

        $rolesyPermisosService = app(RolesyPermisosService::class);

        try {
            $payload = [
                'name' => $this->name,
                'permissions' => $this->permissionSelected,
            ];

            if ($this->role) {
                $payload['role_id'] = $this->role->id;
                $payload['role'] = $this->role->name;
                $rolesyPermisosService->updateRole($payload);
                $this->role = Role::with('permissions')->findOrFail($this->role->id);
            } else {
                $rolesyPermisosService->createRoles($payload);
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
