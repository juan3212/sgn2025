<?php

use App\Livewire\Pages\Estudiantes\Boletin;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupBoletinSqliteSchema(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    $schema = Schema::connection('sqlite');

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

    $schema->create('usuarios', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->string('apellido');
        $table->string('nuip')->unique();
        $table->string('correo')->unique();
        $table->string('password_hash');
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

    $schema->create('base_materia', function (Blueprint $table) {
        $table->id();
        $table->string('nombre_materia');
        $table->timestamps();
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

    $schema->create('periodos', function (Blueprint $table) {
        $table->id();
        $table->string('periodo');
        $table->date('fecha_inicio')->nullable();
        $table->date('fecha_fin')->nullable();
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

    $schema->create('notas_recuperaciones', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('periodo_id');
        $table->decimal('nota_final', 5, 2);
        $table->timestamps();
    });

    $schema->create('competencias', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->text('descripcion')->nullable();
        $table->integer('porcentaje')->default(100);
        $table->unsignedBigInteger('periodo_id');
        $table->timestamps();
    });

    $schema->create('notas_finales_competencias', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('materia_id');
        $table->unsignedBigInteger('competencia_id');
        $table->decimal('nota_final', 5, 2)->nullable();
        $table->timestamps();
    });

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function seedBoletinFixture(bool $withDirector = true): array
{
    DB::table('grados')->insert(['id' => 5, 'grado' => 'Quinto']);
    DB::table('grupos')->insert(['id' => 1, 'grupo' => 'A']);

    Role::create(['name' => 'estudiante', 'guard_name' => 'web']);
    Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);

    $director = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Gomez',
        'nuip' => '90000001',
        'correo' => 'ana.gomez@example.com',
        'password_hash' => 'secret',
    ]);
    $director->assignRole('profesor');

    $admin = Usuario::create([
        'nombre' => 'Laura',
        'apellido' => 'Admin',
        'nuip' => '90000002',
        'correo' => 'laura.admin@example.com',
        'password_hash' => 'secret',
    ]);
    $admin->assignRole('administrador');

    $student = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'Perez',
        'nuip' => '10000001',
        'correo' => 'carlos.perez@example.com',
        'password_hash' => 'secret',
    ]);
    $student->assignRole('estudiante');

    $otherStudent = Usuario::create([
        'nombre' => 'Maria',
        'apellido' => 'Lopez',
        'nuip' => '10000002',
        'correo' => 'maria.lopez@example.com',
        'password_hash' => 'secret',
    ]);
    $otherStudent->assignRole('estudiante');

    DB::table('usuario_grado')->insert([
        ['usuario_id' => $student->id, 'grado_id' => 5, 'grupo_id' => 1],
        ['usuario_id' => $otherStudent->id, 'grado_id' => 5, 'grupo_id' => 1],
    ]);

    DB::table('base_materia')->insert([
        ['id' => 1, 'nombre_materia' => 'MATHEMATICS'],
        ['id' => 2, 'nombre_materia' => 'SCHOOL BEHAVIOR'],
    ]);

    DB::table('materias')->insert([
        [
            'id' => 10,
            'materia_id' => 1,
            'grado_id' => 5,
            'grupo_id' => 1,
            'intensidad_horaria' => 5,
            'profesor_id' => $director->id,
        ],
        [
            'id' => 11,
            'materia_id' => 2,
            'grado_id' => 5,
            'grupo_id' => 1,
            'intensidad_horaria' => 1,
            'profesor_id' => $withDirector ? $director->id : null,
        ],
    ]);

    DB::table('periodos')->insert([
        ['id' => 1, 'periodo' => 'P1', 'fecha_inicio' => '2026-01-15', 'fecha_fin' => '2026-03-31'],
        ['id' => 2, 'periodo' => 'P2', 'fecha_inicio' => '2026-04-01', 'fecha_fin' => '2026-06-30'],
        ['id' => 3, 'periodo' => 'P3', 'fecha_inicio' => '2026-07-01', 'fecha_fin' => '2026-09-30'],
        ['id' => 4, 'periodo' => 'P4', 'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-12-15'],
    ]);

    DB::table('notas_finales_materias')->insert([
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'periodo_id' => 1, 'nota_final' => 5.5],
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'periodo_id' => 2, 'nota_final' => 8.5],
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'periodo_id' => 3, 'nota_final' => 9.0],
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'periodo_id' => 4, 'nota_final' => 9.5],
    ]);

    DB::table('notas_recuperaciones')->insert([
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'periodo_id' => 1, 'nota_final' => 7.5],
    ]);

    DB::table('competencias')->insert([
        [
            'id' => 100,
            'nombre' => 'C1',
            'descripcion' => 'Resuelve problemas algebraicos',
            'porcentaje' => 50,
            'periodo_id' => 2,
        ],
        [
            'id' => 101,
            'nombre' => 'C2',
            'descripcion' => 'Aplica geometria analitica',
            'porcentaje' => 50,
            'periodo_id' => 4,
        ],
    ]);

    DB::table('notas_finales_competencias')->insert([
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'competencia_id' => 100, 'nota_final' => 4.25],
        ['estudiante_id' => $student->id, 'materia_id' => 10, 'competencia_id' => 101, 'nota_final' => 4.50],
    ]);

    return compact('director', 'admin', 'student', 'otherStudent');
}

