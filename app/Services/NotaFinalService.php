<?php

namespace App\Services;
use App\Models\Actividad;
use App\Models\NotaFinalCompetencia;
use App\Models\NotaFinalMateria;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Services\CalcularNotasService;

class NotaFinalService
{
    public const ERROR_MIN_UNA_NOTA = 'El estudiante debe tener al menos una nota';

    private const BATCH_CHUNK_SIZE = 500;

    /**
     * Roles administrativos (en minúsculas) autorizados a guardar notas de cualquier materia/grupo.
     *
     * @var array<int, string>
     */
    private const ADMIN_ROLES = ['super-admin', 'administrador'];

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
     * Normaliza, deduplica por clave (estudiante_id, actividad_id) y ordena de forma determinista
     * un lote de notas antes de autorización y persistencia.
     *
     * Contrato de `observacion`:
     * - Si la clave `observacion` está presente en cualquier ítem de la misma clave, prevalece
     *   el último valor explícito (`has_observacion = true`).
     * - Si se omite, `has_observacion = false` para preservar cualquier observación existente en BD.
     *
     * @param  array<int, array{estudiante_id: int|string, actividad_id: int|string, valor: int|float|string, observacion?: ?string}>  $notas
     * @return array<int, array{estudiante_id: int, actividad_id: int, valor: int|float|string, has_observacion: bool, observacion: ?string}>
     */
    public static function normalizeNotasBatch(array $notas): array
    {
        $notasPorClave = [];
        foreach ($notas as $nota) {
            $estudianteId = (int) $nota['estudiante_id'];
            $actividadId = (int) $nota['actividad_id'];
            $key = "{$estudianteId}:{$actividadId}";
            $hasObservacion = array_key_exists('observacion', $nota);

            if (isset($notasPorClave[$key])) {
                $notasPorClave[$key]['valor'] = $nota['valor'];
                if ($hasObservacion) {
                    $notasPorClave[$key]['has_observacion'] = true;
                    $notasPorClave[$key]['observacion'] = $nota['observacion'];
                }
            } else {
                $notasPorClave[$key] = [
                    'estudiante_id' => $estudianteId,
                    'actividad_id' => $actividadId,
                    'valor' => $nota['valor'],
                    'has_observacion' => $hasObservacion,
                    'observacion' => $hasObservacion ? $nota['observacion'] : null,
                ];
            }
        }

        $notasRows = array_values($notasPorClave);
        usort($notasRows, static function (array $a, array $b): int {
            return ($a['estudiante_id'] <=> $b['estudiante_id'])
                ?: ($a['actividad_id'] <=> $b['actividad_id']);
        });

        return $notasRows;
    }

    /**
     * Persiste en lote las notas normalizadas en `notas` y recalcula una sola vez
     * `notas_finales_competencias` y `notas_finales_materias` dentro de una transacción.
     *
     * La autorización y validación de negocio deben verificarse antes de invocar este método.
     *
     * @param  array<int, array{estudiante_id: int, actividad_id: int, valor: int|float|string, has_observacion?: bool, observacion?: ?string}>  $notasRows
     */
    public static function persistNotasBatch(array $notasRows): void
    {
        if ($notasRows === []) {
            return;
        }

        DB::transaction(function () use ($notasRows): void {
            $rowsConObservacion = [];
            $rowsSinObservacion = [];

            foreach ($notasRows as $row) {
                if (! empty($row['has_observacion'])) {
                    $rowsConObservacion[] = [
                        'estudiante_id' => $row['estudiante_id'],
                        'actividad_id' => $row['actividad_id'],
                        'valor' => $row['valor'],
                        'observacion' => $row['observacion'] ?? null,
                    ];
                } else {
                    $rowsSinObservacion[] = [
                        'estudiante_id' => $row['estudiante_id'],
                        'actividad_id' => $row['actividad_id'],
                        'valor' => $row['valor'],
                    ];
                }
            }

            foreach (array_chunk($rowsConObservacion, self::BATCH_CHUNK_SIZE) as $chunk) {
                DB::table('notas')->upsert(
                    $chunk,
                    ['estudiante_id', 'actividad_id'],
                    ['valor', 'observacion'],
                );
            }

            foreach (array_chunk($rowsSinObservacion, self::BATCH_CHUNK_SIZE) as $chunk) {
                DB::table('notas')->upsert(
                    $chunk,
                    ['estudiante_id', 'actividad_id'],
                    ['valor'],
                );
            }

            self::updateNotasFinalesBatch($notasRows);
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

            self::validateCompetenciaNotasInvariant($competenciasAfectadas);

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

    /**
     * Valida la invariante P-18 por competencia: un estudiante no puede quedar con al menos
     * una nota marcada como 'NA' y cero notas numéricas válidas (observacion IS NULL) en una
     * misma combinación (estudiante_id, materia_id, competencia_id).
     *
     * @param  array<int|string, array{estudiante: int, materia: int, competencia: int}>  $competenciasAfectadas
     *
     * @throws ValidationException
     */
    public static function validateCompetenciaNotasInvariant(array $competenciasAfectadas): void
    {
        if ($competenciasAfectadas === []) {
            return;
        }

        $porMateria = [];
        foreach ($competenciasAfectadas as $combo) {
            $estudianteId = (int) $combo['estudiante'];
            $materiaId = (int) $combo['materia'];
            $competenciaId = (int) $combo['competencia'];
            $key = "{$estudianteId}:{$materiaId}:{$competenciaId}";
            $porMateria[$materiaId][$competenciaId][$estudianteId] = $key;
        }

        foreach ($porMateria as $materiaId => $porCompetencia) {
            foreach (array_chunk(array_keys($porCompetencia), 100) as $chunkCompetenciaIds) {
                $estudiantesDelChunk = [];
                foreach ($chunkCompetenciaIds as $competenciaId) {
                    foreach ($porCompetencia[$competenciaId] as $estudianteId => $key) {
                        $estudiantesDelChunk[$estudianteId][$key] = true;
                    }
                }

                foreach (array_chunk($estudiantesDelChunk, 200, true) as $chunkEstudiantes) {
                    $chunkEstudianteIds = array_keys($chunkEstudiantes);
                    $targetKeys = [];
                    foreach ($chunkEstudiantes as $keysEstudiante) {
                        foreach ($keysEstudiante as $key => $_) {
                            $targetKeys[$key] = true;
                        }
                    }

                    $violaciones = DB::table('notas')
                        ->select(
                            'notas.estudiante_id',
                            'actividades.materia_id',
                            'actividades.competencia_id',
                        )
                        ->join('actividades', 'notas.actividad_id', '=', 'actividades.id')
                        ->where('actividades.materia_id', $materiaId)
                        ->whereIn('actividades.competencia_id', $chunkCompetenciaIds)
                        ->whereIn('notas.estudiante_id', $chunkEstudianteIds)
                        ->groupBy(
                            'notas.estudiante_id',
                            'actividades.materia_id',
                            'actividades.competencia_id',
                        )
                        ->havingRaw("SUM(CASE WHEN UPPER(TRIM(COALESCE(notas.observacion, ''))) = 'NA' THEN 1 ELSE 0 END) > 0")
                        ->havingRaw('SUM(CASE WHEN notas.observacion IS NULL THEN 1 ELSE 0 END) = 0')
                        ->get();

                    foreach ($violaciones as $row) {
                        $key = ((int) $row->estudiante_id).':'.((int) $row->materia_id).':'.((int) $row->competencia_id);
                        if (isset($targetKeys[$key])) {
                            throw ValidationException::withMessages([
                                'notas' => [self::ERROR_MIN_UNA_NOTA],
                            ]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Verifica autenticación, existencia de actividades y, para usuarios sin rol administrativo,
     * titularidad de cada materia y pertenencia de cada estudiante al grado/grupo correspondiente.
     *
     * Retorna `null` si está autorizado o un arreglo estructurado con `status`, `message` y `error_type`
     * para que los controladores respondan en formato JSON consistente.
     *
     * @param  mixed  $user
     * @param  array<int, int>  $actividadIds
     * @param  array<int, array{estudiante_id: int, actividad_id: int}>  $notasRows
     * @return array{status: int, message: string, error_type: string}|null
     */
    public static function authorizeNotasPayload($user, array $actividadIds, array $notasRows = []): ?array
    {
        if (! $user) {
            return [
                'status' => 401,
                'message' => 'No autenticado',
                'error_type' => 'auth',
            ];
        }

        $ids = [];
        foreach ($actividadIds as $id) {
            $ids[(int) $id] = true;
        }
        foreach ($notasRows as $row) {
            $ids[(int) $row['actividad_id']] = true;
        }

        $actividadIdsUnicos = array_keys($ids);
        if ($actividadIdsUnicos === []) {
            return null;
        }

        $actividades = [];
        foreach (array_chunk($actividadIdsUnicos, self::BATCH_CHUNK_SIZE) as $chunkIds) {
            $rows = DB::table('actividades')
                ->join('materias', 'actividades.materia_id', '=', 'materias.id')
                ->whereIn('actividades.id', $chunkIds)
                ->select(
                    'actividades.id',
                    'materias.profesor_id',
                    'materias.grado_id',
                    'materias.grupo_id',
                )
                ->get();

            foreach ($rows as $row) {
                $actividades[(int) $row->id] = $row;
            }
        }

        if (count($actividades) !== count($actividadIdsUnicos)) {
            return [
                'status' => 404,
                'message' => 'Actividad no encontrada',
                'error_type' => 'not_found',
            ];
        }

        if (self::isAdminUser($user)) {
            return null;
        }

        foreach ($actividades as $actividad) {
            if ((int) $actividad->profesor_id !== (int) $user->id) {
                return [
                    'status' => 403,
                    'message' => 'No autorizado para modificar notas de estas actividades',
                    'error_type' => 'auth',
                ];
            }
        }

        if ($notasRows === []) {
            return null;
        }

        $estudiantesPorGrupo = [];
        foreach ($notasRows as $row) {
            $actividad = $actividades[(int) $row['actividad_id']];
            $grupoKey = ((int) $actividad->grado_id).':'.((int) $actividad->grupo_id);
            if (! isset($estudiantesPorGrupo[$grupoKey])) {
                $estudiantesPorGrupo[$grupoKey] = [
                    'grado_id' => (int) $actividad->grado_id,
                    'grupo_id' => (int) $actividad->grupo_id,
                    'estudiantes' => [],
                ];
            }
            $estudiantesPorGrupo[$grupoKey]['estudiantes'][(int) $row['estudiante_id']] = true;
        }

        foreach ($estudiantesPorGrupo as $grupo) {
            $estudianteIds = array_keys($grupo['estudiantes']);
            $autorizados = 0;

            foreach (array_chunk($estudianteIds, self::BATCH_CHUNK_SIZE) as $chunkIds) {
                $autorizados += DB::table('usuario_grado')
                    ->where('grado_id', $grupo['grado_id'])
                    ->where('grupo_id', $grupo['grupo_id'])
                    ->whereIn('usuario_id', $chunkIds)
                    ->distinct()
                    ->count('usuario_id');
            }

            if ($autorizados !== count($estudianteIds)) {
                return [
                    'status' => 403,
                    'message' => 'No autorizado para modificar notas de estudiantes fuera de este grupo',
                    'error_type' => 'auth',
                ];
            }
        }

        return null;
    }

    /**
     * Comprueba si el usuario posee algún rol administrativo sin sensibilidad a mayúsculas.
     *
     * @param  mixed  $user
     */
    private static function isAdminUser($user): bool
    {
        if (method_exists($user, 'getRoleNames')) {
            return $user->getRoleNames()
                ->map(static fn (string $name): string => strtolower($name))
                ->intersect(self::ADMIN_ROLES)
                ->isNotEmpty();
        }

        return method_exists($user, 'hasRole')
            && $user->hasRole(['Super-Admin', 'administrador']);
    }
}