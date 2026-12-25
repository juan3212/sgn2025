<?php

namespace Tests\Unit\Services;

use App\Services\NotaFinalService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NotaFinalServiceTest extends TestCase
{
    use DatabaseTransactions;

    private static int $sequence = 0;

    private function nextSequence(): int
    {
        self::$sequence++;

        return self::$sequence;
    }

    private function createUsuario(string $prefix = 'usr'): int
    {
        $seq = $this->nextSequence();
        $nuip = 990000000000 + ($seq * 1000) + random_int(1, 999);

        return DB::table('usuarios')->insertGetId([
            'nombre' => "Test {$prefix} {$seq}",
            'apellido' => 'NotaFinal',
            'nuip' => $nuip,
            'correo' => "{$prefix}_{$seq}_{$nuip}@test.local",
            'password_hash' => Hash::make('secret'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPeriodo(): int
    {
        $seq = $this->nextSequence();

        return DB::table('periodos')->insertGetId([
            'periodo' => 'TEST_NF_P_' . $seq . '_' . uniqid('', true),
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
            'tipo' => "TEST_NF_TIPO_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createMateria(int $profesorId): int
    {
        $seq = $this->nextSequence();

        $baseMateriaId = DB::table('base_materia')->insertGetId([
            'nombre_materia' => "TEST_NF_BASE_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $gradoId = DB::table('grados')->insertGetId([
            'grado' => "TEST_NF_GRADO_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $grupoId = DB::table('grupos')->insertGetId([
            'grupo' => "TEST_NF_GRUPO_{$seq}",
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
            'nombre' => "TEST_NF_COMP_{$seq}",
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
            'nombre' => "TEST_NF_ACT_{$seq}",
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

    public function test_constructor_carga_datos_desde_actividad_y_sobrescribe_porcentaje_y_periodo_con_competencia(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoCompetencia = $this->createPeriodo();
        $periodoActividad = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoCompetencia, 40);
        $actividadId = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoActividad, 15);

        $service = new NotaFinalService(4.5, $actividadId, $estudianteId);

        $this->assertSame(4.5, $service->nota);
        $this->assertSame($actividadId, $service->actividadId);
        $this->assertSame($estudianteId, $service->estudianteId);
        $this->assertSame($materiaId, $service->materiaId);
        $this->assertSame($competenciaId, $service->competenciaId);

        // Caracterización: select('actividades.*', 'competencias.*') hace que
        // porcentaje y periodo_id provengan de competencias y no de actividades.
        $this->assertEqualsWithDelta(0.4, $service->porcentaje, 0.0001);
        $this->assertSame($periodoCompetencia, $service->periodoId);
    }

    public function test_get_data_from_actividad_retorna_json_404_y_deja_propiedades_nulas_si_actividad_no_existe(): void
    {
        $estudianteId = $this->createUsuario('est');
        $actividadInexistenteId = (int) DB::table('actividades')->max('id') + 999999;

        $service = new NotaFinalService(4.0, $actividadInexistenteId, $estudianteId);

        $this->assertNull($service->materiaId);
        $this->assertNull($service->competenciaId);
        $this->assertNull($service->periodoId);
        $this->assertNull($service->porcentaje);

        $response = $service->getDataFromActividad();

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['error' => 'Actividad no encontrada'], $response->getData(true));
    }

    public function test_update_nota_final_competencia_calcula_aporte_ponderado_sin_persistir_en_bd(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 40);
        $this->attachCompetenciaToMateria($materiaId, $competenciaId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        // Sin notas en BD: ignora el valor pasado al constructor (5.0)
        $service = new NotaFinalService(5.0, $act1, $estudianteId);
        $this->assertEqualsWithDelta(0.0, $service->updateNotaFinalCompetencia(), 0.0001);

        // Con notas válidas y una observada: promedio = (4.0 + 5.0) / 2 = 4.5 -> 4.5 * 0.4 = 1.8
        $this->createNota($estudianteId, $act1, 4.0, null);
        $this->createNota($estudianteId, $act2, 5.0, null);
        $this->createNota($estudianteId, $act3, 1.0, 'Excusa');

        $notaPonderada = $service->updateNotaFinalCompetencia();

        $this->assertEqualsWithDelta(1.8, $notaPonderada, 0.0001);
        $this->assertDatabaseMissing('notas_finales_competencias', [
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
        ]);
        $this->assertDatabaseMissing('notas_finales_materias', [
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
            'periodo_id' => $periodoId,
        ]);
    }

    public function test_calcular_nota_final_materia_suma_notas_finales_de_competencias_del_periodo(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $otroEstudianteId = $this->createUsuario('est2');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materia1 = $this->createMateria($profesorId);
        $materia2 = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodo1, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodo1, 60);
        $compP2 = $this->createCompetencia($profesorId, $periodo2, 100);

        $act1 = $this->createActividad($tipoNotaId, $materia1, $comp1, $periodo1);
        $service = new NotaFinalService(0, $act1, $estudianteId);

        $this->assertSame(0, $service->calcularNotaFinalMateria());

        DB::table('notas_finales_competencias')->insert([
            [
                'estudiante_id' => $estudianteId,
                'materia_id' => $materia1,
                'competencia_id' => $comp1,
                'nota_final' => 1.50,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteId,
                'materia_id' => $materia1,
                'competencia_id' => $comp2,
                'nota_final' => 2.10,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            // Distractores: otro periodo, otra materia, otro estudiante
            [
                'estudiante_id' => $estudianteId,
                'materia_id' => $materia1,
                'competencia_id' => $compP2,
                'nota_final' => 4.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteId,
                'materia_id' => $materia2,
                'competencia_id' => $comp1,
                'nota_final' => 3.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $otroEstudianteId,
                'materia_id' => $materia1,
                'competencia_id' => $comp1,
                'nota_final' => 5.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->assertEqualsWithDelta(3.6, $service->calcularNotaFinalMateria(), 0.0001);
    }

    public function test_get_nota_actual_data_requiere_ambos_registros_en_bd_o_retorna_ceros(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 50);
        $actividadId = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        $service = new NotaFinalService(0, $actividadId, $estudianteId);

        $expectedDefault = [
            'notaCompetencia' => 0,
            'notaMateria' => 0,
            'notaCompetenciaId' => null,
        ];

        // 1. Sin ningún registro
        $this->assertSame($expectedDefault, $service->getNotaActualData());

        // 2. Solo existe notas_finales_competencias -> sigue retornando ceros
        DB::table('notas_finales_competencias')->insert([
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
            'nota_final' => 1.75,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($expectedDefault, $service->getNotaActualData());

        // 3. Existen ambos registros -> retorna valores almacenados
        DB::table('notas_finales_materias')->insert([
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
            'periodo_id' => $periodoId,
            'nota_final' => 4.15,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $actual = $service->getNotaActualData();
        $this->assertEquals('1.75', $actual['notaCompetencia']);
        $this->assertSame($competenciaId, $actual['notaCompetenciaId']);
        $this->assertEqualsWithDelta(4.15, $actual['notaMateria'], 0.0001);

        // 4. Solo existe notas_finales_materias -> vuelve a retornar ceros
        DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $competenciaId)
            ->delete();

        $this->assertSame($expectedDefault, $service->getNotaActualData());
    }

    public function test_update_nota_final_inserta_actualiza_sin_duplicar_y_acumula_competencias_del_periodo(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1a = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act1b = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act2a = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId);

        $nota1aId = $this->createNota($estudianteId, $act1a, 4.0, null);
        $this->createNota($estudianteId, $act1b, 5.0, null); // promedio C1 = 4.5 -> 1.80
        $this->createNota($estudianteId, $act2a, 3.5, null); // promedio C2 = 3.5 -> 2.10

        // Paso 1: primera persistencia de C1
        $serviceC1 = new NotaFinalService(5.0, $act1b, $estudianteId);
        $serviceC1->updateNotaFinal();

        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->count());
        $this->assertEquals('1.80', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(1.8, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->value('nota_final'), 0.0001);

        // Paso 2: persistencia de C2 acumula sobre la misma fila de notas_finales_materias
        $serviceC2 = new NotaFinalService(3.5, $act2a, $estudianteId);
        $serviceC2->updateNotaFinal();

        $this->assertEquals('2.10', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp2)
            ->value('nota_final'));
        $this->assertSame(1, DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->count());
        $this->assertEqualsWithDelta(3.9, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->value('nota_final'), 0.0001);

        // Paso 3: actualizar nota en C1 (4.0 -> 3.0; nuevo promedio = 4.0 -> 1.60; materia = 3.70)
        DB::table('notas')->where('id', $nota1aId)->update(['valor' => 3.0]);
        $serviceC1->updateNotaFinal();

        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->count());
        $this->assertSame(1, DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->count());

        $actualC1 = $serviceC1->getNotaActualData();
        $this->assertEquals('1.60', $actualC1['notaCompetencia']);
        $this->assertSame($comp1, $actualC1['notaCompetenciaId']);
        $this->assertEqualsWithDelta(3.7, $actualC1['notaMateria'], 0.0001);
    }

    public function test_update_nota_final_propaga_redondeo_decimal_8_2_hacia_notas_finales_materias(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 35);
        $this->attachCompetenciaToMateria($materiaId, $competenciaId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);

        // promedio = (4.0 + 4.0 + 5.0) / 3 = 4.33; 4.33 * 0.35 = 1.5155 -> DECIMAL(8,2) guarda 1.52
        $this->createNota($estudianteId, $act1, 4.0, null);
        $this->createNota($estudianteId, $act2, 4.0, null);
        $this->createNota($estudianteId, $act3, 5.0, null);

        $service = new NotaFinalService(5.0, $act3, $estudianteId);
        $service->updateNotaFinal();

        $this->assertEquals('1.52', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $competenciaId)
            ->value('nota_final'));

        // calcularNotaFinalMateria lee el valor ya persistido (1.52) de notas_finales_competencias
        $this->assertEqualsWithDelta(1.52, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->value('nota_final'), 0.0001);
    }

    public function test_update_nota_final_recalcula_competencia_a_cero_si_sus_notas_tienen_observacion(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId);

        $nota1Id = $this->createNota($estudianteId, $act1, 5.0, null); // 2.00
        $this->createNota($estudianteId, $act2, 4.0, null);             // 2.40

        $serviceC1 = new NotaFinalService(5.0, $act1, $estudianteId);
        $serviceC2 = new NotaFinalService(4.0, $act2, $estudianteId);
        $serviceC1->updateNotaFinal();
        $serviceC2->updateNotaFinal();

        // Ahora marcamos la nota de C1 con observación -> C1 pasa a 0.00 y materia a 2.40
        DB::table('notas')->where('id', $nota1Id)->update(['observacion' => 'Incapacidad']);
        $serviceC1->updateNotaFinal();

        $this->assertEquals('0.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(2.4, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->value('nota_final'), 0.0001);
    }

    public function test_update_nota_final_no_modifica_registros_de_otros_periodos_materias_ni_estudiantes(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteA = $this->createUsuario('estA');
        $estudianteB = $this->createUsuario('estB');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materia1 = $this->createMateria($profesorId);
        $materia2 = $this->createMateria($profesorId);

        $compP1 = $this->createCompetencia($profesorId, $periodo1, 50);
        $compP2 = $this->createCompetencia($profesorId, $periodo2, 50);
        $this->attachCompetenciaToMateria($materia1, $compP1);

        $act = $this->createActividad($tipoNotaId, $materia1, $compP1, $periodo1);
        $this->createNota($estudianteA, $act, 4.0, null);

        // Registros preexistentes de otros contextos que deben permanecer intactos
        DB::table('notas_finales_competencias')->insert([
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia1,
                'competencia_id' => $compP2,
                'nota_final' => 3.33,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteB,
                'materia_id' => $materia1,
                'competencia_id' => $compP1,
                'nota_final' => 4.44,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('notas_finales_materias')->insert([
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia1,
                'periodo_id' => $periodo2,
                'nota_final' => 3.33,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteA,
                'materia_id' => $materia2,
                'periodo_id' => $periodo1,
                'nota_final' => 2.22,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estudianteB,
                'materia_id' => $materia1,
                'periodo_id' => $periodo1,
                'nota_final' => 4.44,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $service = new NotaFinalService(4.0, $act, $estudianteA);
        $service->updateNotaFinal();

        $this->assertEqualsWithDelta(2.0, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteA)
            ->where('materia_id', $materia1)
            ->where('periodo_id', $periodo1)
            ->value('nota_final'), 0.0001);

        // Intactos
        $this->assertEquals('3.33', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteA)
            ->where('materia_id', $materia1)
            ->where('competencia_id', $compP2)
            ->value('nota_final'));
        $this->assertEquals('4.44', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteB)
            ->where('materia_id', $materia1)
            ->where('competencia_id', $compP1)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(3.33, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteA)
            ->where('materia_id', $materia1)
            ->where('periodo_id', $periodo2)
            ->value('nota_final'), 0.0001);
        $this->assertEqualsWithDelta(2.22, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteA)
            ->where('materia_id', $materia2)
            ->where('periodo_id', $periodo1)
            ->value('nota_final'), 0.0001);
        $this->assertEqualsWithDelta(4.44, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteB)
            ->where('materia_id', $materia1)
            ->where('periodo_id', $periodo1)
            ->value('nota_final'), 0.0001);
    }

    public function test_update_nota_final_revierte_transaccion_si_falla_insercion_en_notas_finales_materias(): void
    {
        $profesorId = $this->createUsuario('prof');
        $estudianteId = $this->createUsuario('est');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $competenciaId = $this->createCompetencia($profesorId, $periodoId, 40);
        $this->attachCompetenciaToMateria($materiaId, $competenciaId);

        $act = $this->createActividad($tipoNotaId, $materiaId, $competenciaId, $periodoId);
        $this->createNota($estudianteId, $act, 4.5, null);

        $service = new NotaFinalService(4.5, $act, $estudianteId);
        // Forzamos violación de FK en la segunda escritura (notas_finales_materias)
        $service->periodoId = (int) DB::table('periodos')->max('id') + 999999;

        try {
            $service->updateNotaFinal();
            $this->fail('Se esperaba una QueryException al insertar con periodo_id inexistente.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        // El rollback interno debe haber revertido también la primera escritura en notas_finales_competencias
        $this->assertDatabaseMissing('notas_finales_competencias', [
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
        ]);
        $this->assertDatabaseMissing('notas_finales_materias', [
            'estudiante_id' => $estudianteId,
            'materia_id' => $materiaId,
        ]);
    }

    public function test_update_nota_final_lanza_excepcion_y_no_persiste_si_actividad_no_existe(): void
    {
        $estudianteId = $this->createUsuario('est');
        $actividadInexistenteId = (int) DB::table('actividades')->max('id') + 999999;

        $service = new NotaFinalService(4.0, $actividadInexistenteId, $estudianteId);

        try {
            $service->updateNotaFinal();
            $this->fail('Se esperaba una QueryException cuando materiaId/competenciaId son nulos.');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $this->assertDatabaseMissing('notas_finales_competencias', [
            'estudiante_id' => $estudianteId,
        ]);
        $this->assertDatabaseMissing('notas_finales_materias', [
            'estudiante_id' => $estudianteId,
        ]);
    }
}
