<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\UsuariosController;
use App\Http\Middleware\SetDatabaseConnection;
use App\Livewire\Forms\UsuarioForm;
use App\Models\Usuario;
use App\Policies\UsuarioPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupUsuarioPolicySqliteSchema(): void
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

function seedUsuarioPolicyFixtures(): array
{
    $permAdminUsuarios = Permission::create(['name' => 'administrar usuarios', 'guard_name' => 'web']);
    $permVerUsuarios = Permission::create(['name' => 'ver usuarios', 'guard_name' => 'web']);
    $permAdminMaterias = Permission::create(['name' => 'administrar materias', 'guard_name' => 'web']);
    $permAdminRoles = Permission::create(['name' => 'administrar roles', 'guard_name' => 'web']);
    $permAdminGeneral = Permission::create(['name' => 'administracion general', 'guard_name' => 'web']);

    $profesorRole = Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    $profesorRole->givePermissionTo($permAdminMaterias);

    Role::create(['name' => 'estudiante', 'guard_name' => 'web']);
    Role::create(['name' => 'padre', 'guard_name' => 'web']);
    Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
    Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    Role::create(['name' => 'Administrador', 'guard_name' => 'web']);

    $gestorRole = Role::create(['name' => 'gestor-usuarios', 'guard_name' => 'web']);
    $gestorRole->givePermissionTo([$permAdminUsuarios, $permVerUsuarios]);

    $soloVerRole = Role::create(['name' => 'solo-ver-usuarios', 'guard_name' => 'web']);
    $soloVerRole->givePermissionTo($permVerUsuarios);

    $rolPrivilegiado = Role::create(['name' => 'secretaria-roles', 'guard_name' => 'web']);
    $rolPrivilegiado->givePermissionTo([$permAdminRoles, $permAdminGeneral]);

    $gradoId = DB::table('grados')->insertGetId(['grado' => 'Primero']);
    $grupoId = DB::table('grupos')->insertGetId(['grupo' => 'A']);

    $superAdmin = Usuario::create([
        'nombre' => 'Super',
        'apellido' => 'Admin',
        'nuip' => 97000001,
        'correo' => 'usr_super@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $superAdmin->assignRole('Super-Admin');

    $admin = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Admin',
        'nuip' => 97000002,
        'correo' => 'usr_admin@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $admin->assignRole('administrador');

    $gestor = Usuario::create([
        'nombre' => 'Luis',
        'apellido' => 'Gestor',
        'nuip' => 97000003,
        'correo' => 'usr_gestor@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $gestor->assignRole('gestor-usuarios');

    $soloVer = Usuario::create([
        'nombre' => 'Laura',
        'apellido' => 'SoloVer',
        'nuip' => 97000004,
        'correo' => 'usr_solover@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $soloVer->assignRole('solo-ver-usuarios');

    $profesor = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'Profesor',
        'nuip' => 97000005,
        'correo' => 'usr_prof@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $profesor->assignRole('profesor');

    $estudiante1 = Usuario::create([
        'nombre' => 'Mateo',
        'apellido' => 'Estudiante1',
        'nuip' => 97000006,
        'correo' => 'usr_est1@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $estudiante1->assignRole('estudiante');

    $estudiante2 = Usuario::create([
        'nombre' => 'Sofia',
        'apellido' => 'Estudiante2',
        'nuip' => 97000007,
        'correo' => 'usr_est2@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $estudiante2->assignRole('estudiante');

    DB::table('usuario_grado')->insert([
        ['usuario_id' => $estudiante1->id, 'grado_id' => $gradoId, 'grupo_id' => $grupoId],
        ['usuario_id' => $estudiante2->id, 'grado_id' => $gradoId, 'grupo_id' => $grupoId],
    ]);

    return compact(
        'superAdmin',
        'admin',
        'gestor',
        'soloVer',
        'profesor',
        'estudiante1',
        'estudiante2',
        'gradoId',
        'grupoId',
    );
}

test('UsuarioPolicy se descubre automaticamente y aplica jerarquia de roles y proteccion de auto-eliminacion', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    expect(Gate::getPolicyFor(Usuario::class))->toBeInstanceOf(UsuarioPolicy::class);

    // Super-Admin: Gate::allows('delete', $superAdmin) retorna false directamente desde Gate::before
    expect(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['superAdmin']))->toBeFalse()
        ->and(Gate::forUser($fx['superAdmin'])->allows('delete', $fx['admin']))->toBeTrue();

    // administrador puede gestionar usuarios comunes, NO a Super-Admin ni eliminarse a si mismo
    expect(Gate::forUser($fx['admin'])->allows('viewAny', Usuario::class))->toBeTrue()
        ->and(Gate::forUser($fx['admin'])->allows('create', Usuario::class))->toBeTrue()
        ->and(Gate::forUser($fx['admin'])->allows('deleteAny', Usuario::class))->toBeTrue()
        ->and(Gate::forUser($fx['admin'])->allows('update', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['admin'])->allows('delete', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['admin'])->allows('update', $fx['superAdmin']))->toBeFalse()
        ->and(Gate::forUser($fx['admin'])->allows('delete', $fx['superAdmin']))->toBeFalse()
        ->and(Gate::forUser($fx['admin'])->allows('delete', $fx['admin']))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['admin'], 'Super-Admin'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['admin'], 'administrador'))->toBeTrue()
        ->and(UsuarioPolicy::canAssignRole($fx['admin'], 'estudiante'))->toBeTrue();

    // Gestor no-admin solo gestiona/asigna roles sin permisos privilegiados ni permisos que el actor no posea
    $usuarioPrivilegiado = Usuario::create([
        'nombre' => 'Elena',
        'apellido' => 'SecretariaRoles',
        'nuip' => 97000088,
        'correo' => 'usr_secroles@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $usuarioPrivilegiado->assignRole('secretaria-roles');

    expect(Gate::forUser($fx['gestor'])->allows('create', Usuario::class))->toBeTrue()
        ->and(Gate::forUser($fx['gestor'])->allows('update', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['gestor'])->allows('delete', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['gestor'])->allows('update', $fx['admin']))->toBeFalse()
        ->and(Gate::forUser($fx['gestor'])->allows('delete', $fx['admin']))->toBeFalse()
        ->and(Gate::forUser($fx['gestor'])->allows('update', $fx['superAdmin']))->toBeFalse()
        ->and(Gate::forUser($fx['gestor'])->allows('update', $usuarioPrivilegiado))->toBeFalse()
        ->and(Gate::forUser($fx['gestor'])->allows('delete', $usuarioPrivilegiado))->toBeFalse()
        ->and(Gate::forUser($fx['gestor'])->allows('delete', $fx['gestor']))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'Super-Admin'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'administrador'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'secretaria-roles'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'profesor'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'solo-ver-usuarios'))->toBeTrue()
        ->and(UsuarioPolicy::canAssignRole($fx['gestor'], 'estudiante'))->toBeTrue();

    // Solo ver usuarios puede listar/ver pero NO crear, editar ni eliminar
    expect(Gate::forUser($fx['soloVer'])->allows('viewAny', Usuario::class))->toBeTrue()
        ->and(Gate::forUser($fx['soloVer'])->allows('view', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['soloVer'])->allows('create', Usuario::class))->toBeFalse()
        ->and(Gate::forUser($fx['soloVer'])->allows('update', $fx['estudiante1']))->toBeFalse()
        ->and(Gate::forUser($fx['soloVer'])->allows('delete', $fx['estudiante1']))->toBeFalse()
        ->and(Gate::forUser($fx['soloVer'])->allows('deleteAny', Usuario::class))->toBeFalse();

    // Profesor sin permisos de usuarios y estudiante son denegados en administracion
    expect(Gate::forUser($fx['profesor'])->allows('viewAny', Usuario::class))->toBeFalse()
        ->and(Gate::forUser($fx['profesor'])->allows('create', Usuario::class))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante1'])->allows('view', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante1'])->allows('view', $fx['estudiante2']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante1'])->allows('delete', $fx['estudiante2']))->toBeFalse();
});

test('DELETE /usuarios/{usuario} y POST /usuarios/bulk-delete verifican UsuarioPolicy, jerarquia y auto-eliminacion', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->deleteJson(route('usuarios.destroy', $fx['estudiante1']))->assertUnauthorized();
    $this->postJson(route('usuarios.bulk-destroy'), ['ids' => [$fx['estudiante1']->id]])->assertUnauthorized();

    // Profesor sin permiso y soloVer -> 403
    $this->actingAs($fx['profesor'])->deleteJson(route('usuarios.destroy', $fx['estudiante1']))->assertForbidden();
    $this->actingAs($fx['soloVer'])->deleteJson(route('usuarios.destroy', $fx['estudiante1']))->assertForbidden();
    $this->actingAs($fx['soloVer'])->postJson(route('usuarios.bulk-destroy'), ['ids' => [$fx['estudiante1']->id]])->assertForbidden();

    // Auto-eliminacion bloqueada incluso para Super-Admin y administrador
    $this->actingAs($fx['superAdmin'])->deleteJson(route('usuarios.destroy', $fx['superAdmin']))->assertForbidden();
    $this->actingAs($fx['admin'])->deleteJson(route('usuarios.destroy', $fx['admin']))->assertForbidden();
    expect(Usuario::find($fx['superAdmin']->id))->not->toBeNull();

    // Jerarquia: gestor no puede eliminar a admin; admin no puede eliminar a Super-Admin
    $this->actingAs($fx['gestor'])->deleteJson(route('usuarios.destroy', $fx['admin']))->assertForbidden();
    $this->actingAs($fx['admin'])->deleteJson(route('usuarios.destroy', $fx['superAdmin']))->assertForbidden();
    expect(Usuario::find($fx['admin']->id))->not->toBeNull()
        ->and(Usuario::find($fx['superAdmin']->id))->not->toBeNull();

    // Bulk destroy: vacio -> 422, >200 -> 422, inexistentes -> 200 count: 0, lote mixto con jerarquia/auto -> 403 atomico
    $this->actingAs($fx['admin'])->postJson(route('usuarios.bulk-destroy'), ['ids' => []])->assertUnprocessable();
    $this->actingAs($fx['admin'])->postJson(route('usuarios.bulk-destroy'), ['ids' => range(1, 201)])->assertUnprocessable();
    $this->actingAs($fx['admin'])->postJson(route('usuarios.bulk-destroy'), ['ids' => [999998, 999999]])
        ->assertOk()
        ->assertJson(['count' => 0]);

    $this->actingAs($fx['admin'])->postJson(route('usuarios.bulk-destroy'), [
        'ids' => [$fx['estudiante1']->id, $fx['superAdmin']->id],
    ])->assertForbidden();
    expect(Usuario::find($fx['estudiante1']->id))->not->toBeNull();

    $this->actingAs($fx['superAdmin'])->postJson(route('usuarios.bulk-destroy'), [
        'ids' => [$fx['estudiante1']->id, $fx['superAdmin']->id],
    ])->assertForbidden();
    expect(Usuario::find($fx['estudiante1']->id))->not->toBeNull();

    // Eliminacion individual por gestor y masiva por admin
    $this->actingAs($fx['gestor'])
        ->deleteJson(route('usuarios.destroy', $fx['estudiante1']))
        ->assertOk();
    expect(Usuario::find($fx['estudiante1']->id))->toBeNull();

    $this->actingAs($fx['admin'])
        ->postJson(route('usuarios.bulk-destroy'), ['ids' => [$fx['estudiante2']->id, $fx['soloVer']->id]])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Usuario::find($fx['estudiante2']->id))->toBeNull()
        ->and(Usuario::find($fx['soloVer']->id))->toBeNull();

    // Inexistente -> 404
    $this->actingAs($fx['superAdmin'])->deleteJson(route('usuarios.destroy', 999999))->assertNotFound();

    // Usuario retirado tambien puede eliminarse por admin (sin caer en 404 por global scope)
    $retirado = Usuario::create([
        'nombre' => 'Retirado',
        'apellido' => 'Test',
        'nuip' => 97000099,
        'correo' => 'usr_retirado@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $retirado->assignRole('estudiante');
    $retirado->retirado = true;
    $retirado->save();
    DB::table('usuario_retirado')->insert([
        'usuario_id' => $retirado->id,
        'motivo_retiro' => 'Traslado',
    ]);

    $this->actingAs($fx['admin'])->deleteJson(route('usuarios.destroy', $retirado->id))->assertOk();
    expect(Usuario::withoutGlobalScope('usuarioRetirado')->find($retirado->id))->toBeNull();
});

test('rutas heredadas generic-delete y bulk-delete mantienen compatibilidad y aplican UsuarioPolicy', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Usuario sin permiso recibe 403 incluso con payload malformado (autorizacion antes de validacion)
    $this->actingAs($fx['profesor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'funcionInvalida',
            'id' => ['no-escalar'],
        ])
        ->assertForbidden();

    $this->actingAs($fx['soloVer'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Usuario',
            'functionName' => 'bulkDelete',
            'ids' => [],
        ])
        ->assertForbidden();

    // Autorizado con id no escalar -> 422; bulk-delete >200 -> 422
    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'destroy',
            'id' => [$fx['estudiante1']->id],
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Usuario',
            'functionName' => 'bulkDelete',
            'ids' => range(1, 201),
        ])
        ->assertUnprocessable();

    // Gestor con solo permisos de usuarios NO puede eliminar Materias via generic-delete
    $this->actingAs($fx['gestor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => 1,
        ])
        ->assertForbidden();

    // generic-delete con functionName=delete: jerarquia -> 403, inexistente -> 404, autorizado -> 200
    $this->actingAs($fx['gestor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'delete',
            'id' => $fx['admin']->id,
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar este recurso']);

    $this->actingAs($fx['gestor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'delete',
            'id' => 999999,
        ])
        ->assertNotFound()
        ->assertJson(['error' => 'Recurso no encontrado']);

    $this->actingAs($fx['gestor'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'delete',
            'id' => $fx['estudiante1']->id,
        ])
        ->assertOk()
        ->assertJson(['success' => 'Eliminado correctamente']);
    expect(Usuario::find($fx['estudiante1']->id))->toBeNull();

    // generic-delete con functionName=destroy: auto-eliminacion -> 403, autorizado -> 200
    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'destroy',
            'id' => $fx['admin']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['admin'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Usuarios',
            'functionName' => 'destroy',
            'id' => $fx['estudiante2']->id,
        ])
        ->assertOk();
    expect(Usuario::find($fx['estudiante2']->id))->toBeNull();

    // bulk-delete heredado: lote mixto con Super-Admin -> 403 atomico; valido -> 200
    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Usuario',
            'functionName' => 'bulkDelete',
            'ids' => [$fx['soloVer']->id, $fx['superAdmin']->id],
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar estos elementos']);
    expect(Usuario::find($fx['soloVer']->id))->not->toBeNull();

    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Usuario',
            'functionName' => 'bulkDelete',
            'ids' => [$fx['soloVer']->id, $fx['profesor']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Usuario::find($fx['soloVer']->id))->toBeNull()
        ->and(Usuario::find($fx['profesor']->id))->toBeNull();
});

test('rutas de listado, DataTables, creacion, edicion e importacion de usuarios verifican UsuarioPolicy', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // edit-user/{userId?} ahora requiere autenticacion (antes estaba expuesta sin middleware)
    $this->get('/edit-user/'.$fx['superAdmin']->id)->assertRedirect(route('login'));
    $this->get('/edit-user')->assertRedirect(route('login'));

    // GET /usuarios y GET /usuarios/data
    $this->actingAs($fx['admin'])
        ->get(route('usuarios'))
        ->assertOk()
        ->assertSee(route('usuarios.bulk-destroy'), false)
        ->assertSee(route('usuarios.destroy', ['usuario' => '__ID__']), false);

    $this->actingAs($fx['soloVer'])
        ->get(route('usuarios'))
        ->assertOk()
        ->assertDontSee(route('usuarios.bulk-destroy'), false);

    $this->actingAs($fx['profesor'])->get(route('usuarios'))->assertForbidden();
    $this->actingAs($fx['profesor'])->getJson(route('user.data'))->assertForbidden();

    // En DataTables, soloVer recibe checkbox y action vacios; admin no recibe Delete sobre si mismo ni sobre Super-Admin
    $soloVerRows = $this->actingAs($fx['soloVer'])->getJson(route('user.data'))->assertOk()->json('data');
    expect($soloVerRows)->not->toBeEmpty()
        ->and($soloVerRows[0]['checkbox'])->toBe('')
        ->and($soloVerRows[0]['action'])->toBe('');

    $adminRows = collect($this->actingAs($fx['admin'])->getJson(route('user.data'))->assertOk()->json('data'))->keyBy('id');
    expect($adminRows[$fx['superAdmin']->id]['checkbox'])->toBe('')
        ->and($adminRows[$fx['superAdmin']->id]['action'])->toBe('')
        ->and($adminRows[$fx['admin']->id]['checkbox'])->toBe('')
        ->and($adminRows[$fx['estudiante1']->id]['checkbox'])->toContain('select-checkbox')
        ->and($adminRows[$fx['estudiante1']->id]['action'])->toContain('/edit-user/'.$fx['estudiante1']->id)
        ->and(array_key_exists('roles', $adminRows[$fx['estudiante1']->id]))->toBeFalse()
        ->and(array_key_exists('permissions', $adminRows[$fx['estudiante1']->id]))->toBeFalse();

    // Profesor con ver usuarios queda acotado a estudiantes en user.data; rol dual administrador+profesor ve a todos
    $profesorConVer = Usuario::create([
        'nombre' => 'Mario',
        'apellido' => 'ProfVer',
        'nuip' => 97000055,
        'correo' => 'usr_profver@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $profesorConVer->assignRole('profesor');
    $profesorConVer->givePermissionTo('ver usuarios');

    $profRows = $this->actingAs($profesorConVer)->getJson(route('user.data'))->assertOk()->json('data');
    expect(collect($profRows)->pluck('role')->unique()->all())->toBe(['estudiante']);

    $dualAdminProf = Usuario::create([
        'nombre' => 'Dual',
        'apellido' => 'AdminProf',
        'nuip' => 97000056,
        'correo' => 'usr_dual@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $dualAdminProf->assignRole(['administrador', 'profesor']);
    $dualRows = $this->actingAs($dualAdminProf)->getJson(route('user.data'))->assertOk()->json('data');
    expect(collect($dualRows)->pluck('id')->all())->toContain($fx['superAdmin']->id, $fx['admin']->id, $fx['estudiante1']->id);

    // create-user, edit-user, retirarUsuario e importaciones/plantilla
    $this->actingAs($fx['admin'])->get(route('create-user'))->assertOk();
    $this->actingAs($fx['gestor'])->get(route('create-user'))->assertOk();
    $this->actingAs($fx['soloVer'])->get(route('create-user'))->assertForbidden();
    $this->actingAs($fx['profesor'])->get(route('create-user'))->assertForbidden();

    $this->actingAs($fx['gestor'])->get('/edit-user/'.$fx['estudiante1']->id)->assertOk();
    $this->actingAs($fx['gestor'])->get('/edit-user/'.$fx['admin']->id)->assertForbidden();
    $this->actingAs($fx['admin'])->get('/edit-user/'.$fx['superAdmin']->id)->assertForbidden();
    $this->actingAs($fx['superAdmin'])->get('/edit-user/'.$fx['admin']->id)->assertOk();
    $this->actingAs($fx['superAdmin'])->get('/edit-user/999999')->assertNotFound();

    // retirarUsuario: bloquea auto-retiro y jerarquia, permite retirar estudiante
    $usuariosController = app(UsuariosController::class);
    $this->actingAs($fx['admin']);
    expect(fn () => $usuariosController->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $fx['admin']->id,
        'motivo_retiro' => 'Auto',
    ])))->toThrow(AuthorizationException::class);

    expect(fn () => $usuariosController->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $fx['superAdmin']->id,
        'motivo_retiro' => 'Jerarquia',
    ])))->toThrow(AuthorizationException::class);

    $this->actingAs($fx['soloVer']);
    expect(fn () => $usuariosController->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $fx['estudiante2']->id,
        'motivo_retiro' => 'Sin permiso',
    ])))->toThrow(AuthorizationException::class);

    $this->actingAs($fx['admin']);
    $retiroResp = $usuariosController->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $fx['estudiante2']->id,
        'motivo_retiro' => 'Traslado voluntario',
    ]));
    expect($retiroResp->getStatusCode())->toBe(302)
        ->and((bool) DB::table('usuarios')->where('id', $fx['estudiante2']->id)->value('retirado'))->toBeTrue()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $fx['estudiante2']->id)->exists())->toBeTrue();

    // Importaciones y plantilla verifican UsuarioPolicy::create
    Storage::fake('local');
    Queue::fake();

    $this->actingAs($fx['admin'])->get(route('users.import.form'))->assertOk();
    $this->actingAs($fx['soloVer'])->get(route('users.import.form'))->assertForbidden();

    foreach (['users.import', 'users.import.teachers', 'users.import.grades', 'users.import.change-password'] as $importRoute) {
        $this->actingAs($fx['soloVer'])->post(route($importRoute), [
            'file' => UploadedFile::fake()->create('data.csv', 2, 'text/csv'),
        ])->assertForbidden();

        $this->actingAs($fx['admin'])->post(route($importRoute), [
            'file' => UploadedFile::fake()->create('data.csv', 2, 'text/csv'),
        ])->assertRedirect(route('usuarios'));
    }

    $this->actingAs($fx['soloVer'])->get(route('users.template'))->assertForbidden();
    $this->actingAs($fx['profesor'])->get(route('users.template'))->assertForbidden();
});

