<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Middleware\SetDatabaseConnection;
use App\Livewire\Forms\Administrador\PermisosForm;
use App\Livewire\Forms\Administrador\RolesForm;
use App\Models\Usuario;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupRolePermissionSqliteSchema(): void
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

function seedRolePermissionFixtures(): array
{
    $permAdminRoles = Permission::create(['name' => 'administrar roles', 'guard_name' => 'web']);
    $permAdminPermisos = Permission::create(['name' => 'administrar permisos', 'guard_name' => 'web']);
    $permAdminGeneral = Permission::create(['name' => 'administracion general', 'guard_name' => 'web']);
    $permAdminMaterias = Permission::create(['name' => 'administrar materias', 'guard_name' => 'web']);
    $permExtra1 = Permission::create(['name' => 'permiso-extra-1', 'guard_name' => 'web']);
    $permExtra2 = Permission::create(['name' => 'permiso-extra-2', 'guard_name' => 'web']);
    $permApi = Permission::create(['name' => 'permiso-solo-api', 'guard_name' => 'api']);

    $superAdminRole = Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
    $adminRole = Role::create(['name' => 'administrador', 'guard_name' => 'web']);

    $gestorRolesRole = Role::create(['name' => 'gestor-roles', 'guard_name' => 'web']);
    $gestorRolesRole->givePermissionTo([$permAdminRoles, $permAdminMaterias, $permExtra1]);

    $soloPermisosRole = Role::create(['name' => 'solo-permisos', 'guard_name' => 'web']);
    $soloPermisosRole->givePermissionTo($permAdminPermisos);

    $profesorRole = Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    $profesorRole->givePermissionTo($permAdminMaterias);

    $rolCustom1 = Role::create(['name' => 'coordinador-academico', 'guard_name' => 'web']);
    $rolCustom1->givePermissionTo($permAdminMaterias);

    $rolCustom2 = Role::create(['name' => 'auxiliar-academico', 'guard_name' => 'web']);
    $rolCustom2->givePermissionTo($permExtra1);

    $superAdmin = Usuario::create([
        'nombre' => 'Super',
        'apellido' => 'Admin',
        'nuip' => 98000001,
        'correo' => 'rp_super@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $superAdmin->assignRole($superAdminRole);

    $admin = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Admin',
        'nuip' => 98000002,
        'correo' => 'rp_admin@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $admin->assignRole($adminRole);

    $gestorRoles = Usuario::create([
        'nombre' => 'Luis',
        'apellido' => 'GestorRoles',
        'nuip' => 98000003,
        'correo' => 'rp_gestor@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $gestorRoles->assignRole($gestorRolesRole);

    $soloPermisos = Usuario::create([
        'nombre' => 'Laura',
        'apellido' => 'SoloPermisos',
        'nuip' => 98000004,
        'correo' => 'rp_permisos@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $soloPermisos->assignRole($soloPermisosRole);

    $profesor = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'Profesor',
        'nuip' => 98000005,
        'correo' => 'rp_prof@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $profesor->assignRole($profesorRole);

    return compact(
        'superAdmin',
        'admin',
        'gestorRoles',
        'soloPermisos',
        'profesor',
        'superAdminRole',
        'adminRole',
        'gestorRolesRole',
        'rolCustom1',
        'rolCustom2',
        'permAdminRoles',
        'permAdminPermisos',
        'permAdminGeneral',
        'permAdminMaterias',
        'permExtra1',
        'permExtra2',
        'permApi',
    );
}

test('RolePolicy y PermissionPolicy se registran y aplican proteccion de roles del sistema y permisos', function () {
    setupRolePermissionSqliteSchema();
    $fx = seedRolePermissionFixtures();

    expect(Gate::getPolicyFor(Role::class))->toBeInstanceOf(RolePolicy::class)
        ->and(Gate::getPolicyFor(Permission::class))->toBeInstanceOf(PermissionPolicy::class);

    // Super-Admin no puede editar ni eliminar el rol Super-Admin, pero si administrador y roles custom
    expect(Gate::forUser($fx['superAdmin'])->allows('update', $fx['superAdminRole']))->toBeFalse()
        ->and(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['superAdminRole']))->toBeFalse()
        ->and(Gate::forUser($fx['superAdmin'])->allows('update', $fx['adminRole']))->toBeTrue()
        ->and(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['adminRole']))->toBeTrue()
        ->and(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['rolCustom1']))->toBeTrue()
        ->and(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['permExtra1']))->toBeTrue();

    // administrador y gestorRoles gestionan roles custom y permisos, pero NO Super-Admin ni administrador
    foreach ([$fx['admin'], $fx['gestorRoles']] as $actor) {
        expect(Gate::forUser($actor)->allows('viewAny', Role::class))->toBeTrue()
            ->and(Gate::forUser($actor)->allows('create', Role::class))->toBeTrue()
            ->and(Gate::forUser($actor)->allows('update', $fx['rolCustom1']))->toBeTrue()
            ->and(Gate::forUser($actor)->allows('delete', $fx['rolCustom1']))->toBeTrue()
            ->and(Gate::forUser($actor)->allows('update', $fx['superAdminRole']))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('delete', $fx['superAdminRole']))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('update', $fx['adminRole']))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('delete', $fx['adminRole']))->toBeFalse()
            ->and(Gate::forUser($actor)->allows('delete', $fx['permExtra1']))->toBeTrue();
    }

    // gestorRoles no-admin no puede editar ni eliminar su propio rol ni roles con permisos superiores
    $rolPrivilegiado = Role::create(['name' => 'rol-con-admin-general', 'guard_name' => 'web']);
    $rolPrivilegiado->givePermissionTo($fx['permAdminGeneral']);

    expect(Gate::forUser($fx['gestorRoles'])->allows('update', $fx['gestorRolesRole']))->toBeFalse()
        ->and(Gate::forUser($fx['gestorRoles'])->allows('delete', $fx['gestorRolesRole']))->toBeFalse()
        ->and(Gate::forUser($fx['gestorRoles'])->allows('update', $rolPrivilegiado))->toBeFalse()
        ->and(Gate::forUser($fx['gestorRoles'])->allows('delete', $rolPrivilegiado))->toBeFalse()
        ->and(RolePolicy::canAssignPermissions($fx['gestorRoles'], [$fx['permAdminGeneral']->name]))->toBeFalse()
        ->and(RolePolicy::canAssignPermissions($fx['gestorRoles'], [$fx['permExtra2']->name]))->toBeFalse()
        ->and(RolePolicy::canAssignPermissions($fx['gestorRoles'], [$fx['permAdminMaterias']->name]))->toBeTrue();

    // soloPermisos gestiona permisos pero NO roles
    expect(Gate::forUser($fx['soloPermisos'])->allows('viewAny', Permission::class))->toBeTrue()
        ->and(Gate::forUser($fx['soloPermisos'])->allows('create', Permission::class))->toBeTrue()
        ->and(Gate::forUser($fx['soloPermisos'])->allows('delete', $fx['permExtra1']))->toBeTrue()
        ->and(Gate::forUser($fx['soloPermisos'])->allows('viewAny', Role::class))->toBeFalse()
        ->and(Gate::forUser($fx['soloPermisos'])->allows('delete', $fx['rolCustom1']))->toBeFalse();

    // Profesor sin permisos de roles/permisos es denegado
    expect(Gate::forUser($fx['profesor'])->allows('viewAny', Role::class))->toBeFalse()
        ->and(Gate::forUser($fx['profesor'])->allows('viewAny', Permission::class))->toBeFalse()
        ->and(Gate::forUser($fx['profesor'])->allows('delete', $fx['rolCustom1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesor'])->allows('delete', $fx['permExtra1']))->toBeFalse();
});

