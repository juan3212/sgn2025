<?php

use App\Services\NotaFinalService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

uses(Tests\TestCase::class, DatabaseTransactions::class);

function nfCrearUsuario(string $rol = 'estudiante'): int
{
    static $seq = 1;
    $nuip = 980000000000 + ($seq++) * 1000 + random_int(1, 999);

    return DB::table('usuarios')->insertGetId([
        'nombre' => 'Test '.ucfirst($rol),
        'apellido' => 'NotaFinal',
        'nuip' => $nuip,
        'correo' => "nf_{$rol}_{$nuip}@example.test",
        'password_hash' => 'not-used-in-service-tests',
    ]);
}

function nfCrearContextoAcademico(): array
{
    $sufijo = bin2hex(random_bytes(4));
    $profesorId = nfCrearUsuario('profesor');
    $estudianteId = nfCrearUsuario('estudiante');

    $gradoId = DB::table('grados')->insertGetId([
        'grado' => "__nf_grado_{$sufijo}",
    ]);

    $grupoId = DB::table('grupos')->insertGetId([
        'grupo' => "__nf_grupo_{$sufijo}",
    ]);

    $baseMateriaId = DB::table('base_materia')->insertGetId([
        'nombre_materia' => "__nf_base_materia_{$sufijo}",
    ]);

    $tipoNotaId = DB::table('tipos_notas')->insertGetId([
        'tipo' => "__nf_tipo_nota_{$sufijo}",
    ]);

    $periodo1Id = DB::table('periodos')->insertGetId([
        'periodo' => "__nf_periodo_1_{$sufijo}",
        'fecha_inicio' => '2026-01-15',
        'fecha_fin' => '2026-03-31',
    ]);

    $periodo2Id = DB::table('periodos')->insertGetId([
        'periodo' => "__nf_periodo_2_{$sufijo}",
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

function nfCrearCompetencia(int $profesorId, int $periodoId, float $porcentaje, ?int $vincularMateriaId = null): int
{
    $competenciaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Competencia NF '.bin2hex(random_bytes(3)),
        'descripcion' => 'Competencia de caracterizacion NotaFinal',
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

function nfCrearActividad(
    int $tipoNotaId,
    int $materiaId,
    int $competenciaId,
    int $periodoId,
    ?float $porcentaje = null
): int {
    return DB::table('actividades')->insertGetId([
        'nombre' => 'Actividad NF '.bin2hex(random_bytes(3)),
        'descripcion' => 'Actividad de caracterizacion NotaFinal',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $competenciaId,
        'periodo_id' => $periodoId,
        'porcentaje' => $porcentaje,
    ]);
}

function nfInsertarNota(int $estudianteId, int $actividadId, float $valor, ?string $observacion = null): void
{
    DB::table('notas')->insert([
        'estudiante_id' => $estudianteId,
        'actividad_id' => $actividadId,
        'valor' => $valor,
        'observacion' => $observacion,
    ]);
}

test('constructor y getDataFromActividad cargan propiedades usando porcentaje y periodo de la competencia', function () {
    $ctx = nfCrearContextoAcademico();
    $competenciaId = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 35, $ctx['materia_id']);

    // Actividad con porcentaje y periodo distintos a la competencia para caracterizar
    // que select('actividades.*', 'competencias.*') hace prevalecer las columnas de competencias.
    $actividadId = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo2_id'], 10);

    $service = new NotaFinalService(9.5, $actividadId, $ctx['estudiante_id']);

    expect($service->nota)->toBe(9.5);
    expect($service->actividadId)->toBe($actividadId);
    expect($service->estudianteId)->toBe($ctx['estudiante_id']);
    expect($service->materiaId)->toBe($ctx['materia_id']);
    expect($service->competenciaId)->toBe($competenciaId);
    expect($service->periodoId)->toBe($ctx['periodo1_id']);
    expect($service->porcentaje)->toBe(0.35);

    // Tambien funciona cuando actividades.porcentaje es null (valor por defecto en BD)
    $actividadPorcentajeNull = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id'], null);
    $serviceNull = new NotaFinalService(8.0, $actividadPorcentajeNull, $ctx['estudiante_id']);

    expect($serviceNull->porcentaje)->toBe(0.35);
    expect($serviceNull->getDataFromActividad())->toBeNull();
});

test('getDataFromActividad devuelve JsonResponse 404 y deja propiedades nulas si la actividad no existe', function () {
    $ctx = nfCrearContextoAcademico();

    $service = new NotaFinalService(8.0, 999999999, $ctx['estudiante_id']);

    expect($service->materiaId)->toBeNull();
    expect($service->competenciaId)->toBeNull();
    expect($service->periodoId)->toBeNull();
    expect($service->porcentaje)->toBeNull();

    $response = $service->getDataFromActividad();

    expect($response)->toBeInstanceOf(JsonResponse::class);
    expect($response->getStatusCode())->toBe(404);
    expect($response->getData(true))->toBe(['error' => 'Actividad no encontrada']);
});

test('updateNotaFinalCompetencia calcula el valor ponderado sin redondear en PHP sin escribir en BD e ignorando la propiedad nota', function () {
    $ctx = nfCrearContextoAcademico();
    $competenciaId = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 35, $ctx['materia_id']);

    $act1 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $act2 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $act3 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $actObs = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);

    nfInsertarNota($ctx['estudiante_id'], $act1, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act2, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act3, 9.0);
    nfInsertarNota($ctx['estudiante_id'], $actObs, 1.0, 'NA');

    // Se pasa nota=10.0 en el constructor, pero el calculo siempre lee desde tabla notas
    $service = new NotaFinalService(10.0, $act1, $ctx['estudiante_id']);

    // Promedio de [8.0, 8.0, 9.0] = 8.33; 8.33 * 0.35 = 2.9155 (sin redondear en PHP)
    expect($service->updateNotaFinalCompetencia())->toEqualWithDelta(2.9155, 0.0000001);

    // No escribe en BD
    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->exists())->toBeFalse();

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->exists())->toBeFalse();

    // Sin notas validas para otro estudiante devuelve 0.0
    $otroEstudianteId = nfCrearUsuario('estudiante');
    $serviceSinNotas = new NotaFinalService(9.0, $act1, $otroEstudianteId);
    expect($serviceSinNotas->updateNotaFinalCompetencia())->toBe(0.0);

    // Competencia con porcentaje 0 devuelve 0.0 incluso con notas existentes
    $compPorcentajeCero = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 0, $ctx['materia_id']);
    $actPorcentajeCero = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compPorcentajeCero, $ctx['periodo1_id']);
    nfInsertarNota($ctx['estudiante_id'], $actPorcentajeCero, 9.5);
    $servicePorcentajeCero = new NotaFinalService(9.5, $actPorcentajeCero, $ctx['estudiante_id']);
    expect($servicePorcentajeCero->updateNotaFinalCompetencia())->toBe(0.0);
});

