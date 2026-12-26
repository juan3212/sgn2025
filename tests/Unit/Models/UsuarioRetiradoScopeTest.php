<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\UsuariosController;
use App\Livewire\Forms\LoginForm;
use App\Livewire\Forms\UsuarioForm;
use App\Models\Usuario;
use App\Models\UsuarioRetirado;
use App\Services\CheckRoleRestrictionService;
use App\Services\PaymentService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupB5SqliteSchema(): void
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

function b5CrearUsuario(string $nombre, int $nuip, bool $retirado = false, string $password = 'secret123'): Usuario
{
    $usuario = Usuario::create([
        'nombre' => $nombre,
        'apellido' => 'Prueba',
        'nuip' => $nuip,
        'correo' => "b5_{$nuip}@example.test",
        'password_hash' => Hash::make($password),
    ]);

    if ($retirado) {
        $usuario->retirado = true;
        $usuario->save();
    }

    return $usuario;
}

test('la migracion de retirado es reversible, idempotente, crea indice y hace backfill sin duplicar', function () {
    setupB5SqliteSchema();

    // 1. Verificar columna e indice creados por la migracion
    expect(Schema::hasColumn('usuarios', 'retirado'))->toBeTrue();

    $indexes = collect(DB::select("PRAGMA index_list('usuarios')"))->pluck('name')->all();
    expect($indexes)->toContain('usuarios_retirado_index');

    // 2. Preparar tres estados: retirado solo por columna, retirado con fila previa en usuario_retirado, y activo
    $soloColumna = b5CrearUsuario('SoloColumna', 98000001, true);
    $conRegistroPrevio = b5CrearUsuario('ConRegistro', 98000002, true);
    DB::table('usuario_retirado')->insert([
        'usuario_id' => $conRegistroPrevio->id,
        'motivo_retiro' => 'Traslado previo',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $activo = b5CrearUsuario('Activo', 98000003, false);

    // 3. Ejecutar down(): respalda soloColumna, conserva registro existente sin duplicar y elimina indice + columna
    $migration = require database_path('migrations/2026_12_26_053407_add_retirado_column_to_usuarios_table.php');
    $migration->down();

    expect(Schema::hasColumn('usuarios', 'retirado'))->toBeFalse()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $soloColumna->id)->count())->toBe(1)
        ->and(DB::table('usuario_retirado')->where('usuario_id', $conRegistroPrevio->id)->count())->toBe(1)
        ->and(DB::table('usuario_retirado')->where('usuario_id', $conRegistroPrevio->id)->value('motivo_retiro'))->toBe('Traslado previo')
        ->and(DB::table('usuario_retirado')->where('usuario_id', $activo->id)->exists())->toBeFalse();

    $indexesAfterDown = collect(DB::select("PRAGMA index_list('usuarios')"))->pluck('name')->all();
    expect($indexesAfterDown)->not->toContain('usuarios_retirado_index');

    // 4. Re-ejecutar down() es idempotente cuando la columna ya no existe
    $migration->down();
    expect(Schema::hasColumn('usuarios', 'retirado'))->toBeFalse();

    // 5. Ejecutar up() nuevamente: recrea columna + indice y hace backfill en lotes para ambos retirados
    $migration->up();

    expect(Schema::hasColumn('usuarios', 'retirado'))->toBeTrue()
        ->and((bool) DB::table('usuarios')->where('id', $soloColumna->id)->value('retirado'))->toBeTrue()
        ->and((bool) DB::table('usuarios')->where('id', $conRegistroPrevio->id)->value('retirado'))->toBeTrue()
        ->and((bool) DB::table('usuarios')->where('id', $activo->id)->value('retirado'))->toBeFalse();

    $indexesAfterUp = collect(DB::select("PRAGMA index_list('usuarios')"))->pluck('name')->all();
    expect($indexesAfterUp)->toContain('usuarios_retirado_index');

    // 6. Re-ejecutar up() es idempotente
    $migration->up();
    expect(Schema::hasColumn('usuarios', 'retirado'))->toBeTrue();
});

