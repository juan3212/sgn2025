<?php

namespace Tests\Unit\Services;

use App\Http\Controllers\notasActividadesController;
use App\Http\Controllers\NotasController;
use App\Services\CalcularNotasService;
use App\Services\NotaFinalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests de paridad, bordes y conteo de consultas para el guardado masivo de notas (Fase B1)
 * sobre la BD configurada en .env usando DatabaseTransactions (sin RefreshDatabase).
 */
class GuardarNotasBatchTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    public function test_save_notas_actividades_reproduce_exactamente_flujo_anterior_con_redondeos_observaciones_y_duplicados(): void
    {
        $profesorId = $this->createUsuario('prof', 'Batch');
        $estA = $this->createUsuario('estA', 'Batch');
        $estB = $this->createUsuario('estB', 'Batch');
        $estIntacto = $this->createUsuario('estInt', 'Batch');

        $periodoComp = $this->createPeriodo();
        $periodoActDiferente = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $otraMateriaId = $this->createMateria($profesorId);

        // C1 (35%) fuerza redondeo DECIMAL(8,2): promedio (4+4+5)/3 = 4.33; 4.33 * 0.35 = 1.5155 -> 1.52
        $comp1 = $this->createCompetencia($profesorId, $periodoComp, 35);
        // C2 (65%) enlazada a dos materias en pivote (caracteriza multi-materia)
        $comp2 = $this->createCompetencia($profesorId, $periodoComp, 65);
        // C3 sin enlace en materia_has_competencia -> debe quedar en 0.00
        $compSinPivote = $this->createCompetencia($profesorId, $periodoComp, 40);

        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);
        $this->attachCompetenciaToMateria($otraMateriaId, $comp2);

        $act1a = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoActDiferente);
        $act1b = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoComp);
        $act1c = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoComp);
        $act2a = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoComp);
        $act2b = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoComp);
        $actSinPivote = $this->createActividad($tipoNotaId, $materiaId, $compSinPivote, $periodoComp);

        // Registro preexistente de otro estudiante que debe permanecer intacto
        DB::table('notas_finales_competencias')->insert([
            'estudiante_id' => $estIntacto,
            'materia_id' => $materiaId,
            'competencia_id' => $comp1,
            'nota_final' => 3.77,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('notas_finales_materias')->insert([
            'estudiante_id' => $estIntacto,
            'materia_id' => $materiaId,
            'periodo_id' => $periodoComp,
            'nota_final' => 3.77,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Pre-sembramos una nota que luego pasará a tener observacion 'NA'
        $this->createNota($estB, $act1a, 5.0, null);

        $payload = [
            // Estudiante A: C1 promedio (4+4+5)/3 = 4.33 -> 1.52; act duplicada toma último valor (5.0)
            ['estudiante_id' => $estA, 'actividad_id' => $act1a, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1b, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1c, 'valor' => 1.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1c, 'valor' => 5.0, 'observacion' => null],
            // Estudiante A: C2 -> una válida (3.333), otra sin clave observacion (4.126) -> avg 3.73 -> 3.73*0.65 = 2.4245 -> 2.42
            ['estudiante_id' => $estA, 'actividad_id' => $act2a, 'valor' => 3.333, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act2b, 'valor' => 4.126],
            // Estudiante A: C3 sin pivote -> 0.00
            ['estudiante_id' => $estA, 'actividad_id' => $actSinPivote, 'valor' => 5.0, 'observacion' => null],
            // Estudiante B: todas en C1 con observacion (NA y cadena vacía) -> C1 = 0.00; C2 = 0.0 (incluido) y 5.0 -> avg 2.5 -> 1.625 -> 1.63
            ['estudiante_id' => $estB, 'actividad_id' => $act1a, 'valor' => 0.0, 'observacion' => 'NA'],
            ['estudiante_id' => $estB, 'actividad_id' => $act1b, 'valor' => 2.0, 'observacion' => ''],
            ['estudiante_id' => $estB, 'actividad_id' => $act2a, 'valor' => 0.0, 'observacion' => null],
            ['estudiante_id' => $estB, 'actividad_id' => $act2b, 'valor' => 5.0, 'observacion' => null],
        ];

        $controller = new notasActividadesController;
        $response = $controller->saveNotasActividades(new Request(['notas' => $payload]));

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertTrue($data['success']);
        $this->assertSame(count($payload), $data['count']);

        // Estudiante A: C1 = 1.52, C2 = 2.42, C3 = 0.00 => Materia en periodoComp = 3.94
        $this->assertEquals('1.52', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->value('nota_final'));
        $this->assertEquals('2.42', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp2)
            ->value('nota_final'));
        $this->assertEquals('0.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compSinPivote)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(3.94, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estA)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoComp)
            ->value('nota_final'), 0.0001);

        // No debe haber creado registro en periodoActDiferente (periodo viene de competencias)
        $this->assertDatabaseMissing('notas_finales_materias', [
            'estudiante_id' => $estA,
            'materia_id' => $materiaId,
            'periodo_id' => $periodoActDiferente,
        ]);

        // Estudiante B: C1 = 0.00, C2 = 1.63 => Materia = 1.63
        $this->assertEquals('0.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estB)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->value('nota_final'));
        $this->assertEquals('1.63', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estB)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp2)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(1.63, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estB)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoComp)
            ->value('nota_final'), 0.0001);

        // Estudiante intacto no fue modificado
        $this->assertEquals('3.77', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estIntacto)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp1)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(3.77, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estIntacto)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoComp)
            ->value('nota_final'), 0.0001);
    }

    public function test_save_notas_actividades_ejecuta_consultas_constantes_por_lote(): void
    {
        $profesorId = $this->createUsuario('prof', 'BatchQ');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $actividades = [
            $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId),
            $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId),
            $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId),
            $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId),
        ];

        $payload = [];
        for ($i = 0; $i < 12; $i++) {
            $estId = $this->createUsuario("est{$i}", 'BatchQ');
            foreach ($actividades as $actId) {
                $payload[] = [
                    'estudiante_id' => $estId,
                    'actividad_id' => $actId,
                    'valor' => 4.25,
                    'observacion' => null,
                ];
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $controller = new notasActividadesController;
            $response = $controller->saveNotasActividades(new Request(['notas' => $payload]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(200, $response->getStatusCode());
        // 48 celdas: 1 upsert notas + 1 select actividades + 1 select notas + 1 upsert nfc + 1 select nfc + 1 upsert nfm = 6 queries
        $this->assertLessThanOrEqual(8, count($queries));
    }

    public function test_notas_controller_save_usa_upsert_preserva_observacion_y_maneja_lote_vacio_y_duplicados(): void
    {
        $profesorId = $this->createUsuario('prof', 'NotasCtrl');
        $estConObs = $this->createUsuario('estObs', 'NotasCtrl');
        $estNormal = $this->createUsuario('estNorm', 'NotasCtrl');

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        // estConObs ya tiene observacion 'NA' en act1 y una nota 4.0 sin observacion en act2
        $this->createNota($estConObs, $act1, 0.0, 'NA');
        $this->createNota($estConObs, $act2, 4.0, null);

        $controller = new NotasController;

        // Lote vacío sigue respondiendo 200 con count 0
        $emptyResp = $controller->save(new Request(['actividad_id' => $act1, 'notas' => []]));
        $this->assertSame(200, $emptyResp->getStatusCode());
        $this->assertSame(0, $emptyResp->getData(true)['count']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $resp = $controller->save(new Request([
                'actividad_id' => $act1,
                'notas' => [
                    ['id' => $estConObs, 'valor' => 5.0],
                    ['id' => $estNormal, 'valor' => 2.0],
                    ['id' => $estNormal, 'valor' => 4.6], // duplicado: último valor gana
                ],
            ]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertTrue($resp->getData(true)['success']);
        $this->assertSame(3, $resp->getData(true)['count']);
        $this->assertLessThanOrEqual(8, count($queries));

        // estConObs conserva observacion 'NA' en act1 (solo cambia valor) -> promedio solo cuenta act2 (4.0) * 0.5 = 2.00
        $notaObs = DB::table('notas')
            ->where('estudiante_id', $estConObs)
            ->where('actividad_id', $act1)
            ->first();
        $this->assertEqualsWithDelta(5.0, (float) $notaObs->valor, 0.0001);
        $this->assertSame('NA', $notaObs->observacion);
        $this->assertEquals('2.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estConObs)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compId)
            ->value('nota_final'));

        // estNormal toma último valor 4.6 -> 4.6 * 0.5 = 2.30
        $this->assertEquals('2.30', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estNormal)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compId)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(2.3, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estNormal)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodoId)
            ->value('nota_final'), 0.0001);
    }

    public function test_notas_controller_save_retorna_error_database_y_hace_rollback_si_actividad_no_existe(): void
    {
        $estId = $this->createUsuario('estErr', 'NotasCtrl');
        $actividadInexistente = (int) DB::table('actividades')->max('id') + 999999;

        $controller = new NotasController;
        $resp = $controller->save(new Request([
            'actividad_id' => $actividadInexistente,
            'notas' => [
                ['id' => $estId, 'valor' => 4.0],
            ],
        ]));

        $this->assertSame(500, $resp->getStatusCode());
        $data = $resp->getData(true);
        $this->assertFalse($data['success']);
        $this->assertSame('database', $data['error_type']);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estId]);
    }

    public function test_update_notas_finales_batch_maneja_vacio_y_falla_con_actividad_inexistente(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            NotaFinalService::updateNotasFinalesBatch([]);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }
        $this->assertCount(0, $queries);

        $estId = $this->createUsuario('estInv', 'Batch');
        $actividadInexistente = (int) DB::table('actividades')->max('id') + 999999;

        $this->expectException(RuntimeException::class);
        NotaFinalService::updateNotasFinalesBatch([
            ['estudiante_id' => $estId, 'actividad_id' => $actividadInexistente],
        ]);
    }

    public function test_calcular_notas_service_batch_coincide_con_metodos_individuales(): void
    {
        $profesorId = $this->createUsuario('prof', 'CalcBatch');
        $estA = $this->createUsuario('estA', 'CalcBatch');
        $estB = $this->createUsuario('estB', 'CalcBatch');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1 = $this->createCompetencia($profesorId, $periodoId, 33);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 67);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1a = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act1b = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act2a = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId);

        $this->createNota($estA, $act1a, 3.333, null);
        $this->createNota($estA, $act1b, 4.555, null);
        $this->createNota($estA, $act2a, 0.0, null);
        $this->createNota($estB, $act1a, 4.0, 'Excusa');

        $service = new CalcularNotasService;

        $this->assertSame([], $service->calcularNotasCompetenciasBatch([]));
        $this->assertSame([], $service->calcularNotasMateriasPeriodoBatch([]));

        $combosComp = [
            ['estudiante' => $estA, 'materia' => $materiaId, 'competencia' => $comp1],
            ['estudiante' => $estA, 'materia' => $materiaId, 'competencia' => $comp2],
            ['estudiante' => $estB, 'materia' => $materiaId, 'competencia' => $comp1],
        ];

        $batchComp = $service->calcularNotasCompetenciasBatch($combosComp);
        foreach ($combosComp as $combo) {
            $key = "{$combo['estudiante']}:{$combo['materia']}:{$combo['competencia']}";
            $expected = $service->calcularNotasCompetencia($combo);
            $this->assertSame($expected, $batchComp[$key]);
        }
    }

    public function test_batch_acumula_competencia_preexistente_del_mismo_periodo_sin_tocar_otros_periodos(): void
    {
        $profesorId = $this->createUsuario('prof', 'Accum');
        $estId = $this->createUsuario('est', 'Accum');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);

        $comp1P1 = $this->createCompetencia($profesorId, $periodo1, 40);
        $comp2P1 = $this->createCompetencia($profesorId, $periodo1, 60);
        $compP2 = $this->createCompetencia($profesorId, $periodo2, 100);
        $this->attachCompetenciaToMateria($materiaId, $comp1P1);
        $this->attachCompetenciaToMateria($materiaId, $comp2P1);

        // Preexistentes: comp1P1 = 1.60 y compP2 = 4.20
        DB::table('notas_finales_competencias')->insert([
            [
                'estudiante_id' => $estId,
                'materia_id' => $materiaId,
                'competencia_id' => $comp1P1,
                'nota_final' => 1.60,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'estudiante_id' => $estId,
                'materia_id' => $materiaId,
                'competencia_id' => $compP2,
                'nota_final' => 4.20,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
        DB::table('notas_finales_materias')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $materiaId,
            'periodo_id' => $periodo2,
            'nota_final' => 4.20,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Guardamos solo comp2P1 (4.0 * 0.60 = 2.40) -> periodo1 debe quedar en 1.60 + 2.40 = 4.00
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2P1, $periodo1);
        $controller = new notasActividadesController;
        $resp = $controller->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estId, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
            ],
        ]));

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertEquals('2.40', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $comp2P1)
            ->value('nota_final'));
        $this->assertEqualsWithDelta(4.0, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodo1)
            ->value('nota_final'), 0.0001);
        // Periodo 2 intacto
        $this->assertEqualsWithDelta(4.2, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estId)
            ->where('materia_id', $materiaId)
            ->where('periodo_id', $periodo2)
            ->value('nota_final'), 0.0001);
    }
}
