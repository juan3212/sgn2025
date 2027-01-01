<?php

namespace Tests\Unit\Services;

use App\Http\Controllers\ActividadesController;
use App\Livewire\Pages\Profesores\MateriasCompetencias;
use App\Models\Materia;
use App\Models\Usuario;
use App\Services\MostrarNotasService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProfesorModulo1EstabilidadTest extends TestCase
{
    protected function tearDown(): void
    {
        Auth::logout();
        parent::tearDown();
    }

    private function setupSqliteSchema(): void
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
            $table->integer('porcentaje')->default(0);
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

        $schema->create('notas_finales_competencias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->decimal('nota_final', 8, 2)->default(0);
            $table->timestamps();
        });

        $schema->create('notas_finales_materias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->decimal('nota_final', 8, 2)->default(0);
            $table->timestamps();
        });

        $schema->create('tipos_notas', function (Blueprint $table) {
            $table->id();
            $table->string('tipo');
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

        $schema->create('usuario_grado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('grado_id');
            $table->unsignedBigInteger('grupo_id');
            $table->timestamps();
        });
    }

    public function test_mostrar_notas_service_no_lanza_error_con_porcentaje_cero_ni_sin_periodo_activo(): void
    {
        $this->setupSqliteSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('roles')->insert([
            ['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web'],
        ]);
        DB::table('usuarios')->insert([
            'id' => 10,
            'nombre' => 'Estudiante',
            'apellido' => 'Prueba',
            'nuip' => '12345678',
            'correo' => 'est@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => 2,
            'model_type' => Usuario::class,
            'model_id' => 10,
        ]);

        $this->actingAs(Usuario::findOrFail(10));

        // 1. Tabla periodos completamente vacía -> calcularPeriodo() = null, mostrarNotasMateria() = 0 (sin 500)
        $service = new MostrarNotasService;
        $this->assertNull($service->calcularPeriodo());
        $this->assertSame(0, $service->mostrarNotasMateria(10, 1));
        $this->assertSame(0, $service->mostrarNotasMateria(10, 1, null, false));

        // 2. Periodos fuera de fecha actual -> fallback al último periodo por fecha_fin DESC
        DB::table('periodos')->insert([
            ['id' => 1, 'periodo' => 'P1', 'fecha_inicio' => '2020-01-01', 'fecha_fin' => '2020-03-31'],
            ['id' => 2, 'periodo' => 'P2', 'fecha_inicio' => '2020-04-01', 'fecha_fin' => '2020-06-30'],
        ]);
        $this->assertSame(2, $service->calcularPeriodo());

        // 3. Competencia con porcentaje = 0 -> retorna 0 sin DivisionByZeroError
        DB::table('base_materia')->insert(['id' => 1, 'nombre_materia' => 'Mat']);
        DB::table('grados')->insert(['id' => 1, 'grado' => '10']);
        DB::table('grupos')->insert(['id' => 1, 'grupo' => 'A']);
        DB::table('materias')->insert(['id' => 1, 'materia_id' => 1, 'grado_id' => 1, 'grupo_id' => 1]);
        DB::table('competencias')->insert([
            'id' => 1,
            'nombre' => 'Comp Cero',
            'porcentaje' => 0,
            'periodo_id' => 2,
        ]);
        DB::table('notas_finales_competencias')->insert([
            'estudiante_id' => 10,
            'materia_id' => 1,
            'competencia_id' => 1,
            'nota_final' => 3.50,
        ]);

        $this->assertSame(0, $service->mostrarNotasCompetencia(10, 1, 1));
    }

    public function test_materias_competencias_sin_periodo_activo_usa_fallback_sin_error_500(): void
    {
        $this->setupSqliteSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
        ]);
        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'administrar competencias', 'guard_name' => 'web'],
        ]);
        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 1],
        ]);
        DB::table('usuarios')->insert([
            'id' => 1,
            'nombre' => 'Prof',
            'apellido' => 'Test',
            'nuip' => '99887766',
            'correo' => 'prof@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => 1,
            'model_type' => Usuario::class,
            'model_id' => 1,
        ]);
        DB::table('base_materia')->insert(['id' => 1, 'nombre_materia' => 'Historia']);
        DB::table('grados')->insert(['id' => 1, 'grado' => '9']);
        DB::table('grupos')->insert(['id' => 1, 'grupo' => 'B']);
        DB::table('materias')->insert(['id' => 5, 'materia_id' => 1, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1]);

        $this->actingAs(Usuario::findOrFail(1));
        $materia = Materia::findOrFail(5);

        // 1. Sin ningún periodo en BD -> no lanza 500, periodoSelected es null
        $componentSinPeriodos = Livewire::test(MateriasCompetencias::class, ['materia' => $materia]);
        $this->assertNull($componentSinPeriodos->get('periodoSelected'));

        // 2. Con periodos vencidos (currentPeriod() === null) -> fallback al último periodo
        DB::table('periodos')->insert([
            ['id' => 10, 'periodo' => 'P1', 'fecha_inicio' => '2021-01-01', 'fecha_fin' => '2021-03-31'],
            ['id' => 20, 'periodo' => 'P2', 'fecha_inicio' => '2021-04-01', 'fecha_fin' => '2021-06-30'],
        ]);

        $componentFallback = Livewire::test(MateriasCompetencias::class, ['materia' => $materia]);
        $this->assertSame(20, $componentFallback->get('periodoSelected'));
    }

    public function test_actividades_controller_data_filtra_por_periodo_id_sin_mezclar_periodos(): void
    {
        $this->setupSqliteSchema();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
        ]);
        DB::table('permissions')->insert([
            ['id' => 1, 'name' => 'administrar actividades', 'guard_name' => 'web'],
        ]);
        DB::table('role_has_permissions')->insert([
            ['permission_id' => 1, 'role_id' => 1],
        ]);
        DB::table('usuarios')->insert([
            'id' => 1,
            'nombre' => 'Prof',
            'apellido' => 'Filtro',
            'nuip' => '55443322',
            'correo' => 'proffiltro@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
        DB::table('model_has_roles')->insert([
            'role_id' => 1,
            'model_type' => Usuario::class,
            'model_id' => 1,
        ]);
        DB::table('base_materia')->insert(['id' => 1, 'nombre_materia' => 'Fisica']);
        DB::table('grados')->insert(['id' => 1, 'grado' => '11']);
        DB::table('grupos')->insert(['id' => 1, 'grupo' => 'A']);
        DB::table('periodos')->insert([
            ['id' => 1, 'periodo' => 'Periodo 1', 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-03-31'],
            ['id' => 2, 'periodo' => 'Periodo 2', 'fecha_inicio' => '2026-04-01', 'fecha_fin' => '2026-06-30'],
        ]);
        DB::table('tipos_notas')->insert(['id' => 1, 'tipo' => 'Taller']);
        DB::table('materias')->insert([
            'id' => 10,
            'materia_id' => 1,
            'grado_id' => 1,
            'grupo_id' => 1,
            'profesor_id' => 1,
        ]);
        DB::table('competencias')->insert([
            'id' => 100,
            'nombre' => 'Comp Fisica',
            'porcentaje' => 50,
            'periodo_id' => 1,
            'profesor_id' => 1,
        ]);
        DB::table('actividades')->insert([
            [
                'id' => 1001,
                'nombre' => 'Actividad Periodo 1',
                'descripcion' => 'Solo P1',
                'tipo_nota' => 1,
                'materia_id' => 10,
                'competencia_id' => 100,
                'periodo_id' => 1,
            ],
            [
                'id' => 1002,
                'nombre' => 'Actividad Periodo 2',
                'descripcion' => 'Solo P2',
                'tipo_nota' => 1,
                'materia_id' => 10,
                'competencia_id' => 100,
                'periodo_id' => 2,
            ],
        ]);

        $this->actingAs(Usuario::findOrFail(1));

        $controller = new ActividadesController;
        $responseP1 = $controller->data(10, 1, 100);
        $this->assertSame(200, $responseP1->getStatusCode());

        $payloadP1 = $responseP1->getData(true);
        $idsP1 = array_column($payloadP1['data'], 'id');
        $this->assertSame([1001], $idsP1);

        $responseP2 = $controller->data(10, 2, 100);
        $this->assertSame(200, $responseP2->getStatusCode());

        $payloadP2 = $responseP2->getData(true);
        $idsP2 = array_column($payloadP2['data'], 'id');
        $this->assertSame([1002], $idsP2);
    }
}
