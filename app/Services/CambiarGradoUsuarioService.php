<?php

namespace App\Services;

use App\Models\Materia;
use App\Models\NotaRecuperacion;
use App\Models\UsuarioGrado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Servicio de dominio para cambio de grado/grupo y promoción de estudiantes.
 *
 * Seguridad y límites de responsabilidad:
 * - Este servicio puede ejecutarse en contexto CLI/colas (p. ej. `ChangeGradeImport` desde
 *   `ImportarArchivoJob`), donde no existe sesión HTTP autenticada (`Auth::user()`).
 * - La autorización administrativa (p. ej. middleware `permission:administrar usuarios` en
 *   `usuarios/import-grades`) y la validación de entrada son responsabilidad exclusiva del invocador.
 */
class CambiarGradoUsuarioService
{
    private const UPSERT_CHUNK_SIZE = 500;

    public function __construct()
    {
        //
    }

    public function changeGradeUser($usuarioId, $gradoActual, $cursoActual, $nuevoGrado, $nuevoCurso, $periodo)
    {
        $isTheSameGrade = $gradoActual == $nuevoGrado;

        $materiasNewGrade = Materia::with([
            'competencias' => function ($query) use ($periodo) {
                $query->where('competencias.periodo_id', $periodo);
            },
            'notasMateria' => function ($query) use ($periodo, $usuarioId) {
                $query->where('estudiante_id', $usuarioId)
                    ->where('periodo_id', $periodo);
            },
            'actividades' => function ($query) use ($periodo, $usuarioId) {
                $query->with(['notas' => function ($query) use ($usuarioId) {
                    $query->where('estudiante_id', $usuarioId);
                }])->where('periodo_id', $periodo);
            },
        ])->where('grado_id', $nuevoGrado)->where('grupo_id', $nuevoCurso)->get();

        $materiasCurrent = Materia::with([
            'competencias' => function ($query) use ($periodo) {
                $query->where('competencias.periodo_id', $periodo);
            },
            'notasMateria' => function ($query) use ($periodo, $usuarioId) {
                $query->where('estudiante_id', $usuarioId)
                    ->where('periodo_id', $periodo);
            },
            'recuperaciones' => function ($query) use ($periodo, $usuarioId) {
                $query->where('estudiante_id', $usuarioId)
                    ->where('periodo_id', $periodo);
            },
            'actividades' => function ($query) use ($periodo, $usuarioId) {
                $query->with(['notas' => function ($query) use ($usuarioId) {
                    $query->where('estudiante_id', $usuarioId);
                }])->where('periodo_id', $periodo);
            },
        ])->where('grado_id', $gradoActual)->where('grupo_id', $cursoActual)->get();

        if (! $isTheSameGrade) {
            return $this->changeGradePromotedUser($usuarioId, $materiasNewGrade, $materiasCurrent, $periodo, $nuevoGrado, $nuevoCurso);
        }

        $oldMateriaIds = $materiasCurrent->pluck('id')->all();

        $notasCompetenciasPorMateria = $oldMateriaIds === []
            ? collect()
            : DB::table('notas_finales_competencias')
                ->join('competencias', 'competencias.id', '=', 'notas_finales_competencias.competencia_id')
                ->where('notas_finales_competencias.estudiante_id', $usuarioId)
                ->whereIn('notas_finales_competencias.materia_id', $oldMateriaIds)
                ->where('competencias.periodo_id', $periodo)
                ->select(
                    'notas_finales_competencias.materia_id',
                    'notas_finales_competencias.competencia_id',
                    'notas_finales_competencias.nota_final',
                    'competencias.porcentaje as competencia_porcentaje',
                )
                ->get()
                ->groupBy('materia_id');

        $notasParaPersistir = [];
        $fallbackCompetenciasRows = [];
        $fallbackMateriasRows = [];
        $recuperacionesParaGuardar = [];

        foreach ($materiasCurrent as $materia) {
            $materiaNew = $materiasNewGrade->firstWhere('materia_id', $materia->materia_id);
            if (! $materiaNew) {
                continue;
            }

            $competenciasOld = $materia->competencias->where('periodo_id', $periodo)->values();
            $competenciasNew = $materiaNew->competencias->where('periodo_id', $periodo)->values();
            $competenciasOldById = $competenciasOld->keyBy('id');
            $competenciasNewById = $competenciasNew->keyBy('id');
            $compMap = $this->mapCompetencias($competenciasOld, $competenciasNew);

            $notasMateriaMigradas = 0;
            $fullyRecalculable = true;

            // Verificar actividades con nota cuya competencia no pudo mapearse
            foreach ($materia->actividades as $actOld) {
                if ($actOld->notas->isNotEmpty() && ! isset($compMap[(int) $actOld->competencia_id])) {
                    $fullyRecalculable = false;
                }
            }

            foreach ($compMap as $oldCompId => $newCompId) {
                $oldComp = $competenciasOldById->get($oldCompId);
                $newComp = $competenciasNewById->get($newCompId);
                if ($oldComp && $newComp && (float) $oldComp->porcentaje !== (float) $newComp->porcentaje) {
                    $fullyRecalculable = false;
                }

                $oldActs = $materia->actividades->where('competencia_id', $oldCompId)->sortBy('id')->values();
                $newActs = $materiaNew->actividades->where('competencia_id', $newCompId)->sortBy('id')->values();
                $actMap = $this->mapActividades($oldActs, $newActs);

                foreach ($oldActs as $oldAct) {
                    $nota = $oldAct->notas->first();
                    if (! $nota) {
                        continue;
                    }

                    if (! isset($actMap[(int) $oldAct->id])) {
                        $fullyRecalculable = false;

                        continue;
                    }

                    $row = [
                        'estudiante_id' => (int) $usuarioId,
                        'actividad_id' => (int) $actMap[(int) $oldAct->id],
                        'valor' => $nota->valor,
                    ];
                    if ($nota->observacion !== null) {
                        $row['observacion'] = $nota->observacion;
                    }

                    $notasParaPersistir[] = $row;
                    $notasMateriaMigradas++;
                }
            }

            $nfcOldMateria = $notasCompetenciasPorMateria->get($materia->id, collect());
            foreach ($nfcOldMateria as $nfcOld) {
                if (! isset($compMap[(int) $nfcOld->competencia_id])) {
                    $fullyRecalculable = false;
                }
            }

            // Si no se pudieron mapear todas las actividades/competencias con igual porcentaje,
            // preservamos las notas finales del periodo para no perder calificaciones.
            if (! $fullyRecalculable || $notasMateriaMigradas === 0) {
                foreach ($nfcOldMateria as $nfcOld) {
                    $targetCompId = $compMap[(int) $nfcOld->competencia_id] ?? null;
                    if ($targetCompId === null) {
                        continue;
                    }

                    $targetComp = $competenciasNewById->get($targetCompId);
                    $notaFinalComp = $this->scaleNotaCompetencia(
                        (float) $nfcOld->nota_final,
                        (float) $nfcOld->competencia_porcentaje,
                        $targetComp ? (float) $targetComp->porcentaje : (float) $nfcOld->competencia_porcentaje,
                    );

                    $fallbackCompetenciasRows[] = [
                        'estudiante_id' => (int) $usuarioId,
                        'materia_id' => (int) $materiaNew->id,
                        'competencia_id' => (int) $targetCompId,
                        'nota_final' => $notaFinalComp,
                    ];
                }

                $notaMateriaOld = $materia->notasMateria->first();
                if ($notaMateriaOld !== null) {
                    $fallbackMateriasRows[] = [
                        'estudiante_id' => (int) $usuarioId,
                        'materia_id' => (int) $materiaNew->id,
                        'periodo_id' => (int) $periodo,
                        'nota_final' => $notaMateriaOld->nota_final,
                    ];
                }
            }

            $recuperacionOld = $materia->recuperaciones->first();
            if ($recuperacionOld !== null) {
                $recuperacionesParaGuardar[] = [
                    'estudiante_id' => (int) $usuarioId,
                    'materia_id' => (int) $materiaNew->id,
                    'periodo_id' => (int) $periodo,
                    'nota_final' => $recuperacionOld->nota_final,
                ];
            }
        }

        DB::transaction(function () use (
            $notasParaPersistir,
            $fallbackCompetenciasRows,
            $fallbackMateriasRows,
            $recuperacionesParaGuardar,
            $usuarioId,
            $nuevoGrado,
            $nuevoCurso,
        ): void {
            if ($notasParaPersistir !== []) {
                NotaFinalService::persistNotasBatch(
                    NotaFinalService::normalizeNotasBatch($notasParaPersistir),
                );
            }

            $this->upsertCompetenciasFinales($fallbackCompetenciasRows);
            $this->upsertMateriasFinales($fallbackMateriasRows);
            $this->upsertRecuperaciones($recuperacionesParaGuardar);

            $this->changeGrade($usuarioId, $nuevoGrado, $nuevoCurso);
        });
    }

