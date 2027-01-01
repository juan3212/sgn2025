<?php

/*
|--------------------------------------------------------------------------
| Módulo 3 — Rol Profesor: Autorización (P-14), Retirados/Roles (P-15)
| y Desacoplamiento de materia de comentarios (P-37)
|--------------------------------------------------------------------------
*/

use App\Models\ComentarioEstudiantePeriodo;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function m3CrearUsuario(string $nombre, string $apellido, ?string $rol = null, array $permisos = [], bool $retirado = false): Usuario
{
    static $seq = 1;
    $nuip = 970000000000 + ($seq++) * 1000 + random_int(1, 999);

    $usuario = Usuario::create([
        'nombre' => $nombre,
        'apellido' => $apellido,
        'nuip' => $nuip,
        'correo' => "m3_{$nuip}@example.test",
        'password_hash' => 'secret-password',
    ]);

    if ($retirado) {
        $usuario->retirado = true;
        $usuario->save();
    }

    if ($rol !== null) {
        $usuario->assignRole(Role::firstOrCreate(['name' => $rol, 'guard_name' => 'web']));
    }

    foreach ($permisos as $permiso) {
        $usuario->givePermissionTo(Permission::firstOrCreate(['name' => $permiso, 'guard_name' => 'web']));
    }

    return Usuario::withoutGlobalScope('usuarioRetirado')->findOrFail($usuario->id);
}

/**
 * @return array<string, mixed>
 */
function m3CrearFixtures(): array
{
    $permisosProfesor = [
        'administrar materias',
        'administrar notas',
        'administrar actividades',
        'administrar competencias',
    ];

    $superAdmin = m3CrearUsuario('Super', 'Admin', 'Super-Admin');
    $admin = m3CrearUsuario('Ana', 'Admin', 'administrador');
    $profesorTitular = m3CrearUsuario('Carlos', 'Titular', 'profesor', $permisosProfesor);
    $profesorAjeno = m3CrearUsuario('Lucia', 'Ajena', 'profesor', $permisosProfesor);
    $profesorComportamiento = m3CrearUsuario('Mario', 'Director', 'profesor', $permisosProfesor);
    $profesorOtroGrupo = m3CrearUsuario('Sofia', 'OtroGrupo', 'profesor', $permisosProfesor);

    $grado1Id = DB::table('grados')->insertGetId(['grado' => 'Decimo', 'created_at' => now(), 'updated_at' => now()]);
    $grupoAId = DB::table('grupos')->insertGetId(['grupo' => 'A', 'created_at' => now(), 'updated_at' => now()]);
    $grupoBId = DB::table('grupos')->insertGetId(['grupo' => 'B', 'created_at' => now(), 'updated_at' => now()]);

    $periodoId = DB::table('periodos')->insertGetId([
        'periodo' => 'Periodo 1',
        'fecha_inicio' => now()->subMonth()->toDateString(),
        'fecha_fin' => now()->addMonth()->toDateString(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $tipoNotaId = DB::table('tipos_notas')->insertGetId([
        'tipo' => 'Taller',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $estActivoZ = m3CrearUsuario('Zara', 'Zapata', 'estudiante', ['ver materias', 'ver notas']);
    $estActivoA = m3CrearUsuario('Andres', 'Alvarez', 'estudiante', ['ver materias', 'ver notas']);
    $estRetirado = m3CrearUsuario('Roberto', 'Retirado', 'estudiante', ['ver materias', 'ver notas'], true);
    $estOtroGrupo = m3CrearUsuario('Elena', 'OtroCurso', 'estudiante', ['ver materias', 'ver notas']);

    // Matrícula en grado1 / grupoA (incluye fila duplicada para estActivoA, retirado, profesor y admin)
    DB::table('usuario_grado')->insert([
        ['usuario_id' => $estActivoZ->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $estActivoA->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $estActivoA->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $estRetirado->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $profesorAjeno->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $admin->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoAId, 'created_at' => now(), 'updated_at' => now()],
        ['usuario_id' => $estOtroGrupo->id, 'grado_id' => $grado1Id, 'grupo_id' => $grupoBId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $baseMathId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'MATH', 'created_at' => now(), 'updated_at' => now()]);
    $baseBehaviorId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'SCHOOL BEHAVIOR', 'created_at' => now(), 'updated_at' => now()]);
    $baseConvivenciaId = DB::table('base_materia')->insertGetId(['nombre_materia' => 'CONVIVENCIA ESCOLAR', 'created_at' => now(), 'updated_at' => now()]);

    $materiaMathId = DB::table('materias')->insertGetId([
        'materia_id' => $baseMathId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 4,
        'profesor_id' => $profesorTitular->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $materiaBehaviorId = DB::table('materias')->insertGetId([
        'materia_id' => $baseBehaviorId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesorComportamiento->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $materiaBehaviorOtroGrupoId = DB::table('materias')->insertGetId([
        'materia_id' => $baseBehaviorId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoBId,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesorOtroGrupo->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $materiaConvivenciaId = DB::table('materias')->insertGetId([
        'materia_id' => $baseConvivenciaId,
        'grado_id' => $grado1Id,
        'grupo_id' => $grupoAId,
        'intensidad_horaria' => 2,
        'profesor_id' => $profesorTitular->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $competenciaId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp 1',
        'descripcion' => 'Competencia principal',
        'porcentaje' => 100,
        'profesor_id' => $profesorTitular->id,
        'periodo_id' => $periodoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $competenciaSinActId = DB::table('competencias')->insertGetId([
        'nombre' => 'Comp Vacia',
        'descripcion' => 'Sin actividades',
        'porcentaje' => 100,
        'profesor_id' => $profesorTitular->id,
        'periodo_id' => $periodoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('materia_has_competencia')->insert([
        ['materia_id' => $materiaMathId, 'competencia_id' => $competenciaId, 'created_at' => now(), 'updated_at' => now()],
        ['materia_id' => $materiaMathId, 'competencia_id' => $competenciaSinActId, 'created_at' => now(), 'updated_at' => now()],
        ['materia_id' => $materiaBehaviorId, 'competencia_id' => $competenciaId, 'created_at' => now(), 'updated_at' => now()],
        ['materia_id' => $materiaConvivenciaId, 'competencia_id' => $competenciaId, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $actividadMathId = DB::table('actividades')->insertGetId([
        'nombre' => 'Taller Math',
        'descripcion' => 'Desc Taller',
        'tipo_nota' => $tipoNotaId,
        'competencia_id' => $competenciaId,
        'materia_id' => $materiaMathId,
        'periodo_id' => $periodoId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('actividades')->insert([
        [
            'nombre' => 'Act Behavior',
            'descripcion' => 'Desc Behavior',
            'tipo_nota' => $tipoNotaId,
            'competencia_id' => $competenciaId,
            'materia_id' => $materiaBehaviorId,
            'periodo_id' => $periodoId,
            'created_at' => now(),
            'updated_at' => now(),
        ],
        [
            'nombre' => 'Act Convivencia',
            'descripcion' => 'Desc Convivencia',
            'tipo_nota' => $tipoNotaId,
            'competencia_id' => $competenciaId,
            'materia_id' => $materiaConvivenciaId,
            'periodo_id' => $periodoId,
            'created_at' => now(),
            'updated_at' => now(),
        ],
    ]);

    return compact(
        'superAdmin',
        'admin',
        'profesorTitular',
        'profesorAjeno',
        'profesorComportamiento',
        'profesorOtroGrupo',
        'grado1Id',
        'grupoAId',
        'grupoBId',
        'periodoId',
        'estActivoZ',
        'estActivoA',
        'estRetirado',
        'estOtroGrupo',
        'materiaMathId',
        'materiaBehaviorId',
        'materiaBehaviorOtroGrupoId',
        'materiaConvivenciaId',
        'competenciaId',
        'competenciaSinActId',
        'actividadMathId',
    );
}

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

test('P-14: NotasController::render y table autorizan titular y admin, rechazan otro profesor (403) y actividad inexistente (404)', function () {
    $fx = m3CrearFixtures();

    // Titular -> 200
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas/'.$fx['actividadMathId'])
        ->assertOk();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/tabla-notas?actividad_id='.$fx['actividadMathId'])
        ->assertOk();

    // Super-Admin y administrador -> 200
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        $this->actingAs($adminUser)->get('/notas/'.$fx['actividadMathId'])->assertOk();
        $this->actingAs($adminUser)->getJson('/tabla-notas?actividad_id='.$fx['actividadMathId'])->assertOk();
    }

    // Otro profesor -> 403
    $this->actingAs($fx['profesorAjeno'])
        ->get('/notas/'.$fx['actividadMathId'])
        ->assertForbidden();
    $this->actingAs($fx['profesorAjeno'])
        ->getJson('/tabla-notas?actividad_id='.$fx['actividadMathId'])
        ->assertForbidden();

    // Actividad inexistente -> 404; no numérico -> 404/422
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas/999999')
        ->assertNotFound();
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas/no-numerico')
        ->assertNotFound();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/tabla-notas?actividad_id=999999')
        ->assertNotFound();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/tabla-notas?actividad_id=abc')
        ->assertUnprocessable();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/tabla-notas')
        ->assertUnprocessable();
});

test('P-14: notasActividadesController::render autoriza titular y admin, rechaza otro profesor (403) y materia inexistente (404)', function () {
    $fx = m3CrearFixtures();

    // Titular -> 200 (con y sin actividades en la competencia)
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas-actividades/'.$fx['materiaMathId'].'/'.$fx['competenciaId'])
        ->assertOk();
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas-actividades/'.$fx['materiaMathId'].'/'.$fx['competenciaSinActId'])
        ->assertOk();

    // Super-Admin y administrador -> 200
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        $this->actingAs($adminUser)
            ->get('/notas-actividades/'.$fx['materiaMathId'].'/'.$fx['competenciaId'])
            ->assertOk();
    }

    // Otro profesor -> 403
    $this->actingAs($fx['profesorAjeno'])
        ->get('/notas-actividades/'.$fx['materiaMathId'].'/'.$fx['competenciaId'])
        ->assertForbidden();

    // Materia inexistente -> 404
    $this->actingAs($fx['profesorTitular'])
        ->get('/notas-actividades/999999/'.$fx['competenciaId'])
        ->assertNotFound();
});

test('P-14: GET /calificaciones/{materia_id}/{periodo_id} autoriza titular y admin, rechaza otro profesor (403) y parametro no numerico (404)', function () {
    $fx = m3CrearFixtures();

    // Titular -> 200
    $this->actingAs($fx['profesorTitular'])
        ->get('/calificaciones/'.$fx['materiaMathId'].'/'.$fx['periodoId'])
        ->assertOk();

    // Super-Admin y administrador -> 200
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        $this->actingAs($adminUser)
            ->get('/calificaciones/'.$fx['materiaMathId'].'/'.$fx['periodoId'])
            ->assertOk();
    }

    // Otro profesor -> 403
    $this->actingAs($fx['profesorAjeno'])
        ->get('/calificaciones/'.$fx['materiaMathId'].'/'.$fx['periodoId'])
        ->assertForbidden();

    // Parámetro no numérico o materia inexistente -> 404
    $this->actingAs($fx['profesorTitular'])
        ->get('/calificaciones/abc/'.$fx['periodoId'])
        ->assertNotFound();
    $this->actingAs($fx['profesorTitular'])
        ->get('/calificaciones/'.$fx['materiaMathId'].'/xyz')
        ->assertNotFound();
    $this->actingAs($fx['profesorTitular'])
        ->get('/calificaciones/999999/'.$fx['periodoId'])
        ->assertNotFound();
});

test('P-14 y P-15: NotasEstudiantes::dataOfEstudiante autoriza titular/admin, rechaza otro profesor (403) y excluye retirados y no-estudiantes sin duplicados', function () {
    $fx = m3CrearFixtures();

    // Otro profesor -> 403
    $this->actingAs($fx['profesorAjeno'])
        ->getJson('/notas-estudiantes?materia='.$fx['materiaMathId'].'&periodo='.$fx['periodoId'])
        ->assertForbidden();

    // Validación de parámetros -> 422 / 404
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/notas-estudiantes')
        ->assertUnprocessable();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/notas-estudiantes?materia=abc')
        ->assertUnprocessable();
    $this->actingAs($fx['profesorTitular'])
        ->getJson('/notas-estudiantes?materia=999999&periodo='.$fx['periodoId'])
        ->assertNotFound();

    // Titular -> 200 y P-15: solo estudiantes activos del curso, ordenados por apellido/nombre, sin duplicados, sin retirados y sin profesor/admin
    $respTitular = $this->actingAs($fx['profesorTitular'])
        ->getJson('/notas-estudiantes?materia='.$fx['materiaMathId'].'&periodo='.$fx['periodoId'])
        ->assertOk();

    $rows = $respTitular->json('data');
    expect($rows)->toHaveCount(2);

    $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
    expect($ids)->toBe([$fx['estActivoA']->id, $fx['estActivoZ']->id])
        ->and($ids)->not->toContain($fx['estRetirado']->id)
        ->and($ids)->not->toContain($fx['profesorAjeno']->id)
        ->and($ids)->not->toContain($fx['admin']->id)
        ->and($ids)->not->toContain($fx['estOtroGrupo']->id);

    // Super-Admin y administrador -> 200
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminUser) {
        $this->actingAs($adminUser)
            ->getJson('/notas-estudiantes?materia='.$fx['materiaMathId'].'&periodo='.$fx['periodoId'])
            ->assertOk();
    }
});

test('P-14 y P-37: ComentariosController valida con 422, autoriza por curso de comportamiento, permite limpiar y respeta config dinamica', function () {
    $fx = m3CrearFixtures();

    // 1. Validación inválida devuelve HTTP 422 (nunca 200)
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [])
        ->assertUnprocessable()
        ->assertJson(['success' => false]);

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', ['comentarios' => []])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                'clave_no_lista' => [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Hola',
                ],
            ],
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => 'no-int',
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Invalido',
                ],
            ],
        ])
        ->assertUnprocessable();

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => str_repeat('a', 501),
                ],
            ],
        ])
        ->assertUnprocessable();

    // 2. Profesor titular de SCHOOL BEHAVIOR en el curso puede crear, actualizar y limpiar ("" y null)
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Excelente convivencia',
                ],
            ],
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)
        ->where('periodo_id', $fx['periodoId'])
        ->value('comentario'))->toBe('Excelente convivencia');

    // Actualizar comentario
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Comentario actualizado',
                ],
            ],
        ])
        ->assertOk();

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)
        ->where('periodo_id', $fx['periodoId'])
        ->value('comentario'))->toBe('Comentario actualizado');

    // Limpiar comentario con cadena vacía "" -> elimina registro
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => '',
                ],
            ],
        ])
        ->assertOk();

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)
        ->where('periodo_id', $fx['periodoId'])
        ->exists())->toBeFalse();

    // Crear y limpiar con null -> elimina registro
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Temporal',
                ],
            ],
        ])
        ->assertOk();

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => null,
                ],
            ],
        ])
        ->assertOk();

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)
        ->where('periodo_id', $fx['periodoId'])
        ->exists())->toBeFalse();

    // 3. Profesor que dicta otra materia (MATH, no comportamiento) en el mismo curso -> 403 sin persistir
    $this->actingAs($fx['profesorTitular'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'No autorizado',
                ],
            ],
        ])
        ->assertForbidden()
        ->assertJson(['success' => false]);

    expect(ComentarioEstudiantePeriodo::count())->toBe(0);

    // 4. Profesor de SCHOOL BEHAVIOR de OTRO grupo -> 403 sin persistir
    $this->actingAs($fx['profesorOtroGrupo'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Otro grupo',
                ],
            ],
        ])
        ->assertForbidden();

    expect(ComentarioEstudiantePeriodo::count())->toBe(0);

    // 5. Lote mixto (un estudiante autorizado + uno de otro grupo o retirado) -> 403 atómico, cero cambios
    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Valido en lote mixto',
                ],
                [
                    'estudiante_id' => $fx['estOtroGrupo']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Fuera de grupo',
                ],
            ],
        ])
        ->assertForbidden();

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Valido con retirado',
                ],
                [
                    'estudiante_id' => $fx['estRetirado']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Estudiante retirado',
                ],
            ],
        ])
        ->assertForbidden();

    expect(ComentarioEstudiantePeriodo::count())->toBe(0);

    // 5b. Profesor de SCHOOL BEHAVIOR intentando guardar comentario sobre un no-estudiante del mismo curso (profesor/admin en usuario_grado) -> 403 sin persistir
    foreach ([$fx['profesorAjeno'], $fx['admin']] as $noEstudianteEnCurso) {
        $this->actingAs($fx['profesorComportamiento'])
            ->postJson('/notas/saveComentarios', [
                'comentarios' => [
                    [
                        'estudiante_id' => $noEstudianteEnCurso->id,
                        'periodo_id' => $fx['periodoId'],
                        'comentario' => 'No deberia guardarse sobre no-estudiante',
                    ],
                ],
            ])
            ->assertForbidden()
            ->assertJson(['success' => false]);
    }

    expect(ComentarioEstudiantePeriodo::count())->toBe(0);

    // 5c. periodo_id inexistente (para profesor y para admin) -> 422 (nunca 500)
    foreach ([$fx['profesorComportamiento'], $fx['superAdmin'], $fx['admin']] as $actor) {
        $this->actingAs($actor)
            ->postJson('/notas/saveComentarios', [
                'comentarios' => [
                    [
                        'estudiante_id' => $fx['estActivoA']->id,
                        'periodo_id' => 999999,
                        'comentario' => 'Periodo inexistente',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJson(['success' => false]);
    }

    // 5d. estudiante_id inexistente: admin -> 422 (nunca 500), profesor -> 403
    foreach ([$fx['superAdmin'], $fx['admin']] as $adminActor) {
        $this->actingAs($adminActor)
            ->postJson('/notas/saveComentarios', [
                'comentarios' => [
                    [
                        'estudiante_id' => 999999,
                        'periodo_id' => $fx['periodoId'],
                        'comentario' => 'Estudiante inexistente',
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJson(['success' => false]);
    }

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => 999999,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Estudiante inexistente para profesor',
                ],
            ],
        ])
        ->assertForbidden()
        ->assertJson(['success' => false]);

    expect(ComentarioEstudiantePeriodo::count())->toBe(0);

    // 6. Super-Admin y administrador pueden guardar comentarios -> 200
    $this->actingAs($fx['superAdmin'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Comentario Super-Admin',
                ],
            ],
        ])
        ->assertOk();

    $this->actingAs($fx['admin'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoZ']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Comentario Admin',
                ],
            ],
        ])
        ->assertOk();

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)->value('comentario'))
        ->toBe('Comentario Super-Admin')
        ->and(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoZ']->id)->value('comentario'))
        ->toBe('Comentario Admin');

    // 7. P-37: Cambio dinámico de config('academic.behavior_subject_names') a ['CONVIVENCIA ESCOLAR']
    config(['academic.behavior_subject_names' => ['CONVIVENCIA ESCOLAR']]);

    // En NotasPeriodo (/calificaciones): CONVIVENCIA ESCOLAR muestra columna Comentarios y SCHOOL BEHAVIOR no
    $this->actingAs($fx['profesorTitular'])
        ->get('/calificaciones/'.$fx['materiaConvivenciaId'].'/'.$fx['periodoId'])
        ->assertOk()
        ->assertSee('Comentarios')
        ->assertSee('data-actividad_id="comentario_periodo"', false);

    $this->actingAs($fx['profesorComportamiento'])
        ->get('/calificaciones/'.$fx['materiaBehaviorId'].'/'.$fx['periodoId'])
        ->assertOk()
        ->assertDontSee('data-actividad_id="comentario_periodo"', false);

    // En ComentariosController: ahora profesorTitular (dicta CONVIVENCIA ESCOLAR) sí está autorizado (200)
    // y profesorComportamiento (solo dicta SCHOOL BEHAVIOR) recibe 403
    $this->actingAs($fx['profesorTitular'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Guardado desde Convivencia Escolar',
                ],
            ],
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(ComentarioEstudiantePeriodo::where('estudiante_id', $fx['estActivoA']->id)
        ->where('periodo_id', $fx['periodoId'])
        ->value('comentario'))->toBe('Guardado desde Convivencia Escolar');

    $this->actingAs($fx['profesorComportamiento'])
        ->postJson('/notas/saveComentarios', [
            'comentarios' => [
                [
                    'estudiante_id' => $fx['estActivoA']->id,
                    'periodo_id' => $fx['periodoId'],
                    'comentario' => 'Ya no es materia de comportamiento',
                ],
            ],
        ])
        ->assertForbidden();
});
