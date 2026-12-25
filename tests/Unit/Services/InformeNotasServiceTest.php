<?php

namespace Tests\Unit\Services;

use App\Exports\InformeMateriasReprobadasExport;
use App\Http\Controllers\administrador\informesController;
use App\Livewire\Pages\Administrador\InformeMaterias;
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

/**
 * Tests de equivalencia y regresión para InformeNotasService y eliminación de
 * instancias directas `new Controller()` en servicios y componentes Livewire (Fase B3).
 *
 * Usa DatabaseTransactions sobre la BD configurada en .env (sin RefreshDatabase).
 */
class InformeNotasServiceTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Auth::logout();
        parent::tearDown();
    }

    private function assignRoleByName(int $usuarioId, string $roleName): void
    {
        $roleId = DB::table('roles')->where('name', $roleName)->value('id');
        $this->assertNotNull($roleId, "Rol no encontrado en BD: {$roleName}");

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

        // 3. Filtro por base_materia específica
        $desdeServicePorMateria = $informeService->generarInforme($gradoId, $grupoId, $mat3['base_id'], $periodoId, 'materia', true);
        $desdeControllerPorMateria = $controller->generarInforme($gradoId, $grupoId, $mat3['base_id'], $periodoId, 'materia', true);
        $this->assertCount(1, $desdeServicePorMateria);
        $this->assertSame($desdeServicePorMateria, $desdeControllerPorMateria);
        $this->assertSame($mat3['nombre'], $desdeServicePorMateria[0]['materias'][0]['materia']);

        // 4. Componente Livewire InformeMaterias coincide exactamente con InformeNotasService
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
    }

    public function test_informe_notas_service_maneja_acumulado_incluir_periodo_actual_y_casos_vacios(): void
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

        $service = app(InformeNotasService::class);
        $controller = new informesController;

        $conActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', true);
        $sinActual = $service->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false);

        $this->assertSame([], $conActual);
        $this->assertCount(1, $sinActual);
        $this->assertSame(4.0, (float) $sinActual[0]['materias'][0]['promedio']);
        $this->assertSame($sinActual, $controller->generarInforme($gradoId, $grupoId, $mat['base_id'], null, 'materia', false));

        // Periodo inválido o filtros sin coincidencias retornan []
        $this->assertSame([], $service->generarInforme($gradoId, $grupoId, null, -1, 'materia', true));
        $this->assertSame([], $service->generarInforme(999999, 999999, null, $p1, 'materia', true));
    }

    public function test_cambiar_grado_usuario_service_migra_notas_promovidas_sin_controlador_ni_sesion(): void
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

        // 2 competencias en cada materia (verifica también alineación de índices ->values() en actividadesNew)
        $compOld1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $compOld2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld1);
        $this->attachCompetenciaToMateria($matOld['id'], $compOld2);

        $compNew1 = $this->createCompetencia($profesorId, $periodoId, 40);
        $compNew2 = $this->createCompetencia($profesorId, $periodoId, 60);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew1);
        $this->attachCompetenciaToMateria($matNew['id'], $compNew2);

        $actOld1 = $this->createActividad($tipoNotaId, $matOld['id'], $compOld1, $periodoId);
        $actOld2 = $this->createActividad($tipoNotaId, $matOld['id'], $compOld2, $periodoId);

        $actNew1 = $this->createActividad($tipoNotaId, $matNew['id'], $compNew1, $periodoId);
        $actNew2 = $this->createActividad($tipoNotaId, $matNew['id'], $compNew2, $periodoId);

        // Matricular en grado anterior y asignar notas en grado anterior
        DB::table('usuario_grado')->insert([
            'usuario_id' => $estudianteId,
            'grado_id' => $gradoOld,
            'grupo_id' => $grupoOld,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->createNota($estudianteId, $actOld1, 8.0);
        $this->createNota($estudianteId, $actOld2, 5.0);

        // Pre-existencia de nota en destino con observación: debe preservar observación y actualizar valor
        $this->createNota($estudianteId, $actNew1, 2.0, 'Obs previa');

        $service = app(CambiarGradoUsuarioService::class);
        $service->changeGradeUser($estudianteId, $gradoOld, $grupoOld, $gradoNew, $grupoNew, $periodoId);

        // 1. Usuario actualizado al nuevo grado y grupo
        $usuarioGrado = DB::table('usuario_grado')->where('usuario_id', $estudianteId)->first();
        $this->assertNotNull($usuarioGrado);
        $this->assertSame($gradoNew, (int) $usuarioGrado->grado_id);
        $this->assertSame($grupoNew, (int) $usuarioGrado->grupo_id);

        // 2. Notas migradas en destino preservando observación existente
        $notaDest1 = DB::table('notas')
            ->where('estudiante_id', $estudianteId)
            ->where('actividad_id', $actNew1)
            ->first();
        $notaDest2 = DB::table('notas')
            ->where('estudiante_id', $estudianteId)
            ->where('actividad_id', $actNew2)
            ->first();

        $this->assertNotNull($notaDest1);
        $this->assertNotNull($notaDest2);
        $this->assertSame(8.0, (float) $notaDest1->valor);
        $this->assertSame('Obs previa', $notaDest1->observacion);
        $this->assertSame(5.0, (float) $notaDest2->valor);
        $this->assertNull($notaDest2->observacion);

        // 3. Notas finales recalculadas por NotaFinalService::updateNotasFinalesBatch:
        // compNew1: tiene observación -> promedio excluye notas con observación -> 0.0
        // compNew2: nota 5.0 sin observación * 60% = 3.0
        // materia: 0.0 + 3.0 = 3.0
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

        $this->assertSame(0.0, (float) $nfComp1);
        $this->assertSame(3.0, (float) $nfComp2);
        $this->assertSame(3.0, (float) $nfMateria);
    }

    public function test_no_existen_instancias_directas_new_controller_en_servicios_ni_livewire(): void
    {
        $directories = [
            app_path('Services'),
            app_path('Livewire'),
        ];

        foreach ($directories as $directory) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $content = (string) file_get_contents($file->getPathname());
                $this->assertSame(
                    0,
                    preg_match('/\bnew\s+[A-Za-z0-9_\\\\]*Controller\b/i', $content),
                    "Instancia directa de Controller detectada en {$file->getPathname()}"
                );
            }
        }

        // Ninguna llamada global a env() en los servicios de informes
        foreach ([app_path('Services/InformeNotasService.php'), app_path('Services/ExportDataService.php')] as $path) {
            $this->assertSame(
                0,
                preg_match('/(?<!->|::)\benv\s*\(/', (string) file_get_contents($path)),
                "Unexpected global env() call in {$path}"
            );
        }
    }
}