test('calcularNotaFinalMateria suma las notas finales de competencias del periodo materia y estudiante actuales', function () {
    $ctx = nfCrearContextoAcademico();
    $otroEstudianteId = nfCrearUsuario('estudiante');

    $comp1 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $comp2 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 60, $ctx['materia_id']);
    $compP2 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo2_id'], 100, $ctx['materia_id']);

    $act1 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $service = new NotaFinalService(0, $act1, $ctx['estudiante_id']);

    expect($service->calcularNotaFinalMateria())->toBe(0);

    DB::table('notas_finales_competencias')->insert([
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $comp1,
            'nota_final' => 2.92,
        ],
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $comp2,
            'nota_final' => 3.50,
        ],
        [
            'estudiante_id' => $ctx['estudiante_id'],
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $compP2,
            'nota_final' => 4.00,
        ],
        [
            'estudiante_id' => $otroEstudianteId,
            'materia_id' => $ctx['materia_id'],
            'competencia_id' => $comp1,
            'nota_final' => 5.00,
        ],
    ]);

    expect($service->calcularNotaFinalMateria())->toEqualWithDelta(6.42, 0.0000001);
});

test('getNotaActualData solo devuelve notas cuando existen ambos registros competencia y materia', function () {
    $ctx = nfCrearContextoAcademico();
    $competenciaId = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $actividadId = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);

    $service = new NotaFinalService(0, $actividadId, $ctx['estudiante_id']);

    // 1. Ningun registro existe
    expect($service->getNotaActualData())->toBe([
        'notaCompetencia' => 0,
        'notaMateria' => 0,
        'notaCompetenciaId' => null,
    ]);

    // 2. Solo existe notas_finales_competencias -> sigue devolviendo ceros
    DB::table('notas_finales_competencias')->insert([
        'estudiante_id' => $ctx['estudiante_id'],
        'materia_id' => $ctx['materia_id'],
        'competencia_id' => $competenciaId,
        'nota_final' => 2.92,
    ]);

    expect($service->getNotaActualData())->toBe([
        'notaCompetencia' => 0,
        'notaMateria' => 0,
        'notaCompetenciaId' => null,
    ]);

    // 3. Existen ambos registros -> devuelve valores (decimal como string en competencia, float en materia)
    DB::table('notas_finales_materias')->insert([
        'estudiante_id' => $ctx['estudiante_id'],
        'materia_id' => $ctx['materia_id'],
        'periodo_id' => $ctx['periodo1_id'],
        'nota_final' => 6.42,
    ]);

    expect($service->getNotaActualData())->toBe([
        'notaCompetencia' => '2.92',
        'notaCompetenciaId' => $competenciaId,
        'notaMateria' => 6.42,
    ]);

    // 4. Solo existe notas_finales_materias (sin notas_finales_competencias) -> devuelve ceros
    DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $competenciaId)
        ->delete();

    expect($service->getNotaActualData())->toBe([
        'notaCompetencia' => 0,
        'notaMateria' => 0,
        'notaCompetenciaId' => null,
    ]);
});

