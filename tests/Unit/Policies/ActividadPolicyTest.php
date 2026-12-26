<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Middleware\SetDatabaseConnection;
use App\Livewire\Forms\ActividadesForm;
use App\Models\Actividad;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\ActividadPolicy;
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

function setupActividadPolicySqliteSchema(): void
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

function seedActividadPolicyFixtures(): array
{
    $permAdminActividades = Permission::create(['name' => 'administrar actividades', 'guard_name' => 'web']);
    $permAdminMaterias = Permission::create(['name' => 'administrar materias', 'guard_name' => 'web']);
    $permVerMaterias = Permission::create(['name' => 'ver materias', 'guard_name' => 'web']);
    $permVerNotas = Permission::create(['name' => 'ver notas', 'guard_name' => 'web']);
    $permAdminEstudiantes = Permission::create(['name' => 'administrar estudiantes', 'guard_name' => 'web']);

    Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
    Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    Role::create(['name' => 'Administrador', 'guard_name' => 'web']);

    $profesorRole = Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    $profesorRole->givePermissionTo([$permAdminActividades, $permAdminMaterias]);

    // Rol con SOLO permiso de actividades (sin administrar materias)
    $soloActividadesRole = Role::create(['name' => 'solo-actividades', 'guard_name' => 'web']);
    $soloActividadesRole->givePermissionTo($permAdminActividades);

    // Rol profesor sin permiso administrar actividades (para validar que no hay bypass de Spatie)
    Role::create(['name' => 'profesor-sin-permiso', 'guard_name' => 'web']);

    $estudianteRole = Role::create(['name' => 'estudiante', 'guard_name' => 'web']);
    $estudianteRole->givePermissionTo([$permVerMaterias, $permVerNotas]);

    $padreRole = Role::create(['name' => 'padre', 'guard_name' => 'web']);
    $padreRole->givePermissionTo($permAdminEstudiantes);

    $grado1Id = DB::table('grados')->insertGetId(['grado' => 'Primero']);
    $grado2Id = DB::table('grados')->insertGetId(['grado' => 'Segundo']);
    $grupoAId = DB::table('grupos')->insertGetId(['grupo' => 'A']);
    $grupoBId = DB::table('grupos')->insertGetId(['grupo' => 'B']);

    $baseMatId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Matemáticas']);
    $baseLenId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'Lenguaje']);

    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'Periodo 1',
        'fecha_inicio' => now()->subDays(10)->toDateString(),
        'fecha_fin' => now()->addDays(10)->toDateString(),
    ]);

    $tipoNotaId = DB::table('tipos_notas')->insertGetId([
        'tipo' => 'Taller',
    ]);

    $superAdmin = Usuario::create([
        'nombre' => 'Super',
        'apellido' => 'Admin',
        'nuip' => 95000001,
        'correo' => 'act_superadmin@example.test',
        'password_hash' => 'secret',
    ]);
    $superAdmin->assignRole('Super-Admin');

    $admin = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Admin',
        'nuip' => 95000002,
        'correo' => 'act_admin@example.test',
        'password_hash' => 'secret',
    ]);
    $admin->assignRole('administrador');

    $profesorA = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'DocenteA',
        'nuip' => 95000003,
        'correo' => 'act_profa@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorA->assignRole('profesor');

    $profesorB = Usuario::create([
        'nombre' => 'Lucia',
        'apellido' => 'DocenteB',
        'nuip' => 95000004,
        'correo' => 'act_profb@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorB->assignRole('profesor');

    $docenteSoloAct = Usuario::create([
        'nombre' => 'Diego',
        'apellido' => 'SoloAct',
        'nuip' => 95000005,
        'correo' => 'act_solo@example.test',
        'password_hash' => 'secret',
    ]);
    $docenteSoloAct->assignRole('solo-actividades');

    $estudiante = Usuario::create([
        'nombre' => 'Mateo',
        'apellido' => 'Estudiante',
        'nuip' => 95000006,
        'correo' => 'act_estudiante@example.test',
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
        'nuip' => 95000007,
        'correo' => 'act_padre@example.test',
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

    $materiaSoloAct = Materia::create([
        'materia_id' => $baseLenId,
        'grado_id' => $grado2Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 2,
        'profesor_id' => $docenteSoloAct->id,
    ]);

    $competenciaCompartidaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Competencia Compartida',
        'descripcion' => 'Descripcion competencia',
        'porcentaje' => 50,
        'periodo_id' => $periodoId,
        'profesor_id' => $profesorA->id,
    ]);

    DB::table('materia_has_competencia')->insert([
        ['materia_id' => $materiaA1->id, 'competencia_id' => $competenciaCompartidaId],
        ['materia_id' => $materiaA2->id, 'competencia_id' => $competenciaCompartidaId],
        ['materia_id' => $materiaB1->id, 'competencia_id' => $competenciaCompartidaId],
        ['materia_id' => $materiaSoloAct->id, 'competencia_id' => $competenciaCompartidaId],
    ]);

    $actividadA1 = Actividad::create([
        'nombre' => 'Taller A1',
        'descripcion' => 'Desc A1',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaA1->id,
        'competencia_id' => $competenciaCompartidaId,
        'periodo_id' => $periodoId,
    ]);

    $actividadA2 = Actividad::create([
        'nombre' => 'Taller A2',
        'descripcion' => 'Desc A2',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaA1->id,
        'competencia_id' => $competenciaCompartidaId,
        'periodo_id' => $periodoId,
    ]);

    $actividadB1 = Actividad::create([
        'nombre' => 'Taller B1',
        'descripcion' => 'Desc B1',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaB1->id,
        'competencia_id' => $competenciaCompartidaId,
        'periodo_id' => $periodoId,
    ]);

    $actividadSoloAct = Actividad::create([
        'nombre' => 'Taller SoloAct',
        'descripcion' => 'Desc SoloAct',
        'tipo_nota' => $tipoNotaId,
        'materia_id' => $materiaSoloAct->id,
        'competencia_id' => $competenciaCompartidaId,
        'periodo_id' => $periodoId,
    ]);

    return compact(
        'superAdmin',
        'admin',
        'profesorA',
        'profesorB',
        'docenteSoloAct',
        'estudiante',
        'padre',
        'materiaA1',
        'materiaA2',
        'materiaB1',
        'materiaSoloAct',
        'periodoId',
        'tipoNotaId',
        'competenciaCompartidaId',
        'actividadA1',
        'actividadA2',
        'actividadB1',
        'actividadSoloAct',
    );
}

test('ActividadPolicy se descubre automaticamente y aplica reglas por rol, permiso y titularidad de materia', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    expect(Gate::getPolicyFor(Actividad::class))->toBeInstanceOf(ActividadPolicy::class);

    // Super-Admin y administrador tienen acceso total
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        expect(Gate::forUser($adminUser)->allows('viewAny', [Actividad::class, $fx['materiaB1']]))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('create', [Actividad::class, $fx['materiaB1']]))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('deleteAny', [Actividad::class, $fx['materiaB1']]))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('view', $fx['actividadB1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('update', $fx['actividadB1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('delete', $fx['actividadB1']))->toBeTrue();
    }

    // Profesor puede gestionar solo actividades de sus propias materias
    expect(Gate::forUser($fx['profesorA'])->allows('viewAny', [Actividad::class, $fx['materiaA1']]))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('create', [Actividad::class, $fx['materiaA1']]))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('deleteAny', [Actividad::class, $fx['materiaA1']]))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['actividadA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['actividadA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['actividadA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('viewAny', [Actividad::class, $fx['materiaB1']]))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('create', [Actividad::class, $fx['materiaB1']]))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['actividadB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['actividadB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['actividadB1']))->toBeFalse();

    // Rol profesor real sin permiso administrar actividades (fail-closed incluso si se revoca el permiso)
    $profesorSinPermiso = Usuario::create([
        'nombre' => 'Revocado',
        'apellido' => 'Docente',
        'nuip' => 95000099,
        'correo' => 'act_revocado@example.test',
        'password_hash' => 'secret',
    ]);
    $materiaRevocado = Materia::create([
        'materia_id' => $fx['materiaA1']->materia_id,
        'grado_id' => $fx['materiaA1']->grado_id,
        'grupo_id' => $fx['materiaA1']->grupo_id,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesorSinPermiso->id,
    ]);
    $profesorRole = Role::findByName('profesor', 'web');
    $profesorRole->revokePermissionTo('administrar actividades');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $profesorSinPermiso->assignRole('profesor');
    expect(Gate::forUser($profesorSinPermiso)->allows('create', [Actividad::class, $materiaRevocado]))->toBeFalse()
        ->and(Gate::forUser($profesorSinPermiso)->allows('deleteAny', [Actividad::class, $materiaRevocado]))->toBeFalse();
    $profesorRole->givePermissionTo('administrar actividades');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Estudiante puede ver solo actividades de su grado/grupo y nunca crear/editar/eliminar
    expect(Gate::forUser($fx['estudiante'])->allows('viewAny', [Actividad::class, $fx['materiaA1']]))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['actividadA1']))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante'])->allows('viewAny', [Actividad::class, $fx['materiaB1']]))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['actividadB1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('create', [Actividad::class, $fx['materiaA1']]))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('update', $fx['actividadA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('delete', $fx['actividadA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('deleteAny', Actividad::class))->toBeFalse();

    // Padre es denegado en todas las acciones
    expect(Gate::forUser($fx['padre'])->allows('viewAny', [Actividad::class, $fx['materiaA1']]))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('view', $fx['actividadA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('create', Actividad::class))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('update', $fx['actividadA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('delete', $fx['actividadA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('deleteAny', Actividad::class))->toBeFalse();

    // Guardas defensivas contra modelos sin persistir / propiedades null
    $actividadVacia = new Actividad;
    expect(Gate::forUser($fx['profesorA'])->allows('delete', $actividadVacia))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $actividadVacia))->toBeFalse();
});

test('DELETE /actividades/{actividad} verifica ActividadPolicy para propietario, otro profesor, admin, estudiante y 404', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->deleteJson(route('actividades.destroy', $fx['actividadA1']))
        ->assertUnauthorized();
    expect(Actividad::find($fx['actividadA1']->id))->not->toBeNull();

    // Estudiante -> 403
    $this->actingAs($fx['estudiante'])
        ->deleteJson(route('actividades.destroy', $fx['actividadA1']))
        ->assertForbidden();

    // Otro profesor -> 403
    $this->actingAs($fx['profesorB'])
        ->deleteJson(route('actividades.destroy', $fx['actividadA1']))
        ->assertForbidden();
    expect(Actividad::find($fx['actividadA1']->id))->not->toBeNull();

    // Profesor titular -> 200 y elimina
    $this->actingAs($fx['profesorA'])
        ->deleteJson(route('actividades.destroy', $fx['actividadA1']))
        ->assertOk()
        ->assertJson(['success' => 'Actividad eliminada con éxito.']);
    expect(Actividad::find($fx['actividadA1']->id))->toBeNull();

    // Administrador elimina actividad de cualquier profesor -> 200
    $this->actingAs($fx['admin'])
        ->deleteJson(route('actividades.destroy', $fx['actividadB1']))
        ->assertOk();
    expect(Actividad::find($fx['actividadB1']->id))->toBeNull();

    // Inexistente -> 404
    $this->actingAs($fx['superAdmin'])
        ->deleteJson(route('actividades.destroy', 999999))
        ->assertNotFound();
});

