<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo en 0.3/A7/A8/A9)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\notasActividadesController;
use App\Livewire\Pages\Estudiantes\Boletin;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupA10SqliteSchema(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Artisan::call('migrate', [
        '--database' => 'sqlite',
        '--force' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function a10ContarQueriesPorTabla(array $queries, string $tabla): int
{
    $patron = '/\bfrom\s+[`"\']?'.preg_quote($tabla, '/').'[`"\']?\b/i';

    return count(array_filter(
        $queries,
        fn (array $q): bool => preg_match($patron, $q['query']) === 1
    ));
}

function a10CrearUsuario(string $nombre, string $apellido, int $nuip): Usuario
{
    return Usuario::create([
        'nombre' => $nombre,
        'apellido' => $apellido,
        'nuip' => $nuip,
        'correo' => "a10_{$nuip}@example.test",
        'password_hash' => 'secret',
    ]);
}

test('getNotasEstudiantes carga notas en una sola consulta y maneja notas faltantes, observaciones y retirados', function () {
    setupA10SqliteSchema();

    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web'],
    ]);

    $profesor = a10CrearUsuario('Prof', 'Uno', 91000001);
    $est1 = a10CrearUsuario('Ana', 'Lopez', 91000011);
    $est2 = a10CrearUsuario('Bruno', 'Diaz', 91000012);
    $est3 = a10CrearUsuario('Carla', 'Ruiz', 91000013);
    $estRetirado = a10CrearUsuario('Ret', 'Irado', 91000014);
    $estOtroGrado = a10CrearUsuario('Otro', 'Grado', 91000015);

    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Sexto']);
    $otroGradoId = DB::table('grados')->insertGetId(['grado' => 'Septimo']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'A']);

    foreach ([$est1, $est2, $est3, $estRetirado] as $est) {
        DB::table('usuario_grado')->insert([
            'usuario_id' => $est->id,
            'grado_id' => $gradoId,
            'grupo_id' => $grupoId,
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => 2,
            'model_type' => Usuario::class,
            'model_id' => $est->id,
        ]);
    }
    $estRetirado->retirado = true;
    $estRetirado->save();
    DB::table('usuario_retirado')->insert([
        'usuario_id' => $estRetirado->id,
        'motivo_retiro' => 'Retiro voluntario',
    ]);

    DB::table('usuario_grado')->insert([
        'usuario_id' => $estOtroGrado->id,
        'grado_id' => $otroGradoId,
        'grupo_id' => $grupoId,
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => 2,
        'model_type' => Usuario::class,
        'model_id' => $estOtroGrado->id,
    ]);

    $baseMateriaId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Matematicas']);
    $materiaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMateriaId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 5,
        'profesor_id' => $profesor->id,
    ]);
    $tipoNotaId = DB::table('tipos_notas')->insertGetId(['tipo' => 'Taller']);
    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'P1',
        'fecha_inicio' => '2026-01-01',
        'fecha_fin' => '2026-03-31',
    ]);
    $compId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp 1',
        'descripcion' => 'Desc 1',
        'porcentaje' => 50,
        'profesor_id' => $profesor->id,
        'periodo_id' => $periodoId,
    ]);
    $otraCompId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp 2',
        'descripcion' => 'Desc 2',
        'porcentaje' => 50,
        'profesor_id' => $profesor->id,
        'periodo_id' => $periodoId,
    ]);

    $act1 = DB::table('actividades')->insertGetId([
        'nombre' => 'Taller 1',
        'descripcion' => 'd1',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $compId,
        'periodo_id' => $periodoId,
        'porcentaje' => 30,
    ]);
    $act2 = DB::table('actividades')->insertGetId([
        'nombre' => 'Quiz 1',
        'descripcion' => 'd2',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $compId,
        'periodo_id' => $periodoId,
        'porcentaje' => 30,
    ]);
    $act3 = DB::table('actividades')->insertGetId([
        'nombre' => 'Examen',
        'descripcion' => 'd3',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $compId,
        'periodo_id' => $periodoId,
        'porcentaje' => 40,
    ]);
    $actOtra = DB::table('actividades')->insertGetId([
        'nombre' => 'Otra',
        'descripcion' => 'd4',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $otraCompId,
        'periodo_id' => $periodoId,
        'porcentaje' => 100,
    ]);

    DB::table('notas')->insert([
        ['estudiante_id' => $est1->id, 'actividad_id' => $act1, 'valor' => 8.5, 'observacion' => null],
        ['estudiante_id' => $est1->id, 'actividad_id' => $act2, 'valor' => 9.25, 'observacion' => null],
        ['estudiante_id' => $est1->id, 'actividad_id' => $act3, 'valor' => 0, 'observacion' => 'NA'],
        ['estudiante_id' => $est1->id, 'actividad_id' => $actOtra, 'valor' => 10, 'observacion' => null],
        ['estudiante_id' => $est2->id, 'actividad_id' => $act1, 'valor' => 5.0, 'observacion' => 'Bien'],
    ]);

    $controller = new notasActividadesController;
    $controller->materia_id = $materiaId;
    $controller->competencia_id = $compId;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $resultados = $controller->getNotasEstudiantes();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(a10ContarQueriesPorTabla($queries, 'notas'))->toBe(1)
        ->and($queries)->toHaveCount(4)
        ->and($resultados)->toHaveCount(3);

    $fila1 = $resultados->firstWhere('estudiante_id', $est1->id);
    expect($fila1['promedio'])->toBe(8.88)
        ->and($fila1['actividades']->toArray())->toBe([
            ['actividad_id' => $act1, 'actividad' => 'Taller 1', 'valor' => 8.5, 'comment' => null],
            ['actividad_id' => $act2, 'actividad' => 'Quiz 1', 'valor' => 9.25, 'comment' => null],
            ['actividad_id' => $act3, 'actividad' => 'Examen', 'valor' => 0.0, 'comment' => 'NA'],
        ]);

    $fila2 = $resultados->firstWhere('estudiante_id', $est2->id);
    expect($fila2['promedio'])->toBe('—')
        ->and($fila2['actividades']->toArray())->toBe([
            ['actividad_id' => $act1, 'actividad' => 'Taller 1', 'valor' => 5.0, 'comment' => 'Bien'],
            ['actividad_id' => $act2, 'actividad' => 'Quiz 1', 'valor' => '', 'comment' => null],
            ['actividad_id' => $act3, 'actividad' => 'Examen', 'valor' => '', 'comment' => null],
        ]);

    $fila3 = $resultados->firstWhere('estudiante_id', $est3->id);
    expect($fila3['promedio'])->toBe('—')
        ->and($fila3['actividades']->pluck('valor')->all())->toBe(['', '', ''])
        ->and($fila3['actividades']->pluck('comment')->all())->toBe([null, null, null]);
});