test('UsuarioForm bloquea propiedades Locked, metodos internos, escalada de roles y no expone password_hash', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    // Usuario sin permiso no puede montar formulario
    $this->actingAs($fx['soloVer']);
    Livewire::test(UsuarioForm::class)->assertForbidden();

    // Gestor no puede montar edicion de administrador ni Super-Admin
    $this->actingAs($fx['gestor']);
    Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['admin']->id])->assertForbidden();
    Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['superAdmin']->id])->assertForbidden();

    // usuarioId es Locked y updateUser ya no es invocable desde cliente
    expect(fn () => Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['estudiante1']->id])
        ->set('usuarioId', $fx['admin']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['estudiante1']->id])
        ->call('updateUser'))
        ->toThrow(MethodNotFoundException::class);

    // No expone password_hash al cliente al montar edicion
    $editForm = Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['estudiante1']->id]);
    expect($editForm->get('password'))->toBe('');

    // Escalada de privilegios bloqueada: gestor no puede asignar administrador, Super-Admin ni rol personalizado privilegiado
    Livewire::test(UsuarioForm::class)
        ->set('name', 'Escalada')
        ->set('last_name', 'Intento')
        ->set('nuip', '97009991')
        ->set('email', 'escalada@example.test')
        ->set('password', 'password123')
        ->set('roleSelected', 'administrador')
        ->call('submit')
        ->assertForbidden();

    Livewire::test(UsuarioForm::class)
        ->set('name', 'EscaladaCustom')
        ->set('last_name', 'Intento')
        ->set('nuip', '97009990')
        ->set('email', 'escalada_custom@example.test')
        ->set('password', 'password123')
        ->set('roleSelected', 'secretaria-roles')
        ->call('submit')
        ->assertForbidden();
    expect(Usuario::where('nuip', '97009991')->exists())->toBeFalse()
        ->and(Usuario::where('nuip', '97009990')->exists())->toBeFalse();

    // En modo edicion, manipular roleSelected no modifica roles existentes (preserva roles multiples)
    $dualTarget = Usuario::create([
        'nombre' => 'Multi',
        'apellido' => 'Rol',
        'nuip' => '97009988',
        'correo' => 'multirol@example.test',
        'password_hash' => Hash::make('password123'),
    ]);
    $dualTarget->assignRole(['administrador', 'profesor']);

    $this->actingAs($fx['superAdmin']);
    Livewire::test(UsuarioForm::class, ['usuarioId' => $dualTarget->id])
        ->set('name', 'Multi Editado')
        ->set('roleSelected', 'estudiante')
        ->set('selectedEstado', 'true')
        ->call('submit')
        ->assertHasNoErrors();
    expect($dualTarget->fresh()->getRoleNames()->all())
        ->toEqualCanonicalizing(['administrador', 'profesor']);

    // Auto-retiro bloqueado en UsuarioForm
    $this->actingAs($fx['admin']);
    Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['admin']->id])
        ->set('selectedEstado', 'false')
        ->call('submit')
        ->assertForbidden();
    expect((bool) DB::table('usuarios')->where('id', $fx['admin']->id)->value('retirado'))->toBeFalse()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $fx['admin']->id)->exists())->toBeFalse();

    // Administrador no puede asignar Super-Admin
    Livewire::test(UsuarioForm::class)
        ->set('name', 'EscaladaAdmin')
        ->set('last_name', 'Intento')
        ->set('nuip', '97009992')
        ->set('email', 'escalada_admin@example.test')
        ->set('password', 'password123')
        ->set('roleSelected', 'Super-Admin')
        ->call('submit')
        ->assertForbidden();
    expect(Usuario::where('nuip', '97009992')->exists())->toBeFalse();

    // Gestor crea usuario con rol permitido y actualiza sin cambiar contrasena (incluso tras resetForm)
    $this->actingAs($fx['gestor']);
    Livewire::test(UsuarioForm::class)
        ->set('name', 'Nuevo')
        ->set('last_name', 'SoloVer')
        ->set('nuip', '97009993')
        ->set('email', 'nuevo_ver@example.test')
        ->set('password', 'password123')
        ->set('roleSelected', 'solo-ver-usuarios')
        ->call('submit')
        ->assertHasNoErrors();
    expect(Usuario::where('nuip', '97009993')->exists())->toBeTrue();

    $originalHash = $fx['estudiante1']->password_hash;
    Livewire::test(UsuarioForm::class, ['usuarioId' => $fx['estudiante1']->id])
        ->set('name', 'Temporal')
        ->call('resetForm')
        ->assertSet('name', 'Mateo')
        ->set('name', 'Mateo Editado')
        ->set('selectedEstado', 'true')
        ->call('submit')
        ->assertHasNoErrors();
    $refreshed = $fx['estudiante1']->fresh();
    expect($refreshed->nombre)->toBe('Mateo Editado')
        ->and($refreshed->password_hash)->toBe($originalHash);
});

