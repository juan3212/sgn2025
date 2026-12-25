<?php

namespace App\Services;

use App\Models\Materia;
use App\Models\NotaFinalMateria;
use App\Models\NotaRecuperacion;
use App\Models\Periodo;
use App\Models\Usuario;

class InformeNotasService
{
    /**
     * Genera el informe de estudiantes con materias reprobadas.
     *
     * @return array<int, array<string, mixed>>
     */
    public function generarInforme(
        $grado = null,
        $grupo = null,
        $materia = null,
        $periodoId = null,
        ?string $tipoInforme = 'reprobados',
        bool $incluirPeriodoActual = true,
    ): array {
        $materiasParaInforme = $tipoInforme === 'reprobados' ? 3 : 1;
        $periodoFiltro = $periodoId;

        if (! $periodoFiltro) {
            $periodo = Periodo::where('fecha_fin', '>', now())->first();
            if ($periodo) {
                $periodoId = $incluirPeriodoActual ? $periodo->id : ($periodo->id - 1);
            } else {
                $periodo = Periodo::orderBy('id', 'desc')->first();
                $periodoId = $periodo ? ($incluirPeriodoActual ? $periodo->id : ($periodo->id - 1)) : null;
            }
        }

        if (! $periodoId || $periodoId <= 0) {
            return [];
        }

        $estudiantes = Usuario::select(
            'usuarios.id',
            'usuarios.nombre',
            'usuarios.apellido',
            'grados.id as gradoID',
            'grados.grado',
            'grupos.id as grupoID',
            'grupos.grupo'
        )
            ->join('model_has_roles', 'model_has_roles.model_id', '=', 'usuarios.id')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('usuario_grado', 'usuario_grado.usuario_id', '=', 'usuarios.id')
            ->join('grados', 'usuario_grado.grado_id', '=', 'grados.id')
            ->join('grupos', 'usuario_grado.grupo_id', '=', 'grupos.id')
            ->where('roles.name', 'estudiante')
            ->where(function ($query) use ($grado, $grupo) {
                if ($grado) {
                    $query->where('grados.id', $grado);
                }
                if ($grupo) {
                    $query->where('grupos.id', $grupo);
                }
            })
            ->get();

        $materiasColeccion = Materia::select('materias.id', 'base_materia.nombre_materia', 'materias.grado_id', 'materias.grupo_id')
            ->join('base_materia', 'base_materia.id', '=', 'materias.materia_id')
            ->where(function ($query) use ($grado, $grupo, $materia) {
                if ($grado) {
                    $query->where('materias.grado_id', $grado);
                }
                if ($grupo) {
                    $query->where('materias.grupo_id', $grupo);
                }
                if ($materia) {
                    $query->where('base_materia.id', $materia);
                }
            })
            ->get();

        $materiaIds = $materiasColeccion->pluck('id')->toArray();

        if (empty($materiaIds) || $estudiantes->isEmpty()) {
            return [];
        }

        $materiasPorGradoGrupo = $materiasColeccion->groupBy(fn ($item) => $item->grado_id.'-'.$item->grupo_id);

        $notasFinales = NotaFinalMateria::select('nota_final', 'periodo_id', 'materia_id', 'estudiante_id')
            ->where(function ($query) use ($periodoFiltro, $periodoId) {
                if (! $periodoFiltro) {
                    $query->where('periodo_id', '<=', $periodoId);
                } else {
                    $query->where('periodo_id', '=', $periodoFiltro);
                }
            })
            ->whereIn('materia_id', $materiaIds)
            ->get()
            ->groupBy('estudiante_id')
            ->map(fn ($notasEstudiante) => $notasEstudiante->groupBy('materia_id'));

        $notasRecuperacion = NotaRecuperacion::select('nota_final', 'periodo_id', 'materia_id', 'estudiante_id')
            ->whereIn('materia_id', $materiaIds)
            ->get()
            ->groupBy('estudiante_id')
            ->map(fn ($notasEstudiante) => $notasEstudiante->groupBy('materia_id')->map(fn ($notasMateria) => $notasMateria->keyBy('periodo_id')));

        $informe = [];

        foreach ($estudiantes as $estudiante) {
            $materiasPerdidas = [];
            $key = $estudiante->gradoID.'-'.$estudiante->grupoID;
            $materiasEstudiante = $materiasPorGradoGrupo->get($key, collect());
            $notasPorMateria = $notasFinales->get($estudiante->id, collect());
            $recuperacionesPorMateria = $notasRecuperacion->get($estudiante->id, collect());

            foreach ($materiasEstudiante as $materiaItem) {
                $notas = $notasPorMateria->get($materiaItem->id, collect())->sortBy('periodo_id');
                $recuperacion = $recuperacionesPorMateria->get($materiaItem->id, collect());

                if ($notas->isEmpty()) {
                    continue;
                }

                $sumaPromedio = 0;

                foreach ($notas as $nota) {
                    $notaRecuperacion = $recuperacion->get($nota->periodo_id);
                    $notaFinalPeriodo = $nota->nota_final;

                    if ($notaRecuperacion) {
                        $sumaPromedio += max($notaFinalPeriodo, $notaRecuperacion->nota_final);
                    } else {
                        $sumaPromedio += $notaFinalPeriodo;
                    }
                }

                $promedioFinal = $sumaPromedio > 0 ? ($sumaPromedio / $notas->count()) : 0;

                if ($promedioFinal < 6) {
                    $materiasPerdidas[] = [
                        'materia' => $materiaItem->nombre_materia,
                        'promedio' => round($promedioFinal, 2),
                    ];
                }
            }

            if (count($materiasPerdidas) >= $materiasParaInforme) {
                $informe[] = [
                    'estudiante' => $estudiante->nombre.' '.$estudiante->apellido,
                    'cantidad materias perdidas' => count($materiasPerdidas),
                    'grado' => $estudiante->grado,
                    'grupo' => $estudiante->grupo,
                    'materias' => $materiasPerdidas,
                ];
            }
        }

        return $informe;
    }
}
