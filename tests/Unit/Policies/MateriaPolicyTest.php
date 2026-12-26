<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Middleware\PaymentStatus;
use App\Http\Middleware\SetDatabaseConnection;
use App\Livewire\Forms\MateriasForm;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\MateriaPolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupMateriaPolicySqliteSchema(): void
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

function seedMateriaPolicyFixtures(): array
{
    $permAdminMaterias = Permission::create(['name' => 'administrar materias', 'guard_name' => 'web']);
    $permVerMaterias = Permission::create(['name' => 'ver materias', 'guard_name' => 'web']);
    $permAdminEstudiantes = Permission::create(['name' => 'administrar estudiantes', 'guard_name' => 'web']);
    $permAdminGeneral = Permission::create(['name' => 'administracion general', 'guard_name' => 'web']);

    Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
    Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    Role::create(['name' => 'Administrador', 'guard_name' => 'web']);

    $profesorRole = Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    $profesorRole->givePermissionTo($permAdminMaterias);

    $docenteRole = Role::create(['name' => 'docente', 'guard_name' => 'web']);
    $docenteRole->givePermissionTo($permAdminMaterias);

    $estudianteRole = Role::create(['name' => 'estudiante', 'guard_name' => 'web']);
    $estudianteRole->givePermissionTo($permVerMaterias);

    $padreRole = Role::create(['name' => 'padre', 'guard_name' => 'web']);
    $padreRole->givePermissionTo($permAdminEstudiantes);

    $gestorGeneralRole = Role::create(['name' => 'gestor-general', 'guard_name' => 'web']);
    $gestorGeneralRole->givePermissionTo($permAdminGeneral);

    $grado1Id = DB::table('grados')->insertGetId(['grado' => 'Primero']);
    $grado2Id = DB::table('grados')->insertGetId(['grado' => 'Segundo']);
    $grupoAId = DB::table('grupos')->insertGetId(['grupo' => 'A']);
    $grupoBId = DB::table('grupos')->insertGetId(['grupo' => 'B']);

    $baseMatId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Matemáticas']);
    $baseLenId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Lenguaje']);

    DB::table('periodos')->insert([
        'periodo' => 'Periodo 1',
        'fecha_inicio' => now()->subDays(10)->toDateString(),
        'fecha_fin' => now()->addDays(10)->toDateString(),
    ]);

    $superAdmin = Usuario::create([
        'nombre' => 'Super',
        'apellido' => 'Admin',
        'nuip' => 94000001,
        'correo' => 'superadmin@example.test',
        'password_hash' => 'secret',
    ]);
    $superAdmin->assignRole('Super-Admin');

    $admin = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Admin',
        'nuip' => 94000002,
        'correo' => 'admin@example.test',
        'password_hash' => 'secret',
    ]);
    $admin->assignRole('administrador');

    $profesorA = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'DocenteA',
        'nuip' => 94000003,
        'correo' => 'profa@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorA->assignRole('profesor');

    $profesorB = Usuario::create([
        'nombre' => 'Lucia',
        'apellido' => 'DocenteB',
        'nuip' => 94000004,
        'correo' => 'profb@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorB->assignRole('profesor');

    $estudiante = Usuario::create([
        'nombre' => 'Mateo',
        'apellido' => 'Estudiante',
        'nuip' => 94000005,
        'correo' => 'estudiante@example.test',
        'password_hash' => 'secret',
    ]);
    $estudiante->assignRole('estudiante');

    DB::table('usuario_grado')->insert([
        'usuario_id' => $estudiante->id,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoAId,
    ]);

    $padre = Usuario::create([
        'nombre' => 'Pedro',
        'apellido' => 'Padre',
        'nuip' => 94000006,
        'correo' => 'padre@example.test',
        'password_hash' => 'secret',
    ]);
    $padre->assignRole('padre');

    $materiaA1 = Materia::create([
        'materia_id' => $baseMatId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 4,
        'profesor_id' => $profesorA->id,
    ]);

    $materiaA2 = Materia::create([
        'materia_id' => $baseLenId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoBId,
        'intensidad_horaria' => 3,
        'profesor_id' => $profesorA->id,
    ]);

    $materiaB1 = Materia::create([
        'materia_id' => $baseMatId,
        'grado_id' => $grado2Id,
        'grupo_id' => $grupoBId,
        'intensidad_horaria' => 5,
        'profesor_id' => $profesorB->id,
    ]);

    return compact(
        'superAdmin',
        'admin',
        'profesorA',
        'profesorB',
        'estudiante',
        'padre',
        'materiaA1',
        'materiaA2',
        'materiaB1',
        'baseMatId',
        'baseLenId',
        'grado1Id',
        'grado2Id',
        'grupoAId',
        'grupoBId',
    );
}

test('MateriaPolicy se descubre automaticamente y aplica reglas por rol y titularidad', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    expect(Gate::getPolicyFor(Materia::class))->toBeInstanceOf(MateriaPolicy::class);

    // Super-Admin y administrador tienen acceso total
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        expect(Gate::forUser($adminUser)->allows('viewAny', Materia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('create', Materia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('deleteAny', Materia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('view', $fx['materiaA1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('update', $fx['materiaB1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('delete', $fx['materiaB1']))->toBeTrue();
    }

    // Profesor puede gestionar solo sus propias materias
    expect(Gate::forUser($fx['profesorA'])->allows('viewAny', Materia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('create', Materia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('deleteAny', Materia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['materiaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['materiaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['materiaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['materiaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['materiaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['materiaB1']))->toBeFalse();

    // Estudiante puede ver materias de su grado/grupo, no otras ni modificar/eliminar
    expect(Gate::forUser($fx['estudiante'])->allows('viewAny', Materia::class))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['materiaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['materiaA2']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['materiaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('create', Materia::class))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('update', $fx['materiaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('delete', $fx['materiaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('deleteAny', Materia::class))->toBeFalse();

    // Usuario sin permisos sobre materias (padre) es denegado en todas las acciones
    expect(Gate::forUser($fx['padre'])->allows('viewAny', Materia::class))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('view', $fx['materiaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('create', Materia::class))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('update', $fx['materiaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('delete', $fx['materiaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('deleteAny', Materia::class))->toBeFalse();

    // Guardas contra propiedades null en Materia sin persistir
    $materiaVacia = new Materia;
    expect(Gate::forUser($fx['profesorA'])->allows('delete', $materiaVacia))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $materiaVacia))->toBeFalse();
});

test('DELETE /materias/{materia} verifica MateriaPolicy para propietario, otro profesor, admin, estudiante y 404', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado no autenticado
    $this->deleteJson(route('materias.destroy', $fx['materiaA1']))
        ->assertStatus(401);
    expect(Materia::find($fx['materiaA1']->id))->not->toBeNull();

    // Estudiante -> 403
    $this->actingAs($fx['estudiante'])
        ->deleteJson(route('materias.destroy', $fx['materiaA1']))
        ->assertForbidden();
    expect(Materia::find($fx['materiaA1']->id))->not->toBeNull();

    // Otro profesor -> 403
    $this->actingAs($fx['profesorB'])
        ->deleteJson(route('materias.destroy', $fx['materiaA1']))
        ->assertForbidden();
    expect(Materia::find($fx['materiaA1']->id))->not->toBeNull();

    // Profesor titular -> 200 y elimina
    $this->actingAs($fx['profesorA'])
        ->deleteJson(route('materias.destroy', $fx['materiaA1']))
        ->assertOk()
        ->assertJson(['success' => 'Materia eliminada exitosamente.']);
    expect(Materia::find($fx['materiaA1']->id))->toBeNull();

    // Administrador elimina materia de cualquier profesor -> 200
    $this->actingAs($fx['admin'])
        ->deleteJson(route('materias.destroy', $fx['materiaB1']))
        ->assertOk();
    expect(Materia::find($fx['materiaB1']->id))->toBeNull();

    // Inexistente -> 404
    $this->actingAs($fx['superAdmin'])
        ->deleteJson(route('materias.destroy', 999999))
        ->assertNotFound();
});

test('POST /materias/bulk-delete verifica MateriaPolicy atomicamente, autenticacion, IDs inexistentes y limite maximo', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->postJson(route('materias.bulk-destroy'), ['ids' => [$fx['materiaA1']->id]])
        ->assertUnauthorized();

    // Estudiante -> 403
    $this->actingAs($fx['estudiante'])
        ->postJson(route('materias.bulk-destroy'), ['ids' => [$fx['materiaA1']->id]])
        ->assertForbidden();

    // Lote vacio -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('materias.bulk-destroy'), ['ids' => []])
        ->assertUnprocessable();

    // Lote por encima del limite maximo (201 IDs) -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('materias.bulk-destroy'), ['ids' => range(1, 201)])
        ->assertUnprocessable();

    // IDs inexistentes -> 200 con count: 0
    $this->actingAs($fx['profesorA'])
        ->postJson(route('materias.bulk-destroy'), ['ids' => [999998, 999999]])
        ->assertOk()
        ->assertJson(['count' => 0]);

    // Lote mixto (propia + ajena) -> 403 y NO elimina ninguna
    $this->actingAs($fx['profesorA'])
        ->postJson(route('materias.bulk-destroy'), [
            'ids' => [$fx['materiaA1']->id, $fx['materiaB1']->id],
        ])
        ->assertForbidden();

    expect(Materia::find($fx['materiaA1']->id))->not->toBeNull()
        ->and(Materia::find($fx['materiaB1']->id))->not->toBeNull();

    // Lote con solo materias propias del profesor -> 200
    $this->actingAs($fx['profesorA'])
        ->postJson(route('materias.bulk-destroy'), [
            'ids' => [$fx['materiaA1']->id, $fx['materiaA2']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);

    expect(Materia::find($fx['materiaA1']->id))->toBeNull()
        ->and(Materia::find($fx['materiaA2']->id))->toBeNull()
        ->and(Materia::find($fx['materiaB1']->id))->not->toBeNull();

    // Administrador elimina cualquier materia restante -> 200
    $this->actingAs($fx['admin'])
        ->postJson(route('materias.bulk-destroy'), [
            'ids' => [$fx['materiaB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 1]);

    expect(Materia::find($fx['materiaB1']->id))->toBeNull();
});

test('rutas heredadas generic-delete y bulk-delete mantienen compatibilidad, validan entrada y aplican MateriaPolicy', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Estudiante y padre siguen bloqueados con 403 en rutas heredadas
    $this->actingAs($fx['estudiante'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $fx['materiaA1']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['padre'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Materia',
            'functionName' => 'bulkDelete',
            'ids' => [$fx['materiaA1']->id],
        ])
        ->assertForbidden();

    // id no escalar (array) para Materias retorna 422 (no 500 TypeError)
    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'destroy',
            'id' => [$fx['materiaA1']->id, $fx['materiaA2']->id],
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => 'no-numerico',
        ])
        ->assertUnprocessable();

    // bulk-delete heredado con >200 IDs propaga 422 (no 500)
    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Materia',
            'functionName' => 'bulkDelete',
            'ids' => range(1, 201),
        ])
        ->assertUnprocessable();

    // generic-delete con functionName=delete: otro profesor -> 403
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $fx['materiaA1']->id,
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar este recurso']);
    expect(Materia::find($fx['materiaA1']->id))->not->toBeNull();

    // generic-delete con functionName=delete: inexistente -> 404
    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => 999999,
        ])
        ->assertNotFound()
        ->assertJson(['error' => 'Recurso no encontrado']);

    // generic-delete con functionName=delete: propietario -> 200
    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $fx['materiaA1']->id,
        ])
        ->assertOk()
        ->assertJson(['success' => 'Eliminado correctamente']);
    expect(Materia::find($fx['materiaA1']->id))->toBeNull();

    // generic-delete con functionName=destroy: otro profesor -> 403, propietario -> 200
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'destroy',
            'id' => $fx['materiaA2']->id,
        ])
        ->assertForbidden();
    expect(Materia::find($fx['materiaA2']->id))->not->toBeNull();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'destroy',
            'id' => $fx['materiaA2']->id,
        ])
        ->assertOk();
    expect(Materia::find($fx['materiaA2']->id))->toBeNull();

    // administrador (sin permiso explicito administrar materias) funciona en generic-delete y bulk-delete
    $materiaParaAdmin1 = Materia::create([
        'materia_id' => $fx['baseMatId'],
        'grado_id' => $fx['grado1Id'],
        'grupo_id' => $fx['grupoAId'],
        'intensidad_horaria' => 2,
        'profesor_id' => $fx['profesorA']->id,
    ]);
    $materiaParaAdmin2 = Materia::create([
        'materia_id' => $fx['baseLenId'],
        'grado_id' => $fx['grado1Id'],
        'grupo_id' => $fx['grupoAId'],
        'intensidad_horaria' => 2,
        'profesor_id' => $fx['profesorA']->id,
    ]);

    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $materiaParaAdmin1->id,
        ])
        ->assertOk();
    expect(Materia::find($materiaParaAdmin1->id))->toBeNull();

    // bulk-delete heredado para model=Materia: lote mixto -> 403 atomico
    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Materia',
            'functionName' => 'bulkDelete',
            'ids' => [$materiaParaAdmin2->id, $fx['materiaB1']->id],
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar estos elementos']);
    expect(Materia::find($materiaParaAdmin2->id))->not->toBeNull()
        ->and(Materia::find($fx['materiaB1']->id))->not->toBeNull();

    // bulk-delete heredado para administrador elimina todas
    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Materia',
            'functionName' => 'bulkDelete',
            'ids' => [$materiaParaAdmin2->id, $fx['materiaB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Materia::find($materiaParaAdmin2->id))->toBeNull()
        ->and(Materia::find($fx['materiaB1']->id))->toBeNull();
});

test('dashboard redirige roles sin permisos de materias, materias/data es fail-closed y vista detalle verifica view', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    $this->withoutMiddleware([SetDatabaseConnection::class, PaymentStatus::class]);

    // Padre redirige a dashboard-estudiantes en / y /dashboard (sin 403), pero /materias/data responde 403
    $this->actingAs($fx['padre'])->get(route('home'))->assertRedirect(route('dashboard-estudiantes'));
    $this->actingAs($fx['padre'])->get(route('dashboard'))->assertRedirect(route('dashboard-estudiantes'));
    $this->actingAs($fx['padre'])->getJson(route('materias.data'))->assertForbidden();

    // Rol con administracion general redirige a dashboard-administrador
    $gestor = Usuario::create([
        'nombre' => 'Sofia',
        'apellido' => 'Gestora',
        'nuip' => 94000007,
        'correo' => 'gestora@example.test',
        'password_hash' => 'secret',
    ]);
    $gestor->assignRole('gestor-general');
    $this->actingAs($gestor)->get(route('dashboard'))->assertRedirect(route('dashboard-administrador'));

    // Usuario sin ningun permiso recibe 403 en /dashboard
    $sinPermisos = Usuario::create([
        'nombre' => 'Nadie',
        'apellido' => 'SinRol',
        'nuip' => 94000008,
        'correo' => 'sinrol@example.test',
        'password_hash' => 'secret',
    ]);
    $this->actingAs($sinPermisos)->get(route('dashboard'))->assertForbidden();

    // Dashboard para profesor incluye las rutas dedicadas
    $dashboardResponse = $this->actingAs($fx['profesorA'])->get(route('dashboard'));
    $dashboardResponse->assertOk()
        ->assertSee(route('materias.bulk-destroy'), false)
        ->assertSee(route('materias.destroy', ['materia' => '__ID__']), false);

    // GET /materias/data para profesor, estudiante, estudiante sin usuario_grado, docente (sin rol profesor) y Administrador (case-insensitive)
    $profData = $this->actingAs($fx['profesorA'])->getJson(route('materias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($profData)->pluck('id')->all())->toEqualCanonicalizing([$fx['materiaA1']->id, $fx['materiaA2']->id])
        ->and($profData[0]['action'])->toContain('/edit/materias/')
        ->and($profData[0]['action'])->toContain('class="btn btn-xs btn-danger delete"');

    $studentData = $this->actingAs($fx['estudiante'])->getJson(route('materias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($studentData)->pluck('id')->all())->toBe([$fx['materiaA1']->id])
        ->and($studentData[0]['checkbox'])->toBe('')
        ->and($studentData[0]['action'])->toBe('');

    // Estudiante sin registro en usuario_grado -> 0 materias (fail-closed)
    $estudianteSinGrado = Usuario::create([
        'nombre' => 'Luis',
        'apellido' => 'SinGrado',
        'nuip' => 94000009,
        'correo' => 'singrado@example.test',
        'password_hash' => 'secret',
    ]);
    $estudianteSinGrado->assignRole('estudiante');
    $sinGradoData = $this->actingAs($estudianteSinGrado)->getJson(route('materias.data'))
        ->assertOk()
        ->json('data');
    expect($sinGradoData)->toBe([]);

    // Usuario no-admin con permiso administrar materias via rol docente (no profesor) -> solo sus propias materias (0 si no tiene)
    $docenteSinMaterias = Usuario::create([
        'nombre' => 'Elena',
        'apellido' => 'Docente',
        'nuip' => 94000010,
        'correo' => 'docente@example.test',
        'password_hash' => 'secret',
    ]);
    $docenteSinMaterias->assignRole('docente');
    $docenteData = $this->actingAs($docenteSinMaterias)->getJson(route('materias.data'))
        ->assertOk()
        ->json('data');
    expect($docenteData)->toBe([]);

    // Rol Administrador (mayuscula inicial) ve todas las materias
    $adminMayus = Usuario::create([
        'nombre' => 'Mario',
        'apellido' => 'AdminMayus',
        'nuip' => 94000011,
        'correo' => 'adminmayus@example.test',
        'password_hash' => 'secret',
    ]);
    $adminMayus->assignRole('Administrador');
    $adminMayusData = $this->actingAs($adminMayus)->getJson(route('materias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($adminMayusData)->pluck('id')->all())
        ->toEqualCanonicalizing([$fx['materiaA1']->id, $fx['materiaA2']->id, $fx['materiaB1']->id]);

    // Vista detalle GET /materia/{materia} y GET /competenciasMateria verifican MateriaPolicy::view
    $this->actingAs($fx['profesorA'])->get(route('materia', $fx['materiaA1']->id))->assertOk();
    $this->actingAs($fx['profesorA'])->get(route('materia', $fx['materiaB1']->id))->assertForbidden();
    $this->actingAs($fx['estudiante'])->get(route('materia', $fx['materiaA1']->id))->assertOk();
    $this->actingAs($fx['estudiante'])->get(route('materia', $fx['materiaB1']->id))->assertForbidden();
    $this->actingAs($fx['padre'])->get(route('materia', $fx['materiaA1']->id))->assertForbidden();
    $this->actingAs($fx['admin'])->get(route('materia', $fx['materiaB1']->id))->assertOk();
    $this->actingAs($fx['admin'])->get(route('materia', 999999))->assertNotFound();

    $compId = DB::table('competencias')->insertGetId([
        'nombre' => 'C1',
        'descripcion' => 'Competencia A1',
        'porcentaje' => 50,
        'periodo_id' => 1,
        'profesor_id' => $fx['profesorA']->id,
    ]);
    DB::table('materia_has_competencia')->insert([
        'materia_id' => $fx['materiaA1']->id,
        'competencia_id' => $compId,
    ]);
    $permAdminComp = Permission::firstOrCreate(['name' => 'administrar competencias', 'guard_name' => 'web']);
    Role::findByName('profesor', 'web')->givePermissionTo($permAdminComp);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $profCompData = $this->actingAs($fx['profesorA'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaA1']->id, 'periodo' => 1]))
        ->assertOk()
        ->json('data');
    expect($profCompData)->toHaveCount(1)
        ->and($profCompData[0]['checkbox'])->toContain('select-checkbox')
        ->and($profCompData[0]['actions'])->toContain('/edit/competencias/'.$compId);

    $this->actingAs($fx['profesorA'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaB1']->id, 'periodo' => 1]))->assertForbidden();

    $studentCompData = $this->actingAs($fx['estudiante'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaA1']->id, 'periodo' => 1]))
        ->assertOk()
        ->json('data');
    expect($studentCompData)->toHaveCount(1)
        ->and($studentCompData[0]['checkbox'])->toBe('')
        ->and($studentCompData[0]['actions'])->toBe('');

    $this->actingAs($fx['estudiante'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaB1']->id, 'periodo' => 1]))->assertForbidden();
    $this->actingAs($fx['padre'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaA1']->id, 'periodo' => 1]))->assertForbidden();
    $this->actingAs($fx['admin'])->getJson(route('competenciasMateria', ['materia' => $fx['materiaB1']->id, 'periodo' => 1]))->assertOk();
    $this->actingAs($fx['admin'])->getJson(route('competenciasMateria', ['materia' => 999999, 'periodo' => 1]))->assertNotFound();
    $this->actingAs($fx['admin'])->getJson(route('competenciasMateria', ['materia' => ['invalido'], 'periodo' => 1]))->assertUnprocessable();

    // create-materia y edit/materias/{materia}
    $this->actingAs($fx['admin'])->get(route('create-materia'))->assertOk();
    $this->actingAs($fx['profesorA'])->get(route('create-materia'))->assertOk();
    $this->actingAs($fx['estudiante'])->get(route('create-materia'))->assertForbidden();
    $this->actingAs($fx['padre'])->get(route('create-materia'))->assertForbidden();

    $this->actingAs($fx['admin'])->get(route('materias.edit', $fx['materiaB1']->id))->assertOk();
    $this->actingAs($fx['profesorA'])->get(route('materias.edit', $fx['materiaA1']->id))->assertOk();
    $this->actingAs($fx['profesorA'])->get(route('materias.edit', $fx['materiaB1']->id))->assertForbidden();
    $this->actingAs($fx['estudiante'])->get(route('materias.edit', $fx['materiaA1']->id))->assertForbidden();
    $this->actingAs($fx['superAdmin'])->get(route('materias.edit', 999999))->assertNotFound();
});

test('MateriasForm bloquea propiedades Locked, metodos privados e inyeccion de teacher_id', function () {
    setupMateriaPolicySqliteSchema();
    $fx = seedMateriaPolicyFixtures();

    // Estudiante no puede montar formulario de creacion
    $this->actingAs($fx['estudiante']);
    Livewire::test(MateriasForm::class)->assertForbidden();

    // Profesor no puede montar materia ajena
    $this->actingAs($fx['profesorA']);
    Livewire::test(MateriasForm::class, ['subjectId' => $fx['materiaB1']->id])
        ->assertForbidden();

    // Propiedades Locked (subjectId, isNewSubject, isTeacher) no se pueden manipular desde el cliente
    expect(fn () => Livewire::test(MateriasForm::class, ['subjectId' => $fx['materiaA1']->id])
        ->set('subjectId', $fx['materiaB1']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(MateriasForm::class)
        ->set('isNewSubject', false))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(MateriasForm::class)
        ->set('isTeacher', false))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Metodos internos (getCurrentData, saveSubject, subjectAlreadyExist) no son invocables desde cliente (cierra IDOR)
    expect(fn () => Livewire::test(MateriasForm::class)
        ->call('getCurrentData', $fx['materiaB1']->id))
        ->toThrow(MethodNotFoundException::class);

    expect(fn () => Livewire::test(MateriasForm::class)
        ->call('saveSubject', $fx['grupoAId']))
        ->toThrow(MethodNotFoundException::class);

    // Profesor intentando inyectar teacher_id de otro docente al editar sigue persistiendo su propio profesor_id
    Livewire::test(MateriasForm::class, ['subjectId' => $fx['materiaA1']->id])
        ->set('teacher_id', $fx['profesorB']->id)
        ->set('ih', 6)
        ->call('submit')
        ->assertHasNoErrors();

    $materiaA1Refreshed = $fx['materiaA1']->fresh();
    expect((int) $materiaA1Refreshed->intensidad_horaria)->toBe(6)
        ->and((int) $materiaA1Refreshed->profesor_id)->toBe($fx['profesorA']->id);

    // Usuario no-admin con permiso administrar materias via rol docente (sin rol profesor) tambien queda forzado a su propio ID
    $docente = Usuario::create([
        'nombre' => 'Elena',
        'apellido' => 'Docente',
        'nuip' => 94000012,
        'correo' => 'docente2@example.test',
        'password_hash' => 'secret',
    ]);
    $docente->assignRole('docente');

    $this->actingAs($docente);
    Livewire::test(MateriasForm::class)
        ->assertSet('isTeacher', true)
        ->set('subjectSelected', $fx['baseLenId'])
        ->set('ih', 4)
        ->set('gradeSelected', $fx['grado2Id'])
        ->set('classSelected', $fx['grupoAId'])
        ->set('teacher_id', $fx['profesorB']->id)
        ->call('submit')
        ->assertHasNoErrors();

    $creadaPorDocente = Materia::where('materia_id', $fx['baseLenId'])
        ->where('grado_id', $fx['grado2Id'])
        ->where('grupo_id', $fx['grupoAId'])
        ->first();
    expect($creadaPorDocente)->not->toBeNull()
        ->and((int) $creadaPorDocente->profesor_id)->toBe($docente->id);

    // Usuario con rol dual administrador + profesor se trata como admin (puede asignar otro docente)
    $adminYProfesor = Usuario::create([
        'nombre' => 'Dual',
        'apellido' => 'AdminProf',
        'nuip' => 94000013,
        'correo' => 'dual@example.test',
        'password_hash' => 'secret',
    ]);
    $adminYProfesor->assignRole(['administrador', 'profesor']);

    $this->actingAs($adminYProfesor);
    Livewire::test(MateriasForm::class)
        ->assertSet('isTeacher', false)
        ->set('subjectSelected', $fx['baseLenId'])
        ->set('ih', 5)
        ->set('gradeSelected', $fx['grado2Id'])
        ->set('classSelected', $fx['grupoBId'])
        ->set('teacher_id', $fx['profesorB']->id)
        ->call('submit')
        ->assertHasNoErrors();

    $creadaPorDual = Materia::where('materia_id', $fx['baseLenId'])
        ->where('grado_id', $fx['grado2Id'])
        ->where('grupo_id', $fx['grupoBId'])
        ->first();
    expect($creadaPorDual)->not->toBeNull()
        ->and((int) $creadaPorDual->profesor_id)->toBe($fx['profesorB']->id);
});