test('getNotasEstudiantes evita consultar la tabla notas cuando no hay estudiantes', function () {
    setupA10SqliteSchema();

    $profesor = a10CrearUsuario('Prof', 'Vacio', 91000101);
    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Octavo']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'B']);
    $baseMateriaId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Historia']);
    $materiaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMateriaId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesor->id,
    ]);
    $tipoNotaId = DB::table('tipos_notas')->insertGetId(['tipo' => 'Taller']);
    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'P1',
        'fecha_inicio' => '2026-01-01',
        'fecha_fin' => '2026-03-31',
    ]);
    $compId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp 1',
        'descripcion' => 'Desc 1',
        'porcentaje' => 100,
        'profesor_id' => $profesor->id,
        'periodo_id' => $periodoId,
    ]);
    DB::table('actividades')->insert([
        'nombre' => 'Ensayo',
        'descripcion' => 'd1',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $compId,
        'periodo_id' => $periodoId,
        'porcentaje' => 100,
    ]);

    $controller = new notasActividadesController;
    $controller->materia_id = $materiaId;
    $controller->competencia_id = $compId;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $resultados = $controller->getNotasEstudiantes();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($resultados)->toHaveCount(0)
        ->and(a10ContarQueriesPorTabla($queries, 'notas'))->toBe(0);
});