    public function changeGradeUserAllPeriods($usuarioId, $gradoActual, $cursoActual, $nuevoGrado, $nuevoCurso, $periodo)
    {
        $materiasNewGrade = Materia::with([
            'competencias' => function ($query) use ($periodo) {
                $query->where('competencias.periodo_id', '<', $periodo);
            },
            'actividades' => function ($query) use ($periodo) {
                $query->where('periodo_id', '<', $periodo);
            },
        ])->where('grado_id', $nuevoGrado)->where('grupo_id', $nuevoCurso)->get();

        $materiasCurrent = Materia::with([
            'competencias' => function ($query) use ($periodo) {
                $query->where('competencias.periodo_id', '<', $periodo);
            },
            'actividades' => function ($query) use ($periodo, $usuarioId) {
                $query->with(['notas' => function ($query) use ($usuarioId) {
                    $query->where('estudiante_id', $usuarioId);
                }])->where('periodo_id', '<', $periodo);
            },
        ])->where('grado_id', $gradoActual)->where('grupo_id', $cursoActual)->get();

        $oldMateriaIds = $materiasCurrent->pluck('id')->all();
        if ($oldMateriaIds === []) {
            return;
        }

        $nfcPorMateria = DB::table('notas_finales_competencias')
            ->join('competencias', 'competencias.id', '=', 'notas_finales_competencias.competencia_id')
            ->where('notas_finales_competencias.estudiante_id', $usuarioId)
            ->whereIn('notas_finales_competencias.materia_id', $oldMateriaIds)
            ->where('competencias.periodo_id', '<', $periodo)
            ->select(
                'notas_finales_competencias.materia_id',
                'notas_finales_competencias.competencia_id',
                'notas_finales_competencias.nota_final',
                'competencias.periodo_id as competencia_periodo_id',
                'competencias.porcentaje as competencia_porcentaje',
            )
            ->get()
            ->groupBy('materia_id');

        $nfmPorMateria = DB::table('notas_finales_materias')
            ->where('estudiante_id', $usuarioId)
            ->whereIn('materia_id', $oldMateriaIds)
            ->where('periodo_id', '<', $periodo)
            ->get()
            ->groupBy('materia_id');

        $recuperacionesPorMateria = DB::table('notas_recuperaciones')
            ->where('estudiante_id', $usuarioId)
            ->whereIn('materia_id', $oldMateriaIds)
            ->where('periodo_id', '<', $periodo)
            ->get()
            ->groupBy('materia_id');

        $notasActividadesRows = [];
        $competenciasFinalesRows = [];
        $materiasFinalesRows = [];
        $recuperacionesRows = [];

        foreach ($materiasCurrent as $materia) {
            $materiaNew = $materiasNewGrade->firstWhere('materia_id', $materia->materia_id);
            if (! $materiaNew) {
                continue;
            }

            $oldCompsByPeriodo = $materia->competencias->groupBy('periodo_id');
            $newCompsByPeriodo = $materiaNew->competencias->groupBy('periodo_id');
            $oldActsByPeriodo = $materia->actividades->groupBy('periodo_id');
            $newActsByPeriodo = $materiaNew->actividades->groupBy('periodo_id');
            $nfcByPeriodo = $nfcPorMateria->get($materia->id, collect())->groupBy('competencia_periodo_id');

            $periodos = collect()
                ->merge($oldCompsByPeriodo->keys())
                ->merge($oldActsByPeriodo->keys())
                ->merge($nfcByPeriodo->keys())
                ->unique()
                ->sort()
                ->values();

            foreach ($periodos as $pastPeriodo) {
                $compsOldP = $oldCompsByPeriodo->get($pastPeriodo, collect())->values();
                $compsNewP = $newCompsByPeriodo->get($pastPeriodo, collect())->values();
                $compsNewById = $compsNewP->keyBy('id');
                $compMap = $this->mapCompetencias($compsOldP, $compsNewP);

                $actsOldP = $oldActsByPeriodo->get($pastPeriodo, collect());
                $actsNewP = $newActsByPeriodo->get($pastPeriodo, collect());

                foreach ($compMap as $oldCompId => $newCompId) {
                    $oldActs = $actsOldP->where('competencia_id', $oldCompId)->sortBy('id')->values();
                    $newActs = $actsNewP->where('competencia_id', $newCompId)->sortBy('id')->values();
                    $actMap = $this->mapActividades($oldActs, $newActs);

                    foreach ($oldActs as $oldAct) {
                        $nota = $oldAct->notas->first();
                        if (! $nota || ! isset($actMap[(int) $oldAct->id])) {
                            continue;
                        }

                        $row = [
                            'estudiante_id' => (int) $usuarioId,
                            'actividad_id' => (int) $actMap[(int) $oldAct->id],
                            'valor' => $nota->valor,
                        ];
                        if ($nota->observacion !== null) {
                            $row['observacion'] = $nota->observacion;
                        }

                        $notasActividadesRows[] = $row;
                    }
                }

                foreach ($nfcByPeriodo->get($pastPeriodo, collect()) as $nfcOld) {
                    $targetCompId = $compMap[(int) $nfcOld->competencia_id] ?? null;
                    if ($targetCompId === null) {
                        continue;
                    }

                    $targetComp = $compsNewById->get($targetCompId);
                    $notaFinalComp = $this->scaleNotaCompetencia(
                        (float) $nfcOld->nota_final,
                        (float) $nfcOld->competencia_porcentaje,
                        $targetComp ? (float) $targetComp->porcentaje : (float) $nfcOld->competencia_porcentaje,
                    );

                    $competenciasFinalesRows[] = [
                        'estudiante_id' => (int) $usuarioId,
                        'materia_id' => (int) $materiaNew->id,
                        'competencia_id' => (int) $targetCompId,
                        'nota_final' => $notaFinalComp,
                    ];
                }
            }

            foreach ($nfmPorMateria->get($materia->id, collect()) as $nfmOld) {
                $materiasFinalesRows[] = [
                    'estudiante_id' => (int) $usuarioId,
                    'materia_id' => (int) $materiaNew->id,
                    'periodo_id' => (int) $nfmOld->periodo_id,
                    'nota_final' => $nfmOld->nota_final,
                ];
            }

            foreach ($recuperacionesPorMateria->get($materia->id, collect()) as $recOld) {
                $recuperacionesRows[] = [
                    'estudiante_id' => (int) $usuarioId,
                    'materia_id' => (int) $materiaNew->id,
                    'periodo_id' => (int) $recOld->periodo_id,
                    'nota_final' => $recOld->nota_final,
                ];
            }
        }

        DB::transaction(function () use (
            $notasActividadesRows,
            $competenciasFinalesRows,
            $materiasFinalesRows,
            $recuperacionesRows,
        ): void {
            if ($notasActividadesRows !== []) {
                $this->upsertNotasRaw(NotaFinalService::normalizeNotasBatch($notasActividadesRows));
            }

            $this->upsertCompetenciasFinales($competenciasFinalesRows);
            $this->upsertMateriasFinales($materiasFinalesRows);
            $this->upsertRecuperaciones($recuperacionesRows);
        });
    }