test('DELETE /gestion-roles/{role} y DELETE /gestion-permisos/{permission} verifican Policies', function () {
    setupRolePermissionSqliteSchema();
    $fx = seedRolePermissionFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->deleteJson(route('gestion-roles.destroy', $fx['rolCustom1']))->assertUnauthorized();
    $this->deleteJson(route('gestion-permisos.destroy', $fx['permExtra1']))->assertUnauthorized();

    // Sin permiso -> 403
    $this->actingAs($fx['profesor'])->deleteJson(route('gestion-roles.destroy', $fx['rolCustom1']))->assertForbidden();
    $this->actingAs($fx['soloPermisos'])->deleteJson(route('gestion-roles.destroy', $fx['rolCustom1']))->assertForbidden();
    $this->actingAs($fx['profesor'])->deleteJson(route('gestion-permisos.destroy', $fx['permExtra1']))->assertForbidden();

    // Proteccion de roles del sistema
    $this->actingAs($fx['superAdmin'])->deleteJson(route('gestion-roles.destroy', $fx['superAdminRole']))->assertForbidden();
    $this->actingAs($fx['admin'])->deleteJson(route('gestion-roles.destroy', $fx['adminRole']))->assertForbidden();
    expect(Role::find($fx['superAdminRole']->id))->not->toBeNull()
        ->and(Role::find($fx['adminRole']->id))->not->toBeNull();

    // Eliminacion autorizada de rol y permiso
    $this->actingAs($fx['gestorRoles'])
        ->deleteJson(route('gestion-roles.destroy', $fx['rolCustom1']))
        ->assertOk();
    expect(Role::find($fx['rolCustom1']->id))->toBeNull();

    $this->actingAs($fx['soloPermisos'])
        ->deleteJson(route('gestion-permisos.destroy', $fx['permExtra1']))
        ->assertOk();
    expect(Permission::find($fx['permExtra1']->id))->toBeNull();

    // Inexistentes -> 404
    $this->actingAs($fx['superAdmin'])->deleteJson(route('gestion-roles.destroy', 999999))->assertNotFound();
    $this->actingAs($fx['superAdmin'])->deleteJson(route('gestion-permisos.destroy', 999999))->assertNotFound();
});