test('el scope usuarioRetirado filtra por columna calificada sin consultar usuario_retirado y protege mass assignment', function () {
    setupB5SqliteSchema();

    // Proteccion de mass-assignment: retirado no debe ser fillable
    $creadoConFlag = Usuario::create([
        'nombre' => 'Masivo',
        'apellido' => 'Seguro',
        'nuip' => 98000010,
        'correo' => 'b5_98000010@example.test',
        'password_hash' => Hash::make('secret123'),
        'retirado' => true,
    ]);
    expect($creadoConFlag->fresh()->retirado)->toBeFalse();

    $activo = b5CrearUsuario('Activo', 98000011, false);
    $retirado = b5CrearUsuario('Retirado', 98000012, true);

    DB::flushQueryLog();
    DB::enableQueryLog();
    $activos = Usuario::orderBy('id')->get();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($activos->pluck('id')->all())->toBe([$creadoConFlag->id, $activo->id])
        ->and($queries)->toHaveCount(1)
        ->and(strtolower($queries[0]['query']))->not->toContain('usuario_retirado')
        ->and(strtolower($queries[0]['query']))->toContain('retirado');

    // Consulta con JOIN contra una tabla que tambien tiene columna 'retirado' no debe producir ambiguedad SQL
    Schema::create('tmp_estado_externo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('usuario_id');
        $table->boolean('retirado')->default(false);
    });
    DB::table('tmp_estado_externo')->insert([
        ['usuario_id' => $activo->id, 'retirado' => true],
        ['usuario_id' => $retirado->id, 'retirado' => false],
    ]);

    $conJoin = Usuario::select('usuarios.id')
        ->join('tmp_estado_externo', 'tmp_estado_externo.usuario_id', '=', 'usuarios.id')
        ->get();

    expect($conJoin->pluck('id')->all())->toBe([$activo->id]);

    $todos = Usuario::withoutGlobalScope('usuarioRetirado')->orderBy('id')->get();
    expect($todos->pluck('id')->all())->toBe([$creadoConFlag->id, $activo->id, $retirado->id]);
});

test('retirarUsuario, UsuarioForm y UsuarioRetirado mantienen sincronizada la columna retirado y usuario_retirado', function () {
    setupB5SqliteSchema();

    $permAdmin = Permission::create(['name' => 'administrar usuarios', 'guard_name' => 'web']);
    $adminRole = Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    $adminRole->givePermissionTo($permAdmin);
    Role::create(['name' => 'estudiante', 'guard_name' => 'web']);

    $admin = b5CrearUsuario('Admin', 98000021);
    $admin->assignRole('administrador');

    $estudiante = b5CrearUsuario('Estudiante', 98000022);
    $estudiante->assignRole('estudiante');

    $this->actingAs($admin);

    // Retirar via UsuariosController::retirarUsuario
    $controller = app(UsuariosController::class);
    $resp = $controller->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $estudiante->id,
        'motivo_retiro' => 'Cambio de ciudad',
    ]));

    expect($resp->getStatusCode())->toBe(302)
        ->and(Usuario::find($estudiante->id))->toBeNull()
        ->and(Usuario::withoutGlobalScope('usuarioRetirado')->find($estudiante->id)?->retirado)->toBeTrue()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $estudiante->id)->value('motivo_retiro'))->toBe('Cambio de ciudad');

    // Idempotente sobre usuario ya retirado (usa withoutGlobalScope justificadamente)
    $controller->retirarUsuario(Request::create('/retirar', 'POST', [
        'usuario_id' => $estudiante->id,
        'motivo_retiro' => 'Motivo actualizado',
    ]));
    expect(DB::table('usuario_retirado')->where('usuario_id', $estudiante->id)->value('motivo_retiro'))->toBe('Motivo actualizado');

    // Editar datos en UsuarioForm manteniendo retirado conserva el motivo_retiro existente
    Livewire::test(UsuarioForm::class, ['usuarioId' => $estudiante->id])
        ->assertSet('estado', true)
        ->assertSet('selectedEstado', 'false')
        ->set('name', 'Estudiante Editado')
        ->call('submit')
        ->assertHasNoErrors();
    expect(DB::table('usuario_retirado')->where('usuario_id', $estudiante->id)->value('motivo_retiro'))->toBe('Motivo actualizado');

    // Reactivar y volver a retirar desde UsuarioForm
    Livewire::test(UsuarioForm::class, ['usuarioId' => $estudiante->id])
        ->set('selectedEstado', 'true')
        ->call('submit')
        ->assertHasNoErrors();

    expect(Usuario::find($estudiante->id))->not->toBeNull()
        ->and(Usuario::find($estudiante->id)?->retirado)->toBeFalse()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $estudiante->id)->exists())->toBeFalse();

    Livewire::test(UsuarioForm::class, ['usuarioId' => $estudiante->id])
        ->assertSet('estado', false)
        ->assertSet('selectedEstado', 'true')
        ->set('selectedEstado', 'false')
        ->call('submit')
        ->assertHasNoErrors();

    expect(Usuario::find($estudiante->id))->toBeNull()
        ->and(Usuario::withoutGlobalScope('usuarioRetirado')->find($estudiante->id)?->retirado)->toBeTrue()
        ->and(DB::table('usuario_retirado')->where('usuario_id', $estudiante->id)->exists())->toBeTrue();

    // Escrituras directas via modelo UsuarioRetirado mantienen sincronizada la columna usuarios.retirado
    $otro = b5CrearUsuario('Otro', 98000023);
    $registro = UsuarioRetirado::create([
        'usuario_id' => $otro->id,
        'motivo_retiro' => 'Escritura directa',
    ]);
    expect(Usuario::find($otro->id))->toBeNull()
        ->and(Usuario::withoutGlobalScope('usuarioRetirado')->find($otro->id)?->retirado)->toBeTrue();

    $registro->delete();
    expect(Usuario::find($otro->id))->not->toBeNull()
        ->and(Usuario::find($otro->id)?->retirado)->toBeFalse();

    // Si existieran filas duplicadas en usuario_retirado (BD sin indice UNIQUE), eliminar una no reactiva al usuario
    Schema::table('usuario_retirado', function (Blueprint $table) {
        $table->dropUnique('usuario_retirado_usuario_id_unique');
    });

    $dup1 = UsuarioRetirado::create([
        'usuario_id' => $otro->id,
        'motivo_retiro' => 'Registro 1',
    ]);
    $dup2 = UsuarioRetirado::create([
        'usuario_id' => $otro->id,
        'motivo_retiro' => 'Registro 2',
    ]);

    $dup1->delete();
    expect(Usuario::withoutGlobalScope('usuarioRetirado')->find($otro->id)?->retirado)->toBeTrue();

    $dup2->delete();
    expect(Usuario::find($otro->id)?->retirado)->toBeFalse();
});

