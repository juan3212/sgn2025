<?php

namespace App\Services;

use App\Models\Materia;
use App\Models\NotaFinalMateria;
use App\Models\NotaRecuperacion;
use App\Models\Periodo;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class ExportDataService
{
    public const ROLE_ESTUDIANTE_ID = 2;

    /**
     * Build the base/filtered query for users DataTable and Excel export.
     *
     * @param  array<string, mixed>  $filters
     */
    public function buildUsuariosQuery(array $filters = []): EloquentBuilder
    {
        $query = Usuario::withoutGlobalScope('usuarioRetirado')
            ->select(
                'usuarios.id as id',
                'usuarios.nombre as nombre',
                'usuarios.apellido as apellido',
                'usuarios.nuip as nuip',
                'usuarios.correo as correo',
                'grados.grado as grado',
                'grupos.grupo as grupo',
                'roles.name as role',
            )
            ->leftJoin('usuario_grado', 'usuario_grado.usuario_id', '=', 'usuarios.id')
            ->leftJoin('grados', 'grados.id', '=', 'usuario_grado.grado_id')
            ->leftJoin('grupos', 'grupos.id', '=', 'usuario_grado.grupo_id')
            ->leftJoin('model_has_roles', 'model_has_roles.model_id', '=', 'usuarios.id')
            ->leftJoin('roles', 'roles.id', '=', 'model_has_roles.role_id');

        if (! empty($filters['grado'])) {
            $query->where('grados.id', $filters['grado']);
        }

        if (! empty($filters['grupo'])) {
            $query->where('grupos.id', $filters['grupo']);
        }

        if (! empty($filters['solo_estudiantes'])) {
            $query->where('roles.id', self::ROLE_ESTUDIANTE_ID);
        } elseif (! empty($filters['role'])) {
            $query->where('roles.id', $filters['role']);
        }

        return $query;
    }

    /**
     * Build the electronic billing query shared by DataTable and Excel export.
     */
    public function buildFacturacionQuery(): QueryBuilder
    {
        return DB::table('matricula_completada_info as info')
            ->join('usuario_facturacion as fact', 'fact.estudiante_id', '=', 'info.estudiante_id')
            ->join('usuarios', 'usuarios.id', '=', 'fact.acudiente_id')
            ->join('usuarios as estudiantes', 'estudiantes.id', '=', 'fact.estudiante_id')
            ->join('usuario_grado', 'usuario_grado.usuario_id', '=', 'estudiantes.id')
            ->join('grados', 'grados.id', '=', DB::raw('(usuario_grado.grado_id)+1'))
            ->leftJoin('usuario_contacto as contacto', function ($join) {
                $join->on('contacto.id', '=', DB::raw('(SELECT id FROM usuario_contacto WHERE usuario_id = usuarios.id ORDER BY id ASC LIMIT 1)'));
            })
            ->select(
                'info.estudiante_id',
                'info.updated_at as fecha_facturacion',
                'fact.*',
                'usuarios.nombre as nombre_acudiente',
                'usuarios.apellido as apellido_acudiente',
                'usuarios.nuip as nuip_acudiente',
                'estudiantes.*',
                'usuario_grado.*',
                'grados.*',
                'contacto.*'
            )
            ->orderBy('info.estudiante_id');
    }

    /**
     * Generate the failing subjects report shared by informesController and queued exports.
     *
     * @return array<int, array<string, mixed>>
     */
    public function generarInformeMaterias(
        $grado = null,
        $grupo = null,
        $materia = null,
        $periodoId = null,
        string $tipoInforme = 'reprobados',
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