test('POST /actividades/bulk-delete verifica ActividadPolicy atomicamente, autenticacion, IDs inexistentes y limite', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->postJson(route('actividades.bulk-destroy'), ['ids' => [$fx['actividadA1']->id]])
        ->assertUnauthorized();

    // Estudiante -> 403
    $this->actingAs($fx['estudiante'])
        ->postJson(route('actividades.bulk-destroy'), ['ids' => [$fx['actividadA1']->id]])
        ->assertForbidden();

    // Lote vacio -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('actividades.bulk-destroy'), ['ids' => []])
        ->assertUnprocessable();

    // Lote por encima del limite maximo (>200) -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('actividades.bulk-destroy'), ['ids' => range(1, 201)])
        ->assertUnprocessable();

    // IDs inexistentes -> 200 con count: 0
    $this->actingAs($fx['profesorA'])
        ->postJson(route('actividades.bulk-destroy'), ['ids' => [999998, 999999]])
        ->assertOk()
        ->assertJson(['count' => 0]);

    // Lote mixto (propia + ajena) -> 403 y NO elimina ninguna
    $this->actingAs($fx['profesorA'])
        ->postJson(route('actividades.bulk-destroy'), [
            'ids' => [$fx['actividadA1']->id, $fx['actividadB1']->id],
        ])
        ->assertForbidden();
    expect(Actividad::find($fx['actividadA1']->id))->not->toBeNull()
        ->and(Actividad::find($fx['actividadB1']->id))->not->toBeNull();

    // Lote con solo actividades propias del profesor -> 200
    $this->actingAs($fx['profesorA'])
        ->postJson(route('actividades.bulk-destroy'), [
            'ids' => [$fx['actividadA1']->id, $fx['actividadA2']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Actividad::find($fx['actividadA1']->id))->toBeNull()
        ->and(Actividad::find($fx['actividadA2']->id))->toBeNull()
        ->and(Actividad::find($fx['actividadB1']->id))->not->toBeNull();

    // Administrador elimina restante -> 200
    $this->actingAs($fx['admin'])
        ->postJson(route('actividades.bulk-destroy'), [
            'ids' => [$fx['actividadB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 1]);
    expect(Actividad::find($fx['actividadB1']->id))->toBeNull();
});

test('rutas heredadas generic-delete y bulk-delete mantienen compatibilidad y aplican ActividadPolicy', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Estudiante y padre -> 403 incluso con id/ids malformados (autorizacion antes que validacion de entrada)
    $this->actingAs($fx['estudiante'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'funcionInvalida',
            'id' => ['no-escalar'],
        ])
        ->assertForbidden();

    $this->actingAs($fx['padre'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Actividad',
            'functionName' => 'bulkDelete',
            'ids' => [],
        ])
        ->assertForbidden();

    // id no escalar para Actividades -> 422 (no 500 TypeError)
    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'destroy',
            'id' => [$fx['actividadA1']->id, $fx['actividadA2']->id],
        ])
        ->assertUnprocessable();

    // bulk-delete heredado con >200 IDs propaga 422 (no 500)
    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Actividad',
            'functionName' => 'bulkDelete',
            'ids' => range(1, 201),
        ])
        ->assertUnprocessable();

    // generic-delete con functionName=delete: otro profesor -> 403, inexistente -> 404, propietario -> 200
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'delete',
            'id' => $fx['actividadA1']->id,
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar este recurso']);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'delete',
            'id' => 999999,
        ])
        ->assertNotFound()
        ->assertJson(['error' => 'Recurso no encontrado']);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'delete',
            'id' => $fx['actividadA1']->id,
        ])
        ->assertOk()
        ->assertJson(['success' => 'Eliminado correctamente']);
    expect(Actividad::find($fx['actividadA1']->id))->toBeNull();

    // generic-delete con functionName=destroy: otro profesor -> 403, propietario -> 200
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'destroy',
            'id' => $fx['actividadA2']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'destroy',
            'id' => $fx['actividadA2']->id,
        ])
        ->assertOk();
    expect(Actividad::find($fx['actividadA2']->id))->toBeNull();

    // Usuario con SOLO permiso administrar actividades (sin administrar materias) puede eliminar su actividad pero NO materias
    $this->actingAs($fx['docenteSoloAct'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $fx['materiaSoloAct']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['docenteSoloAct'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Actividades',
            'functionName' => 'delete',
            'id' => $fx['actividadSoloAct']->id,
        ])
        ->assertOk();
    expect(Actividad::find($fx['actividadSoloAct']->id))->toBeNull();

    // bulk-delete heredado para model=Actividad: lote mixto -> 403 atomico; administrador -> 200
    $actividadA3 = Actividad::create([
        'nombre' => 'Taller A3',
        'descripcion' => 'Desc A3',
        'tipo_nota' => $fx['tipoNotaId'],
        'materia_id' => $fx['materiaA1']->id,
        'competencia_id' => $fx['competenciaCompartidaId'],
        'periodo_id' => $fx['periodoId'],
    ]);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Actividad',
            'functionName' => 'bulkDelete',
            'ids' => [$actividadA3->id, $fx['actividadB1']->id],
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar estos elementos']);
    expect(Actividad::find($actividadA3->id))->not->toBeNull()
        ->and(Actividad::find($fx['actividadB1']->id))->not->toBeNull();

    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Actividad',
            'functionName' => 'bulkDelete',
            'ids' => [$actividadA3->id, $fx['actividadB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Actividad::find($actividadA3->id))->toBeNull()
        ->and(Actividad::find($fx['actividadB1']->id))->toBeNull();
});

test('rutas de lectura, DataTables, creacion y edicion de actividades verifican ActividadPolicy', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Vista listado actividades/{materia}/{periodo}/{competencia}
    $this->actingAs($fx['profesorA'])
        ->get(route('actividades', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk()
        ->assertSee(route('actividades.bulk-destroy'), false)
        ->assertSee(route('actividades.destroy', ['actividad' => '__ID__']), false);

    $this->actingAs($fx['profesorB'])
        ->get(route('actividades', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();

    $this->actingAs($fx['estudiante'])
        ->get(route('actividades', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk()
        ->assertDontSee(route('actividades.bulk-destroy'), false);

    $this->actingAs($fx['estudiante'])
        ->get(route('actividades', [$fx['materiaB1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();

    $this->actingAs($fx['padre'])
        ->get(route('actividades', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();

    // DataTables tabla-prueba/{materia}/{periodo}/{competencia}
    $profData = $this->actingAs($fx['profesorA'])
        ->getJson(route('tabla-prueba', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk()
        ->json('data');
    expect(collect($profData)->pluck('id')->all())->toEqualCanonicalizing([$fx['actividadA1']->id, $fx['actividadA2']->id])
        ->and($profData[0]['action'])->toContain('/edit/actividades/')
        ->and($profData[0]['action'])->toContain('class="btn btn-danger btn-xs delete"');

    $studentData = $this->actingAs($fx['estudiante'])
        ->getJson(route('tabla-prueba', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk()
        ->json('data');
    expect(collect($studentData)->pluck('id')->all())->toEqualCanonicalizing([$fx['actividadA1']->id, $fx['actividadA2']->id])
        ->and($studentData[0]['checkbox'])->toBe('')
        ->and($studentData[0]['action'])->toBe('');

    $this->actingAs($fx['profesorB'])
        ->getJson(route('tabla-prueba', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();

    $this->actingAs($fx['estudiante'])
        ->getJson(route('tabla-prueba', [$fx['materiaB1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();

    // create-actividad/{materia}/{periodo}/{competencia}
    $this->actingAs($fx['profesorA'])
        ->get(route('create-actividad', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk();
    $this->actingAs($fx['admin'])
        ->get(route('create-actividad', [$fx['materiaB1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertOk();
    $this->actingAs($fx['profesorB'])
        ->get(route('create-actividad', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();
    $this->actingAs($fx['estudiante'])
        ->get(route('create-actividad', [$fx['materiaA1']->id, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertForbidden();
    $this->actingAs($fx['admin'])
        ->get(route('create-actividad', [999999, $fx['periodoId'], $fx['competenciaCompartidaId']]))
        ->assertNotFound();

    // edit/actividades/{actividad}
    $this->actingAs($fx['profesorA'])
        ->get(route('actividades.edit', $fx['actividadA1']->id))
        ->assertOk();
    $this->actingAs($fx['admin'])
        ->get(route('actividades.edit', $fx['actividadB1']->id))
        ->assertOk();
    $this->actingAs($fx['profesorB'])
        ->get(route('actividades.edit', $fx['actividadA1']->id))
        ->assertForbidden();
    $this->actingAs($fx['estudiante'])
        ->get(route('actividades.edit', $fx['actividadA1']->id))
        ->assertForbidden();
    $this->actingAs($fx['admin'])
        ->get(route('actividades.edit', 999999))
        ->assertNotFound();
});

test('ActividadesForm bloquea propiedades Locked, metodos internos y materias ajenas en creacion masiva', function () {
    setupActividadPolicySqliteSchema();
    $fx = seedActividadPolicyFixtures();

    // Estudiante no puede montar formulario de creacion ni edicion
    $this->actingAs($fx['estudiante']);
    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->assertForbidden();

    // Profesor no puede montar materia o actividad ajena
    $this->actingAs($fx['profesorA']);
    Livewire::test(ActividadesForm::class, ['id' => $fx['actividadB1']->id])
        ->assertForbidden();

    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaB1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->assertForbidden();

    // Propiedades Locked (actividadId, materia, periodo) no manipulables desde cliente
    expect(fn () => Livewire::test(ActividadesForm::class, ['id' => $fx['actividadA1']->id])
        ->set('actividadId', $fx['actividadB1']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->set('materia', $fx['materiaB1']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->set('periodo', 999))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Metodos protegidos no invocables desde el cliente
    expect(fn () => Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->call('saveActividad', $fx['materiaB1']->id))
        ->toThrow(MethodNotFoundException::class);

    // actividadesForAllCheck solo expone materias del propio profesor (nunca materiaB1)
    $form = Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])->set('actividadesForAllCheck', true);

    expect($form->get('materiasSelected'))
        ->toEqualCanonicalizing([$fx['materiaA1']->id, $fx['materiaA2']->id])
        ->not->toContain($fx['materiaB1']->id);

    // Inyectar materiaB1 en materiasSelected y enviar submit() -> 403 atomico (no crea ninguna actividad)
    $countBefore = Actividad::count();
    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('nombre', 'Actividad Inyectada')
        ->set('descripcion', 'Intento IDOR')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->set('actividadesForAllCheck', true)
        ->set('materiasSelected', [$fx['materiaA1']->id, $fx['materiaB1']->id])
        ->call('submit')
        ->assertForbidden();
    expect(Actividad::count())->toBe($countBefore);

    // Competencia ajena o de otro periodo: bloqueada tanto en mount() como al manipular competencia en submit()
    $otroPeriodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'Periodo 2',
        'fecha_inicio' => now()->addDays(20)->toDateString(),
        'fecha_fin' => now()->addDays(40)->toDateString(),
    ]);
    $competenciaOtroPeriodoId = DB::table('competencias')->insertGetId([
        'nombre' => 'Competencia Periodo 2',
        'descripcion' => 'Otro periodo',
        'porcentaje' => 50,
        'periodo_id' => $otroPeriodoId,
        'profesor_id' => $fx['profesorA']->id,
    ]);
    DB::table('materia_has_competencia')->insert([
        'materia_id' => $fx['materiaA1']->id,
        'competencia_id' => $competenciaOtroPeriodoId,
    ]);
    $competenciaAjenaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Competencia Solo Profesor B',
        'descripcion' => 'No ligada a materiaA1',
        'porcentaje' => 50,
        'periodo_id' => $fx['periodoId'],
        'profesor_id' => $fx['profesorB']->id,
    ]);
    DB::table('materia_has_competencia')->insert([
        'materia_id' => $fx['materiaB1']->id,
        'competencia_id' => $competenciaAjenaId,
    ]);

    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $competenciaOtroPeriodoId,
    ])->assertForbidden();

    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $competenciaAjenaId,
    ])->assertForbidden();

    $countBeforeComp = Actividad::count();
    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('competencia', $competenciaAjenaId)
        ->set('nombre', 'Actividad Competencia Ajena')
        ->set('descripcion', 'Inyeccion')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->call('submit')
        ->assertForbidden();

    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('competencia', $competenciaOtroPeriodoId)
        ->set('nombre', 'Actividad Otro Periodo')
        ->set('descripcion', 'Inyeccion')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->call('submit')
        ->assertForbidden();
    expect(Actividad::count())->toBe($countBeforeComp);

    // Materia propia sin enlace a la competencia en materia_has_competencia -> 403 en creacion masiva
    $materiaSinCompetencia = Materia::create([
        'materia_id' => $fx['materiaA2']->materia_id,
        'grado_id' => $fx['materiaA2']->grado_id,
        'grupo_id' => $fx['materiaA1']->grupo_id,
        'intensidad_horaria' => 2,
        'profesor_id' => $fx['profesorA']->id,
    ]);
    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('nombre', 'Actividad Materia Sin Competencia')
        ->set('descripcion', 'No enlazada')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->set('actividadesForAllCheck', true)
        ->set('materiasSelected', [$fx['materiaA1']->id, $materiaSinCompetencia->id])
        ->call('submit')
        ->assertForbidden();
    expect(Actividad::count())->toBe($countBeforeComp);

    // Intentar activar actividadesForAllCheck y enviar materiasSelected durante edicion no crea duplicados ni altera competencia
    $countBeforeEdit = Actividad::count();
    Livewire::test(ActividadesForm::class, ['id' => $fx['actividadA1']->id])
        ->set('actividadesForAllCheck', true)
        ->assertSet('actividadesForAllCheck', false)
        ->set('materiasSelected', [$fx['materiaA1']->id, $fx['materiaA2']->id])
        ->set('competencia', $competenciaAjenaId)
        ->set('nombre', 'Taller A1 Editado Seguro')
        ->call('submit')
        ->assertHasNoErrors();
    expect(Actividad::count())->toBe($countBeforeEdit)
        ->and($fx['actividadA1']->fresh()->nombre)->toBe('Taller A1 Editado Seguro')
        ->and((int) $fx['actividadA1']->fresh()->competencia_id)->toBe($fx['competenciaCompartidaId']);

    // Propietario puede actualizar su propia actividad y crear en sus propias materias
    Livewire::test(ActividadesForm::class, ['id' => $fx['actividadA1']->id])
        ->set('nombre', 'Taller A1 Actualizado')
        ->call('submit')
        ->assertHasNoErrors();
    expect($fx['actividadA1']->fresh()->nombre)->toBe('Taller A1 Actualizado');

    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('nombre', 'Nuevo Taller Propio')
        ->set('descripcion', 'Descripcion valida')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->call('submit')
        ->assertHasNoErrors();
    expect(Actividad::where('nombre', 'Nuevo Taller Propio')->where('materia_id', $fx['materiaA1']->id)->exists())->toBeTrue();

    // Administrador con actividadesForAllCheck si puede crear sobre materias de multiples docentes
    $this->actingAs($fx['admin']);
    Livewire::test(ActividadesForm::class, [
        'materia' => $fx['materiaA1']->id,
        'periodo' => $fx['periodoId'],
        'competencia' => $fx['competenciaCompartidaId'],
    ])
        ->set('nombre', 'Taller Global Admin')
        ->set('descripcion', 'Aplicado a todas')
        ->set('tipoSelected', $fx['tipoNotaId'])
        ->set('actividadesForAllCheck', true)
        ->set('materiasSelected', [$fx['materiaA1']->id, $fx['materiaB1']->id])
        ->call('submit')
        ->assertHasNoErrors();

    expect(Actividad::where('nombre', 'Taller Global Admin')->where('materia_id', $fx['materiaA1']->id)->exists())->toBeTrue()
        ->and(Actividad::where('nombre', 'Taller Global Admin')->where('materia_id', $fx['materiaB1']->id)->exists())->toBeTrue();
});
