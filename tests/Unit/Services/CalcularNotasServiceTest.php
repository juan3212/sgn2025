<?php

use App\Services\CalcularNotasService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class, DatabaseTransactions::class);

function cnCrearUsuario(string $rol = 'estudiante'): int
{
    static $seq = 1;
    $nuip = 990000000000 + ($seq++) * 1000 + random_int(1, 999);

    return DB::table('usuarios')->insertGetId([
        'nombre' => 'Test '.ucfirst($rol),
        'apellido' => 'Caracterizacion',
        'nuip' => $nuip,
        'correo' => "test_{$rol}_{$nuip}@example.test",
        'password_hash' => 'not-used-in-service-tests',
    ]);
}

function cnCrearContextoAcademico(): array
{
    $sufijo = bin2hex(random_bytes(4));
    $profesorId = cnCrearUsuario('profesor');
    $estudianteId = cnCrearUsuario('estudiante');

    $gradoId = DB::table('grados')->insertGetId([
        'grado' => "__test_grado_{$sufijo}",
    ]);

    $grupoId = DB::table('grupos')->insertGetId([
        'grupo' => "__test_grupo_{$sufijo}",
    ]);

    $baseMateriaId = DB::table('base_materia')->insertGetId([
        'nombre_materia' => "__test_base_materia_{$sufijo}",
    ]);

    $tipoNotaId = DB::table('tipos_notas')->insertGetId([
        'tipo' => "__test_tipo_nota_{$sufijo}",
    ]);

    $periodo1Id = DB::table('periodos')->insertGetId([
        'periodo' => "__test_periodo_1_{$sufijo}",
        'fecha_inicio' => '2026-01-15',
        'fecha_fin' => '2026-03-31',
    ]);

    $periodo2Id = DB::table('periodos')->insertGetId([
        'periodo' => "__test_periodo_2_{$sufijo}",
        'fecha_inicio' => '2026-04-01',
        'fecha_fin' => '2026-06-30',
    ]);

    $materiaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMateriaId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 4,
        'profesor_id' => $profesorId,
    ]);

    return [
        'profesor_id' => $profesorId,
        'estudiante_id' => $estudianteId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'base_materia_id' => $baseMateriaId,
        'tipo_nota_id' => $tipoNotaId,
        'periodo1_id' => $periodo1Id,
        'periodo2_id' => $periodo2Id,
        'materia_id' => $materiaId,
    ];
}

function cnCrearCompetencia(int $profesorId, int $periodoId, float $porcentaje, ?int $vincularMateriaId = null): int
{
    $competenciaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Competencia '.bin2hex(random_bytes(3)),
        'descripcion' => 'Descripcion de caracterizacion',
        'porcentaje' => $porcentaje,
        'profesor_id' => $profesorId,
        'periodo_id' => $periodoId,
    ]);

    if ($vincularMateriaId !== null) {
        DB::table('materia_has_competencia')->insert([
            'materia_id' => $vincularMateriaId,
            'competencia_id' => $competenciaId,
        ]);
    }

    return $competenciaId;
}

function cnCrearActividad(
    int $tipoNotaId,
    int $materiaId,
    int $competenciaId,
    int $periodoId,
    ?float $porcentaje = null
): int {
    return DB::table('actividades')->insertGetId([
        'nombre' => 'Actividad '.bin2hex(random_bytes(3)),
        'descripcion' => 'Actividad de caracterizacion',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $competenciaId,
        'periodo_id' => $periodoId,
        'porcentaje' => $porcentaje,
    ]);
}

function cnInsertarNota(int $estudianteId, int $actividadId, float $valor, ?string $observacion = null): void
{
    DB::table('notas')->insert([
        'estudiante_id' => $estudianteId,
        'actividad_id' => $actividadId,
        'valor' => $valor,
        'observacion' => $observacion,
    ]);
}

test('promedioNotas calcula promedio aritmetico redondeado a dos decimales y lanza DivisionByZeroError con array vacio', function () {
    $service = new CalcularNotasService;

    expect($service->promedioNotas([8.0, 9.0, 10.0]))->toBe(9.0);
    expect($service->promedioNotas([8.0, 8.0, 9.0]))->toBe(8.33);
    expect($service->promedioNotas([8.5, 8.5, 9.0]))->toBe(8.67);
    expect($service->promedioNotas([4.125, 4.125]))->toBe(4.13);
    expect($service->promedioNotas([10.0, 0.0]))->toBe(5.0);
    expect($service->promedioNotas([7.35]))->toBe(7.35);
    expect($service->promedioNotas([0]))->toBe(0.0);
    expect($service->promedioNotas(['7.5', '8.5']))->toBe(8.0);

    expect(fn () => $service->promedioNotas([]))->toThrow(DivisionByZeroError::class);
});