beforeEach(function () {
    setupBoletinSqliteSchema();
});

afterEach(function () {
    Carbon::setTestNow();
});

test('no define boot(), ejecuta 0 queries en $refresh y preserva materiasNotas tras dehydrate/hydrate', function () {
    expect(method_exists(Boletin::class, 'boot'))->toBeFalse();

    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['student' => $student] = seedBoletinFixture();
    session()->put('school_year', 2026);
    $this->actingAs($student);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $component = Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 2)
        ->assertSet('directorCursoNombre', 'Ana Gomez')
        ->assertDispatched('directorCursoNombre', 'Ana Gomez')
        ->assertSee('MATHEMATICS')
        ->assertSee('5.50')
        ->assertSee('7.50')
        ->assertSee('8.50')
        ->assertSee('Resuelve problemas algebraicos')
        ->assertDontSee('Aplica geometria analitica');

    expect(count(DB::getQueryLog()))->toBeGreaterThan(0);

    // El snapshot no debe exponer PII ($user) ni $directorCurso
    $snapshotData = $component->snapshot['data'];
    expect($snapshotData)->not->toHaveKey('user')
        ->and($snapshotData)->not->toHaveKey('directorCurso')
        ->and(json_encode($snapshotData))->not->toContain($student->nuip)
        ->and(json_encode($snapshotData))->not->toContain($student->correo);

    // En un request posterior ($refresh), no se ejecutan queries y se conservan notas y competencias
    DB::flushQueryLog();
    $component->call('$refresh')
        ->assertSee('MATHEMATICS')
        ->assertSee('5.50')
        ->assertSee('7.50')
        ->assertSee('8.50')
        ->assertSee('Resuelve problemas algebraicos');

    expect(DB::getQueryLog())->toHaveCount(0);
});

test('despacha N/A cuando SCHOOL BEHAVIOR no tiene profesor asignado', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['student' => $student] = seedBoletinFixture(withDirector: false);
    session()->put('school_year', 2026);
    $this->actingAs($student);

    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('directorCursoNombre', 'N/A')
        ->assertDispatched('directorCursoNombre', 'N/A');
});

test('recargarBoletin actualiza los datos y vuelve a despachar directorCursoNombre', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['student' => $student] = seedBoletinFixture();
    session()->put('school_year', 2026);
    $this->actingAs($student);

    $component = Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 2)
        ->assertSee('Resuelve problemas algebraicos');

    session()->put('school_year', 2025);

    $component->call('recargarBoletin')
        ->assertSet('periodoId', 4)
        ->assertDispatched('directorCursoNombre', 'Ana Gomez')
        ->assertSee('9.50')
        ->assertSee('Aplica geometria analitica');
});

test('resuelve todas las ramas de periodo de forma determinista con now() y orderBy fecha_fin', function () {
    ['student' => $student] = seedBoletinFixture();
    $this->actingAs($student);

    // Reinsertar periodos en orden inverso para verificar determinismo con orderBy('fecha_fin', 'asc')
    DB::table('periodos')->delete();
    DB::table('periodos')->insert([
        ['id' => 4, 'periodo' => 'P4', 'fecha_inicio' => '2026-10-01', 'fecha_fin' => '2026-12-15'],
        ['id' => 3, 'periodo' => 'P3', 'fecha_inicio' => '2026-07-01', 'fecha_fin' => '2026-09-30'],
        ['id' => 2, 'periodo' => 'P2', 'fecha_inicio' => '2026-04-01', 'fecha_fin' => '2026-06-30'],
        ['id' => 1, 'periodo' => 'P1', 'fecha_inicio' => '2026-01-15', 'fecha_fin' => '2026-03-31'],
    ]);

    // 1. Año distinto al actual -> periodo 4
    Carbon::setTestNow(Carbon::create(2026, 5, 10, 12, 0, 0));
    session()->put('school_year', 2025);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 4);

    // 2. school_year nulo -> asume año actual (no fuerza periodo 4)
    session()->forget('school_year');
    Carbon::setTestNow(Carbon::create(2026, 5, 10, 12, 0, 0));
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 1); // fecha_fin > 2026-05-10 => id 2, mes 5 => 2 - 1 = 1

    // 3. Mes < 4 -> retorna el id del periodo activo
    Carbon::setTestNow(Carbon::create(2026, 2, 10, 12, 0, 0));
    session()->put('school_year', 2026);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 1);

    // 4. Mes >= 11 -> retorna el id del periodo activo
    Carbon::setTestNow(Carbon::create(2026, 11, 10, 12, 0, 0));
    session()->put('school_year', 2026);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 4);

    // 5. Mes entre 4 y 10 -> retorna id - 1
    Carbon::setTestNow(Carbon::create(2026, 8, 10, 12, 0, 0));
    session()->put('school_year', 2026);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', 2); // fecha_fin > 2026-08-10 => id 3, mes 8 => 3 - 1 = 2
});