test('updateNotaFinal persiste competencia con redondeo decimal(8,2) de MySQL y calcula materia desde ese valor persistido', function () {
    $ctx = nfCrearContextoAcademico();
    $competenciaId = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 35, $ctx['materia_id']);

    $act1 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $act2 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    $act3 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);

    nfInsertarNota($ctx['estudiante_id'], $act1, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act2, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act3, 9.0);

    $service = new NotaFinalService(9.0, $act3, $ctx['estudiante_id']);
    $service->updateNotaFinal();

    $rowComp = DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $competenciaId)
        ->first();

    $rowMat = DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->first();

    // 8.33 * 0.35 = 2.9155 -> MySQL decimal(8,2) almacena '2.92'
    expect($rowComp)->not->toBeNull();
    expect($rowComp->nota_final)->toBe('2.92');
    expect($rowComp->created_at)->toBeNull();
    expect($rowComp->updated_at)->toBeNull();

    // notas_finales_materias suma desde notas_finales_competencias ya redondeado (2.92, no 2.9155)
    expect($rowMat)->not->toBeNull();
    expect($rowMat->nota_final)->toBe(2.92);
    expect($rowMat->created_at)->toBeNull();
    expect($rowMat->updated_at)->toBeNull();

    expect($service->getNotaActualData())->toBe([
        'notaCompetencia' => '2.92',
        'notaCompetenciaId' => $competenciaId,
        'notaMateria' => 2.92,
    ]);
});

test('updateNotaFinal acumula varias competencias del mismo periodo y aisla otros periodos materias y estudiantes', function () {
    $ctx = nfCrearContextoAcademico();
    $otroEstudianteId = nfCrearUsuario('estudiante');
    $otraMateriaId = DB::table('materias')->insertGetId([
        'materia_id' => $ctx['base_materia_id'],
        'grado_id' => $ctx['grado_id'],
        'grupo_id' => $ctx['grupo_id'],
        'intensidad_horaria' => 2,
        'profesor_id' => $ctx['profesor_id'],
    ]);

    $comp1 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 35, $ctx['materia_id']);
    $comp2 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 65, $ctx['materia_id']);
    $compP2 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo2_id'], 100, $ctx['materia_id']);

    DB::table('materia_has_competencia')->insert([
        'materia_id' => $otraMateriaId,
        'competencia_id' => $comp1,
    ]);

    $act1a = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $act1b = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $act1c = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    nfInsertarNota($ctx['estudiante_id'], $act1a, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act1b, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act1c, 9.0);
    nfInsertarNota($otroEstudianteId, $act1a, 4.0);

    $actOtraMateria = nfCrearActividad($ctx['tipo_nota_id'], $otraMateriaId, $comp1, $ctx['periodo1_id']);
    nfInsertarNota($ctx['estudiante_id'], $actOtraMateria, 6.0);

    $act2a = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    $act2b = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    $act2c = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);
    nfInsertarNota($ctx['estudiante_id'], $act2a, 7.0);
    nfInsertarNota($ctx['estudiante_id'], $act2b, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act2c, 9.0);

    $actP2 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $compP2, $ctx['periodo2_id']);
    nfInsertarNota($ctx['estudiante_id'], $actP2, 9.5);

    (new NotaFinalService(9.0, $act1c, $ctx['estudiante_id']))->updateNotaFinal();
    (new NotaFinalService(9.0, $act2c, $ctx['estudiante_id']))->updateNotaFinal();
    (new NotaFinalService(9.5, $actP2, $ctx['estudiante_id']))->updateNotaFinal();
    (new NotaFinalService(4.0, $act1a, $otroEstudianteId))->updateNotaFinal();
    (new NotaFinalService(6.0, $actOtraMateria, $ctx['estudiante_id']))->updateNotaFinal();

    // Estudiante principal periodo 1: 2.92 + 5.20 = 8.12
    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp1)
        ->value('nota_final'))->toBe('2.92');

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp2)
        ->value('nota_final'))->toBe('5.20');

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toEqualWithDelta(8.12, 0.0000001);

    // Estudiante principal periodo 2 independiente: 9.5
    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo2_id'])
        ->value('nota_final'))->toBe(9.5);

    // Otra materia con la misma competencia aislada: 6.0 * 0.35 = 2.10
    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $otraMateriaId)
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toBe(2.1);

    // Otro estudiante aislado: 4.0 * 0.35 = 1.40
    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $otroEstudianteId)
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toBe(1.4);
});

