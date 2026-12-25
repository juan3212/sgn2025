<?php

namespace Tests\Unit\Services;

use Illuminate\Support\Facades\DB;

trait NotasFixturesTrait
{
    private const TEST_PASSWORD_HASH = '$2y$04$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';

    private static int $fixtureSequence = 0;

    private function nextSequence(): int
    {
        self::$fixtureSequence++;

        return self::$fixtureSequence;
    }

    private function createUsuario(string $prefix = 'usr', string $apellido = 'Caracterizacion'): int
    {
        $seq = $this->nextSequence();
        $nuip = 980000000000 + ($seq * 1000) + random_int(1, 999);

        return DB::table('usuarios')->insertGetId([
            'nombre' => "Test {$prefix} {$seq}",
            'apellido' => $apellido,
            'nuip' => $nuip,
            'correo' => "{$prefix}_{$seq}_{$nuip}@test.local",
            'password_hash' => self::TEST_PASSWORD_HASH,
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
}
