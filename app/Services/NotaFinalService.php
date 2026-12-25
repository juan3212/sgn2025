<?php

namespace App\Services;
use App\Models\Actividad;
use App\Models\NotaFinalCompetencia;
use App\Models\NotaFinalMateria;
use Illuminate\Support\Facades\DB;
use App\Services\CalcularNotasService;

class NotaFinalService
{
    private const BATCH_CHUNK_SIZE = 500;

    public $nota;
    public $actividadId;
    public $materiaId;
    public $competenciaId;
    public $periodoId;
    public $estudianteId;
    public $porcentaje;

    public function __construct($nota, $actividadId, $estudianteId)
    {
        $this->nota = $nota;
        $this->actividadId = $actividadId;
        $this->estudianteId = $estudianteId;
        $this->getDataFromActividad();
    }

    public function getDataFromActividad()
    {
        $actividad = Actividad::select('actividades.*', 'competencias.*')
            ->join('competencias', 'actividades.competencia_id', '=', 'competencias.id')
            ->where('actividades.id', $this->actividadId)
            ->first();
        if(!$actividad) {
            return response()->json(['error' => 'Actividad no encontrada'], 404);
        }
        
        $this->materiaId = $actividad->materia_id;
        $this->porcentaje = $actividad->porcentaje / 100;
        $this->competenciaId = $actividad->competencia_id;
        $this->periodoId = $actividad->periodo_id;
    }

    public function updateNotaFinalCompetencia()
    {
        $calcularNotas = new CalcularNotasService();
        $nuevaNota = $calcularNotas->calcularNotasCompetencia([
            'competencia' => $this->competenciaId,
            'estudiante' => $this->estudianteId,
            'materia' => $this->materiaId
        ]);
        return $nuevaNota * $this->porcentaje;
    }



    public function calcularNotaFinalMateria()
    {
        $calcularNotas = new CalcularNotasService();
        $notaActualMateria = $calcularNotas->calcularNotasMateriaPeriodo([
            'materia' => $this->materiaId,
            'estudiante' => $this->estudianteId,
            'periodo' => $this->periodoId
        ]);
        return $notaActualMateria;
    }


    public function getNotaActualData()
    {
        $notaCompetencia = NotaFinalCompetencia::select('id','nota_final', 'competencia_id')
            ->where('estudiante_id', $this->estudianteId)
            ->where('materia_id', $this->materiaId)
            ->where('competencia_id', $this->competenciaId)
            ->first();
        
        $notaMateria = NotaFinalMateria::select('id','nota_final')
            ->where('estudiante_id', $this->estudianteId)
            ->where('materia_id', $this->materiaId)
            ->where('periodo_id', $this->periodoId)
            ->first();

        if($notaCompetencia && $notaMateria) {
            return [
                'notaCompetencia' => $notaCompetencia['nota_final'],
                'notaCompetenciaId'=>$notaCompetencia['competencia_id'],
                'notaMateria' => $notaMateria['nota_final'],
            ];
        }

        return [
            'notaCompetencia' => 0,
            'notaMateria' => 0,
            'notaCompetenciaId' => null
        ];
    }

    public function updateNotaFinal()
    {
        DB::transaction(function (): void {
            $notaCompetencia = $this->updateNotaFinalCompetencia();

            DB::table('notas_finales_competencias')->upsert(
                [
                    [
                        'estudiante_id' => $this->estudianteId,
                        'materia_id' => $this->materiaId,
                        'competencia_id' => $this->competenciaId,
                        'nota_final' => $notaCompetencia,
                    ],
                ],
                ['estudiante_id', 'materia_id', 'competencia_id'],
                ['nota_final']
            );

            $notaMateria = $this->calcularNotaFinalMateria();

            DB::table('notas_finales_materias')->upsert(
                [
                    [
                        'estudiante_id' => $this->estudianteId,
                        'materia_id' => $this->materiaId,
                        'periodo_id' => $this->periodoId,
                        'nota_final' => $notaMateria,
                    ],
                ],
                ['estudiante_id', 'materia_id', 'periodo_id'],
                ['nota_final']
            );
        });
    }