test('updateNotaFinal es idempotente y recalcula al editar notas o marcarlas con observacion NA', function () {
    $ctx = nfCrearContextoAcademico();

    $comp1 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 40, $ctx['materia_id']);
    $comp2 = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 60, $ctx['materia_id']);

    $act1a = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $act1b = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp1, $ctx['periodo1_id']);
    $act2 = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $comp2, $ctx['periodo1_id']);

    nfInsertarNota($ctx['estudiante_id'], $act1a, 6.0);
    nfInsertarNota($ctx['estudiante_id'], $act1b, 8.0);
    nfInsertarNota($ctx['estudiante_id'], $act2, 5.0);

    // Inicial: comp1 = 7.0 * 0.40 = 2.80, comp2 = 5.0 * 0.60 = 3.00 -> materia = 5.80
    (new NotaFinalService(8.0, $act1b, $ctx['estudiante_id']))->updateNotaFinal();
    (new NotaFinalService(5.0, $act2, $ctx['estudiante_id']))->updateNotaFinal();
    // Llamada repetida sin cambios: no duplica filas
    (new NotaFinalService(8.0, $act1b, $ctx['estudiante_id']))->updateNotaFinal();

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp1)
        ->count())->toBe(1);

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->count())->toBe(1);

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toEqualWithDelta(5.8, 0.0000001);

    // Actualizar nota de act1a de 6.0 a 10.0 -> comp1 = 9.0 * 0.40 = 3.60 -> materia = 6.60
    DB::table('notas')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('actividad_id', $act1a)
        ->update(['valor' => 10.0]);

    (new NotaFinalService(10.0, $act1a, $ctx['estudiante_id']))->updateNotaFinal();

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp1)
        ->value('nota_final'))->toBe('3.60');

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toEqualWithDelta(6.6, 0.0000001);

    // Marcar act1a con observacion 'NA' -> solo queda act1b (8.0) -> comp1 = 3.20 -> materia = 6.20
    DB::table('notas')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('actividad_id', $act1a)
        ->update(['observacion' => 'NA']);

    (new NotaFinalService(10.0, $act1a, $ctx['estudiante_id']))->updateNotaFinal();

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp1)
        ->value('nota_final'))->toBe('3.20');

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toEqualWithDelta(6.2, 0.0000001);

    // Marcar tambien act1b con 'NA' -> comp1 pasa a 0.00 y materia queda en 3.00 (solo comp2)
    DB::table('notas')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('actividad_id', $act1b)
        ->update(['observacion' => 'NA']);

    (new NotaFinalService(8.0, $act1b, $ctx['estudiante_id']))->updateNotaFinal();

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $comp1)
        ->value('nota_final'))->toBe('0.00');

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('periodo_id', $ctx['periodo1_id'])
        ->value('nota_final'))->toBe(3.0);
});

test('updateNotaFinal revierte la insercion de competencia y relanza QueryException si falla la escritura en notas_finales_materias', function () {
    $ctx = nfCrearContextoAcademico();
    $competenciaId = nfCrearCompetencia($ctx['profesor_id'], $ctx['periodo1_id'], 50, $ctx['materia_id']);
    $actividadId = nfCrearActividad($ctx['tipo_nota_id'], $ctx['materia_id'], $competenciaId, $ctx['periodo1_id']);
    nfInsertarNota($ctx['estudiante_id'], $actividadId, 8.0);

    $service = new NotaFinalService(8.0, $actividadId, $ctx['estudiante_id']);
    // Forzar fallo de FK en notas_finales_materias despues de insertar notas_finales_competencias
    $service->periodoId = 999999999;

    expect(fn () => $service->updateNotaFinal())->toThrow(QueryException::class);

    // El rollback interno debe haber revertido la insercion en notas_finales_competencias
    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->where('competencia_id', $competenciaId)
        ->exists())->toBeFalse();

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->where('materia_id', $ctx['materia_id'])
        ->exists())->toBeFalse();
});

test('updateNotaFinal lanza QueryException cuando la actividad no existe y deja la BD sin cambios', function () {
    $ctx = nfCrearContextoAcademico();
    $service = new NotaFinalService(8.0, 999999999, $ctx['estudiante_id']);

    expect(fn () => $service->updateNotaFinal())->toThrow(QueryException::class);

    expect(DB::table('notas_finales_competencias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->exists())->toBeFalse();

    expect(DB::table('notas_finales_materias')
        ->where('estudiante_id', $ctx['estudiante_id'])
        ->exists())->toBeFalse();
});
