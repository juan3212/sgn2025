<?php

namespace Tests\Unit\Services;

use App\Services\CambiarGradoUsuarioService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Tests de regresión para CambiarGradoUsuarioService (cambio de grupo en mismo grado
 * y migración de períodos anteriores, basados en fallos detectados con datos reales).
 *
 * Usa DatabaseTransactions sobre la BD configurada en .env (sin RefreshDatabase).
 */
class CambiarGradoUsuarioServiceTest extends TestCase
{
    use DatabaseTransactions;
    use NotasFixturesTrait;

    protected function tearDown(): void
    {
        Auth::logout();
        parent::tearDown();
    }

    private function createGradoAndGrupo(string $suffix): array
    {
        $seq = $this->nextSequence();

        $gradoId = DB::table('grados')->insertGetId([
            'grado' => "TEST_CG_GRADO_{$suffix}_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $grupoId = DB::table('grupos')->insertGetId([
            'grupo' => "TEST_CG_GRUPO_{$suffix}_{$seq}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$gradoId, $grupoId];
    }

    private function createMateriaForGradoGrupo(int $profesorId, int $gradoId, int $grupoId, string $nombre, ?int $baseMateriaId = null): array
    {
        $seq = $this->nextSequence();
        $baseId = $baseMateriaId ?? DB::table('base_materia')->insertGetId([
            'nombre_materia' => "{$nombre}_{$seq}",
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

        return ['id' => $materiaId, 'base_id' => $baseId];
    }

    private function createNamedCompetencia(int $profesorId, int $periodoId, string $nombre, float $porcentaje): int
    {
        return DB::table('competencias')->insertGetId([
            'nombre' => $nombre,
            'descripcion' => "Desc {$nombre}",
            'porcentaje' => $porcentaje,
            'profesor_id' => $profesorId,
            'periodo_id' => $periodoId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createNamedActividad(int $tipoNotaId, int $materiaId, int $competenciaId, int $periodoId, string $nombre): int
    {
        return DB::table('actividades')->insertGetId([
            'nombre' => $nombre,
            'descripcion' => "Desc {$nombre}",
            'tipo_nota' => $tipoNotaId,
            'materia_id' => $materiaId,
            'competencia_id' => $competenciaId,
            'periodo_id' => $periodoId,
            'porcentaje' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_cambio_mismo_grado_migra_nombres_duplicados_competencias_distintas_y_no_crea_recuperaciones_en_cero(): void
    {
        $profOld = $this->createUsuario('prof_cg_old', 'Docente');
        $profNew = $this->createUsuario('prof_cg_new', 'Docente');
        $estId = $this->createUsuario('est_cg', 'Estudiante');

        $p1 = $this->createPeriodo('TEST_CG_P1_'.uniqid('', true));
        $p2 = $this->createPeriodo('TEST_CG_P2_'.uniqid('', true));
        $tipoNotaId = $this->createTipoNota();

        [$gradoId, $grupoOld] = $this->createGradoAndGrupo('G2');
        $grupoNew = DB::table('grupos')->insertGetId([
            'grupo' => 'TEST_CG_GRUPO_G1_'.$this->nextSequence(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('usuario_grado')->insert([
            'usuario_id' => $estId,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoOld,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Caso 1: Actividades con nombre duplicado ("ACTIVIDAD EN CLASE" × 4) en el período actual ($p2)
        // Además, en período anterior ($p1) las competencias difieren para verificar que no bloquea $p2.
        $ethicsOld = $this->createMateriaForGradoGrupo($profOld, $gradoId, $grupoOld, 'EthicsDup');
        $ethicsNew = $this->createMateriaForGradoGrupo($profOld, $gradoId, $grupoNew, 'EthicsDup', $ethicsOld['base_id']);

        $ethicsCompP1Old = $this->createNamedCompetencia($profOld, $p1, 'C1', 100);
        $ethicsCompP1New = $this->createNamedCompetencia($profOld, $p1, 'C1', 100);
        $this->attachCompetenciaToMateria($ethicsOld['id'], $ethicsCompP1Old);
        $this->attachCompetenciaToMateria($ethicsNew['id'], $ethicsCompP1New);

        $ethicsCompP2Shared = $this->createNamedCompetencia($profOld, $p2, 'C1', 100);
        $this->attachCompetenciaToMateria($ethicsOld['id'], $ethicsCompP2Shared);
        $this->attachCompetenciaToMateria($ethicsNew['id'], $ethicsCompP2Shared);

        $eOld1 = $this->createNamedActividad($tipoNotaId, $ethicsOld['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eOld2 = $this->createNamedActividad($tipoNotaId, $ethicsOld['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eOld3 = $this->createNamedActividad($tipoNotaId, $ethicsOld['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eOld4 = $this->createNamedActividad($tipoNotaId, $ethicsOld['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');

        $eNew1 = $this->createNamedActividad($tipoNotaId, $ethicsNew['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eNew2 = $this->createNamedActividad($tipoNotaId, $ethicsNew['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eNew3 = $this->createNamedActividad($tipoNotaId, $ethicsNew['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');
        $eNew4 = $this->createNamedActividad($tipoNotaId, $ethicsNew['id'], $ethicsCompP2Shared, $p2, 'ACTIVIDAD EN CLASE');

        $this->createNota($estId, $eOld1, 1.0);
        $this->createNota($estId, $eOld2, 9.5);
        $this->createNota($estId, $eOld3, 9.0);
        $this->createNota($estId, $eOld4, 9.5);

        // Caso 2: Materia con distinto docente y distintos competencia_id (p. ej. SCHOOL BEHAVIOR) con IDs fuera de orden
        $behOld = $this->createMateriaForGradoGrupo($profOld, $gradoId, $grupoOld, 'BehaviorDiff');
        $behNew = $this->createMateriaForGradoGrupo($profNew, $gradoId, $grupoNew, 'BehaviorDiff', $behOld['base_id']);

        $bOldC2 = $this->createNamedCompetencia($profOld, $p2, 'C2', 50);
        $bOldC1 = $this->createNamedCompetencia($profOld, $p2, 'C1', 50);
        $this->attachCompetenciaToMateria($behOld['id'], $bOldC2);
        $this->attachCompetenciaToMateria($behOld['id'], $bOldC1);

        $bNewC1 = $this->createNamedCompetencia($profNew, $p2, 'C1', 50);
        $bNewC2 = $this->createNamedCompetencia($profNew, $p2, 'C2', 50);
        $this->attachCompetenciaToMateria($behNew['id'], $bNewC1);
        $this->attachCompetenciaToMateria($behNew['id'], $bNewC2);

        $bActOldC1 = $this->createNamedActividad($tipoNotaId, $behOld['id'], $bOldC1, $p2, 'ACTIVIDAD');
        $bActOldC2 = $this->createNamedActividad($tipoNotaId, $behOld['id'], $bOldC2, $p2, 'ACTIVIDAD');
        $bActNewC1 = $this->createNamedActividad($tipoNotaId, $behNew['id'], $bNewC1, $p2, 'Asiste puntualmente.');
        $bActNewC2 = $this->createNamedActividad($tipoNotaId, $behNew['id'], $bNewC2, $p2, 'Mantiene el respeto.');

        $this->createNota($estId, $bActOldC1, 10.0);
        $this->createNota($estId, $bActOldC2, 8.0);

        // Recuperación real solo en Ethics ($p2 = 7.5), sin recuperación en Behavior
        DB::table('notas_recuperaciones')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $ethicsOld['id'],
            'periodo_id' => $p2,
            'nota_final' => 7.5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(CambiarGradoUsuarioService::class);
        $service->changeGradeUser($estId, $gradoId, $grupoOld, $gradoId, $grupoNew, $p2);

        // 1. Verificar mapeo 1-a-1 de las 4 actividades duplicadas de Ethics (ninguna en NULL/0 ni sobrescrita)
        $ethicsNotasNew = DB::table('notas')
            ->where('estudiante_id', $estId)
            ->whereIn('actividad_id', [$eNew1, $eNew2, $eNew3, $eNew4])
            ->pluck('valor', 'actividad_id');

        $this->assertCount(4, $ethicsNotasNew);
        $this->assertSame(1.0, (float) $ethicsNotasNew[$eNew1]);
        $this->assertSame(9.5, (float) $ethicsNotasNew[$eNew2]);
        $this->assertSame(9.0, (float) $ethicsNotasNew[$eNew3]);
        $this->assertSame(9.5, (float) $ethicsNotasNew[$eNew4]);

        $nfmEthicsNew = DB::table('notas_finales_materias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $ethicsNew['id'], 'periodo_id' => $p2])
            ->value('nota_final');
        $this->assertSame(7.25, (float) $nfmEthicsNew);

        // 2. Verificar Behavior con distintos competencia_id y nombres ordenados por nombre (C1->C1, C2->C2)
        $behNotasNew = DB::table('notas')
            ->where('estudiante_id', $estId)
            ->whereIn('actividad_id', [$bActNewC1, $bActNewC2])
            ->pluck('valor', 'actividad_id');

        $this->assertSame(10.0, (float) $behNotasNew[$bActNewC1]);
        $this->assertSame(8.0, (float) $behNotasNew[$bActNewC2]);

        $nfcBehC1 = DB::table('notas_finales_competencias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $behNew['id'], 'competencia_id' => $bNewC1])
            ->value('nota_final');
        $nfcBehC2 = DB::table('notas_finales_competencias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $behNew['id'], 'competencia_id' => $bNewC2])
            ->value('nota_final');
        $nfmBehNew = DB::table('notas_finales_materias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $behNew['id'], 'periodo_id' => $p2])
            ->value('nota_final');

        $this->assertSame(5.0, (float) $nfcBehC1);
        $this->assertSame(4.0, (float) $nfcBehC2);
        $this->assertSame(9.0, (float) $nfmBehNew);

        // 3. Verificar recuperaciones: Ethics preserva nota_final=7.5 (no 0) y Behavior NO tiene fila espuria en 0
        $recEthicsNew = DB::table('notas_recuperaciones')
            ->where(['estudiante_id' => $estId, 'materia_id' => $ethicsNew['id'], 'periodo_id' => $p2])
            ->value('nota_final');
        $recBehNewCount = DB::table('notas_recuperaciones')
            ->where(['estudiante_id' => $estId, 'materia_id' => $behNew['id'], 'periodo_id' => $p2])
            ->count();

        $this->assertSame(7.5, (float) $recEthicsNew);
        $this->assertSame(0, $recBehNewCount);

        // 4. Revertir grupoNew -> grupoOld preserva intactas las 4 actividades duplicadas (sin corromper #1)
        $service->changeGradeUser($estId, $gradoId, $grupoNew, $gradoId, $grupoOld, $p2);

        $ethicsNotasReverted = DB::table('notas')
            ->where('estudiante_id', $estId)
            ->whereIn('actividad_id', [$eOld1, $eOld2, $eOld3, $eOld4])
            ->pluck('valor', 'actividad_id');

        $this->assertSame(1.0, (float) $ethicsNotasReverted[$eOld1]);
        $this->assertSame(9.5, (float) $ethicsNotasReverted[$eOld2]);
        $this->assertSame(9.0, (float) $ethicsNotasReverted[$eOld3]);
        $this->assertSame(9.5, (float) $ethicsNotasReverted[$eOld4]);
    }

    public function test_change_grade_user_all_periods_migra_notas_competencias_remapeadas_recuperaciones_y_es_idempotente(): void
    {
        $profOld = $this->createUsuario('prof_allp_old', 'Docente');
        $profNew = $this->createUsuario('prof_allp_new', 'Docente');
        $estId = $this->createUsuario('est_allp', 'Estudiante');

        $p1 = $this->createPeriodo('TEST_ALLP_P1_'.uniqid('', true));
        $p2 = $this->createPeriodo('TEST_ALLP_P2_'.uniqid('', true));
        $p3 = $this->createPeriodo('TEST_ALLP_P3_'.uniqid('', true));
        $tipoNotaId = $this->createTipoNota();

        [$gradoId, $grupoOld] = $this->createGradoAndGrupo('AP_G2');
        $grupoNew = DB::table('grupos')->insertGetId([
            'grupo' => 'TEST_CG_GRUPO_AP_G1_'.$this->nextSequence(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Materia con distintos competencia_id en P1 (igual porcentaje) y distinto # de competencias en P2 (33/33/34 vs 50/50)
        $matOld = $this->createMateriaForGradoGrupo($profOld, $gradoId, $grupoOld, 'ArtsAllP');
        $matNew = $this->createMateriaForGradoGrupo($profNew, $gradoId, $grupoNew, 'ArtsAllP', $matOld['base_id']);

        // P1: C1 (100%) con distinto ID y actividad con espacios/mayúsculas diferentes
        $cP1Old = $this->createNamedCompetencia($profOld, $p1, 'C1', 100);
        $cP1New = $this->createNamedCompetencia($profNew, $p1, 'C1', 100);
        $this->attachCompetenciaToMateria($matOld['id'], $cP1Old);
        $this->attachCompetenciaToMateria($matNew['id'], $cP1New);

        $aP1Old = $this->createNamedActividad($tipoNotaId, $matOld['id'], $cP1Old, $p1, 'JUEGO RITMICO.');
        $aP1New = $this->createNamedActividad($tipoNotaId, $matNew['id'], $cP1New, $p1, 'Juego rítmico');
        $this->createNota($estId, $aP1Old, 8.5, 'Buen desempeño');

        DB::table('notas_finales_competencias')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $matOld['id'],
            'competencia_id' => $cP1Old,
            'nota_final' => 8.50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('notas_finales_materias')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $matOld['id'],
            'periodo_id' => $p1,
            'nota_final' => 8.50,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('notas_recuperaciones')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $matOld['id'],
            'periodo_id' => $p1,
            'nota_final' => 7.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // P2: 3 comps (C1=33%, C2=33%, C3=34%) vs 2 comps (C1=50%, C2=50%)
        $cP2Old1 = $this->createNamedCompetencia($profOld, $p2, 'C1', 33);
        $cP2Old2 = $this->createNamedCompetencia($profOld, $p2, 'C2', 33);
        $cP2Old3 = $this->createNamedCompetencia($profOld, $p2, 'C3', 34);
        $this->attachCompetenciaToMateria($matOld['id'], $cP2Old1);
        $this->attachCompetenciaToMateria($matOld['id'], $cP2Old2);
        $this->attachCompetenciaToMateria($matOld['id'], $cP2Old3);

        $cP2New1 = $this->createNamedCompetencia($profNew, $p2, 'C1', 50);
        $cP2New2 = $this->createNamedCompetencia($profNew, $p2, 'C2', 50);
        $this->attachCompetenciaToMateria($matNew['id'], $cP2New1);
        $this->attachCompetenciaToMateria($matNew['id'], $cP2New2);

        DB::table('notas_finales_competencias')->insert([
            ['estudiante_id' => $estId, 'materia_id' => $matOld['id'], 'competencia_id' => $cP2Old1, 'nota_final' => 1.98, 'created_at' => now(), 'updated_at' => now()], // 6.0 * 33%
            ['estudiante_id' => $estId, 'materia_id' => $matOld['id'], 'competencia_id' => $cP2Old2, 'nota_final' => 2.64, 'created_at' => now(), 'updated_at' => now()], // 8.0 * 33%
            ['estudiante_id' => $estId, 'materia_id' => $matOld['id'], 'competencia_id' => $cP2Old3, 'nota_final' => 2.38, 'created_at' => now(), 'updated_at' => now()], // 7.0 * 34%
        ]);
        DB::table('notas_finales_materias')->insert([
            'estudiante_id' => $estId,
            'materia_id' => $matOld['id'],
            'periodo_id' => $p2,
            'nota_final' => 7.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $service = app(CambiarGradoUsuarioService::class);
        // Ejecutar 2 veces para comprobar idempotencia (sin colisión de índice UNIQUE)
        $service->changeGradeUserAllPeriods($estId, $gradoId, $grupoOld, $gradoId, $grupoNew, $p3);
        $service->changeGradeUserAllPeriods($estId, $gradoId, $grupoOld, $gradoId, $grupoNew, $p3);

        // P1: nota individual migrada con observación, competencia remapeada a $cP1New, nfm=8.50, rec=7.0
        $notaP1New = DB::table('notas')->where(['estudiante_id' => $estId, 'actividad_id' => $aP1New])->first();
        $this->assertNotNull($notaP1New);
        $this->assertSame(8.5, (float) $notaP1New->valor);
        $this->assertSame('Buen desempeño', $notaP1New->observacion);

        $nfcP1New = DB::table('notas_finales_competencias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $matNew['id'], 'competencia_id' => $cP1New])
            ->value('nota_final');
        $this->assertSame(8.5, (float) $nfcP1New);

        $recP1New = DB::table('notas_recuperaciones')
            ->where(['estudiante_id' => $estId, 'materia_id' => $matNew['id'], 'periodo_id' => $p1])
            ->value('nota_final');
        $this->assertSame(7.0, (float) $recP1New);

        // P2: nfm preservado exactamente (7.00) y competencias escaladas al nuevo porcentaje (6.0*50%=3.00, 8.0*50%=4.00)
        $nfmP2New = DB::table('notas_finales_materias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $matNew['id'], 'periodo_id' => $p2])
            ->value('nota_final');
        $nfcP2New1 = DB::table('notas_finales_competencias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $matNew['id'], 'competencia_id' => $cP2New1])
            ->value('nota_final');
        $nfcP2New2 = DB::table('notas_finales_competencias')
            ->where(['estudiante_id' => $estId, 'materia_id' => $matNew['id'], 'competencia_id' => $cP2New2])
            ->value('nota_final');

        $this->assertSame(7.0, (float) $nfmP2New);
        $this->assertSame(3.0, (float) $nfcP2New1);
        $this->assertSame(4.0, (float) $nfcP2New2);

        // Históricos en materia origen permanecen intactos (migración no destructiva)
        $this->assertSame(
            2,
            DB::table('notas_finales_materias')
                ->where('estudiante_id', $estId)
                ->where('materia_id', $matOld['id'])
                ->count()
        );
    }
}
