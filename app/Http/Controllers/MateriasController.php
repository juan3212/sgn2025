<?php

namespace App\Http\Controllers;

use App\Models\Materia;
use App\Models\Periodo;
use App\Models\Usuario;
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
        $this->getUserData();
    }

    public function getUserData()
    {
        $user = Auth::user();
        $this->user = $user;

        if (! $user) {
            $this->isAdmin = false;
            $this->isTeacher = false;

            return;
        }

        $this->isAdmin = $user->hasRole(['Super-Admin', 'administrador']);
        $this->isTeacher = $user->hasRole('profesor');

        if (! $this->isAdmin) {
            // Para usuarios no administradores, cargar su grado y grupo específicos
            $userData = Usuario::with('grados', 'grupos')->find($user->id);
            if ($userData && $userData->grados->isNotEmpty() && $userData->grupos->isNotEmpty()) {
                $this->grado = $userData->grados[0];
                $this->grupo = $userData->grupos[0];
            }
        }
    }

    public function loadData()
    {
        $this->getUserData();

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

        if ($this->isTeacher) {
            $query->where('materias.profesor_id', $this->user->id);
        }

        if (! $this->isAdmin) {
            if (isset($this->grado) && isset($this->grupo)) {
                $query->where('materias.grado_id', $this->grado->id)
                    ->where('materias.grupo_id', $this->grupo->id);
            }
        }

        return $query;
    }

    public function data()
    {
        Gate::authorize('viewAny', Materia::class);

        $query = $this->loadData();

        return datatables()->eloquent($query)
            ->addColumn('checkbox', function ($materia) {
                if (! Gate::allows('delete', $materia)) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.$materia->id.'">';
            })
            ->addColumn('action', function ($materia) {
                $buttons = '';

                if (Gate::allows('update', $materia)) {
                    $buttons .= '<a class="btn btn-xs btn-primary edit" href="/edit/materias/'.$materia->id.'">Edit</a>';
                }

                if (Gate::allows('delete', $materia)) {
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
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));
        $materias = Materia::whereIn('id', $ids)->get();

        foreach ($materias as $materia) {
            Gate::authorize('delete', $materia);
        }

        $count = DB::transaction(function () use ($materias): int {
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
        Gate::authorize('viewAny', Materia::class);

        $this->getUserData();
        $periodo = $this->getPeriodo();

        return view('dashboard', [
            'periodo' => $periodo,
            'grado' => $this->grado,
            'grupo' => $this->grupo,
        ]);
    }
}