test('notasActividad devuelve el valor de la nota sin filtrar observacion y devuelve 0 cuando no existe', function () {
    $ctx = cnCrearContextoAcademico();
    $otroEstudianteId = cnCrearUsuario('estudiante');
    $competenciaId = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);

    $actNormal = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $actCero = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $actConObs = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $actSinNota = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);

    cnInsertarNota($ctx['estudiante_id'], $actNormal, 8.75);
    cnInsertarNota($ctx['estudiante_id'], $actCero, 0.0);
    cnInsertarNota($ctx['estudiante_id'], $actConObs, 6.5, 'NA');
    cnInsertarNota($otroEstudianteId, $actSinNota, 9.5);

    $service = new CalcularNotasService;

    expect($service->notasActividad([
        'actividad' => $actNormal,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(8.75);

    expect($service->notasActividad([
        'actividad' => $actCero,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(0.0);

    // Comportamiento actual: notasActividad no filtra notas.observacion
    expect($service->notasActividad([
        'actividad' => $actConObs,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(6.5);

    expect($service->notasActividad([
        'actividad' => $actSinNota,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(0);

    expect($service->notasActividad([
        'actividad' => 999999999,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(0);
});

test('calcularNotasCompetencia promedia notas sin observacion ignorando porcentaje de actividad y actividades sin calificar', function () {
    $ctx = cnCrearContextoAcademico();
    $competenciaId = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 35, $ctx['materia_id']);

    // Porcentajes distintos en actividades no ponderan el calculo actual
    $act1 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id'], 10);
    $act2 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id'], 20);
    $act3 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id'], 70);
    // Actividad sin nota registrada para el estudiante: no cuenta como 0
    cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id'], 50);

    cnInsertarNota($ctx['estudiante_id'], $act1, 8.0);
    cnInsertarNota($ctx['estudiante_id'], $act2, 8.0);
    cnInsertarNota($ctx['estudiante_id'], $act3, 9.0);

    $service = new CalcularNotasService;

    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $competenciaId,
        'materia' => $ctx['materia_id'],
    ]))->toBe(8.33);
});

test('calcularNotasCompetencia excluye notas con observacion no nula y devuelve 0 si no hay notas validas', function () {
    $ctx = cnCrearContextoAcademico();
    $compMixta = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 50, $ctx['materia_id']);
    $compSoloObs = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 50, $ctx['materia_id']);

    $act1 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compMixta, $ctx['periodo1_id']);
    $act2 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compMixta, $ctx['periodo1_id']);
    $actObsNa = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compMixta, $ctx['periodo1_id']);
    $actObsVacia = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compMixta, $ctx['periodo1_id']);

    cnInsertarNota($ctx['estudiante_id'], $act1, 8.0, null);
    cnInsertarNota($ctx['estudiante_id'], $act2, 9.0, null);
    cnInsertarNota($ctx['estudiante_id'], $actObsNa, 2.0, 'NA');
    cnInsertarNota($ctx['estudiante_id'], $actObsVacia, 1.0, '');

    $actSoloObs = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compSoloObs, $ctx['periodo1_id']);
    cnInsertarNota($ctx['estudiante_id'], $actSoloObs, 7.5, 'NA');

    $service = new CalcularNotasService;

    // Solo promedia [8.0, 9.0] -> 8.5 (excluye 'NA' y '')
    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $compMixta,
        'materia' => $ctx['materia_id'],
    ]))->toBe(8.5);

    // Sin notas registradas para la competencia vinculada -> 0
    $compSinNotas = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 20, $ctx['materia_id']);
    cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compSinNotas, $ctx['periodo1_id']);

    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $compSinNotas,
        'materia' => $ctx['materia_id'],
    ]))->toBe(0);

    // Todas las notas tienen observacion -> 0
    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $compSoloObs,
        'materia' => $ctx['materia_id'],
    ]))->toBe(0);
});

test('calcularNotasCompetencia aisla por estudiante materia y competencia y requiere vinculo en materia_has_competencia', function () {
    $ctx = cnCrearContextoAcademico();
    $otroEstudianteId = cnCrearUsuario('estudiante');
    $otraMateriaId = DB::table('materias')->insertGetId([
        'materia_id' => $ctx['base_materia_id'],
        'grado_id' => $ctx['grado_id'],
        'grupo_id' => $ctx['grupo_id'],
        'intensidad_horaria' => 2,
        'profesor_id' => $ctx['profesor_id'],
    ]);

    $compCompartida = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $otraComp = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 60, $ctx['materia_id']);
    $compSinVinculo = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 30, null);

    // Vincular compCompartida tambien a otraMateriaId para caracterizar el join actual
    DB::table('materia_has_competencia')->insert([
        'materia_id' => $otraMateriaId,
        'competencia_id' => $compCompartida,
    ]);

    $actObjetivo1 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compCompartida, $ctx['periodo1_id']);
    $actObjetivo2 = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compCompartida, $ctx['periodo1_id']);
    $actOtraComp = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $otraComp, $ctx['periodo1_id']);
    $actOtraMateria = cnCrearActividad($ctx['tipo_nota_id'], $otraMateriaId, $compCompartida, $ctx['periodo1_id']);
    $actSinVinculo = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compSinVinculo, $ctx['periodo1_id']);

    cnInsertarNota($ctx['estudiante_id'], $actObjetivo1, 7.0);
    cnInsertarNota($ctx['estudiante_id'], $actObjetivo2, 9.0);
    cnInsertarNota($otroEstudianteId, $actObjetivo1, 1.0);
    cnInsertarNota($ctx['estudiante_id'], $actOtraComp, 2.0);
    cnInsertarNota($ctx['estudiante_id'], $actOtraMateria, 3.0);
    cnInsertarNota($ctx['estudiante_id'], $actSinVinculo, 10.0);

    $service = new CalcularNotasService;

    // Aisla estudiante/materia/competencia y preserva el promedio aunque compCompartida tenga 2 filas en materia_has_competencia
    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $compCompartida,
        'materia' => $ctx['materia_id'],
    ]))->toBe(8.0);

    // Sin fila en materia_has_competencia el INNER JOIN devuelve vacio -> 0
    expect($service->calcularNotasCompetencia([
        'estudiante' => $ctx['estudiante_id'],
        'competencia' => $compSinVinculo,
        'materia' => $ctx['materia_id'],
    ]))->toBe(0);
});

