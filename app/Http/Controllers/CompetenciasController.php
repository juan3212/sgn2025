<?php

namespace App\Http\Controllers;

use App\Models\BaseMateria;
use App\Models\Competencia;
use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Materia;
use App\Models\Periodo;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CompetenciasController extends Controller
{
    public $isAdmin;

    public $isTeacher;

    public $user;

    public $periodo;

    public $grado;

    public $grupo;

    public $materias;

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

    public function loadData()
    {
        $this->getUserData();

        $competencias = Competencia::select(
            'competencias.id',
            'competencias.profesor_id',
            'competencias.nombre',
            'competencias.descripcion',
            'competencias.periodo_id',
            'competencias.porcentaje'
        );

        if (! $this->user instanceof Usuario) {
            return $competencias->whereRaw('1 = 0');
        }

        if ($this->isAdmin) {
            return $competencias;
        }

        if (! $this->user->can('administrar competencias')) {
            return $competencias->whereRaw('1 = 0');
        }

        return $competencias->where('competencias.profesor_id', $this->user->id);
    }

    public function loadDataForFilters()
    {
        $this->getUserData();

        $this->periodo = Periodo::all();

        $materiasQuery = Materia::query();
        if (! $this->isAdmin) {
            if (! $this->user instanceof Usuario || ! $this->user->can('administrar competencias')) {
                $materiasQuery->whereRaw('1 = 0');
            } else {
                $materiasQuery->where('profesor_id', $this->user->id);
            }
        }

        $materias = $materiasQuery->get();

        $gradoIds = $materias->pluck('grado_id')->unique()->toArray();
        $grupoIds = $materias->pluck('grupo_id')->unique()->toArray();
        $materiasIds = $materias->pluck('materia_id')->unique()->toArray();

        $this->grado = Grado::whereIn('id', $gradoIds)->get();
        $this->grupo = Grupo::whereIn('id', $grupoIds)->get();
        $this->materias = BaseMateria::whereIn('id', $materiasIds)->get();

        return [$this->periodo, $this->grado, $this->grupo, $this->materias];
    }

    public function data(Request $request)
    {
        Gate::authorize('viewAny', Competencia::class);

        $competencias = $this->loadData();

        if ($request->grado || $request->grupo || $request->materia) {
            $competencias->whereHas('materias', function ($materiaQuery) use ($request): void {
                if ($request->grado) {
                    $materiaQuery->where('materias.grado_id', $request->grado);
                }

                if ($request->grupo) {
                    $materiaQuery->where('materias.grupo_id', $request->grupo);
                }

                if ($request->materia) {
                    $materiaQuery->where('materias.materia_id', $request->materia);
                }
            });
        }

        if ($request->periodo) {
            $competencias->where('competencias.periodo_id', $request->periodo);
        }

        $deleteAllowedCache = [];
        $canDeleteCompetencia = static function (Competencia $competencia) use (&$deleteAllowedCache): bool {
            $id = (int) $competencia->id;
            if (! array_key_exists($id, $deleteAllowedCache)) {
                $deleteAllowedCache[$id] = Gate::allows('delete', $competencia);
            }

            return $deleteAllowedCache[$id];
        };

        return datatables()->of($competencias)
            ->addColumn('checkbox', function ($competencia) use ($canDeleteCompetencia) {
                if (! $canDeleteCompetencia($competencia)) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.$competencia->id.'">';
            })
            ->addColumn('actions', function ($competencia) use ($canDeleteCompetencia) {
                $buttons = '';

                if (Gate::allows('update', $competencia)) {
                    $buttons .= '<a class="btn btn-xs btn-primary edit" href="/edit/competencias/'.$competencia->id.'">Edit</a>';
                }

                if ($canDeleteCompetencia($competencia)) {
                    $buttons .= ($buttons !== '' ? "\n                            " : '').'<button class="btn btn-xs btn-danger delete" data-id="'.$competencia->id.'">Delete</button>';
                }

                if ($buttons === '') {
                    return '';
                }

                return '<div class="flex flex-wrap gap-1">
                            '.$buttons.'
                        </div>';
            })
            ->rawColumns(['checkbox', 'actions'])
            ->make(true);
    }

    public function create()
    {
        Gate::authorize('create', Competencia::class);

        return view('form-template', [
            'formComponent' => 'forms.competencias-form',
            'formTitle' => 'Agregar competencias',
        ]);
    }

    public function edit(Competencia $competencia)
    {
        Gate::authorize('update', $competencia);

        return view('edit.competencias', ['id' => $competencia->id]);
    }

    public function delete($id)
    {
        $competencia = Competencia::findOrFail($id);
        Gate::authorize('delete', $competencia);
        $competencia->delete();

        return response()->json(['success' => true, 'message' => 'Competencia eliminada con éxito']);
    }

    public function destroy(Competencia $competencia)
    {
        Gate::authorize('delete', $competencia);
        $competencia->delete();

        return response()->json(['success' => 'Competencia eliminada con éxito.']);
    }

    public function bulkDestroy(Request $request)
    {
        Gate::authorize('deleteAny', Competencia::class);

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $count = DB::transaction(function () use ($ids): int {
            $competencias = Competencia::whereIn('id', $ids)->lockForUpdate()->get();

            foreach ($competencias as $competencia) {
                Gate::authorize('delete', $competencia);
            }

            if ($competencias->isEmpty()) {
                return 0;
            }

            return Competencia::whereIn('id', $competencias->pluck('id')->all())->delete();
        });

        return response()->json([
            'success' => "Se han eliminado {$count} elementos correctamente.",
            'count' => $count,
        ]);
    }

    public function detachMateria(Competencia $competencia, Materia $materia)
    {
        Gate::authorize('update', $competencia);

        $user = Auth::user();
        if ($user instanceof Usuario && ! MateriaPolicy::isAdminUser($user) && (int) $materia->profesor_id !== (int) $user->id) {
            abort(403, 'No autorizado para desvincular esta materia.');
        }

        $competencia->materias()->detach($materia->id);

        return response()->json([
            'success' => 'Materia desvinculada con éxito.',
        ]);
    }

    public function bulkDetachMaterias(Request $request, Competencia $competencia)
    {
        Gate::authorize('update', $competencia);

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $user = Auth::user();
        $isAdmin = $user instanceof Usuario && MateriaPolicy::isAdminUser($user);

        $count = DB::transaction(function () use ($competencia, $ids, $user, $isAdmin): int {
            $materias = Materia::whereIn('id', $ids)->lockForUpdate()->get();

            if (! $isAdmin) {
                foreach ($materias as $materia) {
                    if ((int) $materia->profesor_id !== (int) $user?->id) {
                        abort(403, 'No autorizado para desvincular alguna de las materias seleccionadas.');
                    }
                }
            }

            if ($materias->isEmpty()) {
                return 0;
            }

            return $competencia->materias()->detach($materias->pluck('id')->all());
        });

        return response()->json([
            'success' => "Se han desvinculado {$count} elementos correctamente.",
            'count' => $count,
        ]);
    }

    public function render()
    {
        Gate::authorize('viewAny', Competencia::class);

        $this->loadDataForFilters();

        return view('competencias', [
            'periodos' => $this->periodo,
            'grados' => $this->grado,
            'grupos' => $this->grupo,
            'materias' => $this->materias,
        ]);
    }
}
