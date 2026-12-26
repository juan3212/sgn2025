<?php

namespace Tests\Feature;

use App\Http\Middleware\SetDatabaseConnection;
use App\Models\Usuario;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class GestionPagosChangeStateTest extends TestCase
{
    private Usuario $estudiante;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->withoutMiddleware(SetDatabaseConnection::class);

        // Enforce real CSRF verification during these tests (Laravel skips it when runningUnitTests() is true).
        $this->app->bind(ValidateCsrfToken::class, function ($app) {
            return new class($app, $app->make(Encrypter::class)) extends ValidateCsrfToken
            {
                protected function runningUnitTests()
                {
                    return false;
                }
            };
        });

        $this->createTestSchema();
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::firstOrCreate([
            'name' => 'administrar pagos',
            'guard_name' => 'web',
        ]);

        $this->estudiante = $this->createUsuario(20000001);

        DB::table('usuario_estado_pago')->insert([
            'usuario_id' => $this->estudiante->id,
            'estado_pago' => 'no',
        ]);

        DB::table('pago_matricula')->insert([
            'user_id' => $this->estudiante->id,
            'estado_pago' => 'si',
        ]);
    }

    public function test_get_returns_405_method_not_allowed(): void
    {
        $admin = $this->createUsuario(10000001);
        $admin->givePermissionTo('administrar pagos');

        $response = $this->actingAs($admin)
            ->get("/gestion-pagos/change-state/{$this->estudiante->id}/pension");

        $response->assertStatus(405);
    }

    public function test_post_without_csrf_token_returns_419(): void
    {
        $admin = $this->createUsuario(10000002);
        $admin->givePermissionTo('administrar pagos');

        $response = $this->actingAs($admin)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->postJson("/gestion-pagos/change-state/{$this->estudiante->id}/pension");

        $response->assertStatus(419);

        $this->assertDatabaseHas('usuario_estado_pago', [
            'usuario_id' => $this->estudiante->id,
            'estado_pago' => 'no',
        ]);
    }

    public function test_post_without_permission_returns_403(): void
    {
        $user = $this->createUsuario(10000003);

        $response = $this->actingAs($user)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->withHeader('X-CSRF-TOKEN', 'valid-csrf-token')
            ->postJson("/gestion-pagos/change-state/{$this->estudiante->id}/pension");

        $response->assertStatus(403);

        $this->assertDatabaseHas('usuario_estado_pago', [
            'usuario_id' => $this->estudiante->id,
            'estado_pago' => 'no',
        ]);
    }

    public function test_post_authorized_with_valid_csrf_returns_200_and_updates_database(): void
    {
        $admin = $this->createUsuario(10000004);
        $admin->givePermissionTo('administrar pagos');

        $pensionResponse = $this->actingAs($admin)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->withHeader('X-CSRF-TOKEN', 'valid-csrf-token')
            ->postJson("/gestion-pagos/change-state/{$this->estudiante->id}/pension");

        $pensionResponse->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertDatabaseHas('usuario_estado_pago', [
            'usuario_id' => $this->estudiante->id,
            'estado_pago' => 'si',
        ]);

        $matriculaResponse = $this->actingAs($admin)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->withHeader('X-CSRF-TOKEN', 'valid-csrf-token')
            ->postJson("/gestion-pagos/change-state/{$this->estudiante->id}/matricula");

        $matriculaResponse->assertOk()
            ->assertExactJson(['success' => true]);

        $this->assertDatabaseHas('pago_matricula', [
            'user_id' => $this->estudiante->id,
            'estado_pago' => 'no',
        ]);
    }

    public function test_post_with_invalid_tipo_returns_422(): void
    {
        $admin = $this->createUsuario(10000005);
        $admin->givePermissionTo('administrar pagos');

        $response = $this->actingAs($admin)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->withHeader('X-CSRF-TOKEN', 'valid-csrf-token')
            ->postJson("/gestion-pagos/change-state/{$this->estudiante->id}/otro");

        $response->assertStatus(422)
            ->assertJson(['success' => false]);
    }

    public function test_post_for_missing_student_record_returns_404(): void
    {
        $admin = $this->createUsuario(10000006);
        $admin->givePermissionTo('administrar pagos');

        $response = $this->actingAs($admin)
            ->withSession(['_token' => 'valid-csrf-token'])
            ->withHeader('X-CSRF-TOKEN', 'valid-csrf-token')
            ->postJson('/gestion-pagos/change-state/999999/pension');

        $response->assertStatus(404)
            ->assertJson(['success' => false]);
    }

    private function createUsuario(int $nuip): Usuario
    {
        return Usuario::create([
            'nombre' => 'Usuario',
            'apellido' => 'Prueba',
            'nuip' => $nuip,
            'correo' => "usuario_{$nuip}@example.test",
            'password_hash' => 'password',
        ]);
    }

    private function createTestSchema(): void
    {
        Schema::create('usuarios', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('apellido');
            $table->bigInteger('nuip')->unique();
            $table->string('correo')->nullable();
            $table->string('password_hash');
            $table->boolean('retirado')->default(false);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('usuario_retirado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id')->unique();
            $table->string('motivo_retiro');
            $table->timestamps();
        });

        Schema::create('usuario_estado_pago', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->string('estado_pago');
            $table->timestamps();
        });

        Schema::create('pago_matricula', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('estado_pago');
            $table->timestamps();
        });

        $tableNames = config('permission.table_names');
        $columnNames = config('permission.column_names');
        $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';
        $pivotPermission = $columnNames['permission_pivot_key'] ?? 'permission_id';

        Schema::create($tableNames['permissions'], function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });

        Schema::create($tableNames['roles'], function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
            $table->unique(['name', 'guard_name']);
        });

        Schema::create($tableNames['model_has_permissions'], function (Blueprint $table) use ($columnNames, $pivotPermission) {
            $table->unsignedBigInteger($pivotPermission);
            $table->string('model_type');
            $table->unsignedBigInteger($columnNames['model_morph_key']);
            $table->primary([$pivotPermission, $columnNames['model_morph_key'], 'model_type']);
        });

        Schema::create($tableNames['model_has_roles'], function (Blueprint $table) use ($columnNames, $pivotRole) {
            $table->unsignedBigInteger($pivotRole);
            $table->string('model_type');
            $table->unsignedBigInteger($columnNames['model_morph_key']);
            $table->primary([$pivotRole, $columnNames['model_morph_key'], 'model_type']);
        });

        Schema::create($tableNames['role_has_permissions'], function (Blueprint $table) use ($pivotPermission, $pivotRole) {
            $table->unsignedBigInteger($pivotPermission);
            $table->unsignedBigInteger($pivotRole);
            $table->primary([$pivotPermission, $pivotRole]);
        });
    }
}
