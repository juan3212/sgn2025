<?php

/*
|--------------------------------------------------------------------------
| Autorizacion de rutas sensibles (post-revision A/B)
|--------------------------------------------------------------------------
|
| Garantiza que informes, facturacion, certificados, datos de pagos,
| planillas de notas, matricula y contratos no sean accesibles por invitados
| ni por usuarios autenticados sin el permiso/rol correspondiente, y que las
| rutas autorizadas devuelvan 200 OK (sin errores 500 enmascarados).
|
*/

use App\Http\Controllers\administrador\certificadosController;
use App\Http\Controllers\administrador\GestionPagosController;
use App\Http\Controllers\administrador\informesController;
use App\Livewire\Matriculas\Components\InfoBasicaUsuario;
use App\Livewire\Matriculas\Components\InfoContacto;
use App\Livewire\Matriculas\Components\ListaServicios;
use App\Livewire\Matriculas\FormularioMatricula;
use App\Livewire\Pages\Administrador\InformeMaterias;
use App\Models\Usuario;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Crea un usuario con un rol y permisos opcionales. */
function rutaUsuario(?string $rol = null, array $permisos = []): Usuario
{
    static $seq = 1;
    $nuip = 960000000000 + ($seq++) * 1000 + random_int(1, 999);

    $usuario = Usuario::create([
        'nombre' => 'Test',
        'apellido' => 'Rutas',
        'nuip' => $nuip,
        'correo' => "rutas_{$nuip}@example.test",
        'password_hash' => 'secret-password',
    ]);

    if ($rol !== null) {
        $usuario->assignRole(Role::firstOrCreate(['name' => $rol, 'guard_name' => 'web']));
    }

    foreach ($permisos as $permiso) {
        $usuario->givePermissionTo(Permission::firstOrCreate(['name' => $permiso, 'guard_name' => 'web']));
    }

    return $usuario->fresh();
}

/**
 * Crea fixtures mínimos de grado, grupo, período, estudiante matriculado,
 * base_materia, materia, competencia y actividad para verificar respuestas 200 OK reales.
 *
 * @return array{gradoId: int, grupoId: int, periodoId: int, estudiante: Usuario, materiaId: int, competenciaId: int, actividadId: int}
 */