test('LoginForm autentica usuarios activos y rechaza retirados (incluso bloqueados) sin usar withoutGlobalScope', function () {
    setupB5SqliteSchema();

    $role = Role::create(['name' => 'estudiante', 'guard_name' => 'web']);

    $activo = b5CrearUsuario('Activo', 98000030, false, 'secret-pass');
    $activo->assignRole($role);

    $retiradoBloqueado = b5CrearUsuario('Retirado', 98000031, true, 'secret-pass');
    $retiradoBloqueado->assignRole($role);
    DB::table('usuario_bloqueado')->insert([
        'usuario_id' => $retiradoBloqueado->id,
        'servicio' => 'bloqueo_prueba',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $paymentService = Mockery::mock(PaymentService::class);
    $paymentService->shouldReceive('canAccess')->once()->andReturn(true);

    $restrictionService = Mockery::mock(CheckRoleRestrictionService::class);
    $restrictionService->shouldReceive('isRoleBlocked')->once()->with($role->id)->andReturn(false);

    // 1. Usuario activo se autentica correctamente
    $formActivo = new LoginForm(new class extends \Livewire\Component {}, 'form');
    $formActivo->nuip = (string) $activo->nuip;
    $formActivo->password = 'secret-pass';
    $formActivo->authenticate($paymentService, $restrictionService);

    $this->assertAuthenticatedAs($activo);
    expect(session('school_year'))->toBe(date('Y'));

    auth()->logout();

    // 2. Usuario retirado (aunque tenga bloqueo) falla con auth.failed sin revelar estado de bloqueo ni cargar relaciones
    $formRetirado = new LoginForm(new class extends \Livewire\Component {}, 'form');
    $formRetirado->nuip = (string) $retiradoBloqueado->nuip;
    $formRetirado->password = 'secret-pass';

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $formRetirado->authenticate($paymentService, $restrictionService);
        $this->fail('Se esperaba ValidationException para usuario retirado.');
    } catch (ValidationException $e) {
        expect($e->errors()['form.nuip'] ?? [])->toBe([trans('auth.failed')]);
    } finally {
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
    }

    $this->assertGuest();

    // Solo debe ejecutar la consulta filtrada por retirado = 0 sobre usuarios (sin eager loads ni Auth::attempt)
    expect($queries)->toHaveCount(1)
        ->and(strtolower($queries[0]['query']))->toContain('retirado');
});
