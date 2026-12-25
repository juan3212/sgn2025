<?php

namespace Tests\Feature;

use App\Http\Controllers\ActividadesController;
use App\Http\Controllers\CompetenciasController;
use App\Http\Controllers\MateriasController;
use App\Http\Controllers\Matriculas\MostrarContratosController;
use App\Http\Controllers\Notas\ComentariosController;
use App\Http\Controllers\UsuariosController;
use App\Http\Middleware\SetDatabaseConnection;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuthPermisosRoutesTest extends TestCase
{
    private Usuario $estudiante;

    private Usuario $otroEstudiante;

    private Usuario $padre;

    private Usuario $finanzas;

    private Usuario $profesorTitular;

    private Usuario $profesorAjeno;

    private Usuario $adminGeneral;

    private Usuario $superAdmin;

    private int $materiaId;

    private int $actividadId;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cache.default', 'array');
        config()->set('session.driver', 'array');
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $this->withoutMiddleware(SetDatabaseConnection::class);

        $this->createTestSchema();
        $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'ver materias',
            'ver notas',
            'administrar usuarios',
            'ver usuarios',
            'administrar roles',
            'administrar permisos',
            'administrar grados',
            'administrar grupos',
            'administrar actividades',
            'administrar notas',
            'administrar estudiantes',
            'administrar competencias',
            'administrar materias',
            'administrar periodos',
            'administrar pagos',
            'administrar facturacion',
            'administracion general',
        ] as $permissionName) {
            Permission::firstOrCreate([
                'name' => $permissionName,
                'guard_name' => 'web',
            ]);
        }

        $this->estudiante = $this->createUsuarioWithRole(100001, 'estudiante', ['ver materias', 'ver notas']);
        $this->otroEstudiante = $this->createUsuarioWithRole(100002, 'estudiante', ['ver materias', 'ver notas']);
        $this->padre = $this->createUsuarioWithRole(100003, 'padre', ['administrar estudiantes']);
        $this->finanzas = $this->createUsuarioWithRole(100004, 'finanzas', ['administrar usuarios', 'administrar pagos', 'administrar facturacion']);
        $this->profesorTitular = $this->createUsuarioWithRole(100005, 'profesor', [
            'administrar materias',
            'administrar competencias',
            'administrar actividades',
            'administrar notas',
            'ver usuarios',
        ]);
        $this->profesorAjeno = $this->createUsuarioWithRole(100006, 'profesor', [
            'administrar materias',
            'administrar competencias',
            'administrar actividades',
            'administrar notas',
            'ver usuarios',
        ]);
        $this->adminGeneral = $this->createUsuarioWithRole(100007, 'administrador', ['administracion general']);
        $this->superAdmin = $this->createUsuarioWithRole(100008, 'Super-Admin', []);

        DB::table('grados')->insert(['id' => 1, 'grado' => 'Primero']);
        DB::table('grupos')->insert(['id' => 1, 'grupo' => 'A']);
        DB::table('base_materia')->insert(['id' => 1, 'nombre_materia' => 'MATH']);
        DB::table('usuario_grado')->insert([
            'usuario_id' => $this->estudiante->id,
            'grado_id' => 1,
            'grupo_id' => 1,
        ]);

        $this->materiaId = DB::table('materias')->insertGetId([
            'materia_id' => 1,
            'profesor_id' => $this->profesorTitular->id,
            'grado_id' => 1,
            'grupo_id' => 1,
            'intensidad_horaria' => 4,
        ]);

        DB::table('periodos')->insert([
            'id' => 1,
            'periodo' => 1,
            'fecha_inicio' => now()->subDays(10)->toDateString(),
            'fecha_fin' => now()->addDays(10)->toDateString(),
        ]);

        DB::table('competencias')->insert([
            'id' => 1,
            'nombre' => 'Comp 1',
            'descripcion' => 'Desc',
            'periodo_id' => 1,
            'profesor_id' => $this->profesorTitular->id,
            'porcentaje' => 100,
        ]);

        DB::table('tipo_notas')->insert([
            'id' => 1,
            'tipo' => 'Taller',
            'porcentaje' => 100,
        ]);

        $this->actividadId = DB::table('actividades')->insertGetId([
            'nombre' => 'Act 1',
            'descripcion' => 'Desc act',
            'materia_id' => $this->materiaId,
            'competencia_id' => 1,
            'periodo_id' => 1,
            'tipo_nota' => 1,
            'tipo_nota_id' => 1,
            'porcentaje' => 100,
        ]);
    }

    public function test_guest_is_redirected_to_login_on_all_protected_routes(): void
    {
        $routes = [
            '/edit-user/1',
            "/documentos/ver/contrato/{$this->estudiante->id}",
            '/usuarios',
            '/usuarios/data',
            '/materias/data',
            '/competencias/data',
            '/notas-estudiantes',
            "/calificaciones/{$this->materiaId}/1",
            "/notas/{$this->actividadId}",
            "/notas-actividades/{$this->materiaId}/1",
            '/tabla-notas',
            '/periodos/data',
            '/prueba',
            "/tabla-prueba/{$this->materiaId}/1/1",
            '/gestion-roles/data',
            '/gestion-permisos/data',
            '/gestion-permisos',
            '/gestion-pagos/data',
            '/informes',
            '/informes/generarInforme',
            '/informes/exportar',
            '/informes/facturacion-electronica',
            '/informes/facturacion-electronica/export',
            '/informes/facturacion-electronica/data',
            "/certificados/{$this->estudiante->id}",
        ];

        foreach ($routes as $uri) {
            $response = $this->get($uri);
            $response->assertRedirect('/login');
        }
    }

    public function test_edit_user_and_usuarios_data_permissions(): void
    {
        $this->actingAs($this->estudiante)->get('/edit-user/1')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/edit-user/1')->assertStatus(403);
        $this->actingAs($this->padre)->get('/edit-user/1')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/edit-user/1')->assertOk();
        $this->actingAs($this->superAdmin)->get('/edit-user/1')->assertOk();

        $this->actingAs($this->estudiante)->get('/usuarios')->assertStatus(403);
        $this->actingAs($this->padre)->get('/usuarios')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/usuarios')->assertOk();
        $this->actingAs($this->finanzas)->get('/usuarios')->assertOk();

        $this->actingAs($this->estudiante)->get('/usuarios/data')->assertStatus(403);
        $this->actingAs($this->padre)->get('/usuarios/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/usuarios/data')->assertOk();
        $this->actingAs($this->finanzas)->get('/usuarios/data')->assertOk();
        $this->actingAs($this->superAdmin)->get('/usuarios/data')->assertOk();

        // Profesor con solo 'ver usuarios' no puede exportar Excel completo
        $this->actingAs($this->profesorTitular)->get('/usuarios/data?action=export')->assertStatus(403);
    }

    public function test_materias_data_and_competencias_data_permissions(): void
    {
        $this->actingAs($this->padre)->get('/materias/data')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/materias/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/materias/data')->assertOk();
        $this->actingAs($this->superAdmin)->get('/materias/data')->assertOk();

        // Estudiante que pasa PaymentStatus (sin registro en usuario_estado_pago) y posee 'ver materias'/'ver notas' recibe 200
        $this->actingAs($this->estudiante)->get('/materias/data')->assertOk();

        // Estudiante que pasa PaymentStatus pero SIN permisos de materias/notas recibe 403
        $estudianteSinPermisos = Usuario::create([
            'nombre' => 'Sin',
            'apellido' => 'Permisos',
            'nuip' => 100099,
            'correo' => 'sin_permisos_100099@example.test',
            'password_hash' => 'password',
        ]);
        $rolSinPermisos = Role::firstOrCreate(['name' => 'estudiante-sin-permisos', 'guard_name' => 'web']);
        $estudianteSinPermisos->assignRole($rolSinPermisos);
        $this->actingAs($estudianteSinPermisos)->get('/materias/data')->assertStatus(403);

        $this->actingAs($this->estudiante)->get('/competencias/data')->assertStatus(403);
        $this->actingAs($this->padre)->get('/competencias/data')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/competencias/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/competencias/data')->assertOk();
        $this->actingAs($this->superAdmin)->get('/competencias/data')->assertOk();
    }

    public function test_informes_and_certificados_permissions(): void
    {
        // Facturación electrónica (Route::view con string válido + permission:administrar facturacion)
        $this->actingAs($this->estudiante)->get('/informes/facturacion-electronica/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/informes/facturacion-electronica/data')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/informes/facturacion-electronica/data')->assertOk();
        $this->actingAs($this->superAdmin)->get('/informes/facturacion-electronica/data')->assertOk();

        $this->actingAs($this->estudiante)->get('/informes/facturacion-electronica')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/informes/facturacion-electronica')->assertStatus(403);
        $this->actingAs($this->estudiante)->get('/informes/facturacion-electronica/export')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/informes/facturacion-electronica/export')->assertStatus(403);

        // Informes académicos + aislamiento por profesor_id (3 materias reprobadas para tipoInforme 'reprobados')
        DB::table('base_materia')->insert([
            ['id' => 2, 'nombre_materia' => 'SCIENCE'],
            ['id' => 3, 'nombre_materia' => 'ENGLISH'],
        ]);
        $materia2Id = DB::table('materias')->insertGetId([
            'materia_id' => 2,
            'profesor_id' => $this->profesorTitular->id,
            'grado_id' => 1,
            'grupo_id' => 1,
            'intensidad_horaria' => 4,
        ]);
        $materia3Id = DB::table('materias')->insertGetId([
            'materia_id' => 3,
            'profesor_id' => $this->profesorTitular->id,
            'grado_id' => 1,
            'grupo_id' => 1,
            'intensidad_horaria' => 4,
        ]);
        DB::table('notas_finales_materias')->insert([
            ['estudiante_id' => $this->estudiante->id, 'materia_id' => $this->materiaId, 'periodo_id' => 1, 'nota_final' => 3.0],
            ['estudiante_id' => $this->estudiante->id, 'materia_id' => $materia2Id, 'periodo_id' => 1, 'nota_final' => 3.5],
            ['estudiante_id' => $this->estudiante->id, 'materia_id' => $materia3Id, 'periodo_id' => 1, 'nota_final' => 4.0],
        ]);

        $this->actingAs($this->estudiante)->get('/informes')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/informes')->assertStatus(403);
        $this->actingAs($this->estudiante)->get('/informes/generarInforme')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/informes/generarInforme')->assertStatus(403);
        $this->actingAs($this->estudiante)->get('/informes/exportar')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/informes/exportar')->assertStatus(403);

        // Profesor titular ve los reprobados de sus materias; profesor ajeno recibe lista vacía
        $titularInforme = $this->actingAs($this->profesorTitular)->get('/informes/generarInforme/1/1');
        $titularInforme->assertOk();
        $this->assertCount(1, $titularInforme->json());
        $this->assertSame('MATH', $titularInforme->json('0.materias.0.materia'));

        $ajenoInforme = $this->actingAs($this->profesorAjeno)->get('/informes/generarInforme/1/1');
        $ajenoInforme->assertOk();
        $this->assertSame([], $ajenoInforme->json());

        // Administrador general ve el informe institucional
        $adminInforme = $this->actingAs($this->adminGeneral)->get('/informes/generarInforme/1/1');
        $adminInforme->assertOk();
        $this->assertCount(1, $adminInforme->json());

        // Certificados (negativos y positivos)
        $this->actingAs($this->estudiante)->get("/certificados/{$this->estudiante->id}")->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get("/certificados/{$this->estudiante->id}")->assertStatus(403);
        $this->actingAs($this->finanzas)->get("/certificados/{$this->estudiante->id}")->assertStatus(403);
        $this->actingAs($this->padre)->get("/certificados/{$this->estudiante->id}")->assertStatus(403);

        $this->actingAs($this->adminGeneral)
            ->withSession(['school_year' => date('Y')])
            ->get("/certificados/{$this->estudiante->id}")
            ->assertOk();
        $this->assertTrue($this->superAdmin->can('administracion general'));
    }

    public function test_admin_datatables_prueba_and_periodos_permissions(): void
    {
        // gestion-roles/data y gestion-permisos/data
        $this->actingAs($this->estudiante)->get('/gestion-roles/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/gestion-roles/data')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/gestion-roles/data')->assertStatus(403);
        $this->actingAs($this->superAdmin)->get('/gestion-roles/data')->assertOk();

        $this->actingAs($this->estudiante)->get('/gestion-permisos/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/gestion-permisos/data')->assertStatus(403);
        $this->actingAs($this->superAdmin)->get('/gestion-permisos/data')->assertOk();

        $permManager = $this->createUsuarioWithRole(100009, 'gestor-permisos', ['administrar permisos']);
        $this->actingAs($permManager)->get('/gestion-permisos/data')->assertOk();

        // gestion-pagos/data
        $this->actingAs($this->estudiante)->get('/gestion-pagos/data')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/gestion-pagos/data')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/gestion-pagos/data')->assertOk();
        $this->actingAs($this->superAdmin)->get('/gestion-pagos/data')->assertOk();

        // periodos/data exige 'administrar periodos', no 'administrar usuarios'
        $this->actingAs($this->finanzas)->get('/periodos/data')->assertStatus(403);
        $periodManager = $this->createUsuarioWithRole(100010, 'gestor-periodos', ['administrar periodos']);
        $this->actingAs($periodManager)->get('/periodos/data')->assertOk();

        // prueba restringida a Super-Admin
        $this->actingAs($this->estudiante)->get('/prueba')->assertStatus(403);
        $this->actingAs($this->profesorTitular)->get('/prueba')->assertStatus(403);
        $this->actingAs($this->finanzas)->get('/prueba')->assertStatus(403);
    }

    public function test_grade_routes_require_administrar_notas_and_subject_ownership(): void
    {
        // Estudiante bloqueado en todas las rutas docentes de notas
        $this->actingAs($this->estudiante)->get("/notas-estudiantes?materia={$this->materiaId}&periodo=1")->assertStatus(403);
        $this->actingAs($this->estudiante)->get("/calificaciones/{$this->materiaId}/1")->assertStatus(403);
        $this->actingAs($this->estudiante)->get("/notas/{$this->actividadId}")->assertStatus(403);
        $this->actingAs($this->estudiante)->get("/notas-actividades/{$this->materiaId}/1")->assertStatus(403);
        $this->actingAs($this->estudiante)->get("/tabla-notas?actividad_id={$this->actividadId}")->assertStatus(403);

        // Profesor ajeno a la materia recibe 403
        $this->actingAs($this->profesorAjeno)->get("/notas-estudiantes?materia={$this->materiaId}&periodo=1")->assertStatus(403);
        $this->actingAs($this->profesorAjeno)->get("/calificaciones/{$this->materiaId}/1")->assertStatus(403);
        $this->actingAs($this->profesorAjeno)->get("/notas/{$this->actividadId}")->assertStatus(403);
        $this->actingAs($this->profesorAjeno)->get("/notas-actividades/{$this->materiaId}/1")->assertStatus(403);
        $this->actingAs($this->profesorAjeno)->get("/tabla-notas?actividad_id={$this->actividadId}")->assertStatus(403);

        // Profesor titular pasa autorización en lectura
        $this->actingAs($this->profesorTitular)->get("/notas/{$this->actividadId}")->assertOk();
        $this->actingAs($this->profesorTitular)->get("/tabla-notas?actividad_id={$this->actividadId}")->assertOk();
        $this->actingAs($this->superAdmin)->get("/notas/{$this->actividadId}")->assertOk();

        // Escritura POST /notas/save: profesor ajeno bloqueado (403), titular permitido (200)
        $this->actingAs($this->profesorAjeno)
            ->postJson('/notas/save', [
                'actividad_id' => $this->actividadId,
                'notas' => [
                    ['id' => $this->estudiante->id, 'valor' => 9.5],
                ],
            ])
            ->assertStatus(403);

        $this->assertDatabaseMissing('notas', [
            'estudiante_id' => $this->estudiante->id,
            'actividad_id' => $this->actividadId,
        ]);

        $this->actingAs($this->profesorTitular)
            ->postJson('/notas/save', [
                'actividad_id' => $this->actividadId,
                'notas' => [
                    ['id' => $this->estudiante->id, 'valor' => 8.5],
                ],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('notas', [
            'estudiante_id' => $this->estudiante->id,
            'actividad_id' => $this->actividadId,
            'valor' => 8.5,
        ]);

        // Escritura POST /notas/saveNotasActividades: profesor ajeno bloqueado (403), titular permitido (200)
        $this->actingAs($this->profesorAjeno)
            ->postJson('/notas/saveNotasActividades', [
                'notas' => [
                    [
                        'estudiante_id' => $this->estudiante->id,
                        'actividad_id' => $this->actividadId,
                        'valor' => 1.0,
                        'observacion' => 'No autorizado',
                    ],
                ],
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorTitular)
            ->postJson('/notas/saveNotasActividades', [
                'notas' => [
                    [
                        'estudiante_id' => $this->estudiante->id,
                        'actividad_id' => $this->actividadId,
                        'valor' => 9.0,
                        'observacion' => 'Buen trabajo',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('notas', [
            'estudiante_id' => $this->estudiante->id,
            'actividad_id' => $this->actividadId,
            'valor' => 9.0,
        ]);

        // Escritura POST /notas/saveComentarios: profesor ajeno (403), titular (200), null user (401)
        $this->actingAs($this->profesorAjeno)
            ->postJson('/notas/saveComentarios', [
                'comentarios' => [
                    [
                        'estudiante_id' => $this->estudiante->id,
                        'periodo_id' => 1,
                        'comentario' => 'No autorizado',
                    ],
                ],
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorTitular)
            ->postJson('/notas/saveComentarios', [
                'comentarios' => [
                    [
                        'estudiante_id' => $this->estudiante->id,
                        'periodo_id' => 1,
                        'comentario' => 'Excelente desempeño',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('comentarios_estudiante_periodo', [
            'estudiante_id' => $this->estudiante->id,
            'periodo_id' => 1,
            'comentario' => 'Excelente desempeño',
        ]);

        Auth::logout();
        $comentariosCtrl = new ComentariosController;
        try {
            $comentariosCtrl->saveComentarios(Request::create('/notas/saveComentarios', 'POST'));
            $this->fail('Se esperaba HttpException 401 cuando Auth::user() es null en ComentariosController');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        }
    }

    public function test_delete_controller_enforces_per_resource_permissions(): void
    {
        // Profesor con 'administrar materias' NO puede eliminar Usuarios ni Roles
        $this->actingAs($this->profesorTitular)
            ->postJson('/generic-delete', [
                'controller' => 'Usuarios',
                'functionName' => 'delete',
                'id' => $this->estudiante->id,
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorTitular)
            ->postJson('/generic-delete', [
                'controller' => 'RolesyPermisos',
                'functionName' => 'deleteRole',
                'id' => 1,
                'isService' => true,
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorTitular)
            ->postJson('/bulk-delete', [
                'model' => 'Usuario',
                'functionName' => 'delete',
                'ids' => [$this->estudiante->id],
            ])
            ->assertStatus(403);

        // Profesor ajeno NO puede eliminar Materia, Actividad ni Competencia de otro profesor
        $this->actingAs($this->profesorAjeno)
            ->postJson('/generic-delete', [
                'controller' => 'Materias',
                'functionName' => 'delete',
                'id' => $this->materiaId,
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorAjeno)
            ->postJson('/generic-delete', [
                'controller' => 'Actividades',
                'functionName' => 'delete',
                'id' => $this->actividadId,
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorAjeno)
            ->postJson('/generic-delete', [
                'controller' => 'Competencias',
                'functionName' => 'delete',
                'id' => 1,
            ])
            ->assertStatus(403);

        $this->actingAs($this->profesorAjeno)
            ->postJson('/bulk-delete', [
                'model' => 'Actividad',
                'functionName' => 'delete',
                'ids' => [$this->actividadId],
            ])
            ->assertStatus(403);

        $this->assertDatabaseHas('actividades', ['id' => $this->actividadId]);

        // Caso positivo: profesor titular SÍ puede eliminar su propia actividad vía generic-delete y bulk-delete
        $otraActividadId = DB::table('actividades')->insertGetId([
            'nombre' => 'Act propia 2',
            'descripcion' => 'Desc',
            'materia_id' => $this->materiaId,
            'competencia_id' => 1,
            'periodo_id' => 1,
            'tipo_nota' => 1,
            'tipo_nota_id' => 1,
            'porcentaje' => 100,
        ]);

        $this->actingAs($this->profesorTitular)
            ->postJson('/generic-delete', [
                'controller' => 'Actividades',
                'functionName' => 'delete',
                'id' => $otraActividadId,
            ])
            ->assertOk();

        $this->assertDatabaseMissing('actividades', ['id' => $otraActividadId]);

        $bulkActividadId = DB::table('actividades')->insertGetId([
            'nombre' => 'Act propia bulk',
            'descripcion' => 'Desc',
            'materia_id' => $this->materiaId,
            'competencia_id' => 1,
            'periodo_id' => 1,
            'tipo_nota' => 1,
            'tipo_nota_id' => 1,
            'porcentaje' => 100,
        ]);

        $this->actingAs($this->profesorTitular)
            ->postJson('/bulk-delete', [
                'model' => 'Actividad',
                'functionName' => 'delete',
                'ids' => [$bulkActividadId],
            ])
            ->assertOk()
            ->assertJson(['count' => 1]);

        $this->assertDatabaseMissing('actividades', ['id' => $bulkActividadId]);
    }

    public function test_documentos_ver_blocks_idor_non_numeric_id_and_null_user(): void
    {
        // ID no numérico rechazado por whereNumber
        $this->actingAs($this->superAdmin)
            ->get('/documentos/ver/contrato/no-numerico')
            ->assertStatus(404);

        // Estudiante no puede ver contrato de otro estudiante
        $this->actingAs($this->estudiante)
            ->get("/documentos/ver/contrato/{$this->otroEstudiante->id}")
            ->assertStatus(404);

        // Invocación directa sin usuario autenticado aborta 401
        Auth::logout();
        $controller = new MostrarContratosController;
        try {
            $controller->mostrar('contrato', $this->estudiante->id);
            $this->fail('Se esperaba HttpException 401 cuando Auth::user() es null');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        }
    }

    public function test_controllers_handle_null_auth_user_safely_without_constructor_crash(): void
    {
        Auth::logout();

        $materias = app()->make(MateriasController::class);
        $usuarios = app()->make(UsuariosController::class);
        $competencias = app()->make(CompetenciasController::class);
        $actividades = app()->make(ActividadesController::class);

        foreach ([
            fn () => $materias->getUserData(),
            fn () => $usuarios->userData(Request::create('/usuarios/data', 'GET')),
            fn () => $competencias->getUserData(),
            fn () => $actividades->getUserData(),
        ] as $call) {
            try {
                $call();
                $this->fail('Se esperaba HttpException 401 cuando Auth::user() es null');
            } catch (HttpException $e) {
                $this->assertSame(401, $e->getStatusCode());
            }
        }
    }

    public function test_matricula_uses_role_whitelist_against_idor(): void
    {
        DB::table('usuario_estado_pago')->insert([
            'usuario_id' => $this->padre->id,
            'estado_pago' => 'no',
        ]);
        DB::table('pago_matricula')->insert([
            'user_id' => $this->padre->id,
            'estado_pago' => 'si',
        ]);

        // Un padre (no administrador/Super-Admin) intentando abrir matrícula de otro ID es forzado a su propio ID
        $this->actingAs($this->padre);
        request()->setUserResolver(fn () => Auth::user());
        $route = app('router')->getRoutes()->getByName('matricula');
        $view = ($route->getAction('uses'))($this->otroEstudiante->id);
        $this->assertSame($this->padre->id, $view->getData()['estudianteId']);

        // Un Super-Admin sí puede abrir el estudianteId solicitado
        $this->actingAs($this->superAdmin);
        request()->setUserResolver(fn () => Auth::user());
        $adminView = ($route->getAction('uses'))($this->otroEstudiante->id);
        $this->assertSame($this->otroEstudiante->id, $adminView->getData()['estudianteId']);
    }

    private function createUsuarioWithRole(int $nuip, string $roleName, array $permissions): Usuario
    {
        $usuario = Usuario::create([
            'nombre' => ucfirst($roleName),
            'apellido' => 'Test',
            'nuip' => $nuip,
            'correo' => "{$roleName}_{$nuip}@example.test",
            'password_hash' => 'password',
        ]);

        $role = Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => 'web',
        ]);

        if (! empty($permissions)) {
            $role->syncPermissions($permissions);
        }

        $usuario->assignRole($role);

        return $usuario;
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

        Schema::create('grados', function (Blueprint $table) {
            $table->id();
            $table->string('grado');
            $table->timestamps();
        });

        Schema::create('grupos', function (Blueprint $table) {
            $table->id();
            $table->string('grupo');
            $table->timestamps();
        });

        Schema::create('usuario_grado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('grado_id');
            $table->unsignedBigInteger('grupo_id');
            $table->timestamps();
        });

        Schema::create('base_materia', function (Blueprint $table) {
            $table->id();
            $table->string('nombre_materia');
            $table->timestamps();
        });

        Schema::create('materias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('profesor_id');
            $table->unsignedBigInteger('grado_id');
            $table->unsignedBigInteger('grupo_id');
            $table->integer('intensidad_horaria')->default(2);
            $table->timestamps();
        });

        Schema::create('periodos', function (Blueprint $table) {
            $table->id();
            $table->integer('periodo');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->timestamps();
        });

        Schema::create('competencias', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->unsignedBigInteger('periodo_id');
            $table->unsignedBigInteger('profesor_id');
            $table->integer('porcentaje')->default(100);
            $table->timestamps();
        });

        Schema::create('materia_has_competencia', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->timestamps();
        });

        Schema::create('tipo_notas', function (Blueprint $table) {
            $table->id();
            $table->string('tipo');
            $table->float('porcentaje')->default(100);
            $table->timestamps();
        });

        Schema::create('actividades', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->unsignedBigInteger('tipo_nota')->default(1);
            $table->unsignedBigInteger('tipo_nota_id')->default(1);
            $table->float('porcentaje')->default(100);
            $table->timestamps();
        });

        Schema::create('notas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('actividad_id');
            $table->float('valor')->default(0);
            $table->text('observacion')->nullable();
            $table->timestamps();
        });

        Schema::create('notas_finales_competencias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->float('nota_final')->default(0);
            $table->timestamps();
        });

        Schema::create('notas_finales_materias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->float('nota_final')->default(0);
            $table->timestamps();
        });

        Schema::create('notas_recuperaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->float('nota_final')->default(0);
            $table->timestamps();
        });

        Schema::create('comentarios_estudiante_periodo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('periodo_id');
            $table->text('comentario');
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