function crearFixturesAcademicosMinimos(): array
{
    $gradoId = DB::table('grados')->insertGetId([
        'grado' => 'Primero',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $grupoId = DB::table('grupos')->insertGetId([
        'grupo' => 'A',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'Periodo 1',
        'fecha_inicio' => now()->subMonth()->toDateString(),
        'fecha_fin' => now()->addMonth()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $profesor = rutaUsuario('profesor', [
        'administrar materias',
        'administrar notas',
        'administrar actividades',
        'administrar competencias',
    ]);
    $estudiante = rutaUsuario('estudiante', ['ver materias', 'ver notas']);

    DB::table('usuario_grado')->insert([
        'usuario_id' => $estudiante->id,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $baseMateriaId = DB::table('base_materia')->insertGetId([
        'nombre_materia' => 'MATH',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $materiaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMateriaId,
        'grado_id' => $gradoId,
        'grupo_id' => $grupoId,
        'intensidad_horaria' => 4,
        'profesor_id' => $profesor->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tipoNotaId = DB::table('tipos_notas')->insertGetId([
        'tipo' => 'Cognitivo',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $competenciaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp 1',
        'descripcion' => 'Descripcion comp 1',
        'porcentaje' => 100,
        'profesor_id' => $profesor->id,
        'periodo_id' => $periodoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('materia_has_competencia')->insert([
        'materia_id' => $materiaId,
        'competencia_id' => $competenciaId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $actividadId = DB::table('actividades')->insertGetId([
        'nombre' => 'Actividad 1',
        'descripcion' => 'Desc act 1',
        'tipo_nota' => $tipoNotaId,
        'competencia_id' => $competenciaId,
        'materia_id' => $materiaId,
        'periodo_id' => $periodoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return compact('gradoId', 'grupoId', 'periodoId', 'profesor', 'estudiante', 'materiaId', 'competenciaId', 'actividadId');
}

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * [uri, permiso que habilita la ruta]
 * Las rutas de exportacion solo se prueban para el rechazo (no se ejecuta la exportacion).
 */
dataset('rutas_protegidas', [
    'informes' => ['/informes', 'administrar materias'],
    'informes generar' => ['/informes/generarInforme', 'administrar materias'],
    'informes exportar' => ['/informes/exportar', 'administrar materias'],
    'facturacion' => ['/informes/facturacion-electronica', 'administrar facturacion'],
    'facturacion data' => ['/informes/facturacion-electronica/data', 'administrar facturacion'],
    'facturacion export' => ['/informes/facturacion-electronica/export', 'administrar facturacion'],
    'certificados' => ['/certificados/1', 'administrar materias'],
    'gestion pagos data' => ['/gestion-pagos/data', 'administrar pagos'],
    'notas estudiantes' => ['/notas-estudiantes', 'administrar notas'],
    'calificaciones' => ['/calificaciones/1/1', 'administrar notas'],
    'notas actividad' => ['/notas/1', 'administrar notas'],
    'notas actividades' => ['/notas-actividades/1/1', 'administrar notas'],
    'tabla notas' => ['/tabla-notas', 'administrar notas'],
]);

test('invitados son redirigidos al login en rutas sensibles', function (string $uri, string $permiso) {
    $this->get($uri)->assertRedirect(route('login'));
})->with('rutas_protegidas');

test('un estudiante autenticado recibe 403 en rutas sensibles', function (string $uri, string $permiso) {
    $estudiante = rutaUsuario('estudiante', ['ver materias', 'ver notas']);

    $this->actingAs($estudiante)->get($uri)->assertForbidden();
})->with('rutas_protegidas');

test('un padre autenticado recibe 403 en rutas sensibles', function (string $uri, string $permiso) {
    $padre = rutaUsuario('padre', ['administrar estudiantes']);

    $this->actingAs($padre)->get($uri)->assertForbidden();
})->with('rutas_protegidas');

test('con el permiso correcto y fixtures validos todas las rutas sensibles responden 200 OK', function () {
    $fx = crearFixturesAcademicosMinimos();

    $usuarioInformes = rutaUsuario('personal-informes', ['administrar materias']);
    $this->actingAs($usuarioInformes)->get('/informes')->assertOk();
    $this->actingAs($usuarioInformes)->get('/informes/generarInforme')->assertOk();
    $this->actingAs($usuarioInformes)->get('/certificados/'.$fx['estudiante']->id)->assertOk();

    $usuarioFacturacion = rutaUsuario('personal-facturacion', ['administrar facturacion']);
    $this->actingAs($usuarioFacturacion)->get('/informes/facturacion-electronica')->assertOk();
    $this->actingAs($usuarioFacturacion)->get('/informes/facturacion-electronica/data')->assertOk();

    $usuarioPagos = rutaUsuario('personal-pagos', ['administrar pagos']);
    $this->actingAs($usuarioPagos)->get('/gestion-pagos/data')->assertOk();

    $this->actingAs($fx['profesor'])->get('/notas-estudiantes?materia='.$fx['materiaId'].'&periodo='.$fx['periodoId'])->assertOk();
    $this->actingAs($fx['profesor'])->get('/calificaciones/'.$fx['materiaId'].'/'.$fx['periodoId'])->assertOk();
    $this->actingAs($fx['profesor'])->get('/notas/'.$fx['actividadId'])->assertOk();
    $this->actingAs($fx['profesor'])->get('/notas-actividades/'.$fx['materiaId'].'/'.$fx['competenciaId'])->assertOk();
    $this->actingAs($fx['profesor'])->get('/tabla-notas?actividad_id='.$fx['actividadId'])->assertOk();
});

test('el rol administrador accede con 200 OK a informes y facturacion y recibe 403 en gestion-pagos/data sin permiso', function () {
    $admin = rutaUsuario('administrador');

    $this->actingAs($admin)->get('/informes')->assertOk();
    $this->actingAs($admin)->get('/informes/facturacion-electronica/data')->assertOk();
    $this->actingAs($admin)->get('/gestion-pagos/data')->assertForbidden();
});

test('Super-Admin accede con 200 OK a rutas sensibles', function () {
    $superAdmin = rutaUsuario('Super-Admin');

    $this->actingAs($superAdmin)->get('/informes')->assertOk();
    $this->actingAs($superAdmin)->get('/informes/facturacion-electronica/data')->assertOk();
    $this->actingAs($superAdmin)->get('/gestion-pagos/data')->assertOk();
});

test('matriz real de permisos para finanzas y profesor se cumple exactamente', function () {
    $fx = crearFixturesAcademicosMinimos();

    $finanzas = rutaUsuario('finanzas', [
        'administrar usuarios',
        'administrar pagos',
        'administrar facturacion',
        'administracion general',
    ]);
    $profesor = rutaUsuario('profesor', [
        'administrar grados',
        'administrar grupos',
        'administrar actividades',
        'administrar notas',
        'administrar competencias',
        'administrar materias',
    ]);

    // Finanzas: permitido en admin general, pagos, facturacion, matricula y contratos; bloqueado en informes academicos y certificados
    $this->actingAs($finanzas)->get('/dashboard-administrador')->assertOk();
    $this->actingAs($finanzas)->get('/gestion-pagos')->assertOk();
    $this->actingAs($finanzas)->get('/gestion-pagos/data')->assertOk();
    $this->actingAs($finanzas)->get('/informes/facturacion-electronica/data')->assertOk();
    $this->actingAs($finanzas)->get('/matricula/'.$fx['estudiante']->id)->assertOk();
    $this->actingAs($finanzas)->get('/documentos/ver/contrato/'.$fx['estudiante']->id)->assertOk();
    $this->actingAs($finanzas)->get('/informes')->assertForbidden();
    $this->actingAs($finanzas)->get('/certificados/'.$fx['estudiante']->id)->assertForbidden();

    // Profesor: permitido en informes academicos y certificados; bloqueado en facturacion, pagos y change-year
    $this->actingAs($profesor)->get('/informes')->assertOk();
    $this->actingAs($profesor)->get('/certificados/'.$fx['estudiante']->id)->assertOk();
    $this->actingAs($profesor)->get('/informes/facturacion-electronica/data')->assertForbidden();
    $this->actingAs($profesor)->get('/gestion-pagos/data')->assertForbidden();
    $this->actingAs($profesor)->post('/change-year/2025')->assertForbidden();
});

test('documentos/ver exige autenticacion (antes devolvia 500 a invitados)', function () {
    $this->get('/documentos/ver/contrato/1')->assertRedirect(route('login'));
});

test('documentos/ver rechaza a un estudiante que consulta documentos de otro', function () {
    $estudiante = rutaUsuario('estudiante', ['ver materias']);

    $this->actingAs($estudiante)
        ->get('/documentos/ver/contrato/'.($estudiante->id + 999))
        ->assertNotFound();
});

test('el home redirige a invitados al login', function () {
    $this->get('/')->assertRedirect(route('login'));
});

test('change-year exige POST, token CSRF (419), formato de anio y permiso administracion general', function () {
    $finanzas = rutaUsuario('finanzas', ['administracion general']);
    $estudiante = rutaUsuario('estudiante', ['ver materias']);

    $this->actingAs($finanzas)->get('/change-year/2025')->assertStatus(405);
    $this->actingAs($estudiante)->post('/change-year/2025')->assertForbidden();
    $this->actingAs($finanzas)->post('/change-year/abc')->assertNotFound();

    // Forzar verificacion real de CSRF para confirmar 419 sin token
    $this->app->bind(ValidateCsrfToken::class, function ($app) {
        return new class($app, $app->make(Encrypter::class)) extends ValidateCsrfToken
        {
            protected function runningUnitTests()
            {
                return false;
            }
        };
    });

    $this->actingAs($finanzas)
        ->withSession(['_token' => 'csrf-change-year-test'])
        ->post('/change-year/2025')
        ->assertStatus(419);

    $this->actingAs($finanzas)
        ->withSession(['_token' => 'csrf-change-year-test'])
        ->from('/dashboard')
        ->post('/change-year/2025', ['_token' => 'csrf-change-year-test'])
        ->assertRedirect('/dashboard')
        ->assertSessionHas('school_year', 2025);
});

test('matricula resuelve hijo vinculado para padre desde /matricula o /matricula/{padreId} y bloquea ajenos', function () {
    $padre = rutaUsuario('padre', ['administrar estudiantes']);
    $padreSinHijos = rutaUsuario('padre', ['administrar estudiantes']);
    $hijo = rutaUsuario('estudiante', ['ver materias']);
    $ajeno = rutaUsuario('estudiante', ['ver materias']);

    DB::table('usuario_has_child')->insert([
        'parent_id' => $padre->id,
        'child_id' => $hijo->id,
        'parentesco' => 'Padre',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($padre)->get('/matricula/'.$ajeno->id)->assertForbidden();
    $this->actingAs($padreSinHijos)->get('/matricula')->assertForbidden();
    $this->actingAs($padreSinHijos)->get('/matricula/'.$padreSinHijos->id)->assertForbidden();

    $this->actingAs($padre)->get('/matricula')->assertOk();
    $this->actingAs($padre)->get('/matricula/'.$padre->id)->assertOk();
    $this->actingAs($padre)->get('/matricula/'.$hijo->id)->assertOk();

    DB::table('pago_matricula')->insert([
        'user_id' => $hijo->id,
        'estado_pago' => 'si',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Estudiante que intenta consultar otro ID siempre ve su propia matricula
    $this->actingAs($hijo)
        ->get('/matricula/'.$ajeno->id)
        ->assertOk()
        ->assertViewHas('estudianteId', $hijo->id);
});

test('componentes Livewire de matricula bloquean manipulacion IDOR y propiedades Locked', function () {
    $estudiante = rutaUsuario('estudiante', ['ver materias']);
    $victima = rutaUsuario('estudiante', ['ver materias']);

    $contactoVictimaId = DB::table('usuario_contacto')->insertGetId([
        'usuario_id' => $victima->id,
        'telefono' => '3001112222',
        'email' => 'victima@example.test',
        'direccion' => 'Calle Victima 123',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($estudiante);

    // No se puede montar matricula de un tercero
    Livewire::test(FormularioMatricula::class, ['estudianteId' => $victima->id])->assertForbidden();
    Livewire::test(InfoBasicaUsuario::class, ['estudianteId' => $victima->id])->assertForbidden();
    Livewire::test(InfoContacto::class, ['estudianteId' => $victima->id])->assertForbidden();
    Livewire::test(ListaServicios::class, ['usuarioId' => $victima->id])->assertForbidden();

    // Propiedades estudianteId / usuarioId son #[Locked]
    expect(fn () => Livewire::test(FormularioMatricula::class, ['estudianteId' => $estudiante->id])
        ->set('estudianteId', $victima->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(InfoBasicaUsuario::class, ['estudianteId' => $estudiante->id])
        ->set('estudianteId', $victima->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(ListaServicios::class, ['usuarioId' => $estudiante->id])
        ->set('usuarioId', $victima->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // InfoContacto::getContacto no es invocable desde cliente (evita IDOR de lectura de PII)
    expect(fn () => Livewire::test(InfoContacto::class, ['estudianteId' => $estudiante->id])
        ->call('getContacto', $victima->id))
        ->toThrow(MethodNotFoundException::class);

    expect(fn () => Livewire::test(InfoContacto::class, ['estudianteId' => $estudiante->id])
        ->set('tipoUsuario', 'acudiente'))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // InfoContacto::deleteContacto no borra registros de otros usuarios
    Livewire::test(InfoContacto::class, ['estudianteId' => $estudiante->id])
        ->call('deleteContacto', $contactoVictimaId);

    expect(DB::table('usuario_contacto')->where('id', $contactoVictimaId)->exists())->toBeTrue();
});

test('documentos/ver permite padre vinculado y rechaza tipo invalido o padre no vinculado', function () {
    $fx = crearFixturesAcademicosMinimos();
    $padre = rutaUsuario('padre', ['administrar estudiantes']);
    $ajeno = rutaUsuario('estudiante', ['ver materias']);

    DB::table('usuario_has_child')->insert([
        'parent_id' => $padre->id,
        'child_id' => $fx['estudiante']->id,
        'parentesco' => 'Padre',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($padre)->get('/documentos/ver/contrato/'.$ajeno->id)->assertNotFound();
    $this->actingAs($padre)->get('/documentos/ver/invalido/'.$fx['estudiante']->id)->assertNotFound();
    $this->actingAs($padre)->get('/documentos/ver/contrato/'.$fx['estudiante']->id)->assertOk();
});

test('controladores y Livewire sensibles aplican autorizacion defensiva directa', function () {
    $estudiante = rutaUsuario('estudiante', ['ver materias']);
    $this->actingAs($estudiante);

    $informes = new informesController;
    expect(fn () => $informes->generarInforme())->toThrow(HttpException::class);
    expect(fn () => $informes->informeFacturacionElectronica())->toThrow(HttpException::class);
    expect(fn () => $informes->exportarFacturacion())->toThrow(HttpException::class);

    $pagos = new GestionPagosController;
    expect(fn () => $pagos->data())->toThrow(HttpException::class);
    expect(fn () => $pagos->cambiarEstadoPago(1, 'pension'))->toThrow(HttpException::class);

    $certificados = new certificadosController;
    expect(fn () => $certificados->render(1))->toThrow(HttpException::class);

    Livewire::test(InformeMaterias::class)->assertForbidden();
});

test('certificados devuelve 404 si el estudiante no existe o no tiene grado asignado (nunca 500)', function () {
    $admin = rutaUsuario('administrador');
    $sinGrado = rutaUsuario('estudiante', ['ver materias']);

    $this->actingAs($admin)->get('/certificados/999999')->assertNotFound();
    $this->actingAs($admin)->get('/certificados/'.$sinGrado->id)->assertNotFound();
});
