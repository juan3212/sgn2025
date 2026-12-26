<?php

namespace Tests\Unit\Services;

use App\Exports\InformeMateriasReprobadasExport;
use App\Http\Controllers\administrador\informesController;
use App\Livewire\Pages\Administrador\InformeMaterias;
use App\Models\Materia;
use App\Models\Usuario;
use App\Services\CambiarGradoUsuarioService;
use App\Services\ExportDataService;
use App\Services\InformeNotasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;
use Throwable;

/**
 * Tests de equivalencia y regresión para InformeNotasService y eliminación de
 * instancias directas `new Controller()` en servicios y componentes Livewire (Fase B3).
 *
 * Usa DatabaseTransactions sobre la BD aislada `sgn_test` (vía phpunit.xml, sin RefreshDatabase).
 */
class InformeNotasServiceTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    protected function tearDown(): void
    {
        DB::disableQueryLog();
        Carbon::setTestNow();
        Auth::logout();
        parent::tearDown();
    }

    private function assignRoleByName(int $usuarioId, string $roleName): void
    {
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

    private function createGradoAndGrupo(string $suffix): array
    {
        $seq = $this->nextSequence();

        $gradoId = DB::table('grados')->insertGetId([
            'grado' => "TEST_B3_GRADO_{$suffix}_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $grupoId = DB::table('grupos')->insertGetId([
            'grupo' => "TEST_B3_GRUPO_{$suffix}_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$gradoId, $grupoId];
    }

    private function createMateriaForGradoGrupo(int $profesorId, int $gradoId, int $grupoId, string $nombreMateria, ?int $baseMateriaId = null): array
    {
        $seq = $this->nextSequence();
        $baseId = $baseMateriaId ?? DB::table('base_materia')->insertGetId([
            'nombre_materia' => "{$nombreMateria}_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $materiaId = DB::table('materias')->insertGetId([
            'materia_id' => $baseId,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'intensidad_horaria' => 4,
            'profesor_id' => $profesorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $nombreReal = (string) DB::table('base_materia')->where('id', $baseId)->value('nombre_materia');

        return [
            'id' => $materiaId,
            'base_id' => $baseId,
            'nombre' => $nombreReal,
        ];
    }

    public function test_informe_notas_service_es_equivalente_entre_servicio_export_data_controlador_y_livewire(): void
    {
        $profesorId = $this->createUsuario('prof_b3', 'Docente');
        $this->assignRoleByName($profesorId, 'profesor');

        [$gradoId, $grupoId] = $this->createGradoAndGrupo('EQ');
        $periodoId = $this->createPeriodo('TEST_B3_P1_'.uniqid('', true));

        $mat1 = $this->createMateriaForGradoGrupo($profesorId, $gradoId, $grupoId, 'Matematicas');
        $mat2 = $this->createMateriaForGradoGrupo($profesorId, $gradoId, $grupoId, 'Ciencias');
        $mat3 = $this->createMateriaForGradoGrupo($profesorId, $gradoId, $grupoId, 'Historia');
        $mat4 = $this->createMateriaForGradoGrupo($profesorId, $gradoId, $grupoId, 'Ingles');

        // Estudiante A: pierde 3 materias (mat1=4.0, mat2=5.5 tras recuperacion, mat3=3.2), aprueba mat4 por recuperacion (4.5 -> 6.5)
        $estA = $this->createUsuario('estA_b3', 'ReprobadoTres');
        $this->assignRoleByName($estA, 'estudiante');
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estA,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Estudiante B: pierde solo 1 materia (mat1=5.0), aprueba mat2=7.0
        $estB = $this->createUsuario('estB_b3', 'ReprobadoUno');
        $this->assignRoleByName($estB, 'estudiante');
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estB,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Estudiante C: aprueba todas (mat1=6.0 exacto, mat2=8.5) -> nunca debe aparecer
        $estC = $this->createUsuario('estC_b3', 'Aprobado');
        $this->assignRoleByName($estC, 'estudiante');
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estC,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Notas finales
        DB::table('notas_finales_materias')->insert([
            ['estudiante_id' => $estA, 'materia_id' => $mat1['id'], 'periodo_id' => $periodoId, 'nota_final' => 4.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $mat2['id'], 'periodo_id' => $periodoId, 'nota_final' => 4.2, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $mat3['id'], 'periodo_id' => $periodoId, 'nota_final' => 3.2, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $mat4['id'], 'periodo_id' => $periodoId, 'nota_final' => 4.5, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estB, 'materia_id' => $mat1['id'], 'periodo_id' => $periodoId, 'nota_final' => 5.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estB, 'materia_id' => $mat2['id'], 'periodo_id' => $periodoId, 'nota_final' => 7.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estC, 'materia_id' => $mat1['id'], 'periodo_id' => $periodoId, 'nota_final' => 6.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estC, 'materia_id' => $mat2['id'], 'periodo_id' => $periodoId, 'nota_final' => 8.5, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Recuperaciones para estA: mat2 mejora a 5.5 (sigue reprobada), mat4 mejora a 6.5 (aprueba), mat1 recuperacion menor (3.0 -> se conserva 4.0)
        DB::table('notas_recuperaciones')->insert([
            ['estudiante_id' => $estA, 'materia_id' => $mat1['id'], 'periodo_id' => $periodoId, 'nota_final' => 3.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $mat2['id'], 'periodo_id' => $periodoId, 'nota_final' => 5.5, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estA, 'materia_id' => $mat4['id'], 'periodo_id' => $periodoId, 'nota_final' => 6.5, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $adminId = $this->createUsuario('admin_b3_eq', 'Admin');
        $this->assignRoleByName($adminId, 'administrador');
        $this->actingAs(Usuario::findOrFail($adminId));

        $informeService = app(InformeNotasService::class);
        $exportDataService = app(ExportDataService::class);
        $controller = new informesController;

        // 1. Modo 'materia' (>= 1 materia perdida): deben salir estA (3 perdidas) y estB (1 perdida)
        $desdeServiceMateria = $informeService->generarInforme($gradoId, $grupoId, null, $periodoId, 'materia', true);
        $desdeExportMateria = $exportDataService->generarInformeMaterias($gradoId, $grupoId, null, $periodoId, 'materia', true);
        $desdeControllerMateria = $controller->generarInforme($gradoId, $grupoId, null, $periodoId, 'materia', true);

        $this->assertCount(2, $desdeServiceMateria);
        $this->assertSame($desdeServiceMateria, $desdeExportMateria);
        $this->assertSame($desdeServiceMateria, $desdeControllerMateria);
        $this->assertSame(1, $controller->materiasParaInforme);

        // Verificar recuperaciones y estructura de estA
        $filaEstA = collect($desdeServiceMateria)->firstWhere('cantidad materias perdidas', 3);
        $this->assertNotNull($filaEstA);
        $materiasEstA = collect($filaEstA['materias'])->keyBy('materia');
        $this->assertSame(4.0, (float) $materiasEstA[$mat1['nombre']]['promedio']);
        $this->assertSame(5.5, (float) $materiasEstA[$mat2['nombre']]['promedio']);
        $this->assertSame(3.2, (float) $materiasEstA[$mat3['nombre']]['promedio']);
        $this->assertArrayNotHasKey($mat4['nombre'], $materiasEstA->all());

        // 2. Modo 'reprobados' (>= 3 materias perdidas): solo debe salir estA
        $desdeServiceReprobados = $informeService->generarInforme($gradoId, $grupoId, null, $periodoId, 'reprobados', true);
        $desdeExportReprobados = $exportDataService->generarInformeMaterias($gradoId, $grupoId, null, $periodoId, 'reprobados', true);
        $desdeControllerReprobados = $controller->generarInforme($gradoId, $grupoId, null, $periodoId, 'reprobados', true);

        $this->assertCount(1, $desdeServiceReprobados);
        $this->assertSame(3, $desdeServiceReprobados[0]['cantidad materias perdidas']);
        $this->assertSame($desdeServiceReprobados, $desdeExportReprobados);
        $this->assertSame($desdeServiceReprobados, $desdeControllerReprobados);
        $this->assertSame(3, $controller->materiasParaInforme);

        // 3. Reutilizar misma instancia del controlador cambiando de 'reprobados' a 'materia' y valor no-string (true)
        $desdeServicePorMateria = $informeService->generarInforme($gradoId, $grupoId, $mat3['base_id'], $periodoId, 'materia', true);
        $desdeControllerPorMateria = $controller->generarInforme($gradoId, $grupoId, $mat3['base_id'], $periodoId, 'materia', true);
        $this->assertCount(1, $desdeServicePorMateria);
        $this->assertSame($desdeServicePorMateria, $desdeControllerPorMateria);
        $this->assertSame(1, $controller->materiasParaInforme);
        $this->assertSame($mat3['nombre'], $desdeServicePorMateria[0]['materias'][0]['materia']);

        // Comparación estricta en controlador: true != 'reprobados' (consistente con InformeNotasService)
        $controller->generarInforme($gradoId, $grupoId, null, $periodoId, 'reprobados', true);
        $this->assertSame(3, $controller->materiasParaInforme);
        $desdeControllerTipoBool = $controller->generarInforme($gradoId, $grupoId, null, $periodoId, true, true);
        $this->assertSame(1, $controller->materiasParaInforme);
        $this->assertSame($desdeServiceMateria, $desdeControllerTipoBool);

        // 4. Componente Livewire InformeMaterias coincide exactamente con InformeNotasService y maneja exportación vacía
        Excel::fake();

        $livewire = Livewire::test(InformeMaterias::class)
            ->set('gradoSelected', (string) $gradoId)
            ->set('grupoSelected', (string) $grupoId)
            ->set('periodoSelected', (string) $periodoId)
            ->call('getInforme');

        $this->assertSame($desdeServiceMateria, $livewire->get('informe'));

        $livewire->call('exportar', 'csv');
        Excel::matchByRegex();
        Excel::assertDownloaded(
            '/^informe_reprobados_\d{8}_\d{6}\.csv$/',
            fn (InformeMateriasReprobadasExport $export): bool => count($export->array()) === 4
        );

        // Exportación vacía en Livewire actualiza mensaje y no dispara nueva descarga
        $livewireVacio = Livewire::test(InformeMaterias::class)
            ->set('gradoSelected', '999999')
            ->set('grupoSelected', '999999')
            ->set('periodoSelected', (string) $periodoId)
            ->call('exportar', 'xlsx');

        $this->assertSame([], $livewireVacio->get('informe'));
        $this->assertSame(
            'No hay información disponible para exportar con los filtros seleccionados.',
            $livewireVacio->get('informeMessage')
        );
    }

    public function test_informe_notas_service_maneja_acumulado_incluir_periodo_actual_fallback_cerrado_y_casos_vacios(): void
    {
        $profesorId = $this->createUsuario('prof_b3_acc', 'Docente');
        $this->assignRoleByName($profesorId, 'profesor');

        [$gradoId, $grupoId] = $this->createGradoAndGrupo('ACC');
        $mat = $this->createMateriaForGradoGrupo($profesorId, $gradoId, $grupoId, 'Fisica');

        $estId = $this->createUsuario('est_b3_acc', 'Acumulado');
        $this->assignRoleByName($estId, 'estudiante');
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estId,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Crear dos periodos consecutivos en 2035 (dentro del rango TIMESTAMP de MySQL) para aislar now()
        $baseFecha = Carbon::create(2035, 6, 15, 12, 0, 0);
        Carbon::setTestNow($baseFecha);

        // Asegurar que ningún otro periodo tenga fecha_fin > 2035-06-15 dentro de esta transacción
        DB::table('periodos')->where('fecha_fin', '>', $baseFecha)->update([
            'fecha_fin' => '2034-12-31',
        ]);

        $p1 = DB::table('periodos')->insertGetId([
            'periodo' => 'TEST_B3_ACC_P1_'.uniqid('', true),
            'fecha_inicio' => '2035-01-01',
            'fecha_fin' => '2035-03-31',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $p2 = DB::table('periodos')->insertGetId([
            'periodo' => 'TEST_B3_ACC_P2_'.uniqid('', true),
            'fecha_inicio' => '2035-04-01',
            'fecha_fin' => '2035-07-31',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // P1=4.0 (reprueba), P2=9.0 -> acumulado con P2 = 6.5 (aprueba), sin P2 = 4.0 (reprueba)
        DB::table('notas_finales_materias')->insert([
            ['estudiante_id' => $estId, 'materia_id' => $mat['id'], 'periodo_id' => $p1, 'nota_final' => 4.0, 'created_at' => now(), 'updated_at' => now()],
            ['estudiante_id' => $estId, 'materia_id' => $mat['id'], 'periodo_id' => $p2, 'nota_final' => 9.0, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $adminId = $this->createUsuario('admin_b3_acc', 'Admin');
        $this->assignRoleByName($adminId, 'administrador');
        $this->actingAs(Usuario::findOrFail($adminId));

        $service = app(InformeNotasService::class);
        $controller = new informesController;

        // 1. Con período activo (fecha_fin > now()): incluirPeriodoActual true vs false
        $conActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', true);
        $sinActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false);

        $this->assertSame([], $conActual);
        $this->assertCount(1, $sinActual);
        $this->assertSame(4.0, (float) $sinActual[0]['materias'][0]['promedio']);
        $this->assertSame($sinActual, $controller->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false));

        // Livewire InformeMaterias con incluirPeriodoActual = '0' coincide exactamente
        $livewireSinActual = Livewire::test(InformeMaterias::class)
            ->set('gradoSelected', (string) $gradoId)
            ->set('grupoSelected', (string) $grupoId)
            ->set('materiaSelected', (string) $mat['base_id'])
            ->set('periodoSelected', '')
            ->set('incluirPeriodoActual', '0')
            ->call('getInforme');

        $this->assertSame($sinActual, $livewireSinActual->get('informe'));

        // 2. Rama fallback cuando TODOS los períodos ya finalizaron (orderBy('id', 'desc')->first() = $p2)
        Carbon::setTestNow(Carbon::create(2035, 10, 1, 12, 0, 0));

        $fallbackConActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', true);
        $fallbackSinActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false);

        $this->assertSame([], $fallbackConActual);
        $this->assertCount(1, $fallbackSinActual);
        $this->assertSame(4.0, (float) $fallbackSinActual[0]['materias'][0]['promedio']);
        $this->assertSame($fallbackSinActual, $controller->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false));

        // 3. Periodo inválido o filtros sin coincidencias retornan []
        $this->assertSame([], $service->generarInforme($gradoId, $grupoId, null, -1, 'materia', true));
        $this->assertSame([], $service->generarInforme(999999, 999999, null, $p1, 'materia', true));
    }

    public function test_cambiar_grado_usuario_service_migra_multiples_actividades_en_un_solo_lote_sin_sesion(): void
    {
        Auth::logout();
        $this->assertNull(Auth::user());

        $profesorId = $this->createUsuario('prof_b3_promo', 'Docente');
        $estudianteId = $this->createUsuario('est_b3_promo', 'Promovido');
        $this->assignRoleByName($estudianteId, 'estudiante');

        $periodoId = $this->createPeriodo('TEST_B3_PROMO_'.uniqid('', true));
        $tipoNotaId = $this->createTipoNota();

        [$gradoOld, $grupoOld] = $this->createGradoAndGrupo('OLD');
        [$gradoNew, $grupoNew] = $this->createGradoAndGrupo('NEW');

        $matOld = $this->createMateriaForGradoGrupo($profesorId, $gradoOld, $grupoOld, 'LenguajePromo');
        $matNew = $this->createMateriaForGradoGrupo($profesorId, $gradoNew, $grupoNew, 'LenguajePromo', $matOld['base_id']);

        // 2 competencias × 2 actividades cada una (verifica alineación ->values() y múltiples actividades por competencia)
        $compOld1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $compOld2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld1);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld2);

        $compNew1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $compNew2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew1);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew2);

        $actOld1A = $this->createActividad($tipoNotaId, $matOld['id'], $compOld1, $periodoId);
        $actOld1B = $this->createActividad($tipoNotaId, $matOld['id'], $compOld1, $periodoId);
        $actOld2A = $this->createActividad($tipoNotaId, $matOld['id'], $compOld2, $periodoId);
        $actOld2B = $this->createActividad($tipoNotaId, $matOld['id'], $compOld2, $periodoId);

        $actNew1A = $this->createActividad($tipoNotaId, $matNew['id'], $compNew1, $periodoId);
        $actNew1B = $this->createActividad($tipoNotaId, $matNew['id'], $compNew1, $periodoId);
        $actNew2A = $this->createActividad($tipoNotaId, $matNew['id'], $compNew2, $periodoId);
        $actNew2B = $this->createActividad($tipoNotaId, $matNew['id'], $compNew2, $periodoId);

        // Matricular en grado anterior y asignar notas en las 4 actividades
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estudianteId,
            'grado_id' => $gradoOld,
            'grupo_id' => $grupoOld,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createNota($estudianteId, $actOld1A, 8.0);
        $this->createNota($estudianteId, $actOld1B, 6.0);
        $this->createNota($estudianteId, $actOld2A, 5.0);
        $this->createNota($estudianteId, $actOld2B, 7.0);

        // Pre-existencia de nota en destino con observación: debe preservar observación y actualizar valor
        $this->createNota($estudianteId, $actNew1A, 2.0, 'Obs previa');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $service = app(CambiarGradoUsuarioService::class);
        $service->changeGradeUser($estudianteId, $gradoOld, $grupoOld, $gradoNew, $grupoNew, $periodoId);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Verificar que notas_finales_materias se recalculó/upserteó UNA sola vez para toda la promoción (no 1 vez por competencia)
        $upsertsMaterias = array_filter($queries, static function (array $entry): bool {
            $sql = strtolower($entry['query'] ?? '');

            return str_contains($sql, 'insert into `notas_finales_materias`');
        });
        $this->assertCount(1, $upsertsMaterias);

        // 1. Usuario actualizado al nuevo grado y grupo
        $usuarioGrado = DB::table('usuario_grado')->where('usuario_id', $estudianteId)->first();
        $this->assertNotNull($usuarioGrado);
        $this->assertSame($gradoNew, (int) $usuarioGrado->grado_id);
        $this->assertSame($grupoNew, (int) $usuarioGrado->grupo_id);

        // 2. Las 4 notas migradas en destino preservando observación existente en actNew1A
        $notasDestino = DB::table('notas')
            ->where('estudiante_id', $estudianteId)
            ->whereIn('actividad_id', [$actNew1A, $actNew1B, $actNew2A, $actNew2B])
            ->get()
            ->keyBy('actividad_id');

        $this->assertCount(4, $notasDestino);
        $this->assertSame(8.0, (float) $notasDestino[$actNew1A]->valor);
        $this->assertSame('Obs previa', $notasDestino[$actNew1A]->observacion);
        $this->assertSame(6.0, (float) $notasDestino[$actNew1B]->valor);
        $this->assertNull($notasDestino[$actNew1B]->observacion);
        $this->assertSame(5.0, (float) $notasDestino[$actNew2A]->valor);
        $this->assertSame(7.0, (float) $notasDestino[$actNew2B]->valor);

        // 3. Notas finales recalculadas por NotaFinalService::persistNotasBatch:
        // compNew1: actNew1A tiene observación (excluida), actNew1B=6.0 -> promedio=6.0 * 40% = 2.40
        // compNew2: actNew2A=5.0, actNew2B=7.0 -> promedio=6.0 * 60% = 3.60
        // materia: 2.40 + 3.60 = 6.00
        $nfComp1 = DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $matNew['id'])
            ->where('competencia_id', $compNew1)
            ->value('nota_final');
        $nfComp2 = DB::table('notas_finales_competencias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $matNew['id'])
            ->where('competencia_id', $compNew2)
            ->value('nota_final');
        $nfMateria = DB::table('notas_finales_materias')
            ->where('estudiante_id', $estudianteId)
            ->where('materia_id', $matNew['id'])
            ->where('periodo_id', $periodoId)
            ->value('nota_final');

        $this->assertSame(2.4, (float) $nfComp1);
        $this->assertSame(3.6, (float) $nfComp2);
        $this->assertSame(6.0, (float) $nfMateria);
    }

    public function test_cambiar_grado_usuario_service_revierte_atomicamente_promocion_ante_error_en_lote(): void
    {
        Auth::logout();

        $profesorId = $this->createUsuario('prof_b3_rb', 'Docente');
        $estudianteId = $this->createUsuario('est_b3_rb', 'Rollback');
        $this->assignRoleByName($estudianteId, 'estudiante');

        $periodoId = $this->createPeriodo('TEST_B3_RB_'.uniqid('', true));
        $tipoNotaId = $this->createTipoNota();

        [$gradoOld, $grupoOld] = $this->createGradoAndGrupo('RB_OLD');
        [$gradoNew, $grupoNew] = $this->createGradoAndGrupo('RB_NEW');

        $matOld = $this->createMateriaForGradoGrupo($profesorId, $gradoOld, $grupoOld, 'ArteRollback');
        $matNew = $this->createMateriaForGradoGrupo($profesorId, $gradoNew, $grupoNew, 'ArteRollback', $matOld['base_id']);

        $compOld1 = $this->createCompetencia($profesorId, $periodoId, 50);
        $compOld2 = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld1);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld2);

        $compNew1 = $this->createCompetencia($profesorId, $periodoId, 50);
        $compNew2 = $this->createCompetencia($profesorId, $periodoId, 50);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew1);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew2);

        $actOld1 = $this->createActividad($tipoNotaId, $matOld['id'], $compOld1, $periodoId);
        $actOld2 = $this->createActividad($tipoNotaId, $matOld['id'], $compOld2, $periodoId);
        $actNew1 = $this->createActividad($tipoNotaId, $matNew['id'], $compNew1, $periodoId);
        $actNew2 = $this->createActividad($tipoNotaId, $matNew['id'], $compNew2, $periodoId);

        DB::table('usuario_grado')->insert([
            'usuario_id' => $estudianteId,
            'grado_id' => $gradoOld,
            'grupo_id' => $grupoOld,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createNota($estudianteId, $actOld1, 9.0);
        $this->createNota($estudianteId, $actOld2, 7.5);

        $materiasCurrent = Materia::with([
            'competencias',
            'actividades' => function ($query) use ($periodoId, $estudianteId) {
                $query->with(['notas' => function ($q) use ($estudianteId) {
                    $q->where('estudiante_id', $estudianteId);
                }]);
                $query->where('periodo_id', $periodoId);
            },
        ])->where('id', $matOld['id'])->get();

        $materiasNew = Materia::with([
            'competencias',
            'actividades' => function ($query) use ($periodoId) {
                $query->where('periodo_id', $periodoId);
            },
        ])->where('id', $matNew['id'])->get();

        // Corromper la actividad de la 2da competencia en memoria con un ID inexistente para provocar fallo SQL/FK
        $actividadFalla = $materiasNew->first()->actividades->firstWhere('id', $actNew2);
        $this->assertNotNull($actividadFalla);
        $actividadFalla->id = 999999999;

        $service = app(CambiarGradoUsuarioService::class);
        $thrown = false;

        try {
            $service->changeGradePromotedUser($estudianteId, $materiasNew, $materiasCurrent, $periodoId, $gradoNew, $grupoNew);
        } catch (Throwable) {
            $thrown = true;
        }

        $this->assertTrue($thrown, 'Se esperaba una excepción al fallar la persistencia del lote promovido.');

        // Ninguna nota de la primera competencia debió quedar confirmada en destino
        $this->assertSame(
            0,
            DB::table('notas')
                ->where('estudiante_id', $estudianteId)
                ->whereIn('actividad_id', [$actNew1, $actNew2])
                ->count()
        );
        $this->assertSame(
            0,
            DB::table('notas_finales_competencias')
                ->where('estudiante_id', $estudianteId)
                ->where('materia_id', $matNew['id'])
                ->count()
        );
        $this->assertSame(
            0,
            DB::table('notas_finales_materias')
                ->where('estudiante_id', $estudianteId)
                ->where('materia_id', $matNew['id'])
                ->count()
        );

        // El grado del estudiante debió permanecer intacto en el origen
        $usuarioGrado = DB::table('usuario_grado')->where('usuario_id', $estudianteId)->first();
        $this->assertSame($gradoOld, (int) $usuarioGrado->grado_id);
        $this->assertSame($grupoOld, (int) $usuarioGrado->grupo_id);
    }

    public function test_no_existen_instancias_directas_new_controller_en_capas_no_controlador(): void
    {
        $directories = [
            app_path('Services'),
            app_path('Livewire'),
            app_path('Jobs'),
            app_path('Console'),
            app_path('Exports'),
        ];

        foreach ($directories as $directory) {
            if (! is_dir($directory)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $content = (string) file_get_contents($file->getPathname());
                $codeWithoutComments = $this->stripPhpComments($content);

                $this->assertSame(
                    0,
                    preg_match('/\bnew\s+[A-Za-z0-9_\\\\]*Controller\b/i', $codeWithoutComments),
                    "Instancia directa de Controller detectada en {$file->getPathname()}"
                );
            }
        }

        // Ninguna llamada global a env() en los servicios de informes
        foreach ([app_path('Services/InformeNotasService.php'), app_path('Services/ExportDataService.php')] as $path) {
            $codeWithoutComments = $this->stripPhpComments((string) file_get_contents($path));

            $this->assertSame(
                0,
                preg_match('/(?<!->|::)\benv\s*\(/', $codeWithoutComments),
                "Unexpected global env() call in {$path}"
            );
        }
    }

    private function stripPhpComments(string $source): string
    {
        $output = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $output .= $token[1];
            } else {
                $output .= $token;
            }
        }

        return $output;
    }
}