test('getNotasEstudiantes preserva semantica first() por id asc ante filas duplicadas en notas', function () {
    setupA10SqliteSchema();

    // Simular tabla notas sin indice UNIQUE (datos heredados duplicados)
    DB::statement('DROP INDEX notas_estudiante_actividad_unique');

    DB::table('roles')->insert(['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web']);

    $profesor = a10CrearUsuario('Prof', 'Dup', 91000201);
    $est = a10CrearUsuario('Est', 'Dup', 91000202);
    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Noveno']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'A']);

    DB::table('usuario_grado')->insert([
        'usuario_id' => $est->id,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
    ]);
    DB::table('model_has_roles')->insert([
        'role_id' => 2,
        'model_type' => Usuario::class,
        'model_id' => $est->id,
    ]);

    $baseMateriaId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Fisica']);
    $materiaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMateriaId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 3,
        'profesor_id' => $profesor->id,
    ]);
    $tipoNotaId = DB::table('tipos_notas')->insertGetId(['tipo' => 'Quiz']);
    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'P1',
        'fecha_inicio' => '2026-01-01',
        'fecha_fin' => '2026-03-31',
    ]);
    $compId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp Dup',
        'descripcion' => 'Desc',
        'porcentaje' => 100,
        'profesor_id' => $profesor->id,
        'periodo_id' => $periodoId,
    ]);
    $actId = DB::table('actividades')->insertGetId([
        'nombre' => 'Act Dup',
        'descripcion' => 'd1',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaId,
        'competencia_id' => $compId,
        'periodo_id' => $periodoId,
        'porcentaje' => 100,
    ]);

    DB::table('notas')->insert([
        'estudiante_id' => $est->id,
        'actividad_id' => $actId,
        'valor' => 8.5,
        'observacion' => 'primera',
    ]);
    DB::table('notas')->insert([
        'estudiante_id' => $est->id,
        'actividad_id' => $actId,
        'valor' => 2.0,
        'observacion' => 'segunda',
    ]);

    $controller = new notasActividadesController;
    $controller->materia_id = $materiaId;
    $controller->competencia_id = $compId;

    $resultados = $controller->getNotasEstudiantes();
    $actividad = $resultados->first()['actividades']->first();

    expect($actividad['valor'])->toBe(8.5)
        ->and($actividad['comment'])->toBe('primera')
        ->and($resultados->first()['promedio'])->toBe('—');
});

