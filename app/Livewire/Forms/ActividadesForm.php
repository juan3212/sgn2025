<?php

namespace App\Livewire\Forms;

use App\Models\Actividad;
use App\Models\Competencia;
use App\Models\Materia;
use App\Models\MateriaHasCompetencia;
use App\Models\TipoNota;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class ActividadesForm extends Component
{
    #[Locked]
    public $actividadId = null;

    public $nombre;

    public $descripcion;

    public $tipo;

    public $tipoSelected;

    public $materiasSelected = []; // materias seleccionadas

    #[Locked]
    public $materia; // materia seleccionada

    public $materias = []; // materias con competencia

    #[Locked]
    public $periodo;

    public $competencia;

    public $competencias;

    public $actividadesForAllCheck = false;

    public function mount($id = null, $materia = null, $periodo = null, $competencia = null)
    {
        $this->actividadId = $id;
        $this->tipo = TipoNota::all();

        if ($id) {
            $actividad = Actividad::with('materia')->findOrFail($id);
            Gate::authorize('update', $actividad);
            $this->populateFromActividad($actividad);
        } elseif ($competencia !== null) {
            $materiaModel = Materia::findOrFail($materia);
            Gate::authorize('create', [Actividad::class, $materiaModel]);
            $this->assertCompetenciaLinkedToMaterias((int) $competencia, (int) $periodo, [(int) $materiaModel->id]);
            $this->materia = $materiaModel->id;
            $this->periodo = $periodo;
            $this->competencia = $competencia;
        } else {
            $materiaModel = Materia::findOrFail($materia);
            Gate::authorize('create', [Actividad::class, $materiaModel]);
            $this->materia = $materiaModel->id;
            $this->periodo = $periodo;
            $this->loadCompetencias();
        }
    }

    protected function rules()
    {
        $rules = [
            'nombre' => 'required|string',
            'descripcion' => 'required|string',
            'tipoSelected' => 'required',
        ];

        if (! $this->actividadId) {
            $rules['competencia'] = 'required|integer|min:1';
        }

        if ($this->actividadesForAllCheck && ! $this->actividadId) {
            $rules['materiasSelected'] = 'required|array|min:1|max:200';
            $rules['materiasSelected.*'] = 'integer|min:1';
        }

        return $rules;
    }

    protected function loadCompetencias()
    {
        $this->competencias = Competencia::join('materia_has_competencia', 'competencias.id', '=', 'materia_has_competencia.competencia_id')
            ->where('periodo_id', $this->periodo)
            ->where('materia_id', $this->materia)
            ->get();
    }

    public function updatedActividadesForAllCheck()
    {
        if ($this->actividadId) {
            $this->actividadesForAllCheck = false;
            $this->materias = [];
            $this->materiasSelected = [];

            return;
        }

        if ($this->actividadesForAllCheck) {
            $this->materias = $this->getMaterias();
            $this->materiasSelected = array_column($this->materias, 'id_materia');
        } else {
            $this->materias = [];
            $this->materiasSelected = [];
        }
    }

    protected function getMaterias()
    {
        $query = MateriaHasCompetencia::join('materias', 'materias.id', '=', 'materia_has_competencia.materia_id')
            ->join('base_materia', 'base_materia.id', '=', 'materias.materia_id')
            ->join('grados', 'grados.id', '=', 'materias.grado_id')
            ->join('grupos', 'grupos.id', '=', 'materias.grupo_id')
            ->select('materias.id as id_materia', 'base_materia.nombre_materia', 'grados.grado', 'grupos.grupo')
            ->where('competencia_id', $this->competencia);

        $user = Auth::user();
        if (! $user instanceof Usuario) {
            return [];
        }

        if (! MateriaPolicy::isAdminUser($user)) {
            $query->where('materias.profesor_id', $user->id);
        }

        return $query->get()->toArray();
    }

    protected function populateFromActividad(Actividad $actividad): void
    {
        $this->nombre = $actividad->nombre;
        $this->descripcion = $actividad->descripcion;
        $this->tipoSelected = $actividad->tipo_nota;
        $this->materia = $actividad->materia_id;
        $this->periodo = $actividad->periodo_id;
        $this->competencia = $actividad->competencia_id;
    }

    protected function saveActividad($materia_id, ?int $competenciaId = null)
    {
        Actividad::updateOrCreate(
            ['id' => $this->actividadId],
            [
                'nombre' => $this->nombre,
                'descripcion' => $this->descripcion,
                'tipo_nota' => $this->tipoSelected,
                'materia_id' => $materia_id,
                'periodo_id' => $this->periodo,
                'competencia_id' => $competenciaId ?? $this->competencia,
            ]
        );
    }

    public function submit()
    {
        $this->validate();

        [$targetMateriaIds, $fixedCompetenciaId] = $this->authorizeAndResolveTargetMaterias();

        DB::beginTransaction();
        try {
            foreach ($targetMateriaIds as $materiaId) {
                $this->saveActividad($materiaId, $fixedCompetenciaId);
            }

            DB::commit();

            return $this->afterSave();
        } catch (AuthorizationException|ValidationException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error al guardar actividad', ['error' => $e->getMessage()]);
            session()->flash('error', 'Error al guardar la actividad: '.$e->getMessage());
        }
    }

    protected function afterSave()
    {
        if ($this->actividadId) {
            session()->flash('message', 'Actividad actualizada exitosamente.');
        } else {
            $this->reset('nombre', 'descripcion', 'tipoSelected');
            session()->flash('message', 'Actividad guardada exitosamente.');
        }

        $this->dispatch('actividad-competencia-guardada');
    }

    public function previousPage()
    {
        return $this->redirect(
            route('actividades', [
                'materia' => (int) $this->materia,
                'periodo' => (int) $this->periodo,
                'competencia' => (int) $this->competencia,
            ]),
            navigate: true
        );
    }

    public function render()
    {
        return view('livewire.forms.actividades-form');
    }

    /**
     * @return array{0: array<int, int>, 1: int|null}
     */
    private function authorizeAndResolveTargetMaterias(): array
    {
        if ($this->actividadId) {
            $actividad = Actividad::with('materia')->findOrFail($this->actividadId);
            Gate::authorize('update', $actividad);

            return [[(int) $actividad->materia_id], (int) $actividad->competencia_id];
        }

        $targetIds = $this->actividadesForAllCheck
            ? array_values(array_unique(array_map('intval', $this->materiasSelected)))
            : [(int) $this->materia];

        $materias = Materia::whereIn('id', $targetIds)->get();
        if ($materias->count() !== count($targetIds)) {
            abort(404);
        }

        foreach ($materias as $materia) {
            Gate::authorize('create', [Actividad::class, $materia]);
        }

        $this->assertCompetenciaLinkedToMaterias((int) $this->competencia, (int) $this->periodo, $targetIds);

        return [$targetIds, (int) $this->competencia];
    }

    /**
     * @param  array<int, int>  $materiaIds
     */
    private function assertCompetenciaLinkedToMaterias(int $competenciaId, int $periodoId, array $materiaIds): void
    {
        $competenciaExistsForPeriodo = Competencia::where('id', $competenciaId)
            ->where('periodo_id', $periodoId)
            ->exists();

        if (! $competenciaExistsForPeriodo) {
            abort(403, 'La competencia no corresponde al periodo indicado.');
        }

        $linkedCount = MateriaHasCompetencia::where('competencia_id', $competenciaId)
            ->whereIn('materia_id', $materiaIds)
            ->distinct()
            ->count('materia_id');

        if ($linkedCount !== count($materiaIds)) {
            abort(403, 'La competencia no está asociada a todas las materias seleccionadas.');
        }
    }
}
