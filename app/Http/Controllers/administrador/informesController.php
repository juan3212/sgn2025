<?php

namespace App\Http\Controllers\administrador;

use App\Http\Controllers\Controller;
use App\Models\Materia;
use App\Models\NotaFinalMateria;
use App\Models\NotaRecuperacion;
use App\Models\Periodo;
use App\Models\Usuario;
use App\Services\ImportExportQueueService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class informesController extends Controller
{
    //
    public $grado;

    public $grupo;

    public $materia;

    public $periodoId;

    public $tipoInformeAllowed = ['reprobados', 'materias'];

    public $materiasParaInforme = 1; // cantidad de materias perdidas con las que reprueba o genera informe

    public function generarInforme($grado = null, $grupo = null, $materia = null, $periodoId = null, $tipoInforme = 'reprobados', $incluirPeriodoActual = true)
    {
        $this->grado = $grado;
        $this->grupo = $grupo;
        $this->materia = $materia;
        $this->periodoId = $periodoId;

        if ($tipoInforme == 'reprobados') {
            $this->materiasParaInforme = 3;
        }

        // 1. Obtener el Periodo (1 Consulta)
        if (! $this->periodoId) {
            $periodo = Periodo::where('fecha_fin', '>', now())->first();
            if ($periodo) {
                $periodoId = $incluirPeriodoActual ? $periodo->id : ($periodo->id - 1);
            } else {
                $periodo = Periodo::orderBy('id', 'desc')->first();
                $periodoId = $periodo ? ($incluirPeriodoActual ? $periodo->id : ($periodo->id - 1)) : null;
            }
        }

        // Manejar si no hay periodo activo
        if (! $periodoId || $periodoId <= 0) {
            return [];
        }

        $estudiantes = Usuario::select(
            'usuarios.id', 'usuarios.nombre', 'usuarios.apellido',
            'grados.id as gradoID', 'grados.grado',
            'grupos.id as grupoID', 'grupos.grupo'
        )
            ->join('model_has_roles', 'model_has_roles.model_id', '=', 'usuarios.id')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->join('usuario_grado', 'usuario_grado.usuario_id', '=', 'usuarios.id') // ASUNCIÓN
            ->join('grados', 'usuario_grado.grado_id', '=', 'grados.id')
            ->join('grupos', 'usuario_grado.grupo_id', '=', 'grupos.id')
            ->where('roles.name', 'estudiante')
            ->where(function ($query) {
                if ($this->grado) {
                    $query->where('grados.id', $this->grado);
                }
                if ($this->grupo) {
                    $query->where('grupos.id', $this->grupo);
                }
            })
            ->get();

        // 3. Obtener TODAS las materias que coincidan con el filtro
        $materiasColeccion = Materia::select('materias.id', 'base_materia.nombre_materia', 'materias.grado_id', 'materias.grupo_id')
            ->join('base_materia', 'base_materia.id', '=', 'materias.materia_id')
            ->where(function ($query) {
                if ($this->grado) {
                    $query->where('materias.grado_id', $this->grado);
                }
                if ($this->grupo) {
                    $query->where('materias.grupo_id', $this->grupo);
                }
                if ($this->materia) {
                    $query->where('base_materia.id', $this->materia);
                }
            })
            ->get();

        // Obtener las IDs de las materias para el filtro
        $materiaIds = $materiasColeccion->pluck('id')->toArray();

        // Si no hay materias o no hay estudiantes, retornamos vacío
        if (empty($materiaIds) || $estudiantes->isEmpty()) {
            return [];
        }

        // Agrupar materias por "gradoID-grupoID" para búsqueda rápida por estudiante
        $materiasPorGradoGrupo = $materiasColeccion->groupBy(function ($materia) {
            return $materia->grado_id.'-'.$materia->grupo_id;
        });

        // 4. Obtener TODAS las notas finales
        //    Agrupadas por estudiante y luego por materia para búsqueda rápida
        $notasFinales = NotaFinalMateria::select('nota_final', 'periodo_id', 'materia_id', 'estudiante_id')
            ->where(function ($query) use ($periodoId) {
                if (! $this->periodoId) {
                    $query->where('periodo_id', '<=', $periodoId);
                } else {
                    $query->where('periodo_id', '=', $this->periodoId);
                }
            })
            ->whereIn('materia_id', $materiaIds)
            ->get()
            ->groupBy('estudiante_id') // Agrupa por estudiante
            ->map(function ($notasEstudiante) {
                return $notasEstudiante->groupBy('materia_id'); // Luego agrupa por materia
            });

        // 5. Obtener TODAS las notas de recuperación
        //    Agrupadas por estudiante, materia y finalmente por periodo_id
        $notasRecuperacion = NotaRecuperacion::select('nota_final', 'periodo_id', 'materia_id', 'estudiante_id')
            ->whereIn('materia_id', $materiaIds)
            ->get()
            ->groupBy('estudiante_id') // Agrupa por estudiante
            ->map(function ($notasEstudiante) {
                return $notasEstudiante->groupBy('materia_id') // Luego por materia
                    ->map(function ($notasMateria) {
                        return $notasMateria->keyBy('periodo_id'); // Clave por periodo para lookup O(1)
                    });
            });

        $informe = [];

        // Bucle 1: Iterar sobre los estudiantes
        foreach ($estudiantes as $estudiante) {
            $materiasPerdidas = [];

            // Obtener las materias del estudiante desde la colección
            $key = $estudiante->gradoID.'-'.$estudiante->grupoID;
            $materiasEstudiante = $materiasPorGradoGrupo->get($key, collect());

            // Obtener todas las notas de este estudiante (búsqueda en memoria)
            $notasPorMateria = $notasFinales->get($estudiante->id, collect());
            $recuperacionesPorMateria = $notasRecuperacion->get($estudiante->id, collect());

            // Bucle 2: Iterar sobre las materias
            foreach ($materiasEstudiante as $materia) {

                // Obtener notas de esta materia (búsqueda en memoria)
                $notas = $notasPorMateria->get($materia->id, collect())->sortBy('periodo_id');

                // Obtener recuperaciones (búsqueda en memoria)
                $recuperacion = $recuperacionesPorMateria->get($materia->id, collect());

                if ($notas->isEmpty()) {
                    continue; // No hay notas para esta materia
                }

                // --- Lógica de 'promedioFinal' integrada ---
                // lo cual es un error. Esta versión usa los números reales y formatea solo el resultado final.
                $sumaPromedio = 0;

                foreach ($notas as $nota) {
                    $notaRecuperacion = $recuperacion->get($nota->periodo_id); // Búsqueda O(1)

                    $notaFinalPeriodo = $nota->nota_final; // Es un número (float/int)

                    if ($notaRecuperacion) {
                        $sumaPromedio += max($notaFinalPeriodo, $notaRecuperacion->nota_final);
                    } else {
                        $sumaPromedio += $notaFinalPeriodo;
                    }
                }

                $promedioFinal = 0;
                if ($sumaPromedio > 0) {
                    $promedioFinal = $sumaPromedio / $notas->count();
                }
                // --- Fin de 'promedioFinal' ---

                if ($promedioFinal < 6) {
                    $materiasPerdidas[] = [
                        'materia' => $materia->nombre_materia,
                        'promedio' => round($promedioFinal, 2), // Redondeamos el promedio final
                    ];
                }
            }

            if (count($materiasPerdidas) >= $this->materiasParaInforme) {
                $informe[] = [
                    'estudiante' => $estudiante->nombre.' '.$estudiante->apellido,
                    'cantidad materias perdidas' => count($materiasPerdidas),
                    'grado' => $estudiante->grado, // Ya tenemos este dato, no más consultas
                    'grupo' => $estudiante->grupo, // Ya tenemos este dato, no más consultas
                    'materias' => $materiasPerdidas,
                ];
            }
        }

        // 6. Retornar la vista (Total de 5 consultas)
        return $informe;
    }

    public function informeFacturacionElectronica()
    {
        $resultados = $this->getFacturacionQuery()->get();

        return datatables()->of($resultados)->make(true);
    }

    private function getFacturacionQuery()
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
            ->select('info.estudiante_id', 'info.updated_at as fecha_facturacion', 'fact.*',
                'usuarios.nombre as nombre_acudiente', 'usuarios.apellido as apellido_acudiente', 'usuarios.nuip as nuip_acudiente',
                'estudiantes.*', 'usuario_grado.*', 'grados.*', 'contacto.*')
            ->orderBy('info.estudiante_id');
    }

    public function exportarFacturacion()
    {
        $result = app(ImportExportQueueService::class)->encolarExportacion(
            ImportExportQueueService::EXPORT_FACTURACION,
            [],
            'xlsx',
            requestedBy: auth()->id(),
        );

        if (request()->expectsJson()) {
            return response()->json([
                'queued' => true,
                'path' => $result['path'],
                'message' => 'Exportación de facturación electrónica encolada correctamente.',
            ], 202);
        }

        return redirect()
            ->back()
            ->with('success', 'Exportación de facturación electrónica encolada correctamente.');
    }

    public function exportarInforme(Request $request, $grado = null, $grupo = null, $materia = null, $periodoId = null)
    {
        $formato = strtolower((string) $request->query('formato', 'xlsx')) === 'csv' ? 'csv' : 'xlsx';

        $result = app(ImportExportQueueService::class)->encolarExportacion(
            ImportExportQueueService::EXPORT_INFORME_MATERIAS,
            [
                'grado' => $grado,
                'grupo' => $grupo,
                'materia' => $materia,
                'periodo_id' => $periodoId,
                'tipo_informe' => 'materia',
                'incluir_periodo_actual' => true,
            ],
            $formato,
            requestedBy: auth()->id(),
        );

        if ($request->expectsJson()) {
            return response()->json([
                'queued' => true,
                'path' => $result['path'],
                'message' => 'Exportación del informe encolada correctamente.',
            ], 202);
        }

        return redirect()
            ->back()
            ->with('success', 'Exportación del informe encolada correctamente.');
    }
}