    /**
     * Migra notas equivalentes y promueve al estudiante a un grado diferente de forma atómica.
     *
     * Persiste el lote completo mediante `NotaFinalService::persistNotasBatch()` (sin depender de
     * controladores HTTP ni de sesión autenticada) junto con `changeGrade()` dentro de una única
     * transacción, recalculando notas finales una sola vez por promoción.
     */
    public function changeGradePromotedUser($usuarioId, $materiasNew, $materiasCurrent, $periodo, $nuevoGrado, $nuevoCurso)
    {
        $notasPromovidas = [];

        $materiasNew->each(function ($materiaNew) use ($periodo, $materiasCurrent, &$notasPromovidas) {
            $materia = $materiasCurrent->firstWhere('materia_id', $materiaNew->materia_id);
            if (! $materia) {
                return;
            }

            $competenciasOld = $materia->competencias->where('periodo_id', $periodo)->values();
            $competenciasNew = $materiaNew->competencias->where('periodo_id', $periodo)->values();
            if ($competenciasOld->count() !== $competenciasNew->count()) {
                return;
            }

            $compMap = $this->mapCompetencias($competenciasOld, $competenciasNew);

            foreach ($compMap as $oldCompId => $newCompId) {
                $actividadesOld = $materia->actividades->where('competencia_id', $oldCompId)->sortBy('id')->values();
                $actividadesNew = $materiaNew->actividades->where('competencia_id', $newCompId)->sortBy('id')->values();

                if ($actividadesOld->count() !== $actividadesNew->count()) {
                    continue;
                }

                $actMap = $this->mapActividades($actividadesOld, $actividadesNew);
                foreach ($actividadesOld as $oldAct) {
                    $nota = $oldAct->notas->first();
                    if (! $nota || ! isset($actMap[(int) $oldAct->id])) {
                        continue;
                    }

                    $row = [
                        'actividad_id' => (int) $actMap[(int) $oldAct->id],
                        'estudiante_id' => (int) $nota->estudiante_id,
                        'valor' => $nota->valor,
                    ];
                    if ($nota->observacion !== null) {
                        $row['observacion'] = $nota->observacion;
                    }

                    $notasPromovidas[] = $row;
                }
            }
        });

        DB::transaction(function () use ($notasPromovidas, $usuarioId, $nuevoGrado, $nuevoCurso): void {
            if ($notasPromovidas !== []) {
                NotaFinalService::persistNotasBatch(
                    NotaFinalService::normalizeNotasBatch($notasPromovidas),
                );
            }

            $this->changeGrade($usuarioId, $nuevoGrado, $nuevoCurso);
        });
    }