test('calcularNotasMateria devuelve 0 si la materia no tiene competencias vinculadas o no existe', function () {
    $ctx = cnCrearContextoAcademico();
    $service = new CalcularNotasService;

    expect($service->calcularNotasMateria([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(0);

    expect($service->calcularNotasMateria([
        'materia' => 999999999,
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(0);
});

test('calcularNotasMateria pondera cada competencia y promedia los resultados incluyendo competencias sin notas y de otros periodos', function () {
    $ctx = cnCrearContextoAcademico();

    $comp1 = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $comp2 = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 60, $ctx['materia_id']);

    $act1a = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $act1b = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    cnInsertarNota($ctx['estudiante_id'], $act1a, 8.0);
    cnInsertarNota($ctx['estudiante_id'], $act1b, 10.0);
    // comp1: promedio 9.0 -> ponderado 9.0 * 0.40 = 3.6

    $act2a = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    $act2b = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    $act2c = cnCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    cnInsertarNota($ctx['estudiante_id'], $act2a, 7.0);
    cnInsertarNota($ctx['estudiante_id'], $act2b, 7.0);
    cnInsertarNota($ctx['estudiante_id'], $act2c, 8.0);
    // comp2: promedio 7.33 -> ponderado 7.33 * 0.60 = 4.398

    $service = new CalcularNotasService;

    // Comportamiento actual: promedioNotas([3.6, 4.398]) = round(7.998 / 2, 2) = 4.0
    expect($service->calcularNotasMateria([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(4.0);

    // Agregar una competencia en periodo 2 sin notas: aporta 0 y entra en el denominador
    cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo2_id'], 50, $ctx['materia_id']);

    // Comportamiento actual: promedioNotas([3.6, 4.398, 0]) = round(7.998 / 3, 2) = 2.67
    expect($service->calcularNotasMateria([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
    ]))->toBe(2.67);
});

test('calcularNotasMateriaPeriodo suma notas_finales_competencias filtrando por materia estudiante y periodo', function () {
    $ctx = cnCrearContextoAcademico();
    $otroEstudianteId = cnCrearUsuario('estudiante');
    $otraMateriaId = DB::table('materias')->insertGetId([
        'materia_id' => $ctx['base_materia_id'],
        'grado_id' => $ctx['grado_id'],
        'grupo_id' => $ctx['grupo_id'],
        'intensidad_horaria' => 3,
        'profesor_id' => $ctx['profesor_id'],
    ]);

    $compP1a = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 30, $ctx['materia_id']);
    $compP1b = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $compP1c = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 30, $ctx['materia_id']);
    $compP1Cero = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 0, $ctx['materia_id']);
    $compP2 = cnCrearCompetencia($ctx['profesor_id'], $ctx['periodo2_id'], 100, $ctx['materia_id']);

    $service = new CalcularNotasService;

    // Sin registros -> 0
    expect($service->calcularNotasMateriaPeriodo([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
        'periodo' => $ctx['periodo1_id'],
    ]))->toBe(0);

    DB::table('notas_finales_competencias')->insert([
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP1a,
            'nota_final' => 2.50,
        ],
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP1b,
            'nota_final' => 3.15,
        ],
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP1c,
            'nota_final' => 2.85,
        ],
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP1Cero,
            'nota_final' => 0.00,
        ],
        // Otro periodo: no debe sumarse al periodo 1
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP2,
            'nota_final' => 9.00,
        ],
        // Otro estudiante: no debe sumarse
        [
            'estudiante_id' => $otroEstudianteId,
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP1a,
            'nota_final' => 5.00,
        ],
        // Otra materia: no debe sumarse
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $otraMateriaId,
            'competencia_id' => $compP1a,
            'nota_final' => 4.00,
        ],
    ]);

    expect($service->calcularNotasMateriaPeriodo([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
        'periodo' => $ctx['periodo1_id'],
    ]))->toBe(8.5);

    expect($service->calcularNotasMateriaPeriodo([
        'materia' => $ctx['materia_id'],
        'estudiante' => $ctx['estudiante_id'],
        'periodo' => $ctx['periodo2_id'],
    ]))->toBe(9.0);
});