test('Boletin::setNotas ejecuta 3 consultas masivas fijas, ordena, calcula bordes y limpia materia_id de attributes y original', function () {
    setupA10SqliteSchema();

    // Permitir nota_final NULL en SQLite para probar explicitamente el fallback 1 cuando nota_final es null
    DB::statement('PRAGMA foreign_keys = OFF');
    DB::statement('DROP TABLE notas_finales_competencias');
    DB::statement('CREATE TABLE notas_finales_competencias (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        estudiante_id INTEGER NOT NULL,
        materia_id INTEGER NOT NULL,
        competencia_id INTEGER NOT NULL,
        nota_final NUMERIC NULL,
        created_at DATETIME NULL,
        updated_at DATETIME NULL
    )');
    DB::statement('PRAGMA foreign_keys = ON');

    $profesor = a10CrearUsuario('Prof', 'Uno', 92000001);
    $director = a10CrearUsuario('Maria', 'Directora', 92000002);
    $est = a10CrearUsuario('Juan', 'Perez', 92000011);
    $otroEst = a10CrearUsuario('Otro', 'Estudiante', 92000012);

    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Decimo']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'A']);

    $bmMath = DB::table('base_materia')->insertGetId(['nombre_materia' => 'MATH']);
    $bmSci = DB::table('base_materia')->insertGetId(['nombre_materia' => 'SCIENCE']);
    $bmEmpty = DB::table('base_materia')->insertGetId(['nombre_materia' => 'ART']);
    $bmBehav = DB::table('base_materia')->insertGetId(['nombre_materia' => 'SCHOOL BEHAVIOR']);

    $matMath = DB::table('materias')->insertGetId([
        'materia_id' => $bmMath,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 5,
        'profesor_id' => $profesor->id,
    ]);
    $matSci = DB::table('materias')->insertGetId([
        'materia_id' => $bmSci,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 4,
        'profesor_id' => $profesor->id,
    ]);
    $matEmpty = DB::table('materias')->insertGetId([
        'materia_id' => $bmEmpty,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesor->id,
    ]);
    $matBehav = DB::table('materias')->insertGetId([
        'materia_id' => $bmBehav,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 1,
        'profesor_id' => $director->id,
    ]);

    $p1 = DB::table('periodos')->insertGetId(['periodo' => 'P1', 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-03-31']);
    $p2 = DB::table('periodos')->insertGetId(['periodo' => 'P2', 'fecha_inicio' => '2026-04-01', 'fecha_fin' => '2026-06-30']);
    $p3 = DB::table('periodos')->insertGetId(['periodo' => 'P3', 'fecha_inicio' => '2026-07-01', 'fecha_fin' => '2026-09-30']);
    $p4 = DB::table('periodos')->insertGetId(['periodo' => 'P4', 'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-12-31']);

    $compZ = DB::table('competencias')->insertGetId([
        'nombre' => 'Zeta', 'descripcion' => 'Desc Zeta', 'porcentaje' => 40, 'profesor_id' => $profesor->id, 'periodo_id' => $p3,
    ]);
    $compA = DB::table('competencias')->insertGetId([
        'nombre' => 'Alpha', 'descripcion' => 'Desc Alpha', 'porcentaje' => 60, 'profesor_id' => $profesor->id, 'periodo_id' => $p3,
    ]);
    $compZero = DB::table('competencias')->insertGetId([
        'nombre' => 'BetaZero', 'descripcion' => 'Desc Zero', 'porcentaje' => 0, 'profesor_id' => $profesor->id, 'periodo_id' => $p3,
    ]);
    $compNull = DB::table('competencias')->insertGetId([
        'nombre' => 'GammaNull', 'descripcion' => 'Desc Null', 'porcentaje' => 50, 'profesor_id' => $profesor->id, 'periodo_id' => $p3,
    ]);
    $compOtroPeriodo = DB::table('competencias')->insertGetId([
        'nombre' => 'OtroPeriodo', 'descripcion' => 'Desc Otro', 'porcentaje' => 50, 'profesor_id' => $profesor->id, 'periodo_id' => $p2,
    ]);

    // Insertar periodos desordenados para validar orderBy periodo_id asc
    DB::table('notas_finales_materias')->insert([
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p3, 'nota_final' => 6.0],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p1, 'nota_final' => 5.5],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p2, 'nota_final' => 8.125],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p4, 'nota_final' => 9.9],
        ['estudiante_id' => $est->id, 'materia_id' => $matSci, 'periodo_id' => $p3, 'nota_final' => 4.2],
        ['estudiante_id' => $est->id, 'materia_id' => $matSci, 'periodo_id' => $p1, 'nota_final' => 7.0],
        ['estudiante_id' => $est->id, 'materia_id' => $matBehav, 'periodo_id' => $p3, 'nota_final' => 9.5],
        ['estudiante_id' => $otroEst->id, 'materia_id' => $matMath, 'periodo_id' => $p1, 'nota_final' => 1.0],
    ]);

    DB::table('notas_recuperaciones')->insert([
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p2, 'nota_final' => 6.0],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'periodo_id' => $p1, 'nota_final' => 7.2],
        ['estudiante_id' => $est->id, 'materia_id' => $matSci, 'periodo_id' => $p3, 'nota_final' => 6.5],
        ['estudiante_id' => $otroEst->id, 'materia_id' => $matMath, 'periodo_id' => $p1, 'nota_final' => 9.9],
    ]);

    DB::table('notas_finales_competencias')->insert([
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'competencia_id' => $compZ, 'nota_final' => 3.20],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'competencia_id' => $compNull, 'nota_final' => null],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'competencia_id' => $compA, 'nota_final' => 5.40],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'competencia_id' => $compZero, 'nota_final' => 2.00],
        ['estudiante_id' => $est->id, 'materia_id' => $matMath, 'competencia_id' => $compOtroPeriodo, 'nota_final' => 4.00],
        ['estudiante_id' => $est->id, 'materia_id' => $matSci, 'competencia_id' => $compA, 'nota_final' => 4.50],
        ['estudiante_id' => $otroEst->id, 'materia_id' => $matMath, 'competencia_id' => $compA, 'nota_final' => 1.00],
    ]);

    $boletin = new class extends Boletin
    {
        public array $dispatched = [];

        public function dispatch($event, ...$params)
        {
            $this->dispatched[] = [$event, $params];
        }

        public function configurarContexto(array $user, int $periodoId): void
        {
            $this->user = $user;
            $this->periodoId = $periodoId;
        }

        public function ejecutarSetNotas(): void
        {
            $this->setNotas();
        }

        public function obtenerDirectorCurso()
        {
            return $this->directorCurso;
        }

        public function obtenerNotasMateria($materiaId)
        {
            return $this->NotasMateria($materiaId);
        }

        public function obtenerNotasRecuperacion($materiaId)
        {
            return $this->NotasRecuperacion($materiaId);
        }

        public function obtenerNotasCompetencias($materiaId)
        {
            return $this->NotasCompetencias($materiaId);
        }
    };
    $boletin->configurarContexto([
        'id' => $est->id,
        'gradoID' => $gradoId,
        'grupoID' => $grupoId,
    ], $p3);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $boletin->ejecutarSetNotas();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(a10ContarQueriesPorTabla($queries, 'notas_finales_materias'))->toBe(1)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_recuperaciones'))->toBe(1)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_finales_competencias'))->toBe(1)
        ->and($queries)->toHaveCount(5)
        ->and($boletin->obtenerDirectorCurso())->toBe($director->id)
        ->and($boletin->dispatched)->toBe([['directorCursoNombre', ['Maria Directora']]]);

    $porNombre = collect($boletin->materiasNotas)->keyBy('materia');

    $math = $porNombre->get('MATH');
    expect($math['notas'])->toBeInstanceOf(Collection::class)
        ->and($math['notas']->pluck('periodo_id')->all())->toBe([$p1, $p2, $p3])
        ->and($math['notas']->pluck('nota_final')->all())->toBe(['5.50', '8.13', '6.00'])
        ->and($math['recuperacion']->pluck('periodo_id')->all())->toBe([$p1, $p2])
        ->and($math['recuperacion']->pluck('nota_final')->all())->toBe(['7.20', '6.00'])
        ->and($math['promedio'])->toBe(7.11)
        ->and($math['promedioPeriodo'])->toBe('6.00')
        ->and($math['competencias']->keys()->all())->toBe([0, 1, 2, 3])
        ->and($math['competencias']->pluck('descripcion')->all())->toBe(['Desc Alpha', 'Desc Zero', 'Desc Null', 'Desc Zeta'])
        ->and($math['competencias']->pluck('nota_final')->all())->toBe(['9.00', 1, 1, '8.00']);

    $notasMath = $boletin->obtenerNotasMateria($matMath);
    $recupMath = $boletin->obtenerNotasRecuperacion($matMath);
    $compMath = $boletin->obtenerNotasCompetencias($matMath);

    // Verificar atributos y $original limpios (sin materia_id residual) en modelos Eloquent
    foreach ([$notasMath->first(), $recupMath->first(), $compMath->first()] as $modelo) {
        expect($modelo->getAttributes())->not->toHaveKey('materia_id')
            ->and($modelo->getOriginal())->not->toHaveKey('materia_id');
    }

    expect($compMath->pluck('nombre')->all())->toBe(['Alpha', 'BetaZero', 'GammaNull', 'Zeta']);

    $sci = $porNombre->get('SCIENCE');
    expect($sci['promedio'])->toBe(6.75)
        ->and($sci['promedioPeriodo'])->toBe('6.50');

    $empty = $porNombre->get('ART');
    expect($empty['notas'])->toBeInstanceOf(Collection::class)->toHaveCount(0)
        ->and($empty['recuperacion'])->toBeInstanceOf(Collection::class)->toHaveCount(0)
        ->and($empty['competencias'])->toBeInstanceOf(Collection::class)->toHaveCount(0)
        ->and($empty['promedio'])->toBe(0)
        ->and($empty['promedioPeriodo'])->toBe(0);

    // Métodos individuales delegan a las cargas masivas y devuelven resultados equivalentes
    expect($notasMath->map(fn ($n) => ['periodo_id' => $n->periodo_id, 'nota_final' => $n->nota_final])->values()->all())
        ->toBe($math['notas']->all())
        ->and($recupMath->map(fn ($n) => ['periodo_id' => $n->periodo_id, 'nota_final' => $n->nota_final])->values()->all())
        ->toBe($math['recuperacion']->all())
        ->and($compMath->map(fn ($c) => ['descripcion' => $c->descripcion, 'nota_final' => $c->nota_final])->values()->all())
        ->toBe($math['competencias']->all())
        ->and($boletin->obtenerNotasMateria(null))->toBeInstanceOf(EloquentCollection::class)->toHaveCount(0);
});

