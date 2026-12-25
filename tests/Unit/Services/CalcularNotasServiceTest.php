<?php

namespace Tests\Unit\Services;

use App\Services\CalcularNotasService;
use DivisionByZeroError;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CalcularNotasServiceTest extends TestCase
{
    use DatabaseTransactions;

    private static int $sequence = 0;

    private CalcularNotasService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new CalcularNotasService();
    }

    private function nextSequence(): int
    {
        self::$sequence++;

        return self::$sequence;
    }

    private function createUsuario(string $prefix = 'usr'): int
    {
        $seq = $this->nextSequence();
        $nuip = 980000000000 + ($seq * 1000) + random_int(1, 999);

        return DB::table('usuarios')->insertGetId([
            'nombre' => "Test {$prefix} {$seq}",
            'apellido' => 'Caracterizacion',
            'nuip' => $nuip,
            'correo' => "{$prefix}_{$seq}_{$nuip}@test.local",
            'password_hash' => Hash::make('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPeriodo(?string $label = null): int
    {
        $seq = $this->nextSequence();
        $periodo = $label ?? ('TEST_P_' . $seq . '_' . uniqid('', true));

        return DB::table('periodos')->insertGetId([
            'periodo' => $periodo,
            'fecha_inicio' => '2026-01-15',
            'fecha_fin' => '2026-03-30',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createTipoNota(): int
    {
        $seq = $this->nextSequence();

        return DB::table('tipos_notas')->insertGetId([
            'tipo' => "TEST_TIPO_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createMateria(int $profesorId): int
    {
        $seq = $this->nextSequence();

        $baseMateriaId = DB::table('base_materia')->insertGetId([
            'nombre_materia' => "TEST_BASE_MATERIA_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $gradoId = DB::table('grados')->insertGetId([
            'grado' => "TEST_GRADO_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $grupoId = DB::table('grupos')->insertGetId([
            'grupo' => "TEST_GRUPO_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('materias')->insertGetId([
            'materia_id' => $baseMateriaId,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'intensidad_horaria' => 4,
            'profesor_id' => $profesorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createCompetencia(int $profesorId, int $periodoId, float $porcentaje): int
    {
        $seq = $this->nextSequence();

        return DB::table('competencias')->insertGetId([
            'nombre' => "TEST_COMP_{$seq}",
            'descripcion' => "Descripcion competencia {$seq}",
            'porcentaje' => $porcentaje,
            'profesor_id' => $profesorId,
            'periodo_id' => $periodoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function attachCompetenciaToMateria(int $materiaId, int $competenciaId): void
    {
        DB::table('materia_has_competencia')->insert([
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createActividad(
        int $tipoNotaId,
        int $materiaId,
        int $competenciaId,
        int $periodoId,
        ?float $porcentaje = null
    ): int {
        $seq = $this->nextSequence();

        return DB::table('actividades')->insertGetId([
            'nombre' => "TEST_ACT_{$seq}",
            'descripcion' => "Descripcion actividad {$seq}",
            'tipo_nota' => $tipoNotaId,
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
            'periodo_id' => $periodoId,
            'porcentaje' => $porcentaje,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createNota(int $estudianteId, int $actividadId, float $valor, ?string $observacion = null): int
    {
        return DB::table('notas')->insertGetId([
            'estudiante_id' => $estudianteId,
            'actividad_id' => $actividadId,
            'valor' => $valor,
            'observacion' => $observacion,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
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

        $this->assertEquals(4.25, $this->service->notasActividad([
            'actividad' => $actividad1,
            'estudiante' => $estudianteA,
        ]));

        // Caracterización: notasActividad no filtra por observacion
        $this->assertEquals(3.8, $this->service->notasActividad([
            'actividad' => $actividad2,
            'estudiante' => $estudianteA,
        ]));

        $this->assertEquals(0, $this->service->notasActividad([
            'actividad' => $actividad3,
            'estudiante' => $estudianteA,
        ]));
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

        // Caracterización: el JOIN con materia_has_competencia solo une por competencia_id
        // y el WHERE filtra por actividades.materia_id, por lo que encuentra las notas de materia1
        // aunque el pivote apunte a materia2, y excluye las actividades de materia2.
        $this->assertSame(4.5, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materia1,
        ]));

        // Al enlazarla también a materia1, cada nota se duplica uniformemente en el JOIN,
        // pero el promedio aritmético simple permanece idéntico (4.5).
        $this->attachCompetenciaToMateria($materia1, $competenciaId);

        $this->assertSame(4.5, $this->service->calcularNotasCompetencia([
            'estudiante' => $estudianteId,
            'competencia' => $competenciaId,
            'materia' => $materia1,
        ]));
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
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodo1, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodo1, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodo1);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodo1);

        $this->createNota($estudianteId, $act1, 5.0, null); // aporte: 5.0 * 0.4 = 2.0
        $this->createNota($estudianteId, $act2, 4.0, null); // aporte: 4.0 * 0.6 = 2.4

        // Caracterización: calcularNotasMateria aplica promedioNotas() sobre los aportes ponderados
        // en lugar de sumarlos: (2.0 + 2.4) / 2 = 2.2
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
