<?php

namespace App\Http\Controllers;

use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\CheckIsEvaluationService;
use App\Services\MostrarNotasService;
use App\View\Components\progressBar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;

class MateriasCompetenciasController extends Controller
{
    public $materia;

    public $periodo;

    public $mostrarNotasService;

    public $isAdmin;

    public $isTeacher;

    public $user;

    public $checkIsEvaluationService;

    public function __construct()
    {
        $this->mostrarNotasService = new MostrarNotasService;
        $this->checkIsEvaluationService = new CheckIsEvaluationService;
    }

    public function getUserData()
    {
        $user = Auth::user();
        $this->user = $user;

        if (! $user instanceof Usuario) {
            $this->isAdmin = false;
            $this->isTeacher = false;

            return;
        }

        $this->isAdmin = MateriaPolicy::isAdminUser($user);
        $this->isTeacher = ! $this->isAdmin && $user->hasRole('profesor');
    }

    public function getMateriaData()
    {
        $materia = Materia::select('materias.id as id', 'base_materia.nombre_materia as nombre', 'grados.grado as grado', 'grupos.grupo as grupo')
            ->where('materias.id', $this->materia)
            ->join('base_materia', 'materias.materia_id', '=', 'base_materia.id')
            ->join('grados', 'materias.grado_id', '=', 'grados.id')
            ->join('grupos', 'materias.grupo_id', '=', 'grupos.id')
            ->first();
        if ($materia) {
            $materia->nombre = $materia->nombre.' '.$materia->grado.' '.$materia->grupo;
        }

        return $materia;
    }

    public function getCompetencesFromSubjects($materiaId, $periodo)
    {
        $materias = Materia::select('materias.*', 'c.*', 'c.id as id', 'c.profesor_id as profesor_id')
            ->join('materia_has_competencia as mc', 'materias.id', '=', 'mc.materia_id')
            ->leftJoin('competencias as c', 'mc.competencia_id', '=', 'c.id')
            ->where('materias.id', '=', $materiaId)
            ->where('c.periodo_id', '=', $periodo)
            ->get();

        return $materias;
    }

    public function data(Request $request)
    {
        $validated = $request->validate([
            'materia' => 'required|integer|min:1',
            'periodo' => 'nullable|integer|min:1',
        ]);

        $this->getUserData();
        $materia = Materia::findOrFail((int) $validated['materia']);
        Gate::authorize('view', $materia);

        $this->materia = $materia->id;
        $competences = $this->getCompetencesFromSubjects($this->materia, $validated['periodo'] ?? null);
        $isStudent = $this->user->roles->contains('name', 'estudiante');

        $toCompetenciaModel = static function ($row): Competencia {
            $competencia = new Competencia;
            $competencia->id = $row->id;
            $competencia->profesor_id = $row->profesor_id;
            $competencia->exists = true;

            return $competencia;
        };

        return datatables()->of($competences)
            ->setRowClass(function ($competence) use ($isStudent) {
                $isEvaluation = $this->checkIsEvaluationService->checkEvaluation($competence->nombre);

                return ($isEvaluation && $isStudent) ? 'eval' : '';
            })
            ->addColumn('checkbox', function ($competence) use ($toCompetenciaModel) {
                if (! Gate::allows('delete', $toCompetenciaModel($competence))) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.$competence->id.'">';
            })
            ->addColumn('actions', function ($competence) use ($toCompetenciaModel) {
                if (! Gate::allows('update', $toCompetenciaModel($competence))) {
                    return '';
                }

                return '<a class="btn btn-xs btn-primary edit" href="/edit/competencias/'.$competence->id.'">Edit</a>';
            })
            ->addColumn('notas', function ($competencia) use ($isStudent) {
                if ($isStudent && $this->checkIsEvaluationService->checkEvaluation($competencia->nombre)) {
                    return '--';
                }
                $notas = $this->mostrarNotasService->mostrarNotasCompetencia($this->user->id, $competencia->id, $this->materia);
                $notas = number_format($notas, 1, '.');
                $progressBar = new progressBar($notas, 10);

                return Blade::renderComponent($progressBar);
            })
            ->rawColumns(['checkbox', 'actions', 'notas'])
            ->make(true);
    }

    public function render($materiaId)
    {
        $this->getUserData();
        $materia = Materia::findOrFail($materiaId);
        Gate::authorize('view', $materia);

        $this->materia = $materia->id;

        return view('materias-competencias', [
            'materia' => $this->getMateriaData(),
        ]);
    }
}