test('Boletin::setNotas evita las 3 consultas masivas cuando el estudiante no tiene materias', function () {
    setupA10SqliteSchema();

    $est = a10CrearUsuario('Sin', 'Materias', 92000101);
    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Once']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'C']);

    $boletin = new class extends Boletin
    {
        public array $dispatched = [];

        public function dispatch($event, ...$params)
        {
            $this->dispatched[] = [$event, $params];
        }

        public function configurarContexto(array $user, int $periodoId): void
        {
            $this->user = $user;
            $this->periodoId = $periodoId;
        }

        public function ejecutarSetNotas(): void
        {
            $this->setNotas();
        }
    };
    $boletin->configurarContexto([
        'id' => $est->id,
        'gradoID' => $gradoId,
        'grupoID' => $grupoId,
    ], 1);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $boletin->ejecutarSetNotas();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($boletin->materiasNotas)->toBe([])
        ->and($boletin->dispatched)->toBe([['directorCursoNombre', ['N/A']]])
        ->and(a10ContarQueriesPorTabla($queries, 'notas_finales_materias'))->toBe(0)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_recuperaciones'))->toBe(0)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_finales_competencias'))->toBe(0);
});

test('Livewire Boletin renderiza materias, notas, recuperaciones y competencias con cargas masivas', function () {
    setupA10SqliteSchema();

    Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    Role::create(['name' => 'estudiante', 'guard_name' => 'web']);

    $director = a10CrearUsuario('Carlos', 'Director', 93000001);
    $director->assignRole('profesor');

    $estudiante = a10CrearUsuario('Lucia', 'Gomez', 93000002);
    $estudiante->assignRole('estudiante');

    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Quinto']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'A']);

    DB::table('usuario_grado')->insert([
        'usuario_id' => $estudiante->id,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
    ]);

    // Boletin::Periodos() usa date('Y') y asigna periodoId = 4 cuando school_year != date('Y').
    // Usar id = 4 con school_year = '1999' garantiza determinismo en cualquier fecha del calendario.
    $p4 = 4;
    DB::table('periodos')->insert([
        'id' => $p4,
        'periodo' => 'Cuarto',
        'fecha_inicio' => '1999-10-01',
        'fecha_fin' => '1999-12-31',
    ]);

    $bmMath = DB::table('base_materia')->insertGetId(['nombre_materia' => 'ENGLISH']);
    $bmBehav = DB::table('base_materia')->insertGetId(['nombre_materia' => 'SCHOOL BEHAVIOR']);

    $matMath = DB::table('materias')->insertGetId([
        'materia_id' => $bmMath,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 4,
        'profesor_id' => $director->id,
    ]);
    $matBehav = DB::table('materias')->insertGetId([
        'materia_id' => $bmBehav,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 1,
        'profesor_id' => $director->id,
    ]);

    $comp1 = DB::table('competencias')->insertGetId([
        'nombre' => 'C1 Grammar',
        'descripcion' => 'Domina gramatica basica',
        'porcentaje' => 50,
        'profesor_id' => $director->id,
        'periodo_id' => $p4,
    ]);

    DB::table('notas_finales_materias')->insert([
        ['estudiante_id' => $estudiante->id, 'materia_id' => $matMath, 'periodo_id' => $p4, 'nota_final' => 7.5],
        ['estudiante_id' => $estudiante->id, 'materia_id' => $matBehav, 'periodo_id' => $p4, 'nota_final' => 9.0],
    ]);
    DB::table('notas_recuperaciones')->insert([
        ['estudiante_id' => $estudiante->id, 'materia_id' => $matMath, 'periodo_id' => $p4, 'nota_final' => 8.25],
    ]);
    DB::table('notas_finales_competencias')->insert([
        ['estudiante_id' => $estudiante->id, 'materia_id' => $matMath, 'competencia_id' => $comp1, 'nota_final' => 4.25],
    ]);

    session(['school_year' => '1999']);
    Auth::login($estudiante);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $component = Livewire::test(Boletin::class, ['estudianteID' => $estudiante->id]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    $component
        ->assertOk()
        ->assertSee('ENGLISH')
        ->assertSee('SCHOOL BEHAVIOR')
        ->assertSee('7.50')
        ->assertSee('8.25')
        ->assertSee('Domina gramatica basica')
        ->assertSee('8.50')
        ->assertDispatched('directorCursoNombre', 'Carlos Director');

    expect(a10ContarQueriesPorTabla($queries, 'notas_finales_materias'))->toBe(1)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_recuperaciones'))->toBe(1)
        ->and(a10ContarQueriesPorTabla($queries, 'notas_finales_competencias'))->toBe(1);
});
