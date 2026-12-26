<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\CompetenciasServiceController;
use App\Http\Middleware\SetDatabaseConnection;
use App\Livewire\Forms\CompetenciasForm;
use App\Livewire\Pages\Edit\Competencias as EditCompetencias;
use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Usuario;
use App\Policies\CompetenciaPolicy;
use Illuminate\Auth\Access\AuthorizationException;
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

function setupCompetenciaPolicySqliteSchema(): void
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

function seedCompetenciaPolicyFixtures(): array
{
    $permAdminCompetencias = Permission::create(['name' => 'administrar competencias', 'guard_name' => 'web']);
    $permAdminMaterias = Permission::create(['name' => 'administrar materias', 'guard_name' => 'web']);
    $permAdminActividades = Permission::create(['name' => 'administrar actividades', 'guard_name' => 'web']);
    $permVerMaterias = Permission::create(['name' => 'ver materias', 'guard_name' => 'web']);
    $permVerNotas = Permission::create(['name' => 'ver notas', 'guard_name' => 'web']);
    $permAdminEstudiantes = Permission::create(['name' => 'administrar estudiantes', 'guard_name' => 'web']);

    Role::create(['name' => 'Super-Admin', 'guard_name' => 'web']);
    Role::create(['name' => 'administrador', 'guard_name' => 'web']);
    Role::create(['name' => 'Administrador', 'guard_name' => 'web']);

    $profesorRole = Role::create(['name' => 'profesor', 'guard_name' => 'web']);
    $profesorRole->givePermissionTo([$permAdminCompetencias, $permAdminMaterias, $permAdminActividades]);

    $soloCompetenciasRole = Role::create(['name' => 'solo-competencias', 'guard_name' => 'web']);
    $soloCompetenciasRole->givePermissionTo($permAdminCompetencias);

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

    $superAdmin = Usuario::create([
        'nombre' => 'Super',
        'apellido' => 'Admin',
        'nuip' => 96000001,
        'correo' => 'comp_superadmin@example.test',
        'password_hash' => 'secret',
    ]);
    $superAdmin->assignRole('Super-Admin');

    $admin = Usuario::create([
        'nombre' => 'Ana',
        'apellido' => 'Admin',
        'nuip' => 96000002,
        'correo' => 'comp_admin@example.test',
        'password_hash' => 'secret',
    ]);
    $admin->assignRole('administrador');

    $profesorA = Usuario::create([
        'nombre' => 'Carlos',
        'apellido' => 'DocenteA',
        'nuip' => 96000003,
        'correo' => 'comp_profa@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorA->assignRole('profesor');

    $profesorB = Usuario::create([
        'nombre' => 'Lucia',
        'apellido' => 'DocenteB',
        'nuip' => 96000004,
        'correo' => 'comp_profb@example.test',
        'password_hash' => 'secret',
    ]);
    $profesorB->assignRole('profesor');

    $docenteSoloComp = Usuario::create([
        'nombre' => 'Diego',
        'apellido' => 'SoloComp',
        'nuip' => 96000005,
        'correo' => 'comp_solo@example.test',
        'password_hash' => 'secret',
    ]);
    $docenteSoloComp->assignRole('solo-competencias');

    $estudiante = Usuario::create([
        'nombre' => 'Mateo',
        'apellido' => 'Estudiante',
        'nuip' => 96000006,
        'correo' => 'comp_estudiante@example.test',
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
        'nuip' => 96000007,
        'correo' => 'comp_padre@example.test',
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

    $materiaSoloComp = Materia::create([
        'materia_id' => $baseLenId,
        'grado_id' => $grado2Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 2,
        'profesor_id' => $docenteSoloComp->id,
    ]);

    $competenciaA1 = Competencia::create([
        'nombre' => 'C1',
        'descripcion' => 'Competencia A1',
        'porcentaje' => 40,
        'periodo_id' => $periodoId,
        'profesor_id' => $profesorA->id,
    ]);
    $competenciaA1->materias()->attach([$materiaA1->id, $materiaA2->id]);

    $competenciaA2 = Competencia::create([
        'nombre' => 'C2',
        'descripcion' => 'Competencia A2',
        'porcentaje' => 60,
        'periodo_id' => $periodoId,
        'profesor_id' => $profesorA->id,
    ]);
    $competenciaA2->materias()->attach([$materiaA1->id]);

    $competenciaB1 = Competencia::create([
        'nombre' => 'C1',
        'descripcion' => 'Competencia B1',
        'porcentaje' => 50,
        'periodo_id' => $periodoId,
        'profesor_id' => $profesorB->id,
    ]);
    $competenciaB1->materias()->attach([$materiaB1->id]);

    $competenciaSoloComp = Competencia::create([
        'nombre' => 'C3',
        'descripcion' => 'Competencia SoloComp',
        'porcentaje' => 30,
        'periodo_id' => $periodoId,
        'profesor_id' => $docenteSoloComp->id,
    ]);
    $competenciaSoloComp->materias()->attach([$materiaSoloComp->id]);

    return compact(
        'superAdmin',
        'admin',
        'profesorA',
        'profesorB',
        'docenteSoloComp',
        'estudiante',
        'padre',
        'materiaA1',
        'materiaA2',
        'materiaB1',
        'materiaSoloComp',
        'periodoId',
        'competenciaA1',
        'competenciaA2',
        'competenciaB1',
        'competenciaSoloComp',
    );
}

test('CompetenciaPolicy se descubre automaticamente y aplica reglas por rol, permiso y titularidad', function () {
    setupCompetenciaPolicySqliteSchema();
    $fx = seedCompetenciaPolicyFixtures();

    expect(Gate::getPolicyFor(Competencia::class))->toBeInstanceOf(CompetenciaPolicy::class);

    // Super-Admin y administrador tienen acceso total
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        expect(Gate::forUser($adminUser)->allows('viewAny', Competencia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('create', Competencia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('deleteAny', Competencia::class))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('view', $fx['competenciaB1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('update', $fx['competenciaB1']))->toBeTrue()
            ->and(Gate::forUser($adminUser)->allows('delete', $fx['competenciaB1']))->toBeTrue();
    }

    // Profesor puede gestionar solo sus propias competencias
    expect(Gate::forUser($fx['profesorA'])->allows('viewAny', Competencia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('create', Competencia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('deleteAny', Competencia::class))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['competenciaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['competenciaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['competenciaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['profesorA'])->allows('view', $fx['competenciaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['competenciaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['competenciaB1']))->toBeFalse();

    // Rol profesor real sin permiso administrar competencias es denegado (fail-closed)
    $profesorRole = Role::findByName('profesor', 'web');
    $profesorRole->revokePermissionTo('administrar competencias');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    expect(Gate::forUser($fx['profesorA'])->allows('viewAny', Competencia::class))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('update', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['profesorA'])->allows('delete', $fx['competenciaA1']))->toBeFalse();
    $profesorRole->givePermissionTo('administrar competencias');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Estudiante puede ver competencias ligadas a su grado/grupo, nunca administrarlas
    expect(Gate::forUser($fx['estudiante'])->allows('viewAny', Competencia::class))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['competenciaA1']))->toBeTrue()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $fx['competenciaB1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('create', Competencia::class))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('update', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('delete', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('deleteAny', Competencia::class))->toBeFalse();

    // Padre denegado en todas las acciones
    expect(Gate::forUser($fx['padre'])->allows('viewAny', Competencia::class))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('view', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('create', Competencia::class))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('update', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('delete', $fx['competenciaA1']))->toBeFalse()
        ->and(Gate::forUser($fx['padre'])->allows('deleteAny', Competencia::class))->toBeFalse();

    // Guardas defensivas contra modelos sin persistir
    $competenciaVacia = new Competencia;
    expect(Gate::forUser($fx['profesorA'])->allows('delete', $competenciaVacia))->toBeFalse()
        ->and(Gate::forUser($fx['estudiante'])->allows('view', $competenciaVacia))->toBeFalse();
});

test('DELETE /competencias/{competencia}, POST /competencias/bulk-delete y detach verifican CompetenciaPolicy', function () {
    setupCompetenciaPolicySqliteSchema();
    $fx = seedCompetenciaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Invitado -> 401
    $this->deleteJson(route('competencias.destroy', $fx['competenciaA1']))->assertUnauthorized();
    $this->postJson(route('competencias.bulk-destroy'), ['ids' => [$fx['competenciaA1']->id]])->assertUnauthorized();
    $this->deleteJson(route('competencias.materias.detach', [$fx['competenciaA1']->id, $fx['materiaA2']->id]))->assertUnauthorized();
    $this->postJson(route('competencias.materias.bulk-detach', $fx['competenciaA1']->id), ['ids' => [$fx['materiaA2']->id]])->assertUnauthorized();

    // Estudiante y otro profesor -> 403
    $this->actingAs($fx['estudiante'])->deleteJson(route('competencias.destroy', $fx['competenciaA1']))->assertForbidden();
    $this->actingAs($fx['profesorB'])->deleteJson(route('competencias.destroy', $fx['competenciaA1']))->assertForbidden();
    expect(Competencia::find($fx['competenciaA1']->id))->not->toBeNull();

    // Detach materia individual y masivo
    $this->actingAs($fx['profesorB'])
        ->deleteJson(route('competencias.materias.detach', [$fx['competenciaA1']->id, $fx['materiaA2']->id]))
        ->assertForbidden();

    // Profesor titular intentando desvincular materia ajena -> 403
    $this->actingAs($fx['profesorA'])
        ->deleteJson(route('competencias.materias.detach', [$fx['competenciaA1']->id, $fx['materiaB1']->id]))
        ->assertForbidden();

    // Profesor titular desvincula su propia materia -> 200
    $this->actingAs($fx['profesorA'])
        ->deleteJson(route('competencias.materias.detach', [$fx['competenciaA1']->id, $fx['materiaA2']->id]))
        ->assertOk();
    expect($fx['competenciaA1']->materias()->pluck('materias.id')->all())->toBe([$fx['materiaA1']->id]);

    // Bulk detach: lote mixto con materia ajena -> 403 atomico; propia -> 200; >200 -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.materias.bulk-detach', $fx['competenciaA1']->id), [
            'ids' => [$fx['materiaA1']->id, $fx['materiaB1']->id],
        ])
        ->assertForbidden();
    expect($fx['competenciaA1']->materias()->pluck('materias.id')->all())->toBe([$fx['materiaA1']->id]);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.materias.bulk-detach', $fx['competenciaA1']->id), [
            'ids' => range(1, 201),
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.materias.bulk-detach', $fx['competenciaA1']->id), [
            'ids' => [$fx['materiaA1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 1]);
    expect($fx['competenciaA1']->materias()->count())->toBe(0);

    // Administrador puede desvincular individual y masivamente en competencia de cualquier docente
    $fx['competenciaB1']->materias()->syncWithoutDetaching([$fx['materiaA1']->id]);
    $this->actingAs($fx['admin'])
        ->deleteJson(route('competencias.materias.detach', [$fx['competenciaB1']->id, $fx['materiaA1']->id]))
        ->assertOk();
    expect($fx['competenciaB1']->materias()->pluck('materias.id')->all())->toBe([$fx['materiaB1']->id]);

    $this->actingAs($fx['admin'])
        ->postJson(route('competencias.materias.bulk-detach', $fx['competenciaB1']->id), [
            'ids' => [$fx['materiaB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 1]);
    expect($fx['competenciaB1']->materias()->count())->toBe(0);

    // CompetenciasServiceController::detachMateria verifica validacion, CompetenciaPolicy y titularidad
    $fx['competenciaA2']->materias()->syncWithoutDetaching([$fx['materiaA2']->id]);
    $service = app(CompetenciasServiceController::class);

    $this->actingAs($fx['profesorA']);
    expect($service->detachMateria(['competencia_id' => 'invalido'])->getStatusCode())->toBe(422);

    $this->actingAs($fx['profesorB']);
    expect(fn () => $service->detachMateria([
        'competencia_id' => $fx['competenciaA2']->id,
        'materia_id' => $fx['materiaA2']->id,
    ]))->toThrow(AuthorizationException::class);

    $this->actingAs($fx['profesorA']);
    expect(fn () => $service->detachMateria([
        'competencia_id' => $fx['competenciaA2']->id,
        'materia_id' => $fx['materiaB1']->id,
    ]))->toThrow(AuthorizationException::class);

    expect($service->detachMateria([
        'competencia_id' => $fx['competenciaA2']->id,
        'materia_id' => $fx['materiaA2']->id,
    ])->getStatusCode())->toBe(200);
    expect($fx['competenciaA2']->materias()->where('materias.id', $fx['materiaA2']->id)->exists())->toBeFalse();

    $this->actingAs($fx['admin']);
    expect($service->detachMateria([
        'competencia_id' => $fx['competenciaA2']->id,
        'materia_id' => $fx['materiaA1']->id,
    ])->getStatusCode())->toBe(200);
    expect($fx['competenciaA2']->materias()->count())->toBe(0);

    // Bulk destroy: vacio -> 422, >200 -> 422, inexistentes -> 200 count: 0, mixto -> 403 atomico
    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.bulk-destroy'), ['ids' => []])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.bulk-destroy'), ['ids' => range(1, 201)])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.bulk-destroy'), ['ids' => [999998, 999999]])
        ->assertOk()
        ->assertJson(['count' => 0]);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('competencias.bulk-destroy'), [
            'ids' => [$fx['competenciaA1']->id, $fx['competenciaB1']->id],
        ])
        ->assertForbidden();
    expect(Competencia::find($fx['competenciaA1']->id))->not->toBeNull()
        ->and(Competencia::find($fx['competenciaB1']->id))->not->toBeNull();

    // Eliminacion individual y masiva autorizadas
    $this->actingAs($fx['profesorA'])
        ->deleteJson(route('competencias.destroy', $fx['competenciaA1']))
        ->assertOk();
    expect(Competencia::find($fx['competenciaA1']->id))->toBeNull();

    $this->actingAs($fx['admin'])
        ->postJson(route('competencias.bulk-destroy'), [
            'ids' => [$fx['competenciaA2']->id, $fx['competenciaB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Competencia::find($fx['competenciaA2']->id))->toBeNull()
        ->and(Competencia::find($fx['competenciaB1']->id))->toBeNull();

    // Inexistente -> 404
    $this->actingAs($fx['superAdmin'])
        ->deleteJson(route('competencias.destroy', 999999))
        ->assertNotFound();
});

test('rutas heredadas generic-delete y bulk-delete mantienen compatibilidad y aplican CompetenciaPolicy', function () {
    setupCompetenciaPolicySqliteSchema();
    $fx = seedCompetenciaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Usuario sin permiso recibe 403 incluso con id/ids malformados (autorizacion antes de validacion)
    $this->actingAs($fx['estudiante'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'funcionInvalida',
            'id' => ['no-escalar'],
        ])
        ->assertForbidden();

    $this->actingAs($fx['padre'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Competencia',
            'functionName' => 'bulkDelete',
            'ids' => [],
        ])
        ->assertForbidden();

    // Usuario autorizado con id no escalar -> 422; bulk-delete >200 -> 422
    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'destroy',
            'id' => [$fx['competenciaA1']->id],
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Competencia',
            'functionName' => 'bulkDelete',
            'ids' => range(1, 201),
        ])
        ->assertUnprocessable();

    // generic-delete con functionName=delete: otro profesor -> 403, inexistente -> 404, propietario -> 200
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'delete',
            'id' => $fx['competenciaA1']->id,
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar este recurso']);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'delete',
            'id' => 999999,
        ])
        ->assertNotFound()
        ->assertJson(['error' => 'Recurso no encontrado']);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'delete',
            'id' => $fx['competenciaA1']->id,
        ])
        ->assertOk()
        ->assertJson(['success' => 'Eliminado correctamente']);
    expect(Competencia::find($fx['competenciaA1']->id))->toBeNull();

    // generic-delete con functionName=destroy: otro profesor -> 403, propietario -> 200
    $this->actingAs($fx['profesorB'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'destroy',
            'id' => $fx['competenciaA2']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['profesorA'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'destroy',
            'id' => $fx['competenciaA2']->id,
        ])
        ->assertOk();
    expect(Competencia::find($fx['competenciaA2']->id))->toBeNull();

    // Usuario con SOLO permiso administrar competencias puede eliminar su competencia pero NO materias ni actividades
    $this->actingAs($fx['docenteSoloComp'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Materias',
            'functionName' => 'delete',
            'id' => $fx['materiaSoloComp']->id,
        ])
        ->assertForbidden();

    $this->actingAs($fx['docenteSoloComp'])
        ->postJson(route('generic-delete'), [
            'controller' => 'Competencias',
            'functionName' => 'delete',
            'id' => $fx['competenciaSoloComp']->id,
        ])
        ->assertOk();
    expect(Competencia::find($fx['competenciaSoloComp']->id))->toBeNull();

    // bulk-delete heredado para model=Competencia: lote mixto -> 403 atomico; administrador -> 200
    $compA3 = Competencia::create([
        'nombre' => 'C4',
        'descripcion' => 'Competencia A3',
        'porcentaje' => 25,
        'periodo_id' => $fx['periodoId'],
        'profesor_id' => $fx['profesorA']->id,
    ]);

    $this->actingAs($fx['profesorA'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Competencia',
            'functionName' => 'bulkDelete',
            'ids' => [$compA3->id, $fx['competenciaB1']->id],
        ])
        ->assertForbidden()
        ->assertJson(['error' => 'No autorizado para eliminar estos elementos']);
    expect(Competencia::find($compA3->id))->not->toBeNull()
        ->and(Competencia::find($fx['competenciaB1']->id))->not->toBeNull();

    $this->actingAs($fx['admin'])
        ->postJson(route('bulk-delete'), [
            'model' => 'Competencia',
            'functionName' => 'bulkDelete',
            'ids' => [$compA3->id, $fx['competenciaB1']->id],
        ])
        ->assertOk()
        ->assertJson(['count' => 2]);
    expect(Competencia::find($compA3->id))->toBeNull()
        ->and(Competencia::find($fx['competenciaB1']->id))->toBeNull();
});

test('rutas de listado, DataTables, creacion y edicion de competencias verifican CompetenciaPolicy', function () {
    setupCompetenciaPolicySqliteSchema();
    $fx = seedCompetenciaPolicyFixtures();

    $this->withoutMiddleware(SetDatabaseConnection::class);

    // GET /competencias
    $this->actingAs($fx['profesorA'])
        ->get(route('competencias'))
        ->assertOk()
        ->assertSee(route('competencias.bulk-destroy'), false)
        ->assertSee(route('competencias.destroy', ['competencia' => '__ID__']), false);

    $this->actingAs($fx['admin'])->get(route('competencias'))->assertOk();
    $this->actingAs($fx['estudiante'])->get(route('competencias'))->assertForbidden();
    $this->actingAs($fx['padre'])->get(route('competencias'))->assertForbidden();

    // GET /competencias/data fail-closed por titularidad y case-insensitive para Administrador
    $profData = $this->actingAs($fx['profesorA'])->getJson(route('competencias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($profData)->pluck('id')->all())
        ->toEqualCanonicalizing([$fx['competenciaA1']->id, $fx['competenciaA2']->id]);

    // Filtros grado/grupo/materia/periodo en GET /competencias/data preservan aislamiento por profesor_id
    $profFilteredGrupoB = $this->actingAs($fx['profesorA'])
        ->getJson(route('competencias.data', [
            'grado' => $fx['materiaA2']->grado_id,
            'grupo' => $fx['materiaA2']->grupo_id,
            'materia' => $fx['materiaA2']->materia_id,
            'periodo' => $fx['periodoId'],
        ]))
        ->assertOk()
        ->json('data');
    expect(collect($profFilteredGrupoB)->pluck('id')->all())->toBe([$fx['competenciaA1']->id]);

    // Filtrar por grado/grupo de otro docente no filtra competencias ajenas
    $profFilteredAjeno = $this->actingAs($fx['profesorA'])
        ->getJson(route('competencias.data', [
            'grado' => $fx['materiaB1']->grado_id,
            'grupo' => $fx['materiaB1']->grupo_id,
            'periodo' => $fx['periodoId'],
        ]))
        ->assertOk()
        ->json('data');
    expect($profFilteredAjeno)->toBe([]);

    $soloData = $this->actingAs($fx['docenteSoloComp'])->getJson(route('competencias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($soloData)->pluck('id')->all())->toBe([$fx['competenciaSoloComp']->id]);

    $adminMayus = Usuario::create([
        'nombre' => 'Mario',
        'apellido' => 'AdminMayus',
        'nuip' => 96000011,
        'correo' => 'comp_adminmayus@example.test',
        'password_hash' => 'secret',
    ]);
    $adminMayus->assignRole('Administrador');
    $adminData = $this->actingAs($adminMayus)->getJson(route('competencias.data'))
        ->assertOk()
        ->json('data');
    expect(collect($adminData)->pluck('id')->all())
        ->toEqualCanonicalizing([
            $fx['competenciaA1']->id,
            $fx['competenciaA2']->id,
            $fx['competenciaB1']->id,
            $fx['competenciaSoloComp']->id,
        ]);

    $this->actingAs($fx['estudiante'])->getJson(route('competencias.data'))->assertForbidden();
    $this->actingAs($fx['padre'])->getJson(route('competencias.data'))->assertForbidden();

    // create-competencia
    $this->actingAs($fx['profesorA'])->get(route('create-competencia'))->assertOk();
    $this->actingAs($fx['admin'])->get(route('create-competencia'))->assertOk();
    $this->actingAs($fx['estudiante'])->get(route('create-competencia'))->assertForbidden();

    // edit/competencias/{competencia} y tablaCompetenciasEdit/{id}
    $this->actingAs($fx['profesorA'])
        ->get(route('competencias.edit', $fx['competenciaA1']->id))
        ->assertOk()
        ->assertSee(route('competencias.materias.bulk-detach', ['competencia' => $fx['competenciaA1']->id]), false)
        ->assertSee(route('competencias.materias.detach', ['competencia' => $fx['competenciaA1']->id, 'materia' => '__MATERIA_ID__']), false);

    $this->actingAs($fx['admin'])->get(route('competencias.edit', $fx['competenciaB1']->id))->assertOk();
    $this->actingAs($fx['profesorB'])->get(route('competencias.edit', $fx['competenciaA1']->id))->assertForbidden();
    $this->actingAs($fx['estudiante'])->get(route('competencias.edit', $fx['competenciaA1']->id))->assertForbidden();
    $this->actingAs($fx['admin'])->get(route('competencias.edit', 999999))->assertNotFound();

    $this->actingAs($fx['profesorA'])->getJson(route('tablaCompetenciasEdit', ['id' => $fx['competenciaA1']->id]))->assertOk();
    $this->actingAs($fx['admin'])->getJson(route('tablaCompetenciasEdit', ['id' => $fx['competenciaB1']->id]))->assertOk();
    $this->actingAs($fx['profesorB'])->getJson(route('tablaCompetenciasEdit', ['id' => $fx['competenciaA1']->id]))->assertForbidden();
    $this->actingAs($fx['estudiante'])->getJson(route('tablaCompetenciasEdit', ['id' => $fx['competenciaA1']->id]))->assertForbidden();
    $this->actingAs($fx['admin'])->getJson(route('tablaCompetenciasEdit', ['id' => 999999]))->assertNotFound();
});

test('CompetenciasForm y Edit Competencias bloquean propiedades Locked, metodos internos y materias ajenas', function () {
    setupCompetenciaPolicySqliteSchema();
    $fx = seedCompetenciaPolicyFixtures();

    // Estudiante bloqueado en CompetenciasForm
    $this->actingAs($fx['estudiante']);
    Livewire::test(CompetenciasForm::class)->assertForbidden();

    // CompetenciasForm: isTeacher es Locked
    $this->actingAs($fx['profesorA']);
    expect(fn () => Livewire::test(CompetenciasForm::class)->set('isTeacher', false))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    // Busqueda de materias para no-admin solo devuelve sus propias materias (no materiaB1)
    $searchForm = Livewire::test(CompetenciasForm::class)
        ->set('teacher_id', $fx['profesorB']->id)
        ->set('search', 'Mat');
    expect(collect($searchForm->get('subjects'))->pluck('id')->all())
        ->toBe([$fx['materiaA1']->id]);

    // No-admin intentando asociar materiaB1 en selectedSubjects -> 403 atomico (no crea competencia)
    $countBefore = Competencia::count();
    Livewire::test(CompetenciasForm::class)
        ->set('competenceName', 'C9')
        ->set('competenceDescription', 'Intento IDOR')
        ->set('periodoSelected', $fx['periodoId'])
        ->set('porcentaje', 20)
        ->set('selectedSubjects', [$fx['materiaA1']->id, $fx['materiaB1']->id])
        ->call('submit')
        ->assertForbidden();
    expect(Competencia::count())->toBe($countBefore);

    // No-admin manipulando teacher_id sigue persistiendo con su propio profesor_id
    Livewire::test(CompetenciasForm::class)
        ->set('teacher_id', $fx['profesorB']->id)
        ->set('competenceName', 'C5')
        ->set('competenceDescription', 'Competencia legitima')
        ->set('periodoSelected', $fx['periodoId'])
        ->set('porcentaje', 25)
        ->set('selectedSubjects', [$fx['materiaA1']->id])
        ->call('submit')
        ->assertHasNoErrors();

    $creada = Competencia::where('nombre', 'C5')->first();
    expect($creada)->not->toBeNull()
        ->and((int) $creada->profesor_id)->toBe($fx['profesorA']->id);

    // Administrador sin teacher_id falla validacion en CompetenciasForm::submit()
    $this->actingAs($fx['admin']);
    Livewire::test(CompetenciasForm::class)
        ->set('competenceName', 'C7')
        ->set('competenceDescription', 'Sin docente')
        ->set('periodoSelected', $fx['periodoId'])
        ->set('porcentaje', 15)
        ->set('selectedSubjects', [$fx['materiaA1']->id])
        ->call('submit')
        ->assertHasErrors(['teacher_id']);

    // Usuario con rol dual administrador + profesor se trata como admin
    $dual = Usuario::create([
        'nombre' => 'Dual',
        'apellido' => 'AdminProf',
        'nuip' => 96000013,
        'correo' => 'comp_dual@example.test',
        'password_hash' => 'secret',
    ]);
    $dual->assignRole(['administrador', 'profesor']);
    $this->actingAs($dual);
    Livewire::test(CompetenciasForm::class)
        ->assertSet('isTeacher', false)
        ->set('teacher_id', $fx['profesorB']->id)
        ->set('competenceName', 'C6')
        ->set('competenceDescription', 'Creada por dual')
        ->set('periodoSelected', $fx['periodoId'])
        ->set('porcentaje', 30)
        ->set('selectedSubjects', [$fx['materiaB1']->id])
        ->call('submit')
        ->assertHasNoErrors();
    expect((int) Competencia::where('nombre', 'C6')->value('profesor_id'))->toBe($fx['profesorB']->id);

    // Edit\Competencias: bloquear montaje ajeno, Locked competenceId y actualizarNotas, y metodo privado actualizarNota
    $this->actingAs($fx['profesorA']);
    Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaB1']->id])
        ->assertForbidden();

    expect(fn () => Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaA1']->id])
        ->set('competenceId', $fx['competenciaB1']->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaA1']->id])
        ->set('actualizarNotas', true))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaA1']->id])
        ->call('actualizarNota'))
        ->toThrow(MethodNotFoundException::class);

    // No-admin intentando asociar materia ajena en Edit\Competencias::save() -> 403
    Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaA1']->id])
        ->set('subjectsAdded', [$fx['materiaB1']->id])
        ->call('save')
        ->assertForbidden();
    expect($fx['competenciaA1']->materias()->where('materias.id', $fx['materiaB1']->id)->exists())->toBeFalse();

    // Propietario puede actualizar su competencia correctamente
    Livewire::test(EditCompetencias::class, ['competence' => $fx['competenciaA1']->id])
        ->set('competenceDescription', 'Competencia A1 Editada')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('successMessage', 'Competencia guardada exitosamente.');
    expect($fx['competenciaA1']->fresh()->descripcion)->toBe('Competencia A1 Editada');
});
