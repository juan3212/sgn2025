<?php

namespace App\Http\Controllers\estudiantes;

use App\Http\Controllers\Controller;
use App\Models\ComentarioEstudiantePeriodo;
use App\Models\Periodo;
use App\Services\getUserDataService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;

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
        if ($schoolYear < date('Y')) {
            $periodo->id = 4;
        } elseif (date('n') >= '11') {
            $periodo->id += 0;
        } elseif (date('n') <= '4') {
            $periodo->id = 1;
        } else {
            $periodo->id -= 1;
        }

        switch (true) {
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
            if ($e->getCode() === '42S02') {
                return null;
            }

            throw $e;
        }
    }

    public function render($estudianteID = null)
    {
        $usuarioActual = Auth::user();
        if ($estudianteID == null) {
            $estudianteID = $usuarioActual->id;
        }
        if ($estudianteID != $usuarioActual->id && ! $usuarioActual->hasRole(['administrador', 'profesor', 'Super-Admin'])) {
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
