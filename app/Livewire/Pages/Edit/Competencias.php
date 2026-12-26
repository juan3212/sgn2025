<?php

namespace App\Livewire\Pages\Edit;

use App\Http\Controllers\CompetenciasServiceController;
use App\Models\Competencia;
use App\Services\CambiarCompetenciaPorcentajeService;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Clase Componente Competencias
 * Maneja la edición y visualización de competencias en el sistema
 */
class Competencias extends Component
{
    // Propiedades para gestionar datos de competencias
    protected $competenceService;      // Servicio para manejar operaciones relacionadas con competencias

    #[Locked]
    public $competenceId;

    public $competenceName;           // Almacena el nombre de la competencia

    public $competenceDescription;    // Almacena la descripción de la competencia

    public $periodoSelected;         // Período actualmente seleccionado

    public $periodos;

    public $porcentaje;

    public $subjectsAdded = [];      // Lista de materias a asociar

    public $subjectsSelected = [];   // Array de materias seleccionadas

    public $subjects;                // Lista de materias disponibles

    public $search;                  // Término de búsqueda para filtrar materias

    public $errorMessage;

    public $successMessage;

    #[Locked]
    public $actualizarNotas = false;

    /**
     * Método boot - Inicializa el componente con los servicios requeridos
     */
    public function boot(CompetenciasServiceController $competenciasServiceController)
    {
        $this->competenceService = $competenciasServiceController;
    }

    public function mount($competence)
    {
        $competenceModel = $this->fetchCompetenceWithRelations((int) $competence);
        Gate::authorize('update', $competenceModel);

        $this->competenceId = $competenceModel->id;
        $this->mapCompetenceDataToProperties($this->transformCompetenceData($competenceModel));
    }

    /**
     * Maneja las actualizaciones de búsqueda obteniendo materias filtradas
     */
    public function updatedSearch()
    {
        $this->subjects = $this->competenceService->getSubjects($this->search);
    }

    /**
     * Obtiene la competencia con sus datos relacionados (materias, grados, grupos)
     */
    private function fetchCompetenceWithRelations(int $id): Competencia
    {
        return Competencia::with(['materias.materias', 'materias.grado', 'materias.grupo'])
            ->findOrFail($id);
    }

    /**
     * Transforma los datos del modelo de competencia en formato de array
     */
    private function transformCompetenceData(Competencia $competence): array
    {
        return [
            'competenceName' => $competence->nombre,
            'competenceDescription' => $competence->descripcion,
            'periodo' => $competence->periodo_id,
            'porcentaje' => $competence->porcentaje,
            'subjects' => $this->mapSubjects($competence->materias),
        ];
    }

    public function updatedPorcentaje()
    {
        $this->actualizarNotas = true;
    }

    /**
     * Mapea las relaciones de materias a una estructura de array simplificada
     */
    private function mapSubjects($materias)
    {
        return $materias->map(function ($materia) {
            return [
                'id' => $materia->id,
                'name' => $materia->materias->nombre_materia,
                'grade' => $materia->grado->grado,
                'group' => $materia->grupo->grupo,
            ];
        });
    }

    /**
     * Asigna los datos transformados a las propiedades del componente
     */
    private function mapCompetenceDataToProperties(array $competenceData): void
    {
        $this->subjectsSelected = $competenceData['subjects'];
        $this->competenceName = $competenceData['competenceName'];
        $this->competenceDescription = $competenceData['competenceDescription'];
        $this->porcentaje = $competenceData['porcentaje'];
        $this->periodoSelected = $competenceData['periodo'];
    }

    /**
     * Crea y configura el DataTable para mostrar las materias
     */
    public function createTable($id)
    {
        $competenceModel = $this->fetchCompetenceWithRelations((int) $id);
        Gate::authorize('update', $competenceModel);
        $this->mapCompetenceDataToProperties($this->transformCompetenceData($competenceModel));

        return datatables()->of($this->subjectsSelected)
            ->addColumn('checkbox', $this->getCheckboxColumn())
            ->addColumn('actions', $this->getActionsColumn())
            ->rawColumns(['actions', 'checkbox'])
            ->make(true);
    }

    /**
     * Genera el HTML de la columna de checkbox para el DataTable
     */
    private function getCheckboxColumn()
    {
        return function ($subject) {
            return sprintf(
                '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="%s">',
                $subject['id']
            );
        };
    }

    /**
     * Genera el HTML de la columna de acciones para el DataTable
     */
    private function getActionsColumn()
    {
        return function ($subject) {
            return sprintf(
                '<button class="btn btn-xs btn-danger delete" data-id="%s">Delete</button>',
                $subject['id']
            );
        };
    }

    private function actualizarNota()
    {
        $competencia = Competencia::with('materias')
            ->where('id', $this->competenceId)
            ->firstOrFail()
            ->toArray();
        $materias = $competencia['materias'];
        $materiasArray = [];
        foreach ($materias as $materia) {
            $materiasArray[] = $materia;
        }

        $cambiarCompetenciaPorcentajeService = app(CambiarCompetenciaPorcentajeService::class);
        $cambiarCompetenciaPorcentajeService->changeCompetenciaPorcentaje($this->competenceId, $this->porcentaje, $materiasArray, $this->periodoSelected);

        return $competencia;
    }

    public function save()
    {
        $competencia = Competencia::findOrFail($this->competenceId);
        Gate::authorize('update', $competencia);

        $this->validate([
            'competenceName' => 'required|string|max:255',
            'competenceDescription' => 'required|string|max:1000',
            'periodoSelected' => 'required|integer|min:1',
            'porcentaje' => 'required|numeric|min:0|max:100',
            'subjectsAdded' => 'nullable|array|max:200',
            'subjectsAdded.*' => 'integer|min:1',
        ]);

        $request = [
            'id' => $this->competenceId,
            'nombre' => $this->competenceName,
            'descripcion' => $this->competenceDescription,
            'porcentaje' => $this->porcentaje,
            'periodo_id' => $this->periodoSelected,
            'materias' => $this->subjectsAdded,
        ];

        $response = $this->competenceService->update($request);
        $responseData = $response->getData(true);

        if ($responseData['success'] && $this->actualizarNotas) {
            $this->actualizarNota();
            $this->actualizarNotas = false;
        }

        // Reiniciar campos
        $this->reset('search', 'subjectsAdded');

        // Manejar la respuesta
        if ($responseData['success']) {
            $this->successMessage = 'Competencia guardada exitosamente.';
            $this->errorMessage = '';
        } else {
            $this->errorMessage = 'Error al guardar la competencia.';
            $this->successMessage = '';
        }
    }

    /**
     * Renderiza la vista del componente con los datos requeridos
     */
    public function render()
    {
        $this->periodos = $this->competenceService->getPeriodo();

        return view('livewire.pages.edit.competencias');
    }
}
