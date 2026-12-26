<?php

namespace App\Livewire\Forms\Administrador;

use App\Services\RolesyPermisosService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;
use Livewire\Component;
use Spatie\Permission\Models\Permission;

class PermisosForm extends Component
{
    public $name;

    public $guard_name = 'web';

    public $show = false;

    public function mount()
    {
        Gate::authorize('viewAny', Permission::class);
    }

    #[On('open-modal')]
    public function open()
    {
        Gate::authorize('create', Permission::class);
        $this->show = true;
    }

    public function close()
    {
        $this->show = false;
    }

    public function save()
    {
        Gate::authorize('create', Permission::class);

        $rolesyPermisosService = app(RolesyPermisosService::class);
        try {
            $rolesyPermisosService->createPermissions([
                'name' => $this->name,
                'guard_name' => $this->guard_name ?: 'web',
            ]);
            $this->dispatch('alert', type: 'success', message: 'Permiso creado exitosamente');
            $this->reset('name', 'show');
            $this->guard_name = 'web';
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error al crear permiso', ['error' => $e->getMessage()]);
            $this->dispatch('alert', type: 'error', message: 'Error al crear el permiso');
        }
    }

    public function render()
    {
        return view('livewire.forms.administrador.permisos-form');
    }
}