    /**
     * Mapea competencias 1 a 1 del grupo/grado origen al destino sin reutilizar destinos:
     * 1) Mismo ID de competencia.
     * 2) Mismo nombre normalizado (priorizando igual porcentaje).
     * 3) Orden posicional por ID (priorizando igual porcentaje).
     *
     * @return array<int, int>
     */
    private function mapCompetencias(Collection $competenciasOld, Collection $competenciasNew): array
    {
        $oldSorted = $competenciasOld->sortBy('id')->values();
        $newSorted = $competenciasNew->sortBy('id')->values();

        if ($oldSorted->isEmpty() || $newSorted->isEmpty()) {
            return [];
        }

        $map = [];
        $usedNewIds = [];
        $newById = $newSorted->keyBy('id');

        // Paso 1: coincidencia exacta por ID
        foreach ($oldSorted as $oldComp) {
            $oldId = (int) $oldComp->id;
            if ($newById->has($oldId) && ! isset($usedNewIds[$oldId])) {
                $map[$oldId] = $oldId;
                $usedNewIds[$oldId] = true;
            }
        }

        // Paso 2: coincidencia por nombre normalizado (preferir mismo porcentaje)
        foreach ($oldSorted as $oldComp) {
            $oldId = (int) $oldComp->id;
            if (isset($map[$oldId])) {
                continue;
            }

            $oldLabel = $this->normalizeLabel((string) ($oldComp->nombre ?? ''));
            if ($oldLabel === '') {
                continue;
            }

            $matched = $newSorted->first(function ($newComp) use ($usedNewIds, $oldLabel, $oldComp) {
                $newId = (int) $newComp->id;

                return ! isset($usedNewIds[$newId])
                    && $this->normalizeLabel((string) ($newComp->nombre ?? '')) === $oldLabel
                    && (float) ($newComp->porcentaje ?? 0) === (float) ($oldComp->porcentaje ?? 0);
            });

            if (! $matched) {
                $matched = $newSorted->first(function ($newComp) use ($usedNewIds, $oldLabel) {
                    $newId = (int) $newComp->id;

                    return ! isset($usedNewIds[$newId])
                        && $this->normalizeLabel((string) ($newComp->nombre ?? '')) === $oldLabel;
                });
            }

            if ($matched) {
                $newId = (int) $matched->id;
                $map[$oldId] = $newId;
                $usedNewIds[$newId] = true;
            }
        }

        // Paso 3: fallback posicional por orden de ID (preferir mismo porcentaje)
        foreach ($oldSorted as $oldComp) {
            $oldId = (int) $oldComp->id;
            if (isset($map[$oldId])) {
                continue;
            }

            $matched = $newSorted->first(function ($newComp) use ($usedNewIds, $oldComp) {
                $newId = (int) $newComp->id;

                return ! isset($usedNewIds[$newId])
                    && (float) ($newComp->porcentaje ?? 0) === (float) ($oldComp->porcentaje ?? 0);
            });

            if (! $matched) {
                $matched = $newSorted->first(fn ($newComp) => ! isset($usedNewIds[(int) $newComp->id]));
            }

            if ($matched) {
                $newId = (int) $matched->id;
                $map[$oldId] = $newId;
                $usedNewIds[$newId] = true;
            }
        }

        return $map;
    }

    /**
     * Mapea actividades 1 a 1 dentro de una pareja de competencias sin sobrescribir destinos repetidos:
     * 1) Coincidencia exacta de nombre sobre destinos no usados (soporta nombres duplicados 1 a 1).
     * 2) Coincidencia por nombre normalizado (espacios, mayúsculas, tildes y puntuación final).
     * 3) Fallback posicional por orden de ID sobre destinos no usados.
     *
     * @return array<int, int>
     */
    private function mapActividades(Collection $actividadesOld, Collection $actividadesNew): array
    {
        $oldSorted = $actividadesOld->sortBy('id')->values();
        $newSorted = $actividadesNew->sortBy('id')->values();

        if ($oldSorted->isEmpty() || $newSorted->isEmpty()) {
            return [];
        }

        $map = [];
        $usedNewIds = [];

        // Paso 1: coincidencia exacta de nombre sobre actividades destino no asignadas
        foreach ($oldSorted as $oldAct) {
            $oldId = (int) $oldAct->id;
            $matched = $newSorted->first(function ($newAct) use ($usedNewIds, $oldAct) {
                $newId = (int) $newAct->id;

                return ! isset($usedNewIds[$newId])
                    && (string) $newAct->nombre === (string) $oldAct->nombre;
            });

            if ($matched) {
                $newId = (int) $matched->id;
                $map[$oldId] = $newId;
                $usedNewIds[$newId] = true;
            }
        }

        // Paso 2: coincidencia por nombre normalizado
        foreach ($oldSorted as $oldAct) {
            $oldId = (int) $oldAct->id;
            if (isset($map[$oldId])) {
                continue;
            }

            $oldLabel = $this->normalizeLabel((string) ($oldAct->nombre ?? ''));
            if ($oldLabel === '') {
                continue;
            }

            $matched = $newSorted->first(function ($newAct) use ($usedNewIds, $oldLabel) {
                $newId = (int) $newAct->id;

                return ! isset($usedNewIds[$newId])
                    && $this->normalizeLabel((string) ($newAct->nombre ?? '')) === $oldLabel;
            });

            if ($matched) {
                $newId = (int) $matched->id;
                $map[$oldId] = $newId;
                $usedNewIds[$newId] = true;
            }
        }

        // Paso 3: fallback posicional sobre destinos restantes
        $sameCount = $oldSorted->count() === $newSorted->count();
        foreach ($oldSorted as $index => $oldAct) {
            $oldId = (int) $oldAct->id;
            if (isset($map[$oldId])) {
                continue;
            }

            $matched = null;
            if ($sameCount) {
                $candidate = $newSorted->get($index);
                if ($candidate && ! isset($usedNewIds[(int) $candidate->id])) {
                    $matched = $candidate;
                }
            }

            if (! $matched) {
                $matched = $newSorted->first(fn ($newAct) => ! isset($usedNewIds[(int) $newAct->id]));
            }

            if ($matched) {
                $newId = (int) $matched->id;
                $map[$oldId] = $newId;
                $usedNewIds[$newId] = true;
            }
        }

        return $map;
    }