test('ruta heredada generic-delete mantiene compatibilidad para RolesyPermisos y aplica Policies', function () {
    setupRolePermissionSqliteSchema();
    $fx = seedRolePermissionFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Usuario sin permiso recibe 403 antes de validacion de entrada
    $this->actingAs($fx['profesor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'funcionInvalida',
            'id' => ['no-escalar'],
            'isService' => true,
        ])
        ->assertForbidden();

    // soloPermisos NO puede invocar deleteRole ni siquiera con ID malformado o inexistente (403 antes que 422/404)
    $this->actingAs($fx['soloPermisos'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => ['no-escalar'],
            'isService' => true,
        ])
        ->assertForbidden();

    $this->actingAs($fx['soloPermisos'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => 999999,
            'isService' => true,
        ])
        ->assertForbidden();

    // id no escalar para usuario autorizado -> 422
    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => [$fx['rolCustom1']->id],
            'isService' => true,
        ])
        ->assertUnprocessable();

    // Proteccion de Super-Admin y administrador en deleteRole heredado
    $this->actingAs($fx['superAdmin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => $fx['superAdminRole']->id,
            'isService' => true,
        ])
        ->assertForbidden();

    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => $fx['adminRole']->id,
            'isService' => true,
        ])
        ->assertForbidden();

    // Inexistentes -> 404
    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => 999999,
            'isService' => true,
        ])
        ->assertNotFound();

    $this->actingAs($fx['soloPermisos'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deletePermission',
            'id' => 999999,
            'isService' => true,
        ])
        ->assertNotFound();

    // Eliminaciones heredadas autorizadas -> 200
    $this->actingAs($fx['gestorRoles'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deleteRole',
            'id' => $fx['rolCustom2']->id,
            'isService' => true,
        ])
        ->assertOk();
    expect(Role::find($fx['rolCustom2']->id))->toBeNull();

    $this->actingAs($fx['soloPermisos'])
        ->postJson(route('generic-delete'), [
            'controller' => 'RolesyPermisos',
            'functionName' => 'deletePermission',
            'id' => $fx['permExtra2']->id,
            'isService' => true,
        ])
        ->assertOk();
    expect(Permission::find($fx['permExtra2']->id))->toBeNull();
});

