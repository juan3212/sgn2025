<?php

namespace App\Livewire\Pages\Estudiantes;

use App\Models\Materia;
use App\Models\NotaFinalCompetencia;
use App\Models\NotaFinalMateria;
use App\Models\NotaRecuperacion;
use App\Models\Periodo;
use App\Models\Usuario;
use App\Services\getUserDataService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Boletin extends Component
{
    #[Locked]
    public $materiasNotas = [];

    #[Locked]
    public $periodoId;

    #[Locked]
    public $estudianteID;

    protected $user;

    protected $directorCurso;

    #[Locked]
    public $directorCursoNombre;

    public function mount($estudianteID)
    {
        $this->autorizarAccesoEstudiante($estudianteID);
        $this->estudianteID = $estudianteID;
        $this->cargarBoletin();
    }

    public function recargarBoletin(): void
    {
        $this->autorizarAccesoEstudiante($this->estudianteID);
        $this->cargarBoletin();
    }

    protected function normalizarEstudianteId($estudianteID): ?int
    {
        if (is_int($estudianteID)) {
            return $estudianteID > 0 ? $estudianteID : null;
        }

        if (is_string($estudianteID) && ctype_digit($estudianteID) && (int) $estudianteID > 0) {
            return (int) $estudianteID;
        }

        return null;
    }

    protected function autorizarAccesoEstudiante($estudianteID): void
    {
        $usuarioActual = Auth::user();

        abort_if(! $usuarioActual, 403);

        $estudianteId = $this->normalizarEstudianteId($estudianteID);

        $esMismoEstudiante = $estudianteId !== null
            && (int) $usuarioActual->id === $estudianteId;

        $esAcudiente = $estudianteId !== null
            && DB::table('usuario_has_child')
                ->where('parent_id', $usuarioActual->id)
                ->where('child_id', $estudianteId)
                ->exists();

        $tienePermisoAcademico = Gate::forUser($usuarioActual)->any([
            'administracion general',
            'administrar materias',
            'administrar estudiantes',
            'administrar notas',
        ]);

        $tieneRolAutorizado = $usuarioActual->hasRole([
            'administrador',
            'profesor',
            'Super-Admin',
        ]);

        abort_unless(
            $esMismoEstudiante || $esAcudiente || $tienePermisoAcademico || $tieneRolAutorizado,
            403
        );
    }

    protected function limpiarBoletin(): void
    {
        $this->materiasNotas = [];
        $this->directorCurso = null;
        $this->getDirectorCurso();
    }

    protected function cargarBoletin(): void
    {
        $estudianteId = $this->normalizarEstudianteId($this->estudianteID);

        if ($estudianteId === null) {
            $this->periodoId = null;
            $this->limpiarBoletin();

            return;
        }

        $this->getStudentData();
        $this->Periodos();

        if (empty($this->user) || $this->periodoId === null) {
            $this->limpiarBoletin();

            return;
        }

        $this->setNotas();
    }

    protected function getStudentData()
    {
        $estudiante = Usuario::with(['grados', 'grupos'])->find($this->estudianteID);

        if (! $estudiante) {
            $this->user = null;

            return;
        }

        $grado = $estudiante->grados->first();
        $grupo = $estudiante->grupos->first();

        if (! $grado || ! $grupo) {
            $this->user = null;

            return;
        }

        $this->user = [
            'id' => $estudiante->id,
            'gradoID' => $grado->id,
            'grupoID' => $grupo->id,
        ];
    }

    protected function getDirectorCurso()
    {
        $director = $this->directorCurso ? Usuario::find($this->directorCurso) : null;
        if ($director) {
            $nombreDirector = $director->nombre.' '.$director->apellido;
            $this->directorCursoNombre = $nombreDirector;
            $this->dispatch('directorCursoNombre', $nombreDirector);
        } else {
            $this->directorCursoNombre = 'N/A';
            $this->dispatch('directorCursoNombre', 'N/A');
        }
    }

    public function render()
    {
        return view('livewire.pages.estudiantes.boletin');
    }

    protected function Materias()
    {
        $materias = Materia::select(
            'materias.id',
            'base_materia.nombre_materia',
            'materias.intensidad_horaria',
            'materias.profesor_id',
        )
            ->join(
                'base_materia',
                'base_materia.id',
                '=',
                'materias.materia_id',
            )
            ->where('grado_id', $this->user['gradoID'])
            ->where('grupo_id', $this->user['grupoID'])
            ->get();

        return $materias;
    }

    protected function NotasMateria($materiaId)
    {
        if ($materiaId === null) {
            return new EloquentCollection;
        }

        return $this->cargarNotasPorMateria([$materiaId])->get($materiaId) ?? new EloquentCollection;
        $notas = NotaFinalMateria::select('nota_final', 'periodo_id')
            ->where('materia_id', $materiaId)
            ->where('estudiante_id', $this->user['id'])
            ->where('periodo_id', '<=', $this->periodoId)
            ->orderBy('periodo_id', 'asc')
            ->get();
        $notas->each(function ($nota) {
            $nota->nota_final = number_format($nota->nota_final, 2);
        });

        return $notas;
    }

    protected function Periodos()
    {
        $this->periodoId = $this->resolverPeriodoId();
    }

    protected function resolverPeriodoId(): ?int
    {
        $ahora = now();
        $year = session()->get('school_year');

        if (filled($year) && is_numeric($year) && (int) $year !== $ahora->year) {
            return 4;
        }

        $periodo = Periodo::where('fecha_fin', '>', $ahora)
            ->orderBy('fecha_fin', 'asc')
            ->first();

        if (! $periodo) {
            return null;
        }

        if ($ahora->month >= 11 || $ahora->month < 4) {
            return $periodo->id;
        }

        $periodoAnterior = Periodo::where('fecha_fin', '<=', $ahora)
            ->orderBy('fecha_fin', 'desc')
            ->first();

        if ($periodoAnterior) {
            return $periodoAnterior->id;
        }

        return $periodo->id > 1 ? $periodo->id - 1 : null;
    }

    protected function NotasCompetencias($materiaId)
    {
        if ($materiaId === null) {
            return new EloquentCollection;
        }

        return $this->cargarCompetenciasPorMateria([$materiaId])->get($materiaId) ?? new EloquentCollection;
    }

    public function NotasRecuperacion($materiaId)
    {
        if ($materiaId === null) {
            return new EloquentCollection;
        }

        return $this->cargarRecuperacionesPorMateria([$materiaId])->get($materiaId) ?? new EloquentCollection;
        $notasCompetencias = NotaFinalCompetencia::select(
            'competencias.nombre',
            'competencias.descripcion',
            'competencias.porcentaje',
            'notas_finales_competencias.nota_final',
        )
            ->where('estudiante_id', $this->user['id'])
            ->where('materia_id', $materiaId)
            ->join(
                'competencias',
                'competencias.id',
                '=',
                'notas_finales_competencias.competencia_id',
            )
            ->where('competencias.periodo_id', $this->periodoId)
            ->orderBy('competencias.nombre', 'asc')
            ->get();

        $notasCompetencias->each(function ($nota) {
            if ($nota->nota_final !== null && $nota->porcentaje > 0) {
                $nota->nota_final = number_format(
                    $nota->nota_final / ($nota->porcentaje / 100),
                    2,
                );
            } else {
                $nota->nota_final = 1;
            }
        });

        return $notasCompetencias;
    }

    protected function NotasRecuperacion($materiaId)
    {
        $notasRecuperacion = NotaRecuperacion::select(
            'nota_final',
            'periodo_id',
        )
            ->where('materia_id', $materiaId)
            ->where('estudiante_id', $this->user['id'])
            ->orderBy('periodo_id', 'asc')
            ->get();
        $notasRecuperacion->each(function ($nota) {
            $nota->nota_final = number_format($nota->nota_final, 2);
        });

        return $notasRecuperacion;
    }

    protected function promedioFinal($materiaId, $notasMateria, $notasRecuperacion)
    {
        $promedioFinal = 0;
        $promedioPeriodo = 0;
        foreach ($notasMateria as $nota) {
            $notaRecuperacion = $notasRecuperacion->firstWhere(
                'periodo_id',
                $nota->periodo_id,
            );
            if ($notaRecuperacion) {
                $promedioFinal += max(
                    $nota->nota_final,
                    $notaRecuperacion->nota_final,
                );
                if ($nota->periodo_id == $this->periodoId) {
                    $promedioPeriodo = max(
                        $nota->nota_final,
                        $notaRecuperacion->nota_final,
                    );
                }
            } else {
                $promedioFinal += $nota->nota_final;
                if ($nota->periodo_id == $this->periodoId) {
                    $promedioPeriodo = $nota->nota_final;
                }
            }
        }
        if ($promedioFinal > 0) {
            $promedioFinal = round($promedioFinal / count($notasMateria), 2);
        }

        return [$promedioFinal, $promedioPeriodo];
    }
    protected function cargarNotasPorMateria(array $materiaIds)
    {
        if ($materiaIds === []) {
            return collect();
        }

        return NotaFinalMateria::select('materia_id', 'nota_final', 'periodo_id')
            ->whereIn('materia_id', $materiaIds)
            ->where('estudiante_id', $this->user['id'])
            ->where('periodo_id', '<=', $this->periodoId)
            ->orderBy('periodo_id', 'asc')
            ->get()
            ->groupBy('materia_id')
            ->map(fn (EloquentCollection $grupo) => $this->formatearNotasPeriodo($grupo));
    }

    protected function cargarRecuperacionesPorMateria(array $materiaIds)
    {
        if ($materiaIds === []) {
            return collect();
        }

        return NotaRecuperacion::select('materia_id', 'nota_final', 'periodo_id')
            ->whereIn('materia_id', $materiaIds)
            ->where('estudiante_id', $this->user['id'])
            ->orderBy('periodo_id', 'asc')
            ->get()
            ->groupBy('materia_id')
            ->map(fn (EloquentCollection $grupo) => $this->formatearNotasPeriodo($grupo));
    }

    protected function cargarCompetenciasPorMateria(array $materiaIds)
    {
        if ($materiaIds === []) {
            return collect();
        }

        return NotaFinalCompetencia::select(
            'notas_finales_competencias.materia_id',
            'competencias.nombre',
            'competencias.descripcion',
            'competencias.porcentaje',
            'notas_finales_competencias.nota_final',
        )
            ->where('notas_finales_competencias.estudiante_id', $this->user['id'])
            ->whereIn('notas_finales_competencias.materia_id', $materiaIds)
            ->join(
                'competencias',
                'competencias.id',
                '=',
                'notas_finales_competencias.competencia_id',
            )
            ->where('competencias.periodo_id', $this->periodoId)
            ->orderBy('competencias.nombre', 'asc')
            ->get()
            ->groupBy('materia_id')
            ->map(fn (EloquentCollection $grupo) => $this->formatearNotasCompetencias($grupo));
    }

    protected function formatearNotasPeriodo(EloquentCollection $notas): EloquentCollection
    {
        $notas->each(function ($nota) {
            $nota->nota_final = number_format($nota->nota_final, 2);
            unset($nota->materia_id);
            $nota->syncOriginal();
        });

        return $notas;
    }

    protected function formatearNotasCompetencias(EloquentCollection $notasCompetencias): EloquentCollection
    {
        $notasCompetencias->each(function ($nota) {
            if ($nota->nota_final !== null && $nota->porcentaje > 0) {
                $nota->nota_final = number_format(
                    $nota->nota_final / ($nota->porcentaje / 100),
                    2,
                );
            } else {
                $nota->nota_final = 1;
            }
            unset($nota->materia_id);
            $nota->syncOriginal();
        });

        return $notasCompetencias;
    }

    public function setNotas()

    protected function setNotas()
    {
        if (empty($this->user) || $this->periodoId === null) {
            $this->limpiarBoletin();

            return;
        }

        $this->directorCurso = null;
        $materias = $this->Materias();
        $materiasNotas = [];

        if ($materias->isEmpty()) {
            $this->materiasNotas = $materiasNotas;
            $this->getDirectorCurso();

            return;
        }

        $materiaIds = $materias->pluck('id')->unique()->values()->all();
        $notasPorMateria = $this->cargarNotasPorMateria($materiaIds);
        $recuperacionesPorMateria = $this->cargarRecuperacionesPorMateria($materiaIds);
        $competenciasPorMateria = $this->cargarCompetenciasPorMateria($materiaIds);

        foreach ($materias as $materia) {
            if ($materia->nombre_materia == 'SCHOOL BEHAVIOR') {
                $this->directorCurso = $materia->profesor_id;
            }
            $notas = $notasPorMateria->get($materia->id) ?? new EloquentCollection;
            $recuperacion = $recuperacionesPorMateria->get($materia->id) ?? new EloquentCollection;
            $promedioFinal = $this->promedioFinal(
                $materia->id,
                $notas,
                $recuperacion,
            );

            $materiasNotas[] = [
                'materia' => $materia->nombre_materia,
                'intensidad_horaria' => $materia->intensidad_horaria,
                'notas' => $notas,
                'recuperacion' => $recuperacion,
                'promedio' => $promedioFinal[0],
                'promedioPeriodo' => $promedioFinal[1],
                'competencias' => $competenciasPorMateria->get($materia->id) ?? new EloquentCollection,
            ];
            $materiasNotas[] = $this->construirRegistroMateria($materia);
        }
        $this->materiasNotas = $materiasNotas;
        $this->getDirectorCurso();
    }

    protected function construirRegistroMateria($materia): array
    {
        if ($materia->nombre_materia == 'SCHOOL BEHAVIOR') {
            $this->directorCurso = $materia->profesor_id;
        }
        $notas = $this->NotasMateria($materia->id);
        $recuperacion = $this->NotasRecuperacion($materia->id);
        $promedioFinal = $this->promedioFinal(
            $materia->id,
            $notas,
            $recuperacion,
        );

        $notasVista = $notas
            ->toBase()
            ->map(fn ($nota) => [
                'periodo_id' => $nota->periodo_id,
                'nota_final' => $nota->nota_final,
            ])
            ->values();

        $recuperacionVista = $recuperacion
            ->toBase()
            ->map(fn ($nota) => [
                'periodo_id' => $nota->periodo_id,
                'nota_final' => $nota->nota_final,
            ])
            ->values();

        $competenciasVista = $this->NotasCompetencias($materia->id)
            ->toBase()
            ->map(fn ($competencia) => [
                'descripcion' => $competencia->descripcion,
                'nota_final' => $competencia->nota_final,
            ])
            ->values();

        return [
            'materia' => $materia->nombre_materia,
            'intensidad_horaria' => $materia->intensidad_horaria,
            'notas' => $notasVista,
            'recuperacion' => $recuperacionVista,
            'promedio' => $promedioFinal[0],
            'promedioPeriodo' => $promedioFinal[1],
            'competencias' => $competenciasVista,
        ];
    }
}
