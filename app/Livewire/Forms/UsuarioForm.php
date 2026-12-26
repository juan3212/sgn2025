<?php

namespace App\Livewire\Forms;

use App\Models\Grado;
use App\Models\Usuario;
use App\Models\UsuarioGrado;
use App\Models\UsuarioRetirado;
use App\Policies\UsuarioPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Spatie\Permission\Models\Role;

class UsuarioForm extends Component
{
    #[Locked]
    public $usuarioId;

    public $estado;

    public $selectedEstado;

    public $name;

    public $last_name;

    public $email;

    public $nuip;

    public $password;

    public $roles;

    public $roleSelected;

    public $grades;

    public $selectedGrade;

    public $classes;

    public $selectedClass;

    public function boot()
    {
        $user = Auth::user();
        $this->roles = $user instanceof Usuario
            ? Role::with('permissions')->get()
                ->filter(static fn (Role $role): bool => UsuarioPolicy::canAssignRole($user, $role->name))
                ->values()
            : collect();
    }

    public function mount($usuarioId = null)
    {
        $this->usuarioId = $usuarioId !== null ? (int) $usuarioId : null;

        if ($this->usuarioId !== null) {
            $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with(['retirados', 'roles'])->findOrFail($this->usuarioId);
            Gate::authorize('update', $usuario);
            $this->populateFromUsuario($usuario);
        } else {
            Gate::authorize('create', Usuario::class);
        }
    }

    public function submit()
    {
        if ($this->usuarioId !== null) {
            return $this->updateUserInternal();
        }

        Gate::authorize('create', Usuario::class);

        $this->validate([
            'name' => 'string|required',
            'last_name' => 'required',
            'email' => 'nullable|email|max:255',
            'nuip' => 'required|numeric',
            'password' => 'required|min:8',
            'roleSelected' => 'required|string|exists:roles,name',
        ]);

        $actor = Auth::user();
        if (! $actor instanceof Usuario || ! UsuarioPolicy::canAssignRole($actor, (string) $this->roleSelected)) {
            abort(403, 'No autorizado para asignar el rol seleccionado.');
        }

        if ($this->roleSelected === 'estudiante') {
            $this->validate([
                'selectedGrade' => 'required|integer|exists:grados,id',
                'selectedClass' => 'required|integer|exists:grupos,id',
            ]);
        }

        try {
            DB::transaction(function (): void {
                $usuario = Usuario::create([
                    'nombre' => $this->name,
                    'apellido' => $this->last_name,
                    'correo' => $this->email,
                    'nuip' => $this->nuip,
                    'password_hash' => Hash::make($this->password),
                ])->syncRoles($this->roleSelected);

                if ($this->roleSelected === 'estudiante') {
                    UsuarioGrado::create([
                        'usuario_id' => $usuario->id,
                        'grado_id' => $this->selectedGrade,
                        'grupo_id' => $this->selectedClass,
                    ]);
                }
            });

            session()->flash('message', 'User created successfully.');
            $this->reset(
                'name',
                'last_name',
                'email',
                'nuip',
                'password',
                'roleSelected',
                'selectedGrade',
                'selectedClass',
            );
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error al crear usuario', ['error' => $e->getMessage()]);
            session()->flash('error', 'Ocurrió un error al crear el usuario.');
        }
    }

    public function updatedRoleSelected()
    {
        if ($this->roleSelected == 'estudiante') {
            $this->grades = Grado::all();
        } else {
            $this->grades = [];
        }
    }

    public function resetForm()
    {
        if ($this->usuarioId !== null) {
            $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with(['retirados', 'roles'])->findOrFail($this->usuarioId);
            Gate::authorize('update', $usuario);
            $this->populateFromUsuario($usuario);

            return;
        }

        $this->reset(
            'name',
            'last_name',
            'email',
            'nuip',
            'password',
            'roleSelected',
            'selectedGrade',
            'selectedClass',
            'selectedEstado',
        );
    }

    public function render()
    {
        return view('livewire.forms.usuario-form');
    }

    private function populateFromUsuario(Usuario $usuario): void
    {
        $this->estado = $usuario->retirados;
        $this->selectedEstado = $usuario->retirados ? 'false' : 'true';
        $this->name = $usuario->nombre;
        $this->last_name = $usuario->apellido;
        $this->email = $usuario->correo ?? null;
        $this->nuip = $usuario->nuip;
        $this->password = '';
        $this->roleSelected = $usuario->roles->first()?->name;
    }

    private function updateUserInternal()
    {
        $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with(['retirados', 'roles'])->findOrFail($this->usuarioId);
        Gate::authorize('update', $usuario);

        $this->validate([
            'name' => 'string|required',
            'last_name' => 'required',
            'email' => 'nullable|email|max:255',
            'nuip' => 'required|numeric',
            'password' => 'nullable|string|min:8',
            'selectedEstado' => 'required|in:true,false',
        ]);

        if ($this->selectedEstado === 'false' && Auth::id() !== null && (int) $usuario->id === (int) Auth::id()) {
            abort(403, 'No puedes retirar tu propio usuario.');
        }

        try {
            DB::transaction(function () use ($usuario): void {
                $payload = [
                    'nombre' => $this->name,
                    'apellido' => $this->last_name,
                    'correo' => $this->email,
                    'nuip' => $this->nuip,
                ];

                if (filled($this->password)) {
                    $payload['password_hash'] = Hash::make($this->password);
                }

                $usuario->update($payload);

                if ($this->selectedEstado === 'false') {
                    UsuarioRetirado::firstOrCreate(
                        ['usuario_id' => $usuario->id],
                        ['motivo_retiro' => ' ']
                    );
                } else {
                    UsuarioRetirado::where('usuario_id', $usuario->id)->delete();
                }
            });

            $usuario->refresh()->load(['retirados', 'roles']);
            $this->populateFromUsuario($usuario);
            session()->flash('message', 'Usuario actualizado exitosamente');
        } catch (AuthorizationException|ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error al actualizar usuario', ['error' => $e->getMessage()]);
            session()->flash('error', 'Ocurrió un error al actualizar el usuario.');
        }
    }
}