test('rutas de vistas, DataTables y create-role verifican RolePolicy y PermissionPolicy', function () {
    setupRolePermissionSqliteSchema();
    $fx = seedRolePermissionFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Vistas gestion-roles y gestion-permisos usan rutas RESTful dedicadas
    $this->actingAs($fx['admin'])
        ->get(route('gestion-roles'))
        ->assertOk()
        ->assertSee(route('gestion-roles.destroy', ['role' => '__ID__']), false);

    $this->actingAs($fx['soloPermisos'])
        ->get(route('gestion-permisos'))
        ->assertOk()
        ->assertSee(route('gestion-permisos.destroy', ['permission' => '__ID__']), false);

    $this->actingAs($fx['soloPermisos'])->get(route('gestion-roles'))->assertForbidden();
    $this->actingAs($fx['profesor'])->get(route('gestion-roles'))->assertForbidden();
    $this->actingAs($fx['profesor'])->get(route('gestion-permisos'))->assertForbidden();

    // DataTables gestion-roles/data y gestion-permisos/data
    $rolesData = collect($this->actingAs($fx['admin'])->getJson(route('gestion-roles.data'))->assertOk()->json('data'))->keyBy('id');
    expect($rolesData[$fx['adminRole']->id]['action'])->toBe('')
        ->and($rolesData[$fx['adminRole']->id]['delete'])->toBe('')
        ->and($rolesData[$fx['rolCustom1']->id]['action'])->toContain(route('create-role', $fx['rolCustom1']))
        ->and($rolesData[$fx['rolCustom1']->id]['delete'])->toContain('data-id="'.$fx['rolCustom1']->id.'"');

    $this->actingAs($fx['soloPermisos'])->getJson(route('gestion-roles.data'))->assertForbidden();
    $this->actingAs($fx['profesor'])->getJson(route('gestion-roles.data'))->assertForbidden();

    $permRows = collect($this->actingAs($fx['soloPermisos'])->getJson(route('gestion-permisos.data'))->assertOk()->json('data'))->keyBy('id');
    expect($permRows[$fx['permExtra1']->id]['delete'])->toContain('data-id="'.$fx['permExtra1']->id.'"');
    $this->actingAs($fx['profesor'])->getJson(route('gestion-permisos.data'))->assertForbidden();

    // create-role/{role?}
    $this->actingAs($fx['admin'])->get(route('create-role'))->assertOk();
    $this->actingAs($fx['admin'])->get(route('create-role', $fx['rolCustom1']->id))->assertOk();
    $this->actingAs($fx['admin'])->get(route('create-role', $fx['superAdminRole']->id))->assertForbidden();
    $this->actingAs($fx['admin'])->get(route('create-role', $fx['adminRole']->id))->assertForbidden();
    $this->actingAs($fx['superAdmin'])->get(route('create-role', $fx['superAdminRole']->id))->assertForbidden();
    $this->actingAs($fx['superAdmin'])->get(route('create-role', $fx['adminRole']->id))->assertOk();
    $this->actingAs($fx['superAdmin'])->get(route('create-role', 999999))->assertNotFound();
    $this->actingAs($fx['soloPermisos'])->get(route('create-role'))->assertForbidden();
});

