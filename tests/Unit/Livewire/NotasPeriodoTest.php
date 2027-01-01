<?php

use App\Exports\PlanillaNotasPeriodoExport;
use App\Livewire\Pages\Profesores\NotasPeriodo;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupNotasPeriodoSqliteSchema(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    $schema = Schema::connection('sqlite');

    $schema->create('base_materia', function (Blueprint $table) {
        $table->id();
        $table->string('nombre_materia');
        $table->timestamps();
    });

    $schema->create('grados', function (Blueprint $table) {
        $table->id();
        $table->string('grado');
        $table->timestamps();
    });

    $schema->create('grupos', function (Blueprint $table) {
        $table->id();
        $table->string('grupo');
        $table->timestamps();
    });

    $schema->create('periodos', function (Blueprint $table) {
        $table->id();
        $table->string('periodo');
        $table->date('fecha_inicio')->nullable();
        $table->date('fecha_fin')->nullable();
        $table->timestamps();
    });

    $schema->create('tipos_notas', function (Blueprint $table) {
        $table->id();
        $table->string('tipo');
        $table->timestamps();
    });

    $schema->create('usuarios', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->string('apellido');
        $table->string('nuip')->unique();
        $table->string('correo')->unique();
        $table->string('password_hash');
        $table->boolean('retirado')->default(false);
        $table->rememberToken();
        $table->timestamps();
    });

    $schema->create('usuario_retirado', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('usuario_id');
        $table->string('motivo_retiro')->nullable();
        $table->timestamps();
    });

    $schema->create('usuario_grado', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('usuario_id');
        $table->unsignedBigInteger('grado_id');
        $table->unsignedBigInteger('grupo_id');
        $table->timestamps();
    });

    $schema->create('roles', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    $schema->create('permissions', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });

    $schema->create('model_has_roles', function (Blueprint $table) {
        $table->unsignedBigInteger('role_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
    });

    $schema->create('model_has_permissions', function (Blueprint $table) {
        $table->unsignedBigInteger('permission_id');
        $table->string('model_type');
        $table->unsignedBigInteger('model_id');
    });

    $schema->create('role_has_permissions', function (Blueprint $table) {
        $table->unsignedBigInteger('permission_id');
        $table->unsignedBigInteger('role_id');
    });

    $schema->create('materias', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('grado_id');
        $table->unsignedBigInteger('grupo_id');
        $table->integer('intensidad_horaria')->default(4);
        $table->unsignedBigInteger('profesor_id')->nullable();
        $table->timestamps();
    });

    $schema->create('competencias', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->text('descripcion')->nullable();
        $table->integer('porcentaje')->default(100);
        $table->unsignedBigInteger('periodo_id');
        $table->unsignedBigInteger('profesor_id')->nullable();
        $table->timestamps();
    });

    $schema->create('materia_has_competencia', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('competencia_id');
        $table->timestamps();
    });

    $schema->create('actividades', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->text('descripcion')->nullable();
        $table->unsignedBigInteger('tipo_nota')->nullable();
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('competencia_id');
        $table->unsignedBigInteger('periodo_id');
        $table->integer('porcentaje')->nullable();
        $table->timestamps();
    });

    $schema->create('notas', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('actividad_id');
        $table->decimal('valor', 5, 2)->nullable();
        $table->string('observacion')->nullable();
        $table->timestamps();
    });

    $schema->create('notas_finales_materias', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('periodo_id');
        $table->decimal('nota_final', 5, 2);
        $table->timestamps();
    });

    $schema->create('comentarios_estudiante_periodo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('periodo_id');
        $table->text('comentario')->nullable();
        $table->timestamps();
    });
}

