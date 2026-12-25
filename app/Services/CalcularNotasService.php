<?php

namespace App\Services;
use App\Models\Nota;
use App\Models\Competencia;
use App\Models\Materia;
use Illuminate\Support\Facades\DB;

class CalcularNotasService
{
    public function promedioNotas(Array $notas)
    {
        $notasSuma = array_sum($notas);
        $promedio = $notasSuma / count($notas);
        $promedio = round($promedio, 2);
        return $promedio;
    }
    public function notasActividad(Array $data)
    {
        $actividad = $data['actividad'];
        $estudiante = $data['estudiante'];
        $notas = Nota::where('actividad_id', $actividad)
        ->where('estudiante_id', $estudiante)
        ->get()
        ->toArray();
        if(!$notas){
            return 0;
        }
       $notas = $notas[0]['valor'];
        return $notas;
    }

    public function calcularNotasCompetencia(Array $data)
    {

        $estudiante = $data['estudiante'];
        $competencia = $data['competencia'];
        $materia = $data['materia'];
        $notas = Competencia::select('notas.*')
        ->join('materia_has_competencia', 'materia_has_competencia.competencia_id', '=', 'competencias.id')
        ->join('actividades', 'actividades.competencia_id', '=', 'competencias.id')
        ->join('notas', 'notas.actividad_id', '=', 'actividades.id')
        ->where('actividades.materia_id', $materia)
        ->where('actividades.competencia_id', $competencia)
        ->where('notas.estudiante_id', $estudiante)
        ->where('notas.observacion', null)
        ->get();
        $notas = $notas->toArray();
        if(!$notas){
            return 0;
        }
        $notas = array_column($notas, 'valor');
        $promedio = $this->promedioNotas($notas);
        return $promedio;
    }

    public function calcularNotasMateria(Array $data): float|int
    {
        $materia = $data['materia'];
        $estudiante = $data['estudiante'];
        $competencias = Materia::select('competencias.*')
        ->join('materia_has_competencia', 'materia_has_competencia.materia_id', '=', 'materias.id')
        ->join('competencias', 'materia_has_competencia.competencia_id', '=', 'competencias.id')
        ->where('materias.id', $materia)
        ->get()
        ->toArray();
        if(!$competencias){
            return  0;
        }
        $notas = [];
        foreach ($competencias as $competencia) {
            $nota = $this->calcularNotasCompetencia(['competencia' => $competencia['id'], 'estudiante' => $estudiante, 'materia' => $materia]);
            $notas[] = $nota * ($competencia['porcentaje']/100);
        }
        $promedio = $this->promedioNotas($notas);
        return $promedio;
    }

    public function calcularNotasMateriaPeriodo(Array $data): float|int
    {
        $materia = $data['materia'];
        $estudiante = $data['estudiante'];
        $periodo = $data['periodo'];
        $notas = DB::table('notas_finales_competencias')
        ->select('nota_final', 'competencias.periodo_id')
        ->join('competencias', 'notas_finales_competencias.competencia_id', '=', 'competencias.id')
        ->where('materia_id', $materia)
        ->where('estudiante_id', $estudiante)
        ->where('competencias.periodo_id', $periodo)
        ->get()
        ->toArray();
        $notas = array_column($notas, 'nota_final');
        $notaFinal = array_sum($notas);
        return $notaFinal;

    }