    /**
     * Recalcula y persiste en lote notas_finales_competencias y notas_finales_materias
     * una sola vez por cada (estudiante, materia, competencia) y (estudiante, materia, periodo)
     * afectados, manteniendo paridad exacta (incluyendo redondeo DECIMAL(8,2) en competencias)
     * con el flujo secuencial de updateNotaFinal().
     *
     * Todas las lecturas y escrituras se ejecutan dentro de una misma transacción (capturando
     * cualquier \Throwable) y los lotes se ordenan de forma determinista por clave única antes
     * de upsert() para minimizar riesgo de deadlocks concurrentes.
     *
     * @param  array<int, array{estudiante_id: int|string, actividad_id: int|string}>  $items
     *
     * @throws \RuntimeException Si alguna actividad no existe o no tiene competencia asociada.
     */
    public static function updateNotasFinalesBatch(array $items): void
    {
        if ($items === []) {
            return;
        }

        DB::transaction(function () use ($items): void {
            $actividadIds = [];
            foreach ($items as $item) {
                $actividadIds[(int) $item['actividad_id']] = true;
            }

            $actividades = [];
            foreach (array_chunk(array_keys($actividadIds), self::BATCH_CHUNK_SIZE) as $chunkActividadIds) {
                $rows = DB::table('actividades')
                    ->select(
                        'actividades.id as actividad_id',
                        'actividades.materia_id',
                        'actividades.competencia_id',
                        'competencias.porcentaje as competencia_porcentaje',
                        'competencias.periodo_id as competencia_periodo_id'
                    )
                    ->join('competencias', 'actividades.competencia_id', '=', 'competencias.id')
                    ->whereIn('actividades.id', $chunkActividadIds)
                    ->get();

                foreach ($rows as $row) {
                    $actividades[(int) $row->actividad_id] = $row;
                }
            }

            $competenciasAfectadas = [];
            $materiasAfectadas = [];

            foreach ($items as $item) {
                $actividadId = (int) $item['actividad_id'];
                $estudianteId = (int) $item['estudiante_id'];
                $actividad = $actividades[$actividadId] ?? null;

                if (! $actividad) {
                    throw new \RuntimeException("Actividad no encontrada: {$actividadId}");
                }

                $materiaId = (int) $actividad->materia_id;
                $competenciaId = (int) $actividad->competencia_id;
                $periodoId = (int) $actividad->competencia_periodo_id;
                $porcentaje = $actividad->competencia_porcentaje / 100;

                $compKey = "{$estudianteId}:{$materiaId}:{$competenciaId}";
                if (! isset($competenciasAfectadas[$compKey])) {
                    $competenciasAfectadas[$compKey] = [
                        'estudiante' => $estudianteId,
                        'materia' => $materiaId,
                        'competencia' => $competenciaId,
                        'porcentaje' => $porcentaje,
                    ];
                }

                $matKey = "{$estudianteId}:{$materiaId}:{$periodoId}";
                if (! isset($materiasAfectadas[$matKey])) {
                    $materiasAfectadas[$matKey] = [
                        'estudiante' => $estudianteId,
                        'materia' => $materiaId,
                        'periodo' => $periodoId,
                    ];
                }
            }

            $calcularNotas = new CalcularNotasService;
            $promediosCompetencias = $calcularNotas->calcularNotasCompetenciasBatch($competenciasAfectadas);

            $competenciaRows = [];
            foreach ($competenciasAfectadas as $compKey => $meta) {
                $nuevaNota = $promediosCompetencias[$compKey] ?? 0;
                $competenciaRows[] = [
                    'estudiante_id' => $meta['estudiante'],
                    'materia_id' => $meta['materia'],
                    'competencia_id' => $meta['competencia'],
                    'nota_final' => $nuevaNota * $meta['porcentaje'],
                ];
            }

            usort($competenciaRows, static function (array $a, array $b): int {
                return ($a['estudiante_id'] <=> $b['estudiante_id'])
                    ?: ($a['materia_id'] <=> $b['materia_id'])
                    ?: ($a['competencia_id'] <=> $b['competencia_id']);
            });

            foreach (array_chunk($competenciaRows, self::BATCH_CHUNK_SIZE) as $chunk) {
                DB::table('notas_finales_competencias')->upsert(
                    $chunk,
                    ['estudiante_id', 'materia_id', 'competencia_id'],
                    ['nota_final']
                );
            }

            // Se lee desde notas_finales_competencias después del upsert para propagar
            // exactamente el redondeo DECIMAL(8,2) hacia notas_finales_materias.
            $totalesMaterias = $calcularNotas->calcularNotasMateriasPeriodoBatch($materiasAfectadas);

            $materiaRows = [];
            foreach ($materiasAfectadas as $matKey => $meta) {
                $materiaRows[] = [
                    'estudiante_id' => $meta['estudiante'],
                    'materia_id' => $meta['materia'],
                    'periodo_id' => $meta['periodo'],
                    'nota_final' => $totalesMaterias[$matKey] ?? 0,
                ];
            }

            usort($materiaRows, static function (array $a, array $b): int {
                return ($a['estudiante_id'] <=> $b['estudiante_id'])
                    ?: ($a['materia_id'] <=> $b['materia_id'])
                    ?: ($a['periodo_id'] <=> $b['periodo_id']);
            });

            foreach (array_chunk($materiaRows, self::BATCH_CHUNK_SIZE) as $chunk) {
                DB::table('notas_finales_materias')->upsert(
                    $chunk,
                    ['estudiante_id', 'materia_id', 'periodo_id'],
                    ['nota_final']
                );
            }
        });
    }
}