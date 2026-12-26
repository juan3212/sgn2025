<?php

namespace App\Http\Controllers;

use App\Models\Materia;
use App\Models\Periodo;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\MostrarNotasService;
use App\View\Components\progressBar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MateriasController extends Controller
{
    public $user;

    public $isAdmin;

    public $isTeacher;

    public $grado;

    public $grupo;

    public $mostrarNotasService;

    public $d;

    public function __construct()
    {
        $this->mostrarNotasService = new MostrarNotasService;
    }

    public function getUserData()
    {
        $this->resolveCurrentUser();
        $this->grado = null;
        $this->grupo = null;

        if (! $this->user || $this->isAdmin) {
            return;
        }

        // Para usuarios no administradores, cargar su grado y grupo específicos
        $userData = Usuario::with('grados', 'grupos')->find($this->user->id);
        if ($userData && $userData->grados->isNotEmpty() && $userData->grupos->isNotEmpty()) {
            $this->grado = $userData->grados[0];
            $this->grupo = $userData->grupos[0];
        }
    }

    public function loadData()
    {
        $this->resolveCurrentUser();

        $query = Materia::select(
            'materias.id',
            'materias.profesor_id',
            'base_materia.nombre_materia',
            'materias.intensidad_horaria',
            'usuarios.nombre',
            'usuarios.apellido',
            'grados.grado as grado',
            'grupos.grupo as grupo'
        )
            ->join('base_materia', 'materias.materia_id', '=', 'base_materia.id')
            ->join('usuarios', 'materias.profesor_id', '=', 'usuarios.id')
            ->join('grados', 'materias.grado_id', '=', 'grados.id')
            ->join('grupos', 'materias.grupo_id', '=', 'grupos.id');

        if (! $this->user) {
            return $query->whereRaw('1 = 0');
        }

        if ($this->isAdmin) {
            return $query;
        }

        $canManageMaterias = $this->user->can('administrar materias');
        $canViewMaterias = $this->user->can('ver materias');

        if (! $canManageMaterias && ! $canViewMaterias) {
            return $query->whereRaw('1 = 0');
        }

        $userId = $this->user->id;
        $query->where(function ($scope) use ($canManageMaterias, $canViewMaterias, $userId): void {
            if ($canManageMaterias) {
                $scope->where('materias.profesor_id', $userId);
            }

            if ($canViewMaterias) {
                $method = $canManageMaterias ? 'orWhereExists' : 'whereExists';
                $scope->{$method}(function ($subQuery) use ($userId): void {
                    $subQuery->selectRaw('1')
                        ->from('usuario_grado')
                        ->where('usuario_grado.usuario_id', $userId)
                        ->whereColumn('usuario_grado.grado_id', 'materias.grado_id')
                        ->whereColumn('usuario_grado.grupo_id', 'materias.grupo_id');
                });
            }
        });

        return $query;
    }

    public function data()
    {
        Gate::authorize('viewAny', Materia::class);

        $query = $this->loadData();
        $deleteAllowedCache = [];
        $canDeleteMateria = static function (Materia $materia) use (&$deleteAllowedCache): bool {
            $id = (int) $materia->id;
            if (! array_key_exists($id, $deleteAllowedCache)) {
                $deleteAllowedCache[$id] = Gate::allows('delete', $materia);
            }

            return $deleteAllowedCache[$id];
        };

        return datatables()->eloquent($query)
            ->addColumn('checkbox', function ($materia) use ($canDeleteMateria) {
                if (! $canDeleteMateria($materia)) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.$materia->id.'">';
            })
            ->addColumn('action', function ($materia) use ($canDeleteMateria) {
                $buttons = '';

                if (Gate::allows('update', $materia)) {
                    $buttons .= '<a class="btn btn-xs btn-primary edit" href="/edit/materias/'.$materia->id.'">Edit</a>';
                }

                if ($canDeleteMateria($materia)) {
                    $buttons .= ($buttons !== '' ? "\n                        " : '').'<button class="btn btn-xs btn-danger delete" data-id="'.$materia->id.'">Delete</button>';
                }

                return $buttons;
            })
            ->addColumn('notas', function ($materia) {
                $notas = $this->mostrarNotasService->mostrarNotasMateria($this->user->id, $materia->id, null, false);
                $notas = number_format($notas, 2, '.');
                $graficoNotasComponent = new progressBar(grade: $notas, maxGrade: 10.0);

                return Blade::renderComponent($graficoNotasComponent);
            })
            ->filterColumn('nombre_materia', function ($query, $keyword) {
                $query->where('base_materia.nombre_materia', 'LIKE', "%{$keyword}%");
            })
            ->rawColumns(['checkbox', 'action', 'notas'])
            ->make(true);
    }

    public function create()
    {
        Gate::authorize('create', Materia::class);

        return view('form-template', [
            'formComponent' => 'forms.materias-form',
            'formTitle' => 'Agregar materias',
        ]);
    }

    public function edit(Materia $materia)
    {
        Gate::authorize('update', $materia);

        return view('edit.materias', ['id' => $materia->id]);
    }

    public function delete($id)
    {
        $materia = Materia::findOrFail($id);
        Gate::authorize('delete', $materia);
        $materia->delete();

        return response()->json(['success' => 'Materia eliminada exitosamente.']);
    }

    public function destroy(Materia $materia)
    {
        Gate::authorize('delete', $materia);
        $materia->delete();

        return response()->json(['success' => 'Materia eliminada exitosamente.']);
    }

    public function bulkDestroy(Request $request)
    {
        Gate::authorize('deleteAny', Materia::class);

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $count = DB::transaction(function () use ($ids): int {
            $materias = Materia::whereIn('id', $ids)->lockForUpdate()->get();

            foreach ($materias as $materia) {
                Gate::authorize('delete', $materia);
            }

            if ($materias->isEmpty()) {
                return 0;
            }

            return Materia::whereIn('id', $materias->pluck('id')->all())->delete();
        });

        return response()->json([
            'success' => "Se han eliminado {$count} elementos correctamente.",
            'count' => $count,
        ]);
    }

    public function getPeriodo()
    {
        $periodo = Periodo::where('fecha_inicio', '<=', date('Y-m-d'))
            ->where('fecha_fin', '>=', date('Y-m-d'))
            ->first();

        return $periodo?->id;
    }

    public function render()
    {
        $user = Auth::user();
        if (! $user instanceof Usuario) {
            abort(403);
        }

        if (Gate::forUser($user)->denies('viewAny', Materia::class)) {
            $fallbackRoute = $this->resolveFallbackHomeRoute($user);
            if ($fallbackRoute !== null) {
                return redirect()->route($fallbackRoute);
            }

            abort(403);
        }

        $this->getUserData();
        $periodo = $this->getPeriodo();

        return view('dashboard', [
            'periodo' => $periodo,
            'grado' => $this->grado,
            'grupo' => $this->grupo,
        ]);
    }

    private function resolveCurrentUser(): void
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

    private function resolveFallbackHomeRoute(Usuario $user): ?string
    {
        if ($user->can('administracion general')) {
            return 'dashboard-administrador';
        }

        if ($user->can('administrar estudiantes')) {
            return 'dashboard-estudiantes';
        }

        if ($user->can('administrar usuarios') && $user->can('ver usuarios')) {
            return 'usuarios';
        }

        if ($user->can('administrar pagos')) {
            return 'gestion-pagos';
        }

        if ($user->can('administrar roles')) {
            return 'gestion-roles';
        }

        if ($user->can('administrar competencias')) {
            return 'competencias';
        }

        if ($user->can('administrar periodos')) {
            return 'periodos';
        }

        return null;
    }
}
