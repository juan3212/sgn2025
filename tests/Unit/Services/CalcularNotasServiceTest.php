<?php

namespace Tests\Unit\Services;

use App\Services\CalcularNotasService;
use DivisionByZeroError;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests de caracterización para CalcularNotasService sobre la BD configurada en .env.
 *
 * Requiere motor relacional con soporte transaccional y claves foráneas activas
 * (MySQL/InnoDB), ejecutándose dentro de DatabaseTransactions para revertir
 * todos los registros de prueba al finalizar cada test.
 */
class CalcularNotasServiceTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    private CalcularNotasService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CalcularNotasService();
    }

    public function test_promedio_notas_calcula_media_aritmetica_y_redondea_a_dos_decimales(): void
    {
        $this->assertSame(4.5, $this->service->promedioNotas([4.0, 5.0]));
        $this->assertSame(3.33, $this->service->promedioNotas([3.333, 3.333, 3.334]));
        $this->assertSame(4.13, $this->service->promedioNotas([4.126, 4.126]));
        $this->assertSame(4.56, $this->service->promedioNotas([4.555]));
        $this->assertSame(4.0, $this->service->promedioNotas([4, 4, 4]));
        $this->assertSame(0.0, $this->service->promedioNotas([0, 0]));
    }

    public function test_promedio_notas_lanza_division_by_zero_con_arreglo_vacio(): void
    {
        $this->expectException(DivisionByZeroError::class);

        $this->service->promedioNotas([]);
    }

    public function test_notas_actividad_retorna_cero_cuando_no_existe_nota(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);
        $actividadId = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        $resultado = $this->service->notasActividad([
            'actividad' => $actividadId,
            'estudiante' => $estudianteId,
        ]);

        $this->assertSame(0, $resultado);
    }

    public function test_notas_actividad_retorna_valor_exacto_para_actividad_y_estudiante_sin_filtrar_observacion(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteA = $this->createUsuario('estA');
        $estudianteB = $this->createUsuario('estB');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);
        $actividad1 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $actividad2 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $actividad3 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        $this->createNota($estudianteA, $actividad1, 4.25, null);
        $this->createNota($estudianteB, $actividad1, 1.5, null);
        $this->createNota($estudianteA, $actividad2, 3.8, 'Excusa medica');
        $this->createNota($estudianteA, $actividad3, 0.0, null);

        $valorAct1 = $this->service->notasActividad([
            'actividad' => $actividad1,
            'estudiante' => $estudianteA,
        ]);
        $this->assertIsNumeric($valorAct1);
        $this->assertEqualsWithDelta(4.25, (float) $valorAct1, 0.0001);

        // Caracterización: notasActividad no filtra por observacion
        $valorAct2 = $this->service->notasActividad([
            'actividad' => $actividad2,
            'estudiante' => $estudianteA,
        ]);
        $this->assertIsNumeric($valorAct2);
        $this->assertEqualsWithDelta(3.8, (float) $valorAct2, 0.0001);

        // Caracterización: valor numérico 0.0 (distinto de null/false)
        $valorCero = $this->service->notasActividad([
            'actividad' => $actividad3,
            'estudiante' => $estudianteA,
        ]);
        $this->assertIsNumeric($valorCero);
        $this->assertEqualsWithDelta(0.0, (float) $valorCero, 0.0001);
    }

    public function test_calcular_notas_competencia_promedia_notas_sin_observacion_e_ignora_porcentaje_de_actividades(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteA = $this->createUsuario('estA');
        $estudianteB = $this->createUsuario('estB');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competencia1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $competencia2 = $this->createCompetencia($profesorId, $periodoId, 60);

        $this->attachCompetenciaToMateria($materiaId, $competencia1);
        $this->attachCompetenciaToMateria($materiaId, $competencia2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $competencia1, $periodoId, 10);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $competencia1, $periodoId, 20);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $competencia1, $periodoId, 70);
        $actOtraComp = $this->createActividad($tipoNotaId, $materiaId, $competencia2, $periodoId, 100);

        $this->createNota($estudianteA, $act1, 3.0, null);
        $this->createNota($estudianteA, $act2, 4.0, null);
        $this->createNota($estudianteA, $act3, 4.0, null);
        // Distractores: otro estudiante y otra competencia
        $this->createNota($estudianteB, $act1, 1.0, null);
        $this->createNota($estudianteA, $actOtraComp, 1.0, null);

        $resultado = $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteA,
            'competencia' => $competencia1,
            'materia' => $materiaId,
        ]);

        // (3.0 + 4.0 + 4.0) / 3 = 3.6666... -> 3.67 (sin ponderar por porcentaje de actividad)
        $this->assertSame(3.67, $resultado);
    }

    public function test_calcular_notas_competencia_excluye_actividades_sin_nota_e_incluye_notas_con_valor_cero(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $otroEstudianteId = $this->createUsuario('est2');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        // Competencia 1: notas [0.0, 5.0] + una actividad sin nota para el estudiante
        $comp1 = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $comp1);

        $actConCero = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $actConCinco = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $actSinNotaParaEstudiante = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);

        $this->createNota($estudianteId, $actConCero, 0.0, null);
        $this->createNota($estudianteId, $actConCinco, 5.0, null);
        // Otro estudiante sí tiene nota en la tercera actividad, pero el estudiante evaluado no
        $this->createNota($otroEstudianteId, $actSinNotaParaEstudiante, 4.0, null);

        // Caracterización:
        // - La actividad sin fila en notas queda fuera del denominador (INNER JOIN notas)
        // - La nota con valor 0.0 y observacion = null SÍ entra al denominador: (0.0 + 5.0) / 2 = 2.5
        $this->assertSame(2.5, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $comp1,
            'materia' => $materiaId,
        ]));

        // Competencia 2: únicamente una nota con valor 0.0 (más otra actividad sin nota)
        $compSoloCero = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compSoloCero);

        $actSoloCero = $this->createActividad($tipoNotaId, $materiaId, $compSoloCero, $periodoId);
        $this->createActividad($tipoNotaId, $materiaId, $compSoloCero, $periodoId); // sin nota
        $this->createNota($estudianteId, $actSoloCero, 0.0, null);

        // Caracterización: promedioNotas([0.0]) retorna float 0.0 (distinto del int 0 cuando no hay filas)
        $this->assertSame(0.0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $compSoloCero,
            'materia' => $materiaId,
        ]));
    }

    public function test_calcular_notas_competencia_excluye_notas_con_observacion_no_nula(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $competenciaId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act4 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        $this->createNota($estudianteId, $act1, 5.0, null);
        $this->createNota($estudianteId, $act2, 1.0, 'Incapacidad');
        $this->createNota($estudianteId, $act3, 2.0, ''); // cadena vacía != NULL
        $this->createNota($estudianteId, $act4, 3.0, null);

        $resultado = $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materiaId,
        ]);

        $this->assertSame(4.0, $resultado);
    }

    public function test_calcular_notas_competencia_retorna_cero_sin_notas_validas_o_sin_enlace_en_pivote(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        // Caso 1: competencia enlazada pero sin notas
        $compSinNotas = $this->createCompetencia($profesorId, $periodoId, 30);
        $this->attachCompetenciaToMateria($materiaId, $compSinNotas);

        $this->assertSame(0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $compSinNotas,
            'materia' => $materiaId,
        ]));

        // Caso 2: todas las notas tienen observación no nula
        $actObservada = $this->createActividad($tipoNotaId, $materiaId, $compSinNotas, $periodoId);
        $this->createNota($estudianteId, $actObservada, 4.5, 'Excusa');

        $this->assertSame(0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $compSinNotas,
            'materia' => $materiaId,
        ]));

        // Caso 3: competencia con notas válidas pero sin fila en materia_has_competencia
        $compSinPivote = $this->createCompetencia($profesorId, $periodoId, 30);
        $actSinPivote = $this->createActividad($tipoNotaId, $materiaId, $compSinPivote, $periodoId);
        $this->createNota($estudianteId, $actSinPivote, 5.0, null);

        $this->assertSame(0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $compSinPivote,
            'materia' => $materiaId,
        ]));
    }

    public function test_calcular_notas_competencia_caracteriza_join_en_pivote_con_multiples_materias(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materia1 = $this->createMateria($profesorId);
        $materia2 = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);

        // Enlazada únicamente a materia2 inicialmente
        $this->attachCompetenciaToMateria($materia2, $competenciaId);

        $actM1a = $this->createActividad($tipoNotaId, $materia1, $competenciaId, $periodoId);
        $actM1b = $this->createActividad($tipoNotaId, $materia1, $competenciaId, $periodoId);
        $actM2 = $this->createActividad($tipoNotaId, $materia2, $competenciaId, $periodoId);

        $this->createNota($estudianteId, $actM1a, 4.0, null);
        $this->createNota($estudianteId, $actM1b, 5.0, null);
        $this->createNota($estudianteId, $actM2, 1.0, null);

        // P-18: el JOIN con materia_has_competencia filtra explícitamente por materia_id,
        // por lo que sin enlace a materia1 retorna 0 (no usa el enlace de materia2).
        $this->assertSame(0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materia1,
        ]));
        $this->assertSame(0, $this->service->calcularNotasCompetenciasBatch([
            ['estudiante' => $estudianteId, 'competencia' => $competenciaId, 'materia' => $materia1],
        ])["{$estudianteId}:{$materia1}:{$competenciaId}"]);

        // Al enlazarla también a materia1, calcula únicamente las notas de materia1 sin duplicación cartesiana.
        $this->attachCompetenciaToMateria($materia1, $competenciaId);

        $this->assertSame(4.5, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materia1,
        ]));
        $this->assertSame(4.5, $this->service->calcularNotasCompetenciasBatch([
            ['estudiante' => $estudianteId, 'competencia' => $competenciaId, 'materia' => $materia1],
        ])["{$estudianteId}:{$materia1}:{$competenciaId}"]);
    }

    public function test_calcular_notas_competencia_promedio_con_na_ignora_na_en_denominador(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $competenciaId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act4 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        $this->createNota($estudianteId, $act1, 10.0, null);
        $this->createNota($estudianteId, $act2, 9.0, null);
        $this->createNota($estudianteId, $act3, 5.0, null);
        $this->createNota($estudianteId, $act4, 0.0, 'NA');

        // (10 + 9 + 5) / 3 = 8 (NA no entra al denominador)
        $this->assertSame(8.0, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materiaId,
        ]));

        $batch = $this->service->calcularNotasCompetenciasBatch([
            ['estudiante' => $estudianteId, 'competencia' => $competenciaId, 'materia' => $materiaId],
        ]);
        $this->assertSame(8.0, $batch["{$estudianteId}:{$materiaId}:{$competenciaId}"]);
    }

    public function test_calcular_notas_materia_retorna_cero_sin_competencias_asociadas(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $materiaId = $this->createMateria($profesorId);

        $resultado = $this->service->calcularNotasMateria([
            'materia' => $materiaId,
            'estudiante' => $estudianteId,
        ]);

        $this->assertSame(0, $resultado);
    }

    public function test_calcular_notas_materia_promedia_aportes_ponderados_de_todas_las_competencias(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $otroEstudianteId = $this->createUsuario('est2');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $otraMateriaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodo1, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodo1, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodo1);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodo1);

        $this->createNota($estudianteId, $act1, 5.0, null); // aporte: 5.0 * 0.4 = 2.0
        $this->createNota($estudianteId, $act2, 4.0, null); // aporte: 4.0 * 0.6 = 2.4

        // Distractores: otro estudiante en la misma materia y otra materia del mismo estudiante
        $this->createNota($otroEstudianteId, $act1, 1.0, null);
        $compOtraMateria = $this->createCompetencia($profesorId, $periodo1, 100);
        $this->attachCompetenciaToMateria($otraMateriaId, $compOtraMateria);
        $actOtraMateria = $this->createActividad($tipoNotaId, $otraMateriaId, $compOtraMateria, $periodo1);
        $this->createNota($estudianteId, $actOtraMateria, 1.0, null);

        // Caracterización: calcularNotasMateria filtra por materias.id y estudiante,
        // aplicando promedioNotas() sobre los aportes ponderados en lugar de sumarlos: (2.0 + 2.4) / 2 = 2.2
        $this->assertSame(2.2, $this->service->calcularNotasMateria([
            'materia' => $materiaId,
            'estudiante' => $estudianteId,
        ]));

        // Al agregar una competencia en otro periodo sin notas, también entra en el cálculo con 0
        // y aumenta el divisor: (2.0 + 2.4 + 0.0) / 3 = 1.4666... -> 1.47
        $compOtroPeriodoSinNotas = $this->createCompetencia($profesorId, $periodo2, 50);
        $this->attachCompetenciaToMateria($materiaId, $compOtroPeriodoSinNotas);

        $this->assertSame(1.47, $this->service->calcularNotasMateria([
            'materia' => $materiaId,
            'estudiante' => $estudianteId,
        ]));
    }

    public function test_calcular_notas_materia_periodo_retorna_cero_cuando_no_hay_registros(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $materiaId = $this->createMateria($profesorId);

        $resultado = $this->service->calcularNotasMateriaPeriodo([
            'materia' => $materiaId,
            'estudiante' => $estudianteId,
            'periodo' => $periodoId,
        ]);

        $this->assertSame(0, $resultado);
    }

    public function test_calcular_notas_materia_periodo_suma_notas_finales_filtradas_por_materia_estudiante_y_periodo(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteA = $this->createUsuario('estA');
        $estudianteB = $this->createUsuario('estB');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $materia1 = $this->createMateria($profesorId);
        $materia2 = $this->createMateria($profesorId);

        $comp1P1 = $this->createCompetencia($profesorId, $periodo1, 40);
        $comp2P1 = $this->createCompetencia($profesorId, $periodo1, 60);
        $compP2 = $this->createCompetencia($profesorId, $periodo2, 100);

        DB::table('notas_finales_competencias')->insert([
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia1,
                'competencia_id' => $comp1P1,
                'nota_final' => 1.60,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia1,
                'competencia_id' => $comp2P1,
                'nota_final' => 2.25,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // Distractor: otro periodo
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia1,
                'competencia_id' => $compP2,
                'nota_final' => 4.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // Distractor: otra materia en mismo periodo
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia2,
                'competencia_id' => $comp1P1,
                'nota_final' => 3.50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // Distractor: otro estudiante en misma materia y periodo
            [
                'estudiante_id' => $estudianteB,
                'materia_id' => $materia1,
                'competencia_id' => $comp1P1,
                'nota_final' => 4.50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $resultado = $this->service->calcularNotasMateriaPeriodo([
            'materia' => $materia1,
            'estudiante' => $estudianteA,
            'periodo' => $periodo1,
        ]);

        $this->assertEqualsWithDelta(3.85, $resultado, 0.0001);
    }
}
