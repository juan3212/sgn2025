<?php

namespace App\Livewire\Forms;

use App\Models\BaseMateria;
use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class MateriasForm extends Component
{
    #[Locked]
    public $isNewSubject;

    #[Locked]
    public $subjectId;

    public $subjects;

    public $subjectSelected;

    public $ih;

    public $teacherSelected;

    public $teachers;

    public $teacher_id;

    #[Locked]
    public $isTeacher;

    public $gradeSelected;

    public $grades;

    public $classSelected;

    public $classes;

    public function boot()
    {
        $user = Auth::user();
        $isAdmin = $user instanceof Usuario && MateriaPolicy::isAdminUser($user);

        // Solo administradores pueden seleccionar/reasignar docente; cualquier otro usuario
        // (profesor o rol no-admin con permiso administrar materias) queda fijado a su propio ID.
        $this->isTeacher = $user instanceof Usuario ? ! $isAdmin : false;
        if ($this->isTeacher) {
            $this->teacher_id = $user->id;
        }
    }

    public function mount($subjectId = null)
    {
        $this->subjectId = $subjectId;
        if ($subjectId) {
            $materia = Materia::with('profesor')->findOrFail($subjectId);
            Gate::authorize('update', $materia);
            $this->populateFromMateria($materia);
            $this->isNewSubject = false;
        } else {
            Gate::authorize('create', Materia::class);
            $this->isNewSubject = true;
        }
    }

    public function submit()
    {
        $this->authorizeMutation();

        try {
            $materiaId = null;
            if ($this->classSelected == 'todos') {
                try {
                    DB::beginTransaction();
                    foreach ($this->classes as $class) {
                        $materiaId = $this->saveSubject($class->id);
                    }
                    DB::commit();
                } catch (AuthorizationException $e) {
                    DB::rollBack();
                    throw $e;
                } catch (\Exception $e) {
                    DB::rollBack();
                    session()->flash('error', 'Error: '.$e->getMessage());
                }
            } else {
                $materiaId = $this->saveSubject($this->classSelected);
            }
            if ($materiaId) {
                session()->flash('message', 'Materia guardada exitosamente.');
                $this->reset(['subjectSelected', 'ih', 'teacher_id', 'gradeSelected', 'classSelected']);
                if ($this->isTeacher) {
                    $this->teacher_id = Auth::id();
                }
            }
            // Si es una actualización, mantener el ID para futuras ediciones
            if ($this->subjectId) {
                $this->subjectId = $materiaId;
            }
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            session()->flash('error', 'Error: '.$e->getMessage());
        }
    }

    public function render()
    {
        $this->subjects = BaseMateria::all();
        $this->grades = Grado::all();
        $this->classes = Grupo::all();

        return view('livewire.forms.materias-form');
    }

    private function populateFromMateria(Materia $materia): void
    {
        $this->subjectSelected = $materia->materia_id;
        $this->gradeSelected = $materia->grado_id;
        $this->classSelected = $materia->grupo_id;
        $this->teacherSelected = $materia->profesor
            ? $materia->profesor->nombre.' '.$materia->profesor->apellido
            : '';
        $this->teacher_id = $materia->profesor?->id ?? $materia->profesor_id;
        $this->ih = $materia->intensidad_horaria;
    }

    private function subjectAlreadyExist($class): bool
    {
        return Materia::select('id')
            ->where('materia_id', $this->subjectSelected)
            ->where('grado_id', $this->gradeSelected)
            ->where('grupo_id', $class)
            ->exists();
    }

    private function saveSubject($class)
    {
        try {
            if ($this->isNewSubject) {
                if ($this->subjectAlreadyExist($class)) {
                    throw new \Exception('La materia ya existe.');
                }
            }

            $this->validate([
                'subjectSelected' => 'required',
                'ih' => 'required',
                'gradeSelected' => 'required',
                'classSelected' => 'required',
            ]);

            $user = Auth::user();
            $profesorId = ($user instanceof Usuario && MateriaPolicy::isAdminUser($user))
                ? $this->teacher_id
                : $user?->id;

            // Lógica updateOrCreate
            $materia = Materia::updateOrCreate(
                ['id' => $this->subjectId], // Condición para buscar (si existe, actualiza)
                [
                    'materia_id' => $this->subjectSelected,
                    'intensidad_horaria' => $this->ih,
                    'profesor_id' => $profesorId,
                    'grado_id' => $this->gradeSelected,
                    'grupo_id' => $class,
                ]
            );

            return $materia->id;
        } catch (AuthorizationException $e) {
            throw $e;
        } catch (\Exception $e) {
            session()->flash('error', 'Error: '.$e->getMessage());
        }
    }

    private function authorizeMutation(): void
    {
        if ($this->subjectId) {
            $materia = Materia::findOrFail($this->subjectId);
            Gate::authorize('update', $materia);
        } else {
            Gate::authorize('create', Materia::class);
        }
    }
}
