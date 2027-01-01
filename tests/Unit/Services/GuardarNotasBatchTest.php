<?php

namespace Tests\Unit\Services;

use App\Http\Controllers\notasActividadesController;
use App\Http\Controllers\NotasController;
use App\Models\Usuario;
use App\Services\CalcularNotasService;
use App\Services\NotaFinalService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Tests de paridad, seguridad, bordes, chunking y conteo de consultas para el guardado masivo
 * de notas (Fase B1) sobre la BD aislada `sgn_test` (vía phpunit.xml) usando DatabaseTransactions (sin RefreshDatabase).
 */
class GuardarNotasBatchTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    protected function tearDown(): void
    {
        Auth::logout();
        parent::tearDown();
    }

    private function actingAsUsuario(int $usuarioId, ?string $roleName = null): Usuario
    {
        if ($roleName !== null) {
            // La BD de pruebas (sgn_test) no trae roles sembrados: se crean si faltan (revierte DatabaseTransactions).
            $roleId = DB::table('roles')->where('name', $roleName)->value('id')
                ?? DB::table('roles')->insertGetId([
                    'name' => $roleName,
                    'guard_name' => 'web',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => $roleId,
                'model_type' => Usuario::class,
                'model_id' => $usuarioId,
            ]);
        }

        $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->findOrFail($usuarioId);
        $this->actingAs($usuario);

        return $usuario;
    }

    private function enrollEstudianteEnMateria(int $estudianteId, int $materiaId): void
    {
        $materia = DB::table('materias')
            ->select('grado_id', 'grupo_id')
            ->where('id', $materiaId)
            ->firstOrFail();

        DB::table('usuario_grado')->insert([
            'usuario_id' => $estudianteId,
            'grado_id' => $materia->grado_id,
            'grupo_id' => $materia->grupo_id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_indices_unique_compuestos_existen_en_tablas_de_notas(): void
    {
        $expected = [
            'notas' => ['estudiante_id', 'actividad_id'],
            'notas_finales_competencias' => ['estudiante_id', 'materia_id', 'competencia_id'],
            'notas_finales_materias' => ['estudiante_id', 'materia_id', 'periodo_id'],
        ];

        foreach ($expected as $table => $expectedCols) {
            $indexes = DB::select("SHOW INDEX FROM `{$table}`");
            $uniqueKeys = [];
            foreach ($indexes as $idx) {
                if ((int) $idx->Non_unique === 0 && $idx->Key_name !== 'PRIMARY') {
                    $uniqueKeys[$idx->Key_name][(int) $idx->Seq_in_index] = $idx->Column_name;
                }
            }

            $matched = false;
            foreach ($uniqueKeys as $cols) {
                ksort($cols);
                if (array_values($cols) === $expectedCols) {
                    $matched = true;
                    break;
                }
            }

            $this->assertTrue(
                $matched,
                'Falta índice UNIQUE compuesto ('.implode(', ', $expectedCols).") en la tabla {$table}"
            );
        }
    }

    public function test_re_guardar_notas_actualiza_en_sitio_sin_duplicar_en_todas_las_tablas(): void
    {
        $profesorId = $this->createUsuario('prof', 'ReSave');
        $estA = $this->createUsuario('estA', 'ReSave');
        $estB = $this->createUsuario('estB', 'ReSave');

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $comp1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId);

        $this->enrollEstudianteEnMateria($estA, $materiaId);
        $this->enrollEstudianteEnMateria($estB, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        $actividadesCtrl = new notasActividadesController;

        // 1er guardado por lote (inserción)
        $resp1 = $actividadesCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estA, 'actividad_id' => $act1, 'valor' => 3.0, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
                ['estudiante_id' => $estB, 'actividad_id' => $act1, 'valor' => 2.0, 'observacion' => null],
            ],
        ]));
        $this->assertSame(200, $resp1->getStatusCode());

        // 2do guardado por lote sobre las mismas combinaciones (actualización en sitio)
        $resp2 = $actividadesCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estA, 'actividad_id' => $act1, 'valor' => 5.0, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act2, 'valor' => 4.5, 'observacion' => null],
                ['estudiante_id' => $estB, 'actividad_id' => $act1, 'valor' => 4.0, 'observacion' => null],
            ],
        ]));
        $this->assertSame(200, $resp2->getStatusCode());

        // 3er guardado vía NotasController::save sobre act1 (actualización en sitio)
        $notasCtrl = new NotasController;
        $resp3 = $notasCtrl->save(new Request([
            'actividad_id' => $act1,
            'notas' => [
                ['id' => $estA, 'valor' => 4.0],
                ['id' => $estB, 'valor' => 5.0],
            ],
        ]));
        $this->assertSame(200, $resp3->getStatusCode());

        // Verificar COUNT(*) === 1 y valores finales exactos (sin duplicados ni suma doble)
        $this->assertSame(1, DB::table('notas')->where('estudiante_id', $estA)->where('actividad_id', $act1)->count());
        $this->assertSame(1, DB::table('notas')->where('estudiante_id', $estA)->where('actividad_id', $act2)->count());
        $this->assertSame(1, DB::table('notas')->where('estudiante_id', $estB)->where('actividad_id', $act1)->count());

        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->count());
        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp2)->count());
        $this->assertSame(1, DB::table('notas_finales_materias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->count());
        $this->assertSame(1, DB::table('notas_finales_materias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->count());

        // estA: C1 = 4.0*0.4 = 1.60, C2 = 4.5*0.6 = 2.70 => Materia = 4.30
        $this->assertEquals('1.60', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->value('nota_final'));
        $this->assertEquals('2.70', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp2)->value('nota_final'));
        $this->assertEqualsWithDelta(4.3, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->value('nota_final'), 0.0001);

        // estB: C1 = 5.0*0.4 = 2.00 => Materia = 2.00
        $this->assertEquals('2.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->value('nota_final'));
        $this->assertEqualsWithDelta(2.0, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->value('nota_final'), 0.0001);
    }

    public function test_update_nota_final_inserta_y_actualiza_en_sitio_con_upsert_sin_duplicar(): void
    {
        $profesorId = $this->createUsuario('prof', 'SingleUpsert');
        $estId = $this->createUsuario('est', 'SingleUpsert');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $notaId = $this->createNota($estId, $actId, 3.0, null);
        $service = new NotaFinalService(3.0, $actId, $estId);
        $service->updateNotaFinal();

        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('competencia_id', $compId)->count());
        $this->assertEquals('1.50', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));
        $this->assertEqualsWithDelta(1.5, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->value('nota_final'), 0.0001);

        // Actualizar nota y re-ejecutar updateNotaFinal()
        DB::table('notas')->where('id', $notaId)->update(['valor' => 4.8]);
        $service->updateNotaFinal();

        $this->assertSame(1, DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('competencia_id', $compId)->count());
        $this->assertSame(1, DB::table('notas_finales_materias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->count());
        $this->assertEquals('2.40', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));
        $this->assertEqualsWithDelta(2.4, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estId)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->value('nota_final'), 0.0001);
    }

    public function test_save_notas_actividades_reproduce_flujo_anterior_con_redondeos_observaciones_multimateria_y_duplicados(): void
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
        // C2 (65%) enlazada a dos materias en pivote con notas del mismo estudiante en otraMateriaId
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
        $act2OtraMateria = $this->createActividad($tipoNotaId, $otraMateriaId, $comp2, $periodoComp);
        $actSinPivote = $this->createActividad($tipoNotaId, $materiaId, $compSinPivote, $periodoComp);

        // Nota del mismo estudiante en otraMateriaId bajo comp2 (distractor: NO debe contaminar materiaId)
        $this->createNota($estA, $act2OtraMateria, 1.0, null);

        // Pre-sembramos observacion 'NA' en act2b para verificar que omitir 'observacion' la preserva
        // mientras que pasar 'observacion' => null la limpia explícitamente.
        $this->createNota($estB, $act1a, 5.0, null);
        $this->createNota($estB, $act2b, 2.0, 'NA');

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

        $this->enrollEstudianteEnMateria($estA, $materiaId);
        $this->enrollEstudianteEnMateria($estB, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        $payload = [
            // Estudiante A: C1 promedio (4+4+5)/3 = 4.33 -> 1.52; act duplicada toma último valor (5.0)
            ['estudiante_id' => $estA, 'actividad_id' => $act1a, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1b, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1c, 'valor' => 1.0, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act1c, 'valor' => 5.0, 'observacion' => null],
            // Estudiante A: C2 -> 3.333 y 4.126 (sin clave observacion en fila nueva -> NULL) -> avg 3.73 -> 2.42
            // (ignora la nota 1.0 en otraMateriaId)
            ['estudiante_id' => $estA, 'actividad_id' => $act2a, 'valor' => 3.333, 'observacion' => null],
            ['estudiante_id' => $estA, 'actividad_id' => $act2b, 'valor' => 4.126],
            // Estudiante A: C3 sin pivote -> 0.00
            ['estudiante_id' => $estA, 'actividad_id' => $actSinPivote, 'valor' => 5.0, 'observacion' => null],
            // Estudiante B: C1 todas con observacion no-NA ('Excusa' y '') -> 0.00
            // C2: act2a = 5.0 (null), act2b omite 'observacion' -> conserva 'NA' preexistente -> avg solo act2a = 5.0 -> 3.25
            ['estudiante_id' => $estB, 'actividad_id' => $act1a, 'valor' => 2.0, 'observacion' => 'Excusa'],
            ['estudiante_id' => $estB, 'actividad_id' => $act1b, 'valor' => 2.0, 'observacion' => ''],
            ['estudiante_id' => $estB, 'actividad_id' => $act2a, 'valor' => 5.0, 'observacion' => null],
            ['estudiante_id' => $estB, 'actividad_id' => $act2b, 'valor' => 4.0],
        ];

        $controller = new notasActividadesController;
        $response = $controller->saveNotasActividades(new Request(['notas' => $payload]));

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertTrue($data['success']);
        $this->assertSame(count($payload), $data['count']);

        // Estudiante A: C1 = 1.52, C2 = 2.42 (sin contaminacion de otraMateriaId), C3 = 0.00 => Materia = 3.94
        $this->assertEquals('1.52', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->value('nota_final'));
        $this->assertEquals('2.42', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $comp2)->value('nota_final'));
        $this->assertEquals('0.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('competencia_id', $compSinPivote)->value('nota_final'));
        $this->assertEqualsWithDelta(3.94, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estA)->where('materia_id', $materiaId)->where('periodo_id', $periodoComp)->value('nota_final'), 0.0001);

        // No debe haber creado registro en periodoActDiferente ni en otraMateriaId
        $this->assertDatabaseMissing('notas_finales_materias', [
            'estudiante_id' => $estA,
            'materia_id' => $materiaId,
            'periodo_id' => $periodoActDiferente,
        ]);
        $this->assertDatabaseMissing('notas_finales_competencias', [
            'estudiante_id' => $estA,
            'materia_id' => $otraMateriaId,
            'competencia_id' => $comp2,
        ]);

        // Estudiante B: omitir 'observacion' en act2b preservó 'NA' y actualizó valor a 4.0
        $notaB2b = DB::table('notas')->where('estudiante_id', $estB)->where('actividad_id', $act2b)->first();
        $this->assertSame('NA', $notaB2b->observacion);
        $this->assertEqualsWithDelta(4.0, (float) $notaB2b->valor, 0.0001);
        $this->assertEquals('0.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->value('nota_final'));
        $this->assertEquals('3.25', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('competencia_id', $comp2)->value('nota_final'));
        $this->assertEqualsWithDelta(3.25, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estB)->where('materia_id', $materiaId)->where('periodo_id', $periodoComp)->value('nota_final'), 0.0001);

        // Estudiante intacto no fue modificado
        $this->assertEquals('3.77', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estIntacto)->where('materia_id', $materiaId)->where('competencia_id', $comp1)->value('nota_final'));
    }

    public function test_upsert_ordena_filas_de_forma_determinista_y_sin_order_by_en_lecturas_batch(): void
    {
        $profesorId = $this->createUsuario('prof', 'Sort');
        $est1 = $this->createUsuario('est1', 'Sort');
        $est2 = $this->createUsuario('est2', 'Sort');
        $est3 = $this->createUsuario('est3', 'Sort');

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $comp1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $comp2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($materiaId, $comp1);
        $this->attachCompetenciaToMateria($materiaId, $comp2);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $comp1, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $comp2, $periodoId);

        foreach ([$est1, $est2, $est3] as $e) {
            $this->enrollEstudianteEnMateria($e, $materiaId);
        }
        $this->actingAsUsuario($profesorId, 'profesor');

        // Enviamos intencionalmente en orden inverso/desordenado
        $payload = [
            ['estudiante_id' => $est3, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $est1, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $est3, 'actividad_id' => $act1, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $est2, 'actividad_id' => $act1, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $est1, 'actividad_id' => $act1, 'valor' => 4.0, 'observacion' => null],
            ['estudiante_id' => $est2, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
        ];

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $controller = new notasActividadesController;
            $resp = $controller->saveNotasActividades(new Request(['notas' => $payload]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(200, $resp->getStatusCode());

        // Verificar que ninguna lectura batch usa ORDER BY innecesario
        foreach ($queries as $q) {
            if (str_starts_with(strtolower($q['query']), 'select')) {
                $this->assertStringNotContainsStringIgnoringCase('order by', $q['query']);
            }
        }

        // Verificar que los bindings del upsert en notas_finales_materias vienen ordenados por estudiante_id asc
        $upsertNfm = collect($queries)->first(fn ($q) => str_contains($q['query'], 'insert into `notas_finales_materias`'));
        $this->assertNotNull($upsertNfm);
        // Columnas ordenadas alfabeticamente por Laravel upsert: estudiante_id, materia_id, nota_final, periodo_id
        $estOrder = [$upsertNfm['bindings'][0], $upsertNfm['bindings'][4], $upsertNfm['bindings'][8]];
        $this->assertSame([$est1, $est2, $est3], $estOrder);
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
            $this->enrollEstudianteEnMateria($estId, $materiaId);
            foreach ($actividades as $actId) {
                $payload[] = [
                    'estudiante_id' => $estId,
                    'actividad_id' => $actId,
                    'valor' => 4.25,
                    'observacion' => null,
                ];
            }
        }

        $this->actingAsUsuario($profesorId, 'profesor');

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
        // 48 celdas: auth (2-3) + 1 upsert notas + 1 select actividades + 1 select notas + 1 upsert nfc + 1 select nfc + 1 upsert nfm
        $this->assertLessThanOrEqual(10, count($queries));
    }

    public function test_chunking_soporta_mas_de_200_estudiantes_y_mas_de_500_celdas(): void
    {
        $profesorId = $this->createUsuario('prof', 'Chunk');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $materia = DB::table('materias')->select('grado_id', 'grupo_id')->where('id', $materiaId)->first();

        // 210 estudiantes x 3 actividades = 630 celdas (>200 estudiantes y >500 filas de upsert)
        $estIds = [];
        $usuarioGradoRows = [];
        $now = now();
        for ($i = 0; $i < 210; $i++) {
            $estId = $this->createUsuario("ch{$i}", 'Chunk');
            $estIds[] = $estId;
            $usuarioGradoRows[] = [
                'usuario_id' => $estId,
                'grado_id' => $materia->grado_id,
                'grupo_id' => $materia->grupo_id,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        DB::table('usuario_grado')->insert($usuarioGradoRows);

        $payload = [];
        foreach ($estIds as $idx => $estId) {
            $v = ($idx % 2 === 0) ? 4.0 : 5.0;
            $payload[] = ['estudiante_id' => $estId, 'actividad_id' => $act1, 'valor' => $v, 'observacion' => null];
            $payload[] = ['estudiante_id' => $estId, 'actividad_id' => $act2, 'valor' => $v, 'observacion' => null];
            $payload[] = ['estudiante_id' => $estId, 'actividad_id' => $act3, 'valor' => $v, 'observacion' => null];
        }

        $this->actingAsUsuario($profesorId, 'profesor');
        $controller = new notasActividadesController;
        $resp = $controller->saveNotasActividades(new Request(['notas' => $payload]));

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertSame(630, $resp->getData(true)['count']);

        $this->assertSame(210, DB::table('notas_finales_competencias')
            ->where('materia_id', $materiaId)->where('competencia_id', $compId)->whereIn('estudiante_id', $estIds)->count());
        $this->assertSame(210, DB::table('notas_finales_materias')
            ->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->whereIn('estudiante_id', $estIds)->count());

        // Verificar primero, intermedio (>200) y último estudiante
        $this->assertEquals('2.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estIds[0])->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));
        $this->assertEquals('2.50', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estIds[209])->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));
    }

    public function test_notas_controller_save_valida_enteros_preserva_observacion_y_maneja_lote_vacio_y_duplicados(): void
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

        $this->enrollEstudianteEnMateria($estConObs, $materiaId);
        $this->enrollEstudianteEnMateria($estNormal, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        // estConObs ya tiene observacion 'NA' en act1 y una nota 4.0 sin observacion en act2
        $this->createNota($estConObs, $act1, 0.0, 'NA');
        $this->createNota($estConObs, $act2, 4.0, null);

        $controller = new NotasController;

        // Rechaza nota.id decimal ("5.9"), actividad_id no entero y notas no array con 422
        $decimalIdResp = $controller->save(new Request([
            'actividad_id' => $act1,
            'notas' => [['id' => '5.9', 'valor' => 4.0]],
        ]));
        $this->assertSame(422, $decimalIdResp->getStatusCode());

        $badActResp = $controller->save(new Request([
            'actividad_id' => 'abc',
            'notas' => [],
        ]));
        $this->assertSame(422, $badActResp->getStatusCode());

        $badNotasResp = $controller->save(new Request([
            'actividad_id' => $act1,
            'notas' => 'no-es-array',
        ]));
        $this->assertSame(422, $badNotasResp->getStatusCode());

        // Lote vacío sigue respondiendo 200 con count 0
        $emptyResp = $controller->save(new Request(['actividad_id' => $act1, 'notas' => []]));
        $this->assertSame(200, $emptyResp->getStatusCode());
        $this->assertSame(0, $emptyResp->getData(true)['count']);

        $resp = $controller->save(new Request([
            'actividad_id' => $act1,
            'notas' => [
                ['id' => $estConObs, 'valor' => 5.0],
                ['id' => $estNormal, 'valor' => 2.0],
                ['id' => $estNormal, 'valor' => 4.6], // duplicado: último valor gana
            ],
        ]));

        $this->assertSame(200, $resp->getStatusCode());
        $this->assertTrue($resp->getData(true)['success']);
        $this->assertSame(3, $resp->getData(true)['count']);

        // estConObs conserva observacion 'NA' en act1 -> promedio solo cuenta act2 (4.0) * 0.5 = 2.00
        $notaObs = DB::table('notas')->where('estudiante_id', $estConObs)->where('actividad_id', $act1)->first();
        $this->assertEqualsWithDelta(5.0, (float) $notaObs->valor, 0.0001);
        $this->assertSame('NA', $notaObs->observacion);
        $this->assertEquals('2.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estConObs)->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));

        // estNormal toma último valor 4.6 -> 4.6 * 0.5 = 2.30
        $this->assertEquals('2.30', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estNormal)->where('materia_id', $materiaId)->where('competencia_id', $compId)->value('nota_final'));
        $this->assertEqualsWithDelta(2.3, (float) DB::table('notas_finales_materias')
            ->where('estudiante_id', $estNormal)->where('materia_id', $materiaId)->where('periodo_id', $periodoId)->value('nota_final'), 0.0001);
    }

    public function test_autorizacion_por_recurso_y_limite_de_lote_en_ambos_controladores(): void
    {
        $profesorDueno = $this->createUsuario('profA', 'Auth');
        $profesorAjeno = $this->createUsuario('profB', 'Auth');
        $superAdminId = $this->createUsuario('admin', 'Auth');
        $estDelGrupo = $this->createUsuario('estIn', 'Auth');
        $estOtroGrupo = $this->createUsuario('estOut', 'Auth');

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorDueno);
        $compId = $this->createCompetencia($profesorDueno, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->enrollEstudianteEnMateria($estDelGrupo, $materiaId);

        $notasCtrl = new NotasController;
        $actCtrl = new notasActividadesController;

        // 1. Sin autenticar -> JSON 401 consistente en ambos controladores
        Auth::logout();
        $unauthNotas = $notasCtrl->save(new Request(['actividad_id' => $actId, 'notas' => [['id' => $estDelGrupo, 'valor' => 4.0]]]));
        $this->assertSame(401, $unauthNotas->getStatusCode());
        $this->assertFalse($unauthNotas->getData(true)['success']);
        $this->assertSame('auth', $unauthNotas->getData(true)['error_type']);

        $unauthAct = $actCtrl->saveNotasActividades(new Request(['notas' => [['estudiante_id' => $estDelGrupo, 'actividad_id' => $actId, 'valor' => 4.0, 'observacion' => null]]]));
        $this->assertSame(401, $unauthAct->getStatusCode());
        $this->assertFalse($unauthAct->getData(true)['success']);
        $this->assertSame('auth', $unauthAct->getData(true)['error_type']);

        // 2. Profesor ajeno -> JSON 403 en ambos controladores
        $this->actingAsUsuario($profesorAjeno, 'profesor');
        $ajenoNotas = $notasCtrl->save(new Request(['actividad_id' => $actId, 'notas' => [['id' => $estDelGrupo, 'valor' => 4.0]]]));
        $this->assertSame(403, $ajenoNotas->getStatusCode());
        $this->assertFalse($ajenoNotas->getData(true)['success']);
        $this->assertSame('auth', $ajenoNotas->getData(true)['error_type']);

        $ajenoAct = $actCtrl->saveNotasActividades(new Request(['notas' => [['estudiante_id' => $estDelGrupo, 'actividad_id' => $actId, 'valor' => 4.0, 'observacion' => null]]]));
        $this->assertSame(403, $ajenoAct->getStatusCode());
        $this->assertFalse($ajenoAct->getData(true)['success']);
        $this->assertSame('auth', $ajenoAct->getData(true)['error_type']);

        // 3. Rol finanzas (no administrativo académico) -> JSON 403
        $finanzasId = $this->createUsuario('fin', 'Auth');
        $this->actingAsUsuario($finanzasId, 'finanzas');
        $finResp = $actCtrl->saveNotasActividades(new Request(['notas' => [['estudiante_id' => $estDelGrupo, 'actividad_id' => $actId, 'valor' => 4.0, 'observacion' => null]]]));
        $this->assertSame(403, $finResp->getStatusCode());
        $this->assertSame('auth', $finResp->getData(true)['error_type']);

        // 4. Profesor dueño pero estudiante fuera del grado/grupo -> JSON 403 en ambos
        $this->actingAsUsuario($profesorDueno, 'profesor');
        $outNotas = $notasCtrl->save(new Request(['actividad_id' => $actId, 'notas' => [['id' => $estOtroGrupo, 'valor' => 4.0]]]));
        $this->assertSame(403, $outNotas->getStatusCode());
        $this->assertFalse($outNotas->getData(true)['success']);
        $this->assertSame('auth', $outNotas->getData(true)['error_type']);

        $outAct = $actCtrl->saveNotasActividades(new Request(['notas' => [['estudiante_id' => $estOtroGrupo, 'actividad_id' => $actId, 'valor' => 4.0, 'observacion' => null]]]));
        $this->assertSame(403, $outAct->getStatusCode());
        $this->assertFalse($outAct->getData(true)['success']);
        $this->assertSame('auth', $outAct->getData(true)['error_type']);

        // 5. Actividad inexistente (y lote mixto válida + inexistente) -> JSON 404 y cero escrituras parciales
        $actividadInexistente = (int) DB::table('actividades')->max('id') + 999999;
        $notFoundNotas = $notasCtrl->save(new Request([
            'actividad_id' => $actividadInexistente,
            'notas' => [['id' => $estDelGrupo, 'valor' => 4.5]],
        ]));
        $this->assertSame(404, $notFoundNotas->getStatusCode());
        $this->assertFalse($notFoundNotas->getData(true)['success']);
        $this->assertSame('not_found', $notFoundNotas->getData(true)['error_type']);

        $notFoundAct = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estDelGrupo, 'actividad_id' => $actId, 'valor' => 4.5, 'observacion' => null],
                ['estudiante_id' => $estDelGrupo, 'actividad_id' => $actividadInexistente, 'valor' => 4.5, 'observacion' => null],
            ],
        ]));
        $this->assertSame(404, $notFoundAct->getStatusCode());
        $this->assertFalse($notFoundAct->getData(true)['success']);
        $this->assertSame('not_found', $notFoundAct->getData(true)['error_type']);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estDelGrupo, 'actividad_id' => $actId]);

        // 6. Lote mayor a 2000 elementos -> 422 en ambos
        $excedido = array_fill(0, 2001, [
            'estudiante_id' => $estDelGrupo,
            'actividad_id' => $actId,
            'valor' => 4.0,
            'observacion' => null,
        ]);
        $this->assertSame(422, $actCtrl->saveNotasActividades(new Request(['notas' => $excedido]))->getStatusCode());
        $this->assertSame(422, $notasCtrl->save(new Request([
            'actividad_id' => $actId,
            'notas' => array_fill(0, 2001, ['id' => $estDelGrupo, 'valor' => 4.0]),
        ]))->getStatusCode());

        // 7. Super-Admin puede guardar sobre cualquier actividad/estudiante válido en ambos controladores
        $this->actingAsUsuario($superAdminId, 'Super-Admin');
        $adminResp = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estOtroGrupo, 'actividad_id' => $actId, 'valor' => 4.0, 'observacion' => null],
            ],
        ]));
        $this->assertSame(200, $adminResp->getStatusCode());

        $adminNotasResp = $notasCtrl->save(new Request([
            'actividad_id' => $actId,
            'notas' => [['id' => $estOtroGrupo, 'valor' => 4.2]],
        ]));
        $this->assertSame(200, $adminNotasResp->getStatusCode());

        // 8. Rol 'administrador' y variante capitalizada 'Administrador' también están autorizados (case-insensitive)
        $adminRoleId = DB::table('roles')->where('name', 'administrador')->value('id');
        if ($adminRoleId === null) {
            $adminRoleId = DB::table('roles')->insertGetId([
                'name' => 'administrador',
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        foreach (['administrador', 'Administrador'] as $idx => $roleAlias) {
            DB::table('roles')->where('id', $adminRoleId)->update(['name' => $roleAlias]);
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

            $aliasUserId = $this->createUsuario("admAlias{$idx}", 'Auth');
            $this->actingAsUsuario($aliasUserId, $roleAlias);

            $aliasRespAct = $actCtrl->saveNotasActividades(new Request([
                'notas' => [
                    ['estudiante_id' => $estOtroGrupo, 'actividad_id' => $actId, 'valor' => 4.3, 'observacion' => null],
                ],
            ]));
            $this->assertSame(200, $aliasRespAct->getStatusCode());

            $aliasRespNotas = $notasCtrl->save(new Request([
                'actividad_id' => $actId,
                'notas' => [['id' => $estOtroGrupo, 'valor' => 4.4]],
            ]));
            $this->assertSame(200, $aliasRespNotas->getStatusCode());
        }
    }

    public function test_deduplicacion_con_observacion_seguida_de_item_sin_clave_preserva_observacion_y_actualiza_valor(): void
    {
        $profesorId = $this->createUsuario('prof', 'DedupObs');
        $estId = $this->createUsuario('est', 'DedupObs');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->enrollEstudianteEnMateria($estId, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        // Pre-sembramos act2 con 'NA' para verificar el caso inverso: [sin clave] -> [observacion => null]
        $this->createNota($estId, $act2, 1.0, 'NA');

        $controller = new notasActividadesController;
        $resp = $controller->saveNotasActividades(new Request([
            'notas' => [
                // Duplicado 1: primero con observacion 'NA', luego sin clave observacion -> conserva 'NA' y actualiza valor a 4.75
                ['estudiante_id' => $estId, 'actividad_id' => $act1, 'valor' => 1.0, 'observacion' => 'NA'],
                ['estudiante_id' => $estId, 'actividad_id' => $act1, 'valor' => 4.75],
                // Duplicado 2: primero sin clave, luego con observacion => null -> limpia 'NA' y actualiza valor a 4.0
                ['estudiante_id' => $estId, 'actividad_id' => $act2, 'valor' => 2.0],
                ['estudiante_id' => $estId, 'actividad_id' => $act2, 'valor' => 4.0, 'observacion' => null],
            ],
        ]));

        $this->assertSame(200, $resp->getStatusCode());

        $nota1 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act1)->first();
        $this->assertSame('NA', $nota1->observacion);
        $this->assertEqualsWithDelta(4.75, (float) $nota1->valor, 0.0001);

        $nota2 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act2)->first();
        $this->assertNull($nota2->observacion);
        $this->assertEqualsWithDelta(4.0, (float) $nota2->valor, 0.0001);

        // Solo act2 cuenta en el promedio (act1 tiene observacion 'NA'): 4.0 * 0.5 = 2.00
        $this->assertEquals('2.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estId)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compId)
            ->value('nota_final'));
    }

    public function test_rollback_atomico_y_ocultamiento_de_detalles_en_produccion(): void
    {
        $adminId = $this->createUsuario('admin', 'Rollback');
        $estValido = $this->createUsuario('estOk', 'Rollback');
        $estInexistente = (int) DB::table('usuarios')->max('id') + 999999;

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($adminId);
        $compId = $this->createCompetencia($adminId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->actingAsUsuario($adminId, 'Super-Admin');
        $prevDebug = config('app.debug');
        config(['app.debug' => false]);

        try {
            // saveNotasActividades: falla FK de estInexistente dentro de transacción -> revierte estValido
            $actCtrl = new notasActividadesController;
            $respAct = $actCtrl->saveNotasActividades(new Request([
                'notas' => [
                    ['estudiante_id' => $estValido, 'actividad_id' => $actId, 'valor' => 4.5, 'observacion' => null],
                    ['estudiante_id' => $estInexistente, 'actividad_id' => $actId, 'valor' => 4.5, 'observacion' => null],
                ],
            ]));
            $this->assertSame(500, $respAct->getStatusCode());
            $actData = $respAct->getData(true);
            $this->assertFalse($actData['success']);
            $this->assertArrayNotHasKey('errors', $actData);
            $this->assertDatabaseMissing('notas', ['estudiante_id' => $estValido, 'actividad_id' => $actId]);

            // NotasController::save: falla FK de estInexistente -> 500 database, sin error_details en prod
            $notasCtrl = new NotasController;
            $respNotas = $notasCtrl->save(new Request([
                'actividad_id' => $actId,
                'notas' => [
                    ['id' => $estValido, 'valor' => 4.5],
                    ['id' => $estInexistente, 'valor' => 4.5],
                ],
            ]));
            $this->assertSame(500, $respNotas->getStatusCode());
            $notasData = $respNotas->getData(true);
            $this->assertFalse($notasData['success']);
            $this->assertSame('database', $notasData['error_type']);
            $this->assertArrayNotHasKey('error_details', $notasData);
            $this->assertDatabaseMissing('notas', ['estudiante_id' => $estValido, 'actividad_id' => $actId]);
        } finally {
            config(['app.debug' => $prevDebug]);
        }
    }

    public function test_update_notas_finales_batch_maneja_vacio_y_no_deja_transaccion_abierta_ante_fallo(): void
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
        $levelBefore = DB::transactionLevel();

        try {
            NotaFinalService::updateNotasFinalesBatch([
                ['estudiante_id' => $estId, 'actividad_id' => $actividadInexistente],
            ]);
            $this->fail('Se esperaba RuntimeException para actividad inexistente.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString((string) $actividadInexistente, $e->getMessage());
        }

        $this->assertSame($levelBefore, DB::transactionLevel());
    }

    public function test_calcular_notas_service_batch_coincide_con_metodos_individuales_en_competencias_y_materias_periodo(): void
    {
        $profesorId = $this->createUsuario('prof', 'CalcBatch');
        $estA = $this->createUsuario('estA', 'CalcBatch');
        $estB = $this->createUsuario('estB', 'CalcBatch');
        $periodo1 = $this->createPeriodo();
        $periodo2 = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materia1 = $this->createMateria($profesorId);
        $materia2 = $this->createMateria($profesorId);

        $comp1P1 = $this->createCompetencia($profesorId, $periodo1, 33);
        $comp2P1 = $this->createCompetencia($profesorId, $periodo1, 67);
        $compP2 = $this->createCompetencia($profesorId, $periodo2, 100);
        $this->attachCompetenciaToMateria($materia1, $comp1P1);
        $this->attachCompetenciaToMateria($materia1, $comp2P1);
        $this->attachCompetenciaToMateria($materia2, $comp1P1);
        $this->attachCompetenciaToMateria($materia1, $compP2);

        $act1a = $this->createActividad($tipoNotaId, $materia1, $comp1P1, $periodo1);
        $act1b = $this->createActividad($tipoNotaId, $materia1, $comp1P1, $periodo1);
        $act2a = $this->createActividad($tipoNotaId, $materia1, $comp2P1, $periodo1);
        $actM2 = $this->createActividad($tipoNotaId, $materia2, $comp1P1, $periodo1);

        $this->createNota($estA, $act1a, 3.333, null);
        $this->createNota($estA, $act1b, 4.555, null);
        $this->createNota($estA, $act2a, 0.0, null);
        $this->createNota($estA, $actM2, 4.8, null);
        $this->createNota($estB, $act1a, 4.0, 'Excusa');

        $service = new CalcularNotasService;

        $this->assertSame([], $service->calcularNotasCompetenciasBatch([]));
        $this->assertSame([], $service->calcularNotasMateriasPeriodoBatch([]));

        $combosComp = [
            ['estudiante' => $estA, 'materia' => $materia1, 'competencia' => $comp1P1],
            ['estudiante' => $estA, 'materia' => $materia1, 'competencia' => $comp2P1],
            ['estudiante' => $estA, 'materia' => $materia2, 'competencia' => $comp1P1],
            ['estudiante' => $estB, 'materia' => $materia1, 'competencia' => $comp1P1],
        ];

        $batchComp = $service->calcularNotasCompetenciasBatch($combosComp);
        foreach ($combosComp as $combo) {
            $key = "{$combo['estudiante']}:{$combo['materia']}:{$combo['competencia']}";
            $this->assertSame($service->calcularNotasCompetencia($combo), $batchComp[$key]);
        }

        // Poblar notas_finales_competencias para probar paridad de calcularNotasMateriasPeriodoBatch()
        DB::table('notas_finales_competencias')->insert([
            ['estudiante_id' => $estA, 'materia_id' => $materia1, 'competencia_id' => $comp1P1, 'nota_final' => 1.30, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $materia1, 'competencia_id' => $comp2P1, 'nota_final' => 2.45, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $materia1, 'competencia_id' => $compP2, 'nota_final' => 4.10, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $materia2, 'competencia_id' => $comp1P1, 'nota_final' => 1.58, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $combosMat = [
            ['estudiante' => $estA, 'materia' => $materia1, 'periodo' => $periodo1],
            ['estudiante' => $estA, 'materia' => $materia1, 'periodo' => $periodo2],
            ['estudiante' => $estA, 'materia' => $materia2, 'periodo' => $periodo1],
            ['estudiante' => $estB, 'materia' => $materia1, 'periodo' => $periodo1], // sin registros -> 0
        ];

        $batchMat = $service->calcularNotasMateriasPeriodoBatch($combosMat);
        foreach ($combosMat as $combo) {
            $key = "{$combo['estudiante']}:{$combo['materia']}:{$combo['periodo']}";
            $this->assertEqualsWithDelta(
                $service->calcularNotasMateriaPeriodo($combo),
                $batchMat[$key],
                0.000001
            );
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

        $this->enrollEstudianteEnMateria($estId, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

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

    public function test_rango_numerico_0_1_a_10_y_normalizacion_na_en_ambos_controladores(): void
    {
        $profesorId = $this->createUsuario('prof', 'Rango');
        $estId = $this->createUsuario('est', 'Rango');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act4 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->enrollEstudianteEnMateria($estId, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        $actCtrl = new notasActividadesController;
        $notasCtrl = new NotasController;

        // Valores inválidos: 0, -1, 10.1 -> rechazados con 422 en ambos controladores
        foreach ([0, -1, 10.1] as $valorInvalido) {
            $respAct = $actCtrl->saveNotasActividades(new Request([
                'notas' => [
                    ['estudiante_id' => $estId, 'actividad_id' => $act1, 'valor' => $valorInvalido, 'observacion' => null],
                ],
            ]));
            $this->assertSame(422, $respAct->getStatusCode(), "saveNotasActividades debe rechazar valor {$valorInvalido}");

            $respNotas = $notasCtrl->save(new Request([
                'actividad_id' => $act1,
                'notas' => [
                    ['id' => $estId, 'valor' => $valorInvalido],
                ],
            ]));
            $this->assertSame(422, $respNotas->getStatusCode(), "NotasController::save debe rechazar valor {$valorInvalido}");
        }

        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estId, 'actividad_id' => $act1]);

        // Valores válidos en saveNotasActividades: 0.1, 10, NA (sin valor, valor '' y valor null)
        $act5 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act6 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $respValidAct = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estId, 'actividad_id' => $act1, 'valor' => 0.1, 'observacion' => null],
                ['estudiante_id' => $estId, 'actividad_id' => $act2, 'valor' => 10, 'observacion' => null],
                ['estudiante_id' => $estId, 'actividad_id' => $act3, 'observacion' => 'na'],
                ['estudiante_id' => $estId, 'actividad_id' => $act5, 'valor' => '', 'observacion' => 'NA'],
                ['estudiante_id' => $estId, 'actividad_id' => $act6, 'valor' => null, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(200, $respValidAct->getStatusCode());

        $nota1 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act1)->first();
        $nota2 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act2)->first();
        $nota3 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act3)->first();
        $nota5 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act5)->first();
        $nota6 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act6)->first();

        $this->assertEqualsWithDelta(0.1, (float) $nota1->valor, 0.0001);
        $this->assertNull($nota1->observacion);
        $this->assertEqualsWithDelta(10.0, (float) $nota2->valor, 0.0001);
        $this->assertNull($nota2->observacion);
        $this->assertEqualsWithDelta(0.0, (float) $nota3->valor, 0.0001);
        $this->assertSame('NA', $nota3->observacion);
        $this->assertEqualsWithDelta(0.0, (float) $nota5->valor, 0.0001);
        $this->assertSame('NA', $nota5->observacion);
        $this->assertEqualsWithDelta(0.0, (float) $nota6->valor, 0.0001);
        $this->assertSame('NA', $nota6->observacion);

        // Valores válidos en NotasController::save: 0.1, 10 y NA (normaliza valor a 0 y observacion a 'NA')
        $respValidNotas1 = $notasCtrl->save(new Request([
            'actividad_id' => $act1,
            'notas' => [['id' => $estId, 'valor' => 0.1]],
        ]));
        $this->assertSame(200, $respValidNotas1->getStatusCode());

        $respValidNotas2 = $notasCtrl->save(new Request([
            'actividad_id' => $act2,
            'notas' => [['id' => $estId, 'valor' => 10]],
        ]));
        $this->assertSame(200, $respValidNotas2->getStatusCode());

        $respValidNotasNa = $notasCtrl->save(new Request([
            'actividad_id' => $act4,
            'notas' => [['id' => $estId, 'valor' => 5, 'observacion' => ' na ']],
        ]));
        $this->assertSame(200, $respValidNotasNa->getStatusCode());

        $nota4 = DB::table('notas')->where('estudiante_id', $estId)->where('actividad_id', $act4)->first();
        $this->assertEqualsWithDelta(0.0, (float) $nota4->valor, 0.0001);
        $this->assertSame('NA', $nota4->observacion);
    }

    public function test_p18_rechaza_todas_las_notas_de_competencia_en_na_con_422_y_rollback_en_ambos_controladores(): void
    {
        $profesorId = $this->createUsuario('prof', 'P18');
        $estA = $this->createUsuario('estA', 'P18');
        $estB = $this->createUsuario('estB', 'P18');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act4 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->enrollEstudianteEnMateria($estA, $materiaId);
        $this->enrollEstudianteEnMateria($estB, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        $actCtrl = new notasActividadesController;
        $notasCtrl = new NotasController;

        // 1. Lote nuevo en saveNotasActividades: estA tiene todas en NA + estB tiene nota válida -> debe fallar 422 y revertir TODO
        $respNuevo = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estB, 'actividad_id' => $act1, 'valor' => 9.0, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act1, 'valor' => 0, 'observacion' => 'NA'],
                ['estudiante_id' => $estA, 'actividad_id' => $act2, 'valor' => 0, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(422, $respNuevo->getStatusCode());
        $dataNuevo = $respNuevo->getData(true);
        $this->assertFalse($dataNuevo['success']);
        $this->assertSame('El estudiante debe tener al menos una nota', $dataNuevo['message']);
        // Rollback atómico: no persiste ni estA ni estB
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estA, 'actividad_id' => $act1]);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estB, 'actividad_id' => $act1]);

        // 2. Guardar combinación válida (10, 9, 5, NA) => promedio 8.0 * 0.5 = 4.00
        $respValido = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estA, 'actividad_id' => $act1, 'valor' => 10, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act2, 'valor' => 9, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act3, 'valor' => 5, 'observacion' => null],
                ['estudiante_id' => $estA, 'actividad_id' => $act4, 'valor' => 0, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(200, $respValido->getStatusCode());
        $this->assertEquals('4.00', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estA)
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compId)
            ->value('nota_final'));

        // 3. Actualizar todas las notas numéricas existentes de estA a NA en saveNotasActividades -> 422 + rollback
        $respUpdateNa = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estA, 'actividad_id' => $act1, 'valor' => 0, 'observacion' => 'NA'],
                ['estudiante_id' => $estA, 'actividad_id' => $act2, 'valor' => 0, 'observacion' => 'NA'],
                ['estudiante_id' => $estA, 'actividad_id' => $act3, 'valor' => 0, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(422, $respUpdateNa->getStatusCode());
        $this->assertSame('El estudiante debe tener al menos una nota', $respUpdateNa->getData(true)['message']);
        // Las notas previas de estA siguen intactas tras el rollback
        $this->assertNull(DB::table('notas')->where('estudiante_id', $estA)->where('actividad_id', $act1)->value('observacion'));
        $this->assertEqualsWithDelta(10.0, (float) DB::table('notas')->where('estudiante_id', $estA)->where('actividad_id', $act1)->value('valor'), 0.0001);

        // 4. NotasController::save: dejar a estB con una sola nota en NA -> 422 + rollback
        $respNotasCtrlNuevo = $notasCtrl->save(new Request([
            'actividad_id' => $act1,
            'notas' => [
                ['id' => $estB, 'valor' => 0, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(422, $respNotasCtrlNuevo->getStatusCode());
        $this->assertSame('El estudiante debe tener al menos una nota', $respNotasCtrlNuevo->getData(true)['message']);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estB, 'actividad_id' => $act1]);

        // 5. NotasController::save: actualizar la única nota numérica existente de estB a NA -> 422 + rollback
        $this->assertSame(200, $notasCtrl->save(new Request([
            'actividad_id' => $act1,
            'notas' => [['id' => $estB, 'valor' => 7.5]],
        ]))->getStatusCode());

        $respNotasCtrlUpdate = $notasCtrl->save(new Request([
            'actividad_id' => $act1,
            'notas' => [['id' => $estB, 'valor' => 0, 'observacion' => 'NA']],
        ]));
        $this->assertSame(422, $respNotasCtrlUpdate->getStatusCode());
        $this->assertSame('El estudiante debe tener al menos una nota', $respNotasCtrlUpdate->getData(true)['message']);
        $notaB = DB::table('notas')->where('estudiante_id', $estB)->where('actividad_id', $act1)->first();
        $this->assertEqualsWithDelta(7.5, (float) $notaB->valor, 0.0001);
        $this->assertNull($notaB->observacion);

        // 6. P-18 con combinación mixta de observación no-NA ('Excusa') + 'NA' y cero notas con observacion IS NULL -> 422 + rollback
        $estC = $this->createUsuario('estC', 'P18');
        $this->enrollEstudianteEnMateria($estC, $materiaId);

        $respExcusaMasNa = $actCtrl->saveNotasActividades(new Request([
            'notas' => [
                ['estudiante_id' => $estC, 'actividad_id' => $act1, 'valor' => 5.0, 'observacion' => 'Excusa'],
                ['estudiante_id' => $estC, 'actividad_id' => $act2, 'valor' => 0, 'observacion' => 'NA'],
            ],
        ]));
        $this->assertSame(422, $respExcusaMasNa->getStatusCode());
        $this->assertSame('El estudiante debe tener al menos una nota', $respExcusaMasNa->getData(true)['message']);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estC, 'actividad_id' => $act1]);
        $this->assertDatabaseMissing('notas', ['estudiante_id' => $estC, 'actividad_id' => $act2]);
    }

    public function test_save_notas_actividades_rechaza_claves_asociativas_con_puntos_para_evitar_bypass_de_rango(): void
    {
        $profesorId = $this->createUsuario('prof', 'DotKey');
        $estId = $this->createUsuario('est', 'DotKey');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        $this->enrollEstudianteEnMateria($estId, $materiaId);
        $this->actingAsUsuario($profesorId, 'profesor');

        $actCtrl = new notasActividadesController;

        foreach ([999, 0] as $valorInvalido) {
            $resp = $actCtrl->saveNotasActividades(new Request([
                'notas' => [
                    'a.b' => [
                        'estudiante_id' => $estId,
                        'actividad_id' => $actId,
                        'valor' => $valorInvalido,
                        'observacion' => null,
                    ],
                ],
            ]));

            $this->assertSame(422, $resp->getStatusCode());
            $this->assertFalse($resp->getData(true)['success']);
            $this->assertSame('validation', $resp->getData(true)['error_type']);
        }

        $this->assertDatabaseMissing('notas', [
            'estudiante_id' => $estId,
            'actividad_id' => $actId,
        ]);
    }

    public function test_get_notas_estudiantes_calcula_promedio_excluyendo_na_y_vacias(): void
    {
        $profesorId = $this->createUsuario('prof', 'PromVis');
        $estConNa = $this->createUsuario('estNa', 'PromVis');
        $estParcial = $this->createUsuario('estParc', 'PromVis');
        $estSinNotas = $this->createUsuario('estVacio', 'PromVis');

        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);

        $act1 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act2 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act3 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);
        $act4 = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        DB::table('roles')->insertOrIgnore([
            'id' => 2,
            'name' => 'estudiante',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([$estConNa, $estParcial, $estSinNotas] as $estId) {
            $this->enrollEstudianteEnMateria($estId, $materiaId);
            DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => 2,
                'model_type' => Usuario::class,
                'model_id' => $estId,
            ]);
        }

        // estConNa: 10, 9, 5 y NA => promedio 8
        $this->createNota($estConNa, $act1, 10.0, null);
        $this->createNota($estConNa, $act2, 9.0, null);
        $this->createNota($estConNa, $act3, 5.0, null);
        $this->createNota($estConNa, $act4, 0.0, 'NA');

        // estParcial: 9 y 7 (dos actividades vacías sin registro en notas) => promedio 8
        $this->createNota($estParcial, $act1, 9.0, null);
        $this->createNota($estParcial, $act2, 7.0, null);

        $controller = new notasActividadesController;
        $controller->materia_id = $materiaId;
        $controller->competencia_id = $compId;

        $resultados = $controller->getNotasEstudiantes()->keyBy('estudiante_id');

        $filaNa = $resultados->get($estConNa);
        $this->assertNotNull($filaNa);
        $this->assertSame(8.0, $filaNa['promedio']);
        $this->assertSame('NA', $filaNa['actividades']->firstWhere('actividad_id', $act4)['comment']);

        $filaParcial = $resultados->get($estParcial);
        $this->assertNotNull($filaParcial);
        $this->assertSame(8.0, $filaParcial['promedio']);
        $this->assertSame('', $filaParcial['actividades']->firstWhere('actividad_id', $act3)['valor']);
        $this->assertSame('', $filaParcial['actividades']->firstWhere('actividad_id', $act4)['valor']);

        $filaVacio = $resultados->get($estSinNotas);
        $this->assertNotNull($filaVacio);
        $this->assertSame('—', $filaVacio['promedio']);
        $this->assertSame('', $filaVacio['actividades']->firstWhere('actividad_id', $act1)['valor']);
    }

    public function test_notas_controller_save_apply_to_all_aplica_a_todos_activos_excluye_retirados_valida_rango_y_autorizacion(): void
    {
        $profesorDueno = $this->createUsuario('profAll', 'ApplyAll');
        $profesorAjeno = $this->createUsuario('profOut', 'ApplyAll');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorDueno);
        $compId = $this->createCompetencia($profesorDueno, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        DB::table('roles')->insertOrIgnore([
            'id' => 2,
            'name' => 'estudiante',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Crear 35 estudiantes activos (> 30 de la paginación DataTables) + 1 retirado
        $activosIds = [];
        for ($i = 0; $i < 35; $i++) {
            $estId = $this->createUsuario("act{$i}", 'ApplyAll');
            $activosIds[] = $estId;
            $this->enrollEstudianteEnMateria($estId, $materiaId);
            DB::table('model_has_roles')->insertOrIgnore([
                'role_id' => 2,
                'model_type' => Usuario::class,
                'model_id' => $estId,
            ]);
        }

        $retiradoId = $this->createUsuario('retirado', 'ApplyAll');
        $this->enrollEstudianteEnMateria($retiradoId, $materiaId);
        DB::table('model_has_roles')->insertOrIgnore([
            'role_id' => 2,
            'model_type' => Usuario::class,
            'model_id' => $retiradoId,
        ]);
        DB::table('usuarios')->where('id', $retiradoId)->update(['retirado' => true]);

        // El primer estudiante activo tenía 'NA' previo y el segundo tenía 'Excusa'
        $this->createNota($activosIds[0], $actId, 0.0, 'NA');
        $this->createNota($activosIds[1], $actId, 5.0, 'Excusa');

        $controller = new NotasController;

        // 1. Profesor ajeno -> 403
        $this->actingAsUsuario($profesorAjeno, 'profesor');
        $respAjeno = $controller->save(new Request([
            'actividad_id' => $actId,
            'apply_to_all' => true,
            'valor_para_todos' => 8.5,
        ]));
        $this->assertSame(403, $respAjeno->getStatusCode());
        $this->assertFalse($respAjeno->getData(true)['success']);

        // 2. Profesor dueño con valores fuera de rango 0.1–10 -> 422
        $this->actingAsUsuario($profesorDueno, 'profesor');
        foreach ([0, -1, 10.1, 'abc', null] as $valorInvalido) {
            $respInvalido = $controller->save(new Request([
                'actividad_id' => $actId,
                'apply_to_all' => true,
                'valor_para_todos' => $valorInvalido,
            ]));
            $this->assertSame(422, $respInvalido->getStatusCode(), 'apply_to_all debe rechazar valor inválido');
        }

        // 3. Profesor dueño con actividad inexistente -> 404
        $actividadInexistente = (int) DB::table('actividades')->max('id') + 999999;
        $respNotFound = $controller->save(new Request([
            'actividad_id' => $actividadInexistente,
            'apply_to_all' => true,
            'valor_para_todos' => 8.0,
        ]));
        $this->assertSame(404, $respNotFound->getStatusCode());

        // 4. Profesor dueño con valor válido 8.5 -> aplica a los 35 activos y excluye al retirado
        $respOk = $controller->save(new Request([
            'actividad_id' => $actId,
            'apply_to_all' => true,
            'valor_para_todos' => 8.5,
        ]));
        $this->assertSame(200, $respOk->getStatusCode());
        $dataOk = $respOk->getData(true);
        $this->assertTrue($dataOk['success']);
        $this->assertSame(35, $dataOk['count']);

        $notasGuardadas = DB::table('notas')
            ->where('actividad_id', $actId)
            ->whereIn('estudiante_id', $activosIds)
            ->get()
            ->keyBy('estudiante_id');

        $this->assertCount(35, $notasGuardadas);
        foreach ($activosIds as $estId) {
            $this->assertEqualsWithDelta(8.5, (float) $notasGuardadas->get($estId)->valor, 0.0001);
        }

        // El estudiante que tenía 'NA' ahora tiene observacion NULL (nota válida)
        $this->assertNull($notasGuardadas->get($activosIds[0])->observacion);
        // El estudiante que tenía otra observación no-NA ('Excusa') la conserva
        $this->assertSame('Excusa', $notasGuardadas->get($activosIds[1])->observacion);

        // El estudiante retirado NO recibió nota
        $this->assertDatabaseMissing('notas', [
            'estudiante_id' => $retiradoId,
            'actividad_id' => $actId,
        ]);

        // Recalcula notas finales para los activos (ej. 8.5 * 0.5 = 4.25)
        $this->assertEquals('4.25', DB::table('notas_finales_competencias')
            ->where('estudiante_id', $activosIds[34])
            ->where('materia_id', $materiaId)
            ->where('competencia_id', $compId)
            ->value('nota_final'));
    }

    public function test_notas_controller_save_apply_to_all_en_grupo_sin_estudiantes_activos_responde_200_con_count_cero(): void
    {
        $profesorId = $this->createUsuario('profEmpty', 'ApplyEmpty');
        $periodoId = $this->createPeriodo();
        $tipoNotaId = $this->createTipoNota();
        $materiaId = $this->createMateria($profesorId);
        $compId = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($materiaId, $compId);
        $actId = $this->createActividad($tipoNotaId, $materiaId, $compId, $periodoId);

        // Solo un estudiante retirado en el grupo -> 0 estudiantes activos
        DB::table('roles')->insertOrIgnore([
            'id' => 2,
            'name' => 'estudiante',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $retiradoId = $this->createUsuario('retOnly', 'ApplyEmpty');
        $this->enrollEstudianteEnMateria($retiradoId, $materiaId);
        DB::table('model_has_roles')->insertOrIgnore([
            'role_id' => 2,
            'model_type' => Usuario::class,
            'model_id' => $retiradoId,
        ]);
        DB::table('usuarios')->where('id', $retiradoId)->update(['retirado' => true]);

        $this->actingAsUsuario($profesorId, 'profesor');
        $controller = new NotasController;

        $resp = $controller->save(new Request([
            'actividad_id' => $actId,
            'apply_to_all' => true,
            'valor_para_todos' => 7.5,
        ]));

        $this->assertSame(200, $resp->getStatusCode());
        $data = $resp->getData(true);
        $this->assertTrue($data['success']);
        $this->assertSame(0, $data['count']);
        $this->assertSame(0, DB::table('notas')->where('actividad_id', $actId)->count());
    }
}