test('el rol real finanzas gestiona estudiantes y padres con permisos de usuario final pero no roles privilegiados ni profesores', function () {
    setupUsuarioPolicySqliteSchema();
    $fx = seedUsuarioPolicyFixtures();

    $permVerMaterias = Permission::firstOrCreate(['name' => 'ver materias', 'guard_name' => 'web']);
    $permVerNotas = Permission::firstOrCreate(['name' => 'ver notas', 'guard_name' => 'web']);
    $permAdminEstudiantes = Permission::firstOrCreate(['name' => 'administrar estudiantes', 'guard_name' => 'web']);
    $permAdminPagos = Permission::firstOrCreate(['name' => 'administrar pagos', 'guard_name' => 'web']);
    $permAdminFacturacion = Permission::firstOrCreate(['name' => 'administrar facturacion', 'guard_name' => 'web']);

    Role::findByName('estudiante', 'web')->givePermissionTo([$permVerMaterias, $permVerNotas]);
    Role::findByName('padre', 'web')->givePermissionTo($permAdminEstudiantes);

    $finanzasRole = Role::create(['name' => 'finanzas', 'guard_name' => 'web']);
    $finanzasRole->givePermissionTo(['administrar usuarios', $permAdminPagos, $permAdminFacturacion, 'administracion general']);

    $finanzas = Usuario::create([
        'nombre' => 'Sofia',
        'apellido' => 'Finanzas',
        'nuip' => 97000110,
        'correo' => 'finanzas@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $finanzas->assignRole($finanzasRole);

    $otroFinanzas = Usuario::create([
        'nombre' => 'Mario',
        'apellido' => 'Finanzas2',
        'nuip' => 97000111,
        'correo' => 'finanzas2@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $otroFinanzas->assignRole($finanzasRole);

    $padre = Usuario::create([
        'nombre' => 'Pedro',
        'apellido' => 'Padre',
        'nuip' => 97000112,
        'correo' => 'padre@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);
    $padre->assignRole('padre');

    // Finanzas puede crear/asignar/editar/eliminar estudiantes y padres
    expect(UsuarioPolicy::canAssignRole($finanzas, 'estudiante'))->toBeTrue()
        ->and(UsuarioPolicy::canAssignRole($finanzas, 'padre'))->toBeTrue()
        ->and(Gate::forUser($finanzas)->allows('update', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($finanzas)->allows('delete', $fx['estudiante1']))->toBeTrue()
        ->and(Gate::forUser($finanzas)->allows('update', $padre))->toBeTrue()
        ->and(Gate::forUser($finanzas)->allows('delete', $padre))->toBeTrue();

    // Finanzas NO puede asignar ni gestionar profesor, otro finanzas, administrador ni Super-Admin
    expect(UsuarioPolicy::canAssignRole($finanzas, 'profesor'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($finanzas, 'finanzas'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($finanzas, 'administrador'))->toBeFalse()
        ->and(UsuarioPolicy::canAssignRole($finanzas, 'Super-Admin'))->toBeFalse()
        ->and(Gate::forUser($finanzas)->allows('update', $fx['profesor']))->toBeFalse()
        ->and(Gate::forUser($finanzas)->allows('update', $otroFinanzas))->toBeFalse()
        ->and(Gate::forUser($finanzas)->allows('delete', $otroFinanzas))->toBeFalse()
        ->and(Gate::forUser($finanzas)->allows('update', $fx['admin']))->toBeFalse()
        ->and(Gate::forUser($finanzas)->allows('update', $fx['superAdmin']))->toBeFalse();
});
