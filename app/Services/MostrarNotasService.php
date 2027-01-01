<?php

namespace App\Services;

use App\Models\NotaFinalCompetencia;
use App\Models\Competencia;
use App\Models\NotaFinalMateria;
use App\Models\Periodo;
use App\Services\getUserDataService;
use App\Services\CheckIsEvaluationService;

class MostrarNotasService
{
    public $getUserDataService;
    public $isAdmin;
    public $isTeacher;
    public $checkIsEvaluationService;
    public function __construct($forIndividual = true)
    {
        if ($forIndividual) {
            $this->getUserDataService = new getUserDataService;
            $userData = $this->getUserDataService->getUserDataFromAuth();
            $this->checkIsEvaluationService = new CheckIsEvaluationService;
            $this->isAdmin = $userData['isAdmin'];
            $this->isTeacher = $userData['isTeacher'];
        }
    }

    public function calcularPeriodo()
    {
        $periodo = Periodo::where('fecha_inicio', '<=', date('Y-m-d'))
            ->where('fecha_fin', '>=', date('Y-m-d'))
            ->first();

        if (! $periodo) {
            $periodo = Periodo::orderByDesc('fecha_fin')->first();
        }

        return $periodo?->id;
    }

    public function mostrarNotasCompetencia($estudianteId, $competenciaId, $materiaId)
    {
        if ($this->isAdmin || $this->isTeacher) {
            return 0;
        }

        $nota = NotaFinalCompetencia::select('nota_final', 'porcentaje')
            ->join('competencias', 'competencia_id', '=', 'competencias.id')
            ->where('competencia_id', $competenciaId)
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->first();
        if (! $nota || (float) $nota->porcentaje <= 0) {
            return 0;
        }
        $nota = $nota->nota_final / $nota->porcentaje * 100;

        return $nota;
    }

    public function mostrarNotasMateria($estudianteId, $materiaId, $periodoId = null, $withEvaluation = true)
    {
        $periodoId = $periodoId ?? $this->calcularPeriodo();
        if ($periodoId === null) {
            return 0;
        }

        $nota = NotaFinalMateria::select('nota_final')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->first();

        if (! $nota) {
            return 0;
        }

        if ($withEvaluation || $this->isAdmin || $this->isTeacher) {
            return $nota->nota_final ?? 0;
        }
        $evaluation = $this->getEvaluationCompetencia($estudianteId, $materiaId, $periodoId);

        return ($nota->nota_final - $evaluation) ?? 0;
    }

    private function getEvaluationCompetencia($estudianteId, $materiaId, $periodoId = null)
    {
        $periodoId = $periodoId ?? $this->calcularPeriodo();
        if ($periodoId === null) {
            return 0;
        }

        $competencias = Competencia::query();
        $competencias = $this->checkIsEvaluationService->filterEvaluationQuery($competencias)
            ->join('materia_has_competencia', 'id', '=', 'materia_has_competencia.competencia_id')
            ->where('materia_has_competencia.materia_id', $materiaId)
            ->get();

        if ($competencias->isEmpty()) {
            return 0;
        }
        $nota = 0;
        foreach ($competencias as $competencia) {
            $evaluationNota = NotaFinalCompetencia::where('estudiante_id', $estudianteId)
                ->join('competencias', 'competencias.id', '=', 'notas_finales_competencias.competencia_id')
                ->where('competencia_id', $competencia->id)
                ->where('materia_id', $materiaId)
                ->where('competencias.periodo_id', $periodoId)
                ->first();
            if ($evaluationNota && $evaluationNota->nota_final > 0) {
                $nota += $evaluationNota->nota_final;
            }
        }

        return $nota ?? 0;
    }
}