    /**
     * Calcula en lote los promedios por (estudiante, materia, competencia) con la misma
     * semántica de calcularNotasCompetencia(): filtra observacion IS NULL, exige enlace
     * en materia_has_competencia por competencia_id y redondea con promedioNotas().
     *
     * @param  array<int|string, array{estudiante: int, materia: int, competencia: int}>  $combinaciones
     * @return array<string, float|int> Mapa keyed por "{estudiante}:{materia}:{competencia}"
     */
    public function calcularNotasCompetenciasBatch(array $combinaciones): array
    {
        if ($combinaciones === []) {
            return [];
        }

        $resultados = [];
        $porEstudiante = [];

        foreach ($combinaciones as $combo) {
            $estudianteId = (int) $combo['estudiante'];
            $materiaId = (int) $combo['materia'];
            $competenciaId = (int) $combo['competencia'];
            $key = "{$estudianteId}:{$materiaId}:{$competenciaId}";

            $resultados[$key] = 0;
            $porEstudiante[$estudianteId][$key] = [
                'materia' => $materiaId,
                'competencia' => $competenciaId,
            ];
        }

        foreach (array_chunk($porEstudiante, 200, true) as $chunkEstudiantes) {
            $estudianteIds = array_keys($chunkEstudiantes);
            $materiaIds = [];
            $competenciaIds = [];
            $targetKeys = [];

            foreach ($chunkEstudiantes as $combosEstudiante) {
                foreach ($combosEstudiante as $key => $meta) {
                    $targetKeys[$key] = true;
                    $materiaIds[$meta['materia']] = true;
                    $competenciaIds[$meta['competencia']] = true;
                }
            }

            $rows = DB::table('notas')
                ->select(
                    'notas.estudiante_id',
                    'actividades.materia_id',
                    'actividades.competencia_id',
                    'notas.valor'
                )
                ->join('actividades', 'notas.actividad_id', '=', 'actividades.id')
                ->whereIn('notas.estudiante_id', $estudianteIds)
                ->whereIn('actividades.materia_id', array_keys($materiaIds))
                ->whereIn('actividades.competencia_id', array_keys($competenciaIds))
                ->whereNull('notas.observacion')
                ->whereExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('materia_has_competencia')
                        ->whereColumn('materia_has_competencia.competencia_id', 'actividades.competencia_id');
                })
                ->orderBy('notas.id')
                ->get();

            $valoresPorKey = [];
            foreach ($rows as $row) {
                $key = ((int) $row->estudiante_id).':'.((int) $row->materia_id).':'.((int) $row->competencia_id);
                if (! isset($targetKeys[$key])) {
                    continue;
                }
                $valoresPorKey[$key][] = $row->valor;
            }

            foreach ($valoresPorKey as $key => $valores) {
                $resultados[$key] = $this->promedioNotas($valores);
            }
        }

        return $resultados;
    }

    /**
     * Calcula en lote las notas finales de materia por periodo con la misma semántica de
     * calcularNotasMateriaPeriodo(): suma nota_final persistidas en notas_finales_competencias
     * filtradas por estudiante, materia y competencias.periodo_id.
     *
     * @param  array<int|string, array{estudiante: int, materia: int, periodo: int}>  $combinaciones
     * @return array<string, float|int> Mapa keyed por "{estudiante}:{materia}:{periodo}"
     */
    public function calcularNotasMateriasPeriodoBatch(array $combinaciones): array
    {
        if ($combinaciones === []) {
            return [];
        }

        $resultados = [];
        $porEstudiante = [];

        foreach ($combinaciones as $combo) {
            $estudianteId = (int) $combo['estudiante'];
            $materiaId = (int) $combo['materia'];
            $periodoId = (int) $combo['periodo'];
            $key = "{$estudianteId}:{$materiaId}:{$periodoId}";

            $resultados[$key] = 0;
            $porEstudiante[$estudianteId][$key] = [
                'materia' => $materiaId,
                'periodo' => $periodoId,
            ];
        }

        foreach (array_chunk($porEstudiante, 200, true) as $chunkEstudiantes) {
            $estudianteIds = array_keys($chunkEstudiantes);
            $materiaIds = [];
            $periodoIds = [];
            $targetKeys = [];

            foreach ($chunkEstudiantes as $combosEstudiante) {
                foreach ($combosEstudiante as $key => $meta) {
                    $targetKeys[$key] = true;
                    $materiaIds[$meta['materia']] = true;
                    $periodoIds[$meta['periodo']] = true;
                }
            }

            $rows = DB::table('notas_finales_competencias')
                ->select(
                    'notas_finales_competencias.estudiante_id',
                    'notas_finales_competencias.materia_id',
                    'competencias.periodo_id',
                    'notas_finales_competencias.nota_final'
                )
                ->join('competencias', 'notas_finales_competencias.competencia_id', '=', 'competencias.id')
                ->whereIn('notas_finales_competencias.estudiante_id', $estudianteIds)
                ->whereIn('notas_finales_competencias.materia_id', array_keys($materiaIds))
                ->whereIn('competencias.periodo_id', array_keys($periodoIds))
                ->orderBy('notas_finales_competencias.id')
                ->get();

            $valoresPorKey = [];
            foreach ($rows as $row) {
                $key = ((int) $row->estudiante_id).':'.((int) $row->materia_id).':'.((int) $row->periodo_id);
                if (! isset($targetKeys[$key])) {
                    continue;
                }
                $valoresPorKey[$key][] = $row->nota_final;
            }

            foreach ($valoresPorKey as $key => $valores) {
                $resultados[$key] = array_sum($valores);
            }
        }

        return $resultados;
    }
}
