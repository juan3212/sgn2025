<?php

namespace App\Livewire\Forms;

use App\Http\Controllers\CompetenciasServiceController;
use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class CompetenciasForm extends Component
{
    #[Locked]
    public $isTeacher;

    public $subjects;

    public $periodos;

    public $teacher_id;

    public $teacherSelected;

    public $porcentaje;

    public $periodoSelected;

    public $search;

    public $competenceName;

    public $competenceDescription;

    public $selectedSubjects = [];

    public $paginationInfo = [];

    protected $competenciaService;

    public function boot(CompetenciasServiceController $competenciasServiceController)
    {
        $this->competenciaService = $competenciasServiceController;

        $user = Auth::user();
        $isAdmin = $user instanceof Usuario && MateriaPolicy::isAdminUser($user);
        $this->isTeacher = $user instanceof Usuario ? ! $isAdmin : false;
        if ($this->isTeacher) {
            $this->teacher_id = $user->id;
        }
    }

    public function mount()
    {
        Gate::authorize('create', Competencia::class);
    }

    public function updatedSearch()
    {
        $user = Auth::user();
        $teacherId = ($user instanceof Usuario && MateriaPolicy::isAdminUser($user))
            ? $this->teacher_id
            : $user?->id;

        $this->subjects = $this->competenciaService->getSubjects($this->search, $teacherId);
    }

    public function submit()
    {
        Gate::authorize('create', Competencia::class);

        $user = Auth::user();
        $isAdmin = $user instanceof Usuario && MateriaPolicy::isAdminUser($user);

        $rules = [
            'selectedSubjects' => 'required|array|min:1|max:200',
            'selectedSubjects.*' => 'integer|min:1',
            'competenceName' => 'required|string|max:255',
            'competenceDescription' => 'required|string|max:1000',
            'periodoSelected' => 'required|integer|min:1',
            'porcentaje' => 'required|numeric|min:0|max:100',
        ];

        if ($isAdmin) {
            $rules['teacher_id'] = 'required|integer|exists:usuarios,id';
        }

        $this->validate($rules, [
            'selectedSubjects.required' => 'Debes seleccionar al menos una materia.',
            'competenceName.required' => 'El nombre de la competencia es obligatorio.',
            'competenceDescription.required' => 'La descripción de la competencia es obligatoria.',
            'periodoSelected.required' => 'El periodo es obligatorio.',
            'porcentaje.required' => 'El porcentaje es obligatorio.',
            'porcentaje.numeric' => 'El porcentaje debe ser un número.',
            'porcentaje.min' => 'El porcentaje debe ser mayor o igual a 0.',
            'porcentaje.max' => 'El porcentaje debe ser menor o igual a 100.',
            'teacher_id.required' => 'El profesor es obligatorio.',
        ]);

        $profesorId = $isAdmin ? (int) $this->teacher_id : $user?->id;

        $subjectIds = array_values(array_unique(array_map('intval', $this->selectedSubjects)));
        $materias = Materia::whereIn('id', $subjectIds)->get();
        if ($materias->count() !== count($subjectIds)) {
            abort(404);
        }

        if (! $isAdmin) {
            foreach ($materias as $materia) {
                if ((int) $materia->profesor_id !== (int) $user?->id) {
                    abort(403, 'No autorizado para asociar materias de otro profesor.');
                }
            }
        }

        try {
            DB::beginTransaction();

            $competencia = Competencia::create([
                'nombre' => $this->competenceName,
                'descripcion' => $this->competenceDescription,
                'porcentaje' => $this->porcentaje,
                'periodo_id' => $this->periodoSelected,
                'profesor_id' => $profesorId,
            ]);

            $competencia->materias()->sync($subjectIds);

            DB::commit();

            $this->reset(['subjects', 'porcentaje', 'periodoSelected', 'search', 'competenceName', 'competenceDescription', 'selectedSubjects', 'teacherSelected']);
            if ($this->isTeacher) {
                $this->teacher_id = $user?->id;
            } else {
                $this->teacher_id = null;
            }

            $this->dispatch('actividad-competencia-guardada');

            session()->flash('message', 'Competencia creada exitosamente.');
        } catch (AuthorizationException|ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            report($e);
            session()->flash('error', 'Ocurrió un error al crear la competencia. Por favor, intenta nuevamente.');
        }
    }

    public function render()
    {
        $this->periodos = $this->competenciaService->getPeriodo();

        return view('livewire.forms.competencias-form');
    }
}
