<?php

namespace App\Http\Controllers\estudiantes;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Services\getUserDataService;
use App\Models\Materia;
use App\Models\NotaFinalMateria;
use App\Models\NotaFinalCompetencia;
use App\Models\Periodo;
use Illuminate\Database\QueryException;
use App\Models\ComentarioEstudiantePeriodo;
class boletinesController extends Controller
{
    //
    public $estudianteID;
    public $user;
    public $date;
    public function getStudentData()
    {
        $user = new getUserDataService;
        $user = $user->getUserDataFromID($this->estudianteID);
        return $user;
    }

    public function getDate()
    {
        $date = date('d F Y');
        return $date;
    }

    public function getPeriodo()
    {
        $periodo = Periodo::where('fecha_fin', '>', now())
        ->first();
        $schoolYear = session()->get('school_year');
        if($schoolYear < date("Y")){
            $periodo->id = 4;
        }else if(date("n") >= "11"){
            $periodo->id += 0;
        }
        else if(date("n") <= "4"){
            $periodo->id = 1;
        }
        else{
            $periodo->id -= 1;
        }

        switch (true){
            case $periodo->id == 1:
                return ['id' => 1, 'nombre' => 'I'];
            case $periodo->id == 2:
                return ['id' => 2, 'nombre' => 'II'];
            case $periodo->id == 3:
                return ['id' => 3, 'nombre' => 'III'];
            case $periodo->id == 4:
                return ['id' => 4, 'nombre' => 'IV'];
            default:
                return ['id' => 1, 'nombre' => 'I'];
        }
    }

    private function getComments($periodo)
    {
        try {
            return ComentarioEstudiantePeriodo::select('comentario')
                ->where('estudiante_id', $this->estudianteID)
                ->where('periodo_id', $periodo)
                ->first();
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();

            // 42S02: MySQL/MariaDB, 42P01: PostgreSQL, HY000 "no such table": SQLite
            $isMissingTable = $sqlState === '42S02'
                || $sqlState === '42P01'
                || ($sqlState === 'HY000' && str_contains($e->getMessage(), 'no such table'));

            if ($isMissingTable) {
                return null;
            }

            throw $e;
        }
    }

    public function render($estudianteID = null)
    {
        $usuarioActual = Auth::user();
        if($estudianteID == null){
            $estudianteID = $usuarioActual->id;
        }
        if($estudianteID != $usuarioActual->id && !$usuarioActual->hasRole(['administrador', 'profesor', 'Super-Admin'])){
            return redirect()->route('dashboard-estudiantes');
        }
        $this->estudianteID = $estudianteID;
        $user = $this->getStudentData();
        $date = $this->getDate();
        $periodo = $this->getPeriodo();
        $comentario = $this->getComments($periodo['id']);
        return view('pages.estudiantes.boletines', [
            'user' => $user,
            'date' => $date,
            'estudianteID' => $estudianteID,
            'periodo' => $periodo['nombre'],
            'comentario' => $comentario,
            ]);
    }
}