    private function normalizeLabel(string $label): string
    {
        $ascii = Str::lower(Str::ascii(trim($label)));
        $collapsed = preg_replace('/\s+/', ' ', $ascii) ?? $ascii;

        return rtrim($collapsed, ' .,:;');
    }

    private function scaleNotaCompetencia(float $notaFinal, float $oldPorcentaje, float $newPorcentaje): float
    {
        if ($oldPorcentaje <= 0.0 || $oldPorcentaje === $newPorcentaje) {
            return $notaFinal;
        }

        return round(($notaFinal / $oldPorcentaje) * $newPorcentaje, 2);
    }

    /**
     * Persiste únicamente filas en `notas` sin recalcular notas finales (para períodos históricos).
     *
     * @param  array<int, array{estudiante_id: int, actividad_id: int, valor: int|float|string, has_observacion?: bool, observacion?: ?string}>  $notasRows
     */
    private function upsertNotasRaw(array $notasRows): void
    {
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

        foreach (array_chunk($rowsConObservacion, self::UPSERT_CHUNK_SIZE) as $chunk) {
            DB::table('notas')->upsert(
                $chunk,
                ['estudiante_id', 'actividad_id'],
                ['valor', 'observacion'],
            );
        }

        foreach (array_chunk($rowsSinObservacion, self::UPSERT_CHUNK_SIZE) as $chunk) {
            DB::table('notas')->upsert(
                $chunk,
                ['estudiante_id', 'actividad_id'],
                ['valor'],
            );
        }
    }

