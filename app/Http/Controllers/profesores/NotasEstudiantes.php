<?php

namespace App\Http\Controllers\profesores;

use App\Http\Controllers\Controller;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use App\Services\MostrarNotasService;
use App\View\Components\progressBar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Validator;

class NotasEstudiantes extends Controller
{
    //
    public $materia;

    public $periodo;

    public $mostrarNotasService;

    public function __construct($materia = null, $periodo = null)
    {
        $this->materia = $materia;
        $this->periodo = $periodo;
        $this->mostrarNotasService = new MostrarNotasService(false);
    }

    public function dataOfMateria($materia)
    {
        $materia = Materia::where('id', $materia)->first();

        return $materia;
    }

    public function getEstudiantes($materiaId)
    {
        $materia = $materiaId instanceof Materia
            ? $materiaId
            : $this->dataOfMateria($materiaId);

        if (! $materia) {
            return collect();
        }

        return Usuario::query()
            ->select('usuarios.id', 'usuarios.nombre', 'usuarios.apellido')
            ->join('usuario_grado', function ($join) use ($materia) {
                $join->on('usuarios.id', '=', 'usuario_grado.usuario_id')
                    ->where('usuario_grado.grado_id', '=', $materia->grado_id)
                    ->where('usuario_grado.grupo_id', '=', $materia->grupo_id);
            })
            ->whereHas('roles', function ($query) {
                $query->where('name', 'estudiante');
            })
            ->distinct()
            ->orderBy('usuarios.apellido', 'asc')
            ->orderBy('usuarios.nombre', 'asc')
            ->get();
    }

    public function dataOfEstudiante(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            abort(401, 'No autenticado');
        }

        $validator = Validator::make($request->all(), [
            'materia' => ['required', 'integer', 'min:1'],
            'periodo' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Parámetros de consulta inválidos',
                'errors' => $validator->errors(),
            ], 422);
        }

        $materiaId = (int) $request->input('materia');
        $materia = Materia::findOrFail($materiaId);

        $isAuthorized = MateriaPolicy::isAdminUser($user)
            || ($materia->profesor_id !== null && (int) $materia->profesor_id === (int) $user->id);

        if (! $isAuthorized) {
            abort(403, 'No autorizado para consultar los estudiantes de esta materia');
        }

        $estudiante = $this->getEstudiantes($materia);
        $this->periodo = $request->filled('periodo') ? (int) $request->input('periodo') : null;
        $this->materia = $materiaId;

        return datatables()->of($estudiante)
            ->addColumn('nota', function ($estudiante) {
                $notas = $this->mostrarNotasService->mostrarNotasMateria($estudiante->id, $this->materia, $this->periodo);
                $notas = number_format($notas, 2, '.');
                $graficoNotasComponent = new progressBar(grade: $notas, maxGrade: 10.0);

                return Blade::renderComponent($graficoNotasComponent);
            })
            ->rawColumns(['nota'])
            ->make(true);
    }
}
