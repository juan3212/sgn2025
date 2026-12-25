<?php

namespace App\Http\Controllers\administrador;

use App\Exports\FacturacionExport;
use App\Exports\InformeMateriasReprobadasExport;
use App\Http\Controllers\Controller;
use App\Services\ExportDataService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class informesController extends Controller
{
    //
    public $grado;
    public $grupo;
    public $materia;
    public $periodoId;
    public $tipoInformeAllowed = ['reprobados', 'materias'];
    public $materiasParaInforme = 1; //cantidad de materias perdidas con las que reprueba o genera informe

    public function generarInforme($grado = null, $grupo = null, $materia = null, $periodoId = null, $tipoInforme = 'reprobados', $incluirPeriodoActual = true)
    {
        $this->grado = $grado;
        $this->grupo = $grupo;
        $this->materia = $materia;
        $this->periodoId = $periodoId;

        if ($tipoInforme == 'reprobados') {
            $this->materiasParaInforme = 3;
        }

        return app(ExportDataService::class)->generarInformeMaterias(
            $grado,
            $grupo,
            $materia,
            $periodoId,
            (string) $tipoInforme,
            (bool) $incluirPeriodoActual,
        );
    }

    public function informeFacturacionElectronica(){
        $resultados = $this->getFacturacionQuery()->get();
        return datatables()->of($resultados)->make(true);
    }

    private function getFacturacionQuery()
    {
        return app(ExportDataService::class)->buildFacturacionQuery();
    }

    public function exportarFacturacion()
    {
        $query = $this->getFacturacionQuery();
        return Excel::download(new FacturacionExport($query), 'facturacion_electronica.xlsx');
    }

    public function exportarInforme(Request $request, $grado = null, $grupo = null, $materia = null, $periodoId = null)
    {
        $formato = strtolower($request->query('formato', 'xlsx'));
        $informe = $this->generarInforme($grado, $grupo, $materia, $periodoId, 'materia');

        if (empty($informe)) {
            return back()->with('error', 'No hay datos disponibles para exportar con los filtros seleccionados.');
        }

        $timestamp = date('Ymd_His');
        $writerType = $formato === 'csv' ? \Maatwebsite\Excel\Excel::CSV : \Maatwebsite\Excel\Excel::XLSX;
        $extension = $formato === 'csv' ? 'csv' : 'xlsx';

        return Excel::download(
            new InformeMateriasReprobadasExport($informe),
            "informe_materias_reprobadas_{$timestamp}.{$extension}",
            $writerType
        );
    }
}
