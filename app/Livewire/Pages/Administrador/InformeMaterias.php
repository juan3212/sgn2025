<?php

namespace App\Livewire\Pages\Administrador;

use App\Exports\InformeMateriasReprobadasExport;
use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Materia;
use App\Models\Periodo;
use App\Services\InformeNotasService;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;

class InformeMaterias extends Component
{
    public $grados = [];

    public $gradoSelected = '';

    public $grupos = [];

    public $grupoSelected = '';

    public $materias = [];

    public $materiaSelected = '';

    public $informe = [];

    public $periodos = [];

    public $periodoSelected = '';

    public $incluirPeriodoActual = '1';

    public $informeMessage = 'Haga clic en "Generar Informe" para consultar todos los estudiantes o aplique los filtros deseados.';

    public function mount()
    {
        $this->authorizeAccess();
        $this->getInitialData();
    }

    public function getInitialData()
    {
        $this->grados = Grado::all();
        $this->grupos = Grupo::all();
        $this->periodos = Periodo::all();
        $this->getMaterias();
    }

    public function updatedGradoSelected()
    {
        $this->materiaSelected = '';
        $this->getMaterias($this->gradoSelected);
    }

    public function getMaterias($grado = null)
    {
        $query = Materia::select('base_materia.id as id', 'base_materia.nombre_materia as nombre')
            ->join('base_materia', 'base_materia.id', '=', 'materias.materia_id');

        if ($grado) {
            $query->where('materias.grado_id', $grado);
        }

        $this->materias = $query->distinct()
            ->orderBy('base_materia.nombre_materia')
            ->get();
    }

    public function getInforme()
    {
        $this->authorizeAccess();

        $this->informe = app(InformeNotasService::class)->generarInforme(
            $this->gradoSelected ?: null,
            $this->grupoSelected ?: null,
            $this->materiaSelected ?: null,
            $this->periodoSelected ?: null,
            'materia',
            (bool) $this->incluirPeriodoActual
        );

        if (empty($this->informe)) {
            $this->informeMessage = 'No se encontraron estudiantes reprobando materias con los filtros seleccionados.';
        }
    }

    public function exportar($formato = 'xlsx')
    {
        $this->authorizeAccess();

        $this->getInforme();

        if (empty($this->informe)) {
            $this->informeMessage = 'No hay información disponible para exportar con los filtros seleccionados.';

            return null;
        }

        $timestamp = date('Ymd_His');
        $formato = strtolower($formato);
        $extension = $formato === 'csv' ? 'csv' : 'xlsx';
        $writerType = $formato === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;

        return Excel::download(
            new InformeMateriasReprobadasExport($this->informe),
            "informe_reprobados_{$timestamp}.{$extension}",
            $writerType
        );
    }

    public function render()
    {
        return view('livewire.pages.administrador.informe-materias');
    }

    private function authorizeAccess(): void
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        if (
            ! $user->hasRole(['Super-Admin', 'administrador'])
            && ! $user->can('administrar materias')
        ) {
            abort(403, 'No tiene permisos para acceder a los informes académicos.');
        }
    }
}