function seedNotasPeriodoFixture(): void
{
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web'],
    ]);

    DB::table('permissions')->insert([
        ['id' => 1, 'name' => 'administrar actividades', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'administrar competencias', 'guard_name' => 'web'],
    ]);

    DB::table('role_has_permissions')->insert([
        ['permission_id' => 1, 'role_id' => 1],
        ['permission_id' => 2, 'role_id' => 1],
    ]);

    DB::table('periodos')->insert([
        ['id' => 1, 'periodo' => 'Periodo 1'],
        ['id' => 2, 'periodo' => 'Periodo 2'],
    ]);

    DB::table('tipos_notas')->insert([
        ['id' => 1, 'tipo' => 'Taller'],
    ]);

    DB::table('grados')->insert([
        ['id' => 1, 'grado' => '10'],
    ]);

    DB::table('grupos')->insert([
        ['id' => 1, 'grupo' => 'A'],
    ]);

    DB::table('base_materia')->insert([
        ['id' => 1, 'nombre_materia' => 'MATH'],
        ['id' => 2, 'nombre_materia' => 'SCIENCE'],
    ]);

    DB::table('usuarios')->insert([
        [
            'id' => 1,
            'nombre' => 'Docente',
            'apellido' => 'Prueba',
            'nuip' => '90000001',
            'correo' => 'docente@example.test',
            'password_hash' => bcrypt('secret'),
        ],
        [
            'id' => 2,
            'nombre' => 'Ana',
            'apellido' => 'Gomez',
            'nuip' => '10000002',
            'correo' => 'ana@example.test',
            'password_hash' => bcrypt('secret'),
        ],
    ]);

    DB::table('model_has_roles')->insert([
        ['role_id' => 1, 'model_type' => Usuario::class, 'model_id' => 1],
        ['role_id' => 2, 'model_type' => Usuario::class, 'model_id' => 2],
    ]);

    DB::table('usuario_grado')->insert([
        ['usuario_id' => 2, 'grado_id' => 1, 'grupo_id' => 1],
    ]);

    DB::table('materias')->insert([
        ['id' => 10, 'materia_id' => 1, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
        ['id' => 20, 'materia_id' => 2, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
    ]);

    DB::table('competencias')->insert([
        [
            'id' => 100,
            'nombre' => 'Comp Algebra',
            'descripcion' => 'Resolucion de ecuaciones',
            'porcentaje' => 100,
            'periodo_id' => 1,
            'profesor_id' => 1,
        ],
        [
            'id' => 200,
            'nombre' => 'Comp Otra Materia',
            'descripcion' => 'Competencia ajena',
            'porcentaje' => 100,
            'periodo_id' => 1,
            'profesor_id' => 1,
        ],
    ]);

    DB::table('materia_has_competencia')->insert([
        ['materia_id' => 10, 'competencia_id' => 100],
        ['materia_id' => 20, 'competencia_id' => 200],
    ]);

    DB::table('actividades')->insert([
        [
            'id' => 1000,
            'nombre' => 'Taller 1',
            'descripcion' => 'Ejercicios base',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1001,
            'nombre' => 'Taller Otra Materia',
            'descripcion' => 'No debe aparecer',
            'tipo_nota' => 1,
            'materia_id' => 20,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1002,
            'nombre' => 'Taller Otro Periodo',
            'descripcion' => 'No debe aparecer',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 2,
        ],
    ]);

    DB::table('notas')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'actividad_id' => 1000, 'valor' => 9.5, 'observacion' => null],
        ['id' => 2, 'estudiante_id' => 2, 'actividad_id' => 1001, 'valor' => 1.5, 'observacion' => null],
    ]);

    // Insertamos notas de otra materia y otro periodo ANTES que la nota objetivo
    // para garantizar que notasMateria[0] falle si se pierde el filtro del eager loading.
    DB::table('notas_finales_materias')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'materia_id' => 20, 'periodo_id' => 1, 'nota_final' => 2.55],
        ['id' => 2, 'estudiante_id' => 2, 'materia_id' => 10, 'periodo_id' => 2, 'nota_final' => 3.15],
        ['id' => 3, 'estudiante_id' => 2, 'materia_id' => 10, 'periodo_id' => 1, 'nota_final' => 9.45],
    ]);

    DB::table('comentarios_estudiante_periodo')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'periodo_id' => 2, 'comentario' => 'Comentario otro periodo'],
        ['id' => 2, 'estudiante_id' => 2, 'periodo_id' => 1, 'comentario' => 'Comentario periodo actual'],
    ]);
}

function countQueriesMatching(array $queries, string $needle): int
{
    return collect($queries)
        ->filter(fn (string $sql) => str_contains($sql, $needle))
        ->count();
}

beforeEach(function () {
    setupNotasPeriodoSqliteSchema();
    seedNotasPeriodoFixture();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs(Usuario::findOrFail(1));
});

test('el render inicial de NotasPeriodo ejecuta getData una sola vez y filtra los datos al periodo y materia', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000])
        ->and($component->get('estudiantes'))->toHaveCount(1);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('call($refresh) recarga las relaciones filtradas sin exponer notasMateria de otra materia o periodo', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->call('$refresh');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('exportarPlanilla ejecuta getData una sola vez y mantiene competencias, actividades y notasMateria filtradas', function () {
    Excel::fake();
    Excel::matchByRegex();

    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->call('exportarPlanilla');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    Excel::assertDownloaded('/^Planilla_MATH_10_A_P1_\d{8}_\d{6}\.xlsx$/', function (PlanillaNotasPeriodoExport $export) {
        $rows = $export->array();

        return count($rows) === 3
            && count($rows[2]) === 3
            && $rows[2][0] === 'Ana'
            && (float) $rows[2][2] === 9.5;
    });

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('actividad-competencia-guardada ejecuta getData una sola vez y refresca actividades sin perder filtros', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    DB::table('actividades')->insert([
        [
            'id' => 1003,
            'nombre' => 'Taller 2',
            'descripcion' => 'Nueva actividad en materia y periodo',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1004,
            'nombre' => 'Taller Ajeno',
            'descripcion' => 'No debe incluirse',
            'tipo_nota' => 1,
            'materia_id' => 20,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->dispatch('actividad-competencia-guardada');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000, 1003]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('NotasPeriodo retorna 404 cuando la materia no existe', function () {
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 999999,
    ])->assertStatus(404);
});
