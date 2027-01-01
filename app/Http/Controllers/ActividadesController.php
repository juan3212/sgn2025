<?php

namespace App\Http\Controllers;

use App\Models\Actividad;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\CalcularNotasService;
use App\View\Components\progressBar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ActividadesController extends Controller
{
    public $calcularNotasService;

    public $user;

    public $isAdmin;

    public $isTeacher;

    public function __construct()
    {
        $this->calcularNotasService = new CalcularNotasService;
    }

    public function getMateria($materia_id)
    {
        $materia = Materia::select('base_materia.nombre_materia as nombre', 'grados.grado', 'grupos.grupo')
            ->join('base_materia', 'materias.materia_id', 'base_materia.id')
            ->join('grados', 'materias.grado_id', 'grados.id')
            ->join('grupos', 'materias.grupo_id', 'grupos.id')
            ->where('materias.id', $materia_id)
            ->first();

        if (! $materia) {
            return '';
        }

        return $materia->nombre.' '.$materia->grado.' '.$materia->grupo;
    }

    public function getActividades($materia, $periodo, $competencia)
    {
        return Actividad::where('materia_id', $materia)
            ->where('periodo_id', $periodo)
            ->where('competencia_id', $competencia)
            ->count();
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

    public function data($materia, $periodo, $competencia)
    {
        if (! $materia || ! $periodo || ! $competencia) {
            return response()->json(['error' => 'Los parámetros materia_id, competencia_id y periodo_id son obligatorios'], 400);
        }

        $materiaModel = Materia::findOrFail($materia);
        Gate::authorize('viewAny', [Actividad::class, $materiaModel]);
        $this->getUserData();

        $query = Actividad::with('tipoNota')
            ->where('materia_id', $materiaModel->id)
            ->where('periodo_id', $periodo)
            ->where('competencia_id', $competencia);

        $deleteAllowedCache = [];
        $canDeleteActividad = static function (Actividad $actividad) use (&$deleteAllowedCache, $materiaModel): bool {
            $id = (int) $actividad->id;
            if (! array_key_exists($id, $deleteAllowedCache)) {
                $actividadConMateria = (clone $actividad)->setRelation('materia', $materiaModel);
                $deleteAllowedCache[$id] = Gate::allows('delete', $actividadConMateria);
            }

            return $deleteAllowedCache[$id];
        };

        return datatables()->of($query)
            ->addColumn('checkbox', function ($actividad) use ($canDeleteActividad) {
                if (! $canDeleteActividad($actividad)) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.$actividad->id.'">';
            })
            ->addColumn('action', function ($actividad) use ($canDeleteActividad, $materiaModel) {
                $actividadConMateria = (clone $actividad)->setRelation('materia', $materiaModel);
                $buttons = '';

                if (Gate::allows('update', $actividadConMateria)) {
                    $buttons .= '<a href="/edit/actividades/'.$actividad->id.'" class="btn btn-primary btn-xs">Editar</a>';
                }

                if ($canDeleteActividad($actividad)) {
                    $buttons .= ($buttons !== '' ? "\n                                " : '').'<button class="btn btn-danger btn-xs delete" data-id="'.$actividad->id.'">Eliminar</button>';
                }

                if ($buttons === '') {
                    return '';
                }

                return '<div class="flex flex-wrap gap-1">
                                '.$buttons.'
                            </div>';
            })
            ->addColumn('notas', function ($actividad) {
                $nota = $this->calcularNotasService->notasActividad(['actividad' => $actividad->id, 'estudiante' => $this->user->id]);
                $nota = number_format($nota, 1, '.');
                $progressBar = new progressBar($nota, 10);

                return Blade::renderComponent($progressBar);
            })
            ->rawColumns(['checkbox', 'action', 'notas'])
            ->make(true);
    }

    public function render($materia, $periodo, $competencia)
    {
        $materiaModel = Materia::findOrFail($materia);
        Gate::authorize('viewAny', [Actividad::class, $materiaModel]);

        $nombreMateria = $this->getMateria($materiaModel->id);
        $actividades = $this->getActividades($materiaModel->id, $periodo, $competencia);

        return view('actividades', [
            'nombreMateria' => $nombreMateria,
            'materia' => $materiaModel->id,
            'materiaModel' => $materiaModel,
            'periodo' => $periodo,
            'competencia' => $competencia,
            'actividades' => $actividades,
        ]);
    }

    public function create(Materia $materia, $periodo, $competencia)
    {
        Gate::authorize('create', [Actividad::class, $materia]);

        return view('form-template', [
            'formComponent' => 'forms.actividades-form',
            'formTitle' => 'Agregar actividades',
            'params' => [
                'materia' => $materia->id,
                'periodo' => $periodo,
                'competencia' => $competencia,
            ],
        ]);
    }

    public function edit(Actividad $actividad)
    {
        $actividad->loadMissing('materia');
        Gate::authorize('update', $actividad);

        return view('edit.actividades', ['id' => $actividad->id]);
    }

    public function delete($id)
    {
        $actividad = Actividad::with('materia')->findOrFail($id);
        Gate::authorize('delete', $actividad);
        $actividad->delete();

        return response()->json(['message' => 'Actividad eliminada con éxito']);
    }

    public function destroy(Actividad $actividad)
    {
        $actividad->loadMissing('materia');
        Gate::authorize('delete', $actividad);
        $actividad->delete();

        return response()->json(['success' => 'Actividad eliminada con éxito.']);
    }

    public function bulkDestroy(Request $request)
    {
        Gate::authorize('deleteAny', Actividad::class);

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $count = DB::transaction(function () use ($ids): int {
            $actividades = Actividad::with('materia')
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            foreach ($actividades as $actividad) {
                Gate::authorize('delete', $actividad);
            }

            if ($actividades->isEmpty()) {
                return 0;
            }

            return Actividad::whereIn('id', $actividades->pluck('id')->all())->delete();
        });

        return response()->json([
            'success' => "Se han eliminado {$count} elementos correctamente.",
            'count' => $count,
        ]);
    }
}