test('corta con estado vacio controlado sin queries 3xN ni materias reprobadas en 0 cuando no hay periodo vigente', function () {
    Carbon::setTestNow(Carbon::create(2026, 12, 28, 12, 0, 0));
    ['student' => $student] = seedBoletinFixture();
    session()->put('school_year', 2026);
    $this->actingAs($student);

    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('periodoId', null)
        ->assertSet('materiasNotas', [])
        ->assertSet('directorCursoNombre', 'N/A')
        ->assertDispatched('directorCursoNombre', 'N/A')
        ->assertDontSee('MATHEMATICS')
        ->assertDontSee('<table', false)
        ->assertDontSee('id="finalAverage"', false);

    $executedSql = collect(DB::getQueryLog())->pluck('query')->implode(' ');
    expect($executedSql)->not->toContain('notas_finales_materias')
        ->and($executedSql)->not->toContain('notas_recuperaciones')
        ->and($executedSql)->not->toContain('notas_finales_competencias');
});

test('rechaza acceso no autenticado e IDOR de otro estudiante, y permite roles autorizados', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['director' => $profesor, 'admin' => $admin, 'student' => $student, 'otherStudent' => $otherStudent] = seedBoletinFixture();
    session()->put('school_year', 2026);

    // Sin autenticar -> 403
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertForbidden();

    // Otro estudiante -> 403 (IDOR bloqueado)
    $this->actingAs($otherStudent);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertForbidden();

    // Profesor -> permitido
    $this->actingAs($profesor);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('estudianteID', $student->id)
        ->assertSee('MATHEMATICS');

    // Administrador -> permitido
    $this->actingAs($admin);
    Livewire::test(Boletin::class, ['estudianteID' => $student->id])
        ->assertSet('estudianteID', $student->id)
        ->assertSee('MATHEMATICS');
});

test('cargarBoletin no depende de Auth::user() para consultar datos del estudiante', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['student' => $student] = seedBoletinFixture();
    session()->put('school_year', 2026);

    $component = new Boletin;
    $component->estudianteID = $student->id;

    $cargarBoletin = new ReflectionMethod($component, 'cargarBoletin');
    $cargarBoletin->setAccessible(true);
    $cargarBoletin->invoke($component);

    expect($component->periodoId)->toBe(2)
        ->and($component->directorCursoNombre)->toBe('Ana Gomez')
        ->and($component->materiasNotas)->toHaveCount(2);
});

test('bloquea manipulacion de propiedades locked e invocacion directa de metodos internos desde el cliente', function () {
    Carbon::setTestNow(Carbon::create(2026, 7, 15, 10, 0, 0));
    ['student' => $student, 'otherStudent' => $otherStudent] = seedBoletinFixture();
    session()->put('school_year', 2026);
    $this->actingAs($student);

    $component = Livewire::test(Boletin::class, ['estudianteID' => $student->id]);

    expect(fn () => $component->set('estudianteID', $otherStudent->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => $component->set('periodoId', 4))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => $component->set('materiasNotas', []))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => $component->set('directorCursoNombre', 'Fake Teacher'))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    foreach ([
        'getStudentData',
        'getDirectorCurso',
        'Materias',
        'NotasMateria',
        'Periodos',
        'NotasCompetencias',
        'NotasRecuperacion',
        'promedioFinal',
        'setNotas',
    ] as $internalMethod) {
        expect(fn () => $component->call($internalMethod))
            ->toThrow(MethodNotFoundException::class);
    }
});