    /**
     * @param  array<int, array{estudiante_id: int, materia_id: int, competencia_id: int, nota_final: float|int|string}>  $rows
     */
    private function upsertCompetenciasFinales(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $dedup = [];
        foreach ($rows as $row) {
            $key = "{$row['estudiante_id']}:{$row['materia_id']}:{$row['competencia_id']}";
            $dedup[$key] = $row;
        }

        $sorted = array_values($dedup);
        usort($sorted, static function (array $a, array $b): int {
            return ($a['estudiante_id'] <=> $b['estudiante_id'])
                ?: ($a['materia_id'] <=> $b['materia_id'])
                ?: ($a['competencia_id'] <=> $b['competencia_id']);
        });

        foreach (array_chunk($sorted, self::UPSERT_CHUNK_SIZE) as $chunk) {
            DB::table('notas_finales_competencias')->upsert(
                $chunk,
                ['estudiante_id', 'materia_id', 'competencia_id'],
                ['nota_final'],
            );
        }
    }

    /**
     * @param  array<int, array{estudiante_id: int, materia_id: int, periodo_id: int, nota_final: float|int|string}>  $rows
     */
    private function upsertMateriasFinales(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $dedup = [];
        foreach ($rows as $row) {
            $key = "{$row['estudiante_id']}:{$row['materia_id']}:{$row['periodo_id']}";
            $dedup[$key] = $row;
        }

        $sorted = array_values($dedup);
        usort($sorted, static function (array $a, array $b): int {
            return ($a['estudiante_id'] <=> $b['estudiante_id'])
                ?: ($a['materia_id'] <=> $b['materia_id'])
                ?: ($a['periodo_id'] <=> $b['periodo_id']);
        });

        foreach (array_chunk($sorted, self::UPSERT_CHUNK_SIZE) as $chunk) {
            DB::table('notas_finales_materias')->upsert(
                $chunk,
                ['estudiante_id', 'materia_id', 'periodo_id'],
                ['nota_final'],
            );
        }
    }

    /**
     * @param  array<int, array{estudiante_id: int, materia_id: int, periodo_id: int, nota_final: float|int|string}>  $rows
     */
    private function upsertRecuperaciones(array $rows): void
    {
        foreach ($rows as $row) {
            NotaRecuperacion::updateOrCreate(
                [
                    'estudiante_id' => $row['estudiante_id'],
                    'materia_id' => $row['materia_id'],
                    'periodo_id' => $row['periodo_id'],
                ],
                [
                    'nota_final' => $row['nota_final'],
                ],
            );
        }
    }

    private function changeGrade($usuarioId, $nuevoGrado, $nuevoCurso)
    {
        UsuarioGrado::where('usuario_id', $usuarioId)->update([
            'grado_id' => $nuevoGrado,
            'grupo_id' => $nuevoCurso,
        ]);
    }
}