test('RolesForm y PermisosForm verifican Policies, Locked y protegen roles reservados', function () {
    setupRolePermissionSqliteSchema();
    $fx = seedRolePermissionFixtures();

    // RolesForm: sin permiso bloqueado; roles protegidos bloqueados; propiedad role es Locked
    $this->actingAs($fx['soloPermisos']);
    Livewire::test(RolesForm::class)->assertForbidden();

    $this->actingAs($fx['admin']);
    Livewire::test(RolesForm::class, ['role' => $fx['superAdminRole']->id])->assertForbidden();
    Livewire::test(RolesForm::class, ['role' => $fx['adminRole']->id])->assertForbidden();

    expect(fn () => Livewire::test(RolesForm::class, ['role' => $fx['rolCustom1']->id])
        ->set('role', $fx['adminRole']))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // No permite crear ni renombrar a Super-Admin ni administrador como no-Super-Admin
    Livewire::test(RolesForm::class)
        ->set('name', 'Super-Admin')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertForbidden();

    Livewire::test(RolesForm::class)
        ->set('name', 'administrador')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertForbidden();

    Livewire::test(RolesForm::class, ['role' => $fx['rolCustom1']->id])
        ->set('name', 'super-admin')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertForbidden();

    // Asignar permiso de guard api a rol web falla validacion y NO flashea exito ni crea rol
    Livewire::test(RolesForm::class)
        ->set('name', 'rol-guard-invalido')
        ->set('permissionSelected', [$fx['permApi']->name])
        ->call('save')
        ->assertHasErrors(['permissionSelected.0'])
        ->assertDontSee('Role saved successfully');
    expect(Role::where('name', 'rol-guard-invalido')->exists())->toBeFalse();

    // Non-admin gestorRoles no puede crear rol con permiso privilegiado ni editar su propio rol
    $this->actingAs($fx['gestorRoles']);
    Livewire::test(RolesForm::class, ['role' => $fx['gestorRolesRole']->id])->assertForbidden();
    Livewire::test(RolesForm::class)
        ->set('name', 'rol-escalada-gestor')
        ->set('permissionSelected', [$fx['permAdminGeneral']->name])
        ->call('save')
        ->assertForbidden();
    expect(Role::where('name', 'rol-escalada-gestor')->exists())->toBeFalse();

    // Super-Admin tampoco puede crear ni renombrar rol a Super-Admin, pero si puede editar rol administrador
    $this->actingAs($fx['superAdmin']);
    Livewire::test(RolesForm::class)
        ->set('name', 'Super-Admin')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertForbidden();

    Livewire::test(RolesForm::class, ['role' => $fx['rolCustom1']->id])
        ->set('name', 'Super-Admin')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertForbidden();

    Livewire::test(RolesForm::class, ['role' => $fx['adminRole']->id])
        ->set('name', 'administrador')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name, $fx['permAdminGeneral']->name])
        ->call('save')
        ->assertHasNoErrors();
    expect($fx['adminRole']->fresh()->permissions->pluck('name')->all())
        ->toEqualCanonicalizing([$fx['permAdminMaterias']->name, $fx['permAdminGeneral']->name]);

    // Creacion y edicion validas en RolesForm
    $this->actingAs($fx['admin']);
    Livewire::test(RolesForm::class)
        ->set('name', 'nuevo-rol-valido')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name])
        ->call('save')
        ->assertHasNoErrors();
    expect(Role::where('name', 'nuevo-rol-valido')->exists())->toBeTrue();

    Livewire::test(RolesForm::class, ['role' => $fx['rolCustom1']->id])
        ->set('name', 'coordinador-editado')
        ->set('permissionSelected', [$fx['permAdminMaterias']->name, $fx['permExtra1']->name])
        ->call('save')
        ->assertHasNoErrors();
    expect($fx['rolCustom1']->fresh()->name)->toBe('coordinador-editado')
        ->and($fx['rolCustom1']->fresh()->permissions->pluck('name')->all())
        ->toEqualCanonicalizing([$fx['permAdminMaterias']->name, $fx['permExtra1']->name]);

    // PermisosForm: bloqueado sin permiso; permitido para soloPermisos; valida duplicado y guard invalido
    $this->actingAs($fx['profesor']);
    Livewire::test(PermisosForm::class)->assertForbidden();

    $this->actingAs($fx['soloPermisos']);
    Livewire::test(PermisosForm::class)
        ->call('open')
        ->assertSet('show', true)
        ->set('name', 'nuevo permiso test')
        ->set('guard_name', 'web')
        ->call('save')
        ->assertHasNoErrors()
        ->assertDispatched('alert', type: 'success', message: 'Permiso creado exitosamente');
    expect(Permission::where('name', 'nuevo permiso test')->where('guard_name', 'web')->exists())->toBeTrue();

    // Duplicado en mismo guard_name y guard_name invalido -> error de validacion
    Livewire::test(PermisosForm::class)
        ->set('name', 'nuevo permiso test')
        ->set('guard_name', 'web')
        ->call('save')
        ->assertHasErrors(['name']);

    Livewire::test(PermisosForm::class)
        ->set('name', 'permiso-guard-invalido')
        ->set('guard_name', 'invalido')
        ->call('save')
        ->assertHasErrors(['guard_name']);
});
