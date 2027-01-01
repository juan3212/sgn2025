<?php

use Illuminate\Support\Facades\Route;

Route::get('/', [App\Http\Controllers\MateriasController::class, 'render'])
    ->middleware(['auth', 'paymentStatus'])
    ->name('home');

// crear nuevo ciclo y promover estudiantes
Route::post('crear-ciclo', [
    App\Http\Controllers\administrador\SistemaController::class,
    'crearNuevoCiclo',
])
    ->middleware(['auth', 'verified', 'role:Super-Admin'])
    ->name('crear.ciclo');

// cambiar año escolar
Route::post('change-year/{year}', function ($year) {
    $yearString = (string) $year;
    $yearInt = intval($yearString);
    $databaseManager = app(App\Services\SchoolDatabaseManager::class);

    if ($databaseManager->usesSchoolCycles()) {
        $connectionName = $databaseManager->resolveConnectionName();
        if (! $databaseManager->schemaExists('sgn'.$yearString, $connectionName)) {
            return redirect()
                ->back()
                ->with('error', "El ciclo $yearString no está creado todavía.");
        }
    }

    session()->put('school_year', $yearInt);

    return redirect()
        ->back()
        ->with('success', "Año escolar cambiado correctamente a $yearInt");
})
    ->where('year', "\d{4}")
    ->middleware(['auth', 'verified', 'permission:administracion general'])
    ->name('change-year');

Route::get('dashboard', [
    App\Http\Controllers\MateriasController::class,
    'render',
])
    ->middleware(['auth', 'paymentStatus'])
    ->name('dashboard');

Route::get('usuarios', [
    App\Http\Controllers\UsuariosController::class,
    'render',
])
    ->middleware(['auth', 'can:viewAny,'.App\Models\Usuario::class])
    ->name('usuarios');

Route::get('competencias', [
    App\Http\Controllers\CompetenciasController::class,
    'render',
])
    ->middleware(['auth', 'verified', 'can:viewAny,'.App\Models\Competencia::class])
    ->name('competencias');

// boletines
Route::get('boletin/{estudianteID?}', [
    App\Http\Controllers\estudiantes\boletinesController::class,
    'render',
])
    ->middleware(['auth', 'paymentStatus'])
    ->name('boletin');

Route::view('buscar-boletin', 'pages.profesores.buscar-boletin')
    ->middleware(['auth', 'permission:administrar materias'])
    ->name('buscar-boletin');

// competencias de materias
Route::get('materia/{materia}', [
    App\Http\Controllers\MateriasCompetenciasController::class,
    'render',
])
    ->middleware(['auth'])
    ->name('materia');

Route::get('actividades/{materia}/{periodo}/{competencia}', [
    App\Http\Controllers\ActividadesController::class,
    'render',
])
    ->whereNumber(['materia', 'periodo', 'competencia'])
    ->middleware(['auth'])
    ->name('actividades');

Route::view('profile', 'profile')
    ->middleware(['auth'])
    ->name('profile');

// periodos
Route::view('periodos', 'periodos')
    ->middleware(['auth', 'permission:administrar periodos'])
    ->name('periodos');

// rutas para mostrar datatables

// usuarios
Route::get('usuarios/data', [
    App\Http\Controllers\UsuariosController::class,
    'userData',
])
    ->middleware(['auth'])
    ->name('user.data');

Route::delete('usuarios/{usuario}', [
    App\Http\Controllers\UsuariosController::class,
    'destroy',
])
    ->whereNumber('usuario')
    ->middleware(['auth'])
    ->name('usuarios.destroy');

Route::post('usuarios/bulk-delete', [
    App\Http\Controllers\UsuariosController::class,
    'bulkDestroy',
])
    ->middleware(['auth'])
    ->name('usuarios.bulk-destroy');

// materias
Route::get('materias/data', [
    App\Http\Controllers\MateriasController::class,
    'data',
])
    ->middleware(['auth'])
    ->name('materias.data');

Route::delete('materias/{materia}', [
    App\Http\Controllers\MateriasController::class,
    'destroy',
])
    ->whereNumber('materia')
    ->middleware(['auth'])
    ->name('materias.destroy');

Route::post('materias/bulk-delete', [
    App\Http\Controllers\MateriasController::class,
    'bulkDestroy',
])
    ->middleware(['auth'])
    ->name('materias.bulk-destroy');

// competencias
Route::get('competencias/data', [
    App\Http\Controllers\CompetenciasController::class,
    'data',
])
    ->middleware(['auth'])
    ->name('competencias.data');

Route::delete('competencias/{competencia}', [
    App\Http\Controllers\CompetenciasController::class,
    'destroy',
])
    ->whereNumber('competencia')
    ->middleware(['auth'])
    ->name('competencias.destroy');

Route::post('competencias/bulk-delete', [
    App\Http\Controllers\CompetenciasController::class,
    'bulkDestroy',
])
    ->middleware(['auth'])
    ->name('competencias.bulk-destroy');

Route::delete('competencias/{competencia}/materias/{materia}', [
    App\Http\Controllers\CompetenciasController::class,
    'detachMateria',
])
    ->whereNumber(['competencia', 'materia'])
    ->middleware(['auth'])
    ->name('competencias.materias.detach');

Route::post('competencias/{competencia}/materias/bulk-detach', [
    App\Http\Controllers\CompetenciasController::class,
    'bulkDetachMaterias',
])
    ->whereNumber('competencia')
    ->middleware(['auth'])
    ->name('competencias.materias.bulk-detach');

// competencias de materia
Route::get('competenciasMateria', [
    App\Http\Controllers\MateriasCompetenciasController::class,
    'data',
])
    ->middleware(['auth'])
    ->name('competenciasMateria');

// notas por materia y periodo para profesores
Route::get('notas-estudiantes', [
    App\Http\Controllers\profesores\NotasEstudiantes::class,
    'dataOfEstudiante',
])
    ->middleware(['auth', 'role_or_permission:administrador|administrar notas'])
    ->name('notas-estudiantes');

// notas completas por materia y periodo para profesores
Route::get('calificaciones/{materia_id}/{periodo_id}', function (
    $materia_id,
    $periodo_id,
) {
    return view('pages.profesores.administrar-notas', [
        'materiaId' => $materia_id,
        'periodoId' => $periodo_id,
    ]);
})
    ->whereNumber(['materia_id', 'periodo_id'])
    ->middleware(['auth', 'role_or_permission:administrador|administrar notas'])
    ->name('calificaciones');

// actividades
Route::get('actividades/data', [
    App\Http\Controllers\ActividadesController::class,
    'data',
])
    ->middleware(['auth'])
    ->name('actividades.data');

Route::delete('actividades/{actividad}', [
    App\Http\Controllers\ActividadesController::class,
    'destroy',
])
    ->whereNumber('actividad')
    ->middleware(['auth'])
    ->name('actividades.destroy');

Route::post('actividades/bulk-delete', [
    App\Http\Controllers\ActividadesController::class,
    'bulkDestroy',
])
    ->middleware(['auth'])
    ->name('actividades.bulk-destroy');
// notas
Route::get('notas/{actividad_id}', [
    App\Http\Controllers\NotasController::class,
    'render',
])
    ->whereNumber('actividad_id')
    ->middleware(['auth', 'role_or_permission:administrador|administrar notas'])
    ->name('notas.data');

// notas actividades
Route::get('notas-actividades/{materia_id}/{competencia_id}', [
    App\Http\Controllers\notasActividadesController::class,
    'render',
])
    ->whereNumber(['materia_id', 'competencia_id'])
    ->middleware(['auth', 'role_or_permission:administrador|administrar notas'])
    ->name('notas-actividades');

// periodos
Route::get('periodos/data', [
    App\Http\Controllers\PeriodosController::class,
    'getPeriodos',
])
    ->middleware(['auth', 'permission:administrar usuarios'])
    ->name('periodos.data');

// guardar notas
Route::post('notas/save', [
    App\Http\Controllers\NotasController::class,
    'save',
])->middleware(['auth', 'permission:administrar notas']);

// guardar notas de varias actividades
Route::post('notas/saveNotasActividades', [
    App\Http\Controllers\notasActividadesController::class,
    'saveNotasActividades',
])->middleware(['auth', 'permission:administrar notas']);

// guardar comentarios de periodo
Route::post('notas/saveComentarios', [
    App\Http\Controllers\Notas\ComentariosController::class,
    'saveComentarios',
])->middleware(['auth', 'role_or_permission:administrador|administrar notas']);

// edit usuarios
Route::get('edit-user/{userId?}', [
    App\Http\Controllers\UsuariosController::class,
    'edit',
])
    ->whereNumber('userId')
    ->middleware(['auth']);

// edit competencias
Route::get('tablaCompetenciasEdit/{id}', [
    App\Livewire\Pages\Edit\Competencias::class,
    'createTable',
])
    ->whereNumber('id')
    ->middleware(['auth'])
    ->name('tablaCompetenciasEdit');

// edit materias
Route::get('/edit/materias/{materia}', [
    App\Http\Controllers\MateriasController::class,
    'edit',
])
    ->whereNumber('materia')
    ->middleware(['auth'])
    ->can('update', 'materia')
    ->name('materias.edit');

// edit actividades
Route::get('/edit/actividades/{actividad}', [
    App\Http\Controllers\ActividadesController::class,
    'edit',
])
    ->whereNumber('actividad')
    ->middleware(['auth'])
    ->can('update', 'actividad')
    ->name('actividades.edit');

// vistas tipo edit
Route::get('/edit/competencias/{competencia}', [
    App\Http\Controllers\CompetenciasController::class,
    'edit',
])
    ->whereNumber('competencia')
    ->middleware(['auth'])
    ->can('update', 'competencia')
    ->name('competencias.edit');

// mostrar formularios dinamicamente
Route::get('create-user', [
    App\Http\Controllers\UsuariosController::class,
    'create',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('create-user');

Route::get('create-materia', [
    App\Http\Controllers\MateriasController::class,
    'create',
])
    ->middleware(['auth', 'can:create,'.App\Models\Materia::class])
    ->name('create-materia');

Route::get('create-competencia', [
    App\Http\Controllers\CompetenciasController::class,
    'create',
])
    ->middleware(['auth', 'can:create,'.App\Models\Competencia::class])
    ->name('create-competencia');

Route::get('create-periodo/{id}', function ($id) {
    return view('form-template', [
        'formComponent' => 'forms.periodos-form',
        'formTitle' => 'Agregar periodos',
        'params' => [
            'id' => $id,
        ],
    ]);
})
    ->middleware(['auth', 'permission:administrar periodos'])
    ->name('create-periodo');

Route::get('create-actividad/{materia}/{periodo}/{competencia}', [
    App\Http\Controllers\ActividadesController::class,
    'create',
])
    ->whereNumber(['materia', 'periodo', 'competencia'])
    ->middleware(['auth'])
    ->can('create', [App\Models\Actividad::class, 'materia'])
    ->name('create-actividad');

// Rutas tipo DELETE
Route::post('generic-delete', [
    App\Http\Controllers\DeleteController::class,
    'delete',
])
    ->middleware(['auth'])
    ->name('generic-delete');

Route::post('bulk-delete', [
    App\Http\Controllers\DeleteController::class,
    'bulkDelete',
])
    ->middleware(['auth'])
    ->name('bulk-delete');

// Dashboard Administrador
Route::view('dashboard-administrador', 'pages.administrador.dashboard')
    ->middleware(['auth', 'permission:administracion general'])
    ->name('dashboard-administrador');

// rutas Gestion Roles y Permisos
Route::get('gestion-roles/data', [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    'rolesTable',
])
    ->middleware(['auth'])
    ->name('gestion-roles.data');

Route::delete('gestion-roles/{role}', [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    'destroyRole',
])
    ->whereNumber('role')
    ->middleware(['auth'])
    ->name('gestion-roles.destroy');

Route::get('gestion-permisos/data', [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    'permissionTable',
])
    ->middleware(['auth'])
    ->name('gestion-permisos.data');

Route::delete('gestion-permisos/{permission}', [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    'destroyPermission',
])
    ->whereNumber('permission')
    ->middleware(['auth'])
    ->name('gestion-permisos.destroy');

Route::view('gestion-roles', 'pages.administrador.gestion-roles')
    ->middleware(['auth', 'can:viewAny,'.Spatie\Permission\Models\Role::class])
    ->name('gestion-roles');

Route::view('gestion-permisos', 'pages.administrador.gestion-permisos')
    ->middleware(['auth', 'can:viewAny,'.Spatie\Permission\Models\Permission::class])
    ->name('gestion-permisos');

Route::get('create-role/{role?}', [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    'createRole',
])
    ->whereNumber('role')
    ->middleware(['auth'])
    ->name('create-role');

// rutas Gestion Pagos
Route::view('gestion-pagos', 'pages.administrador.gestion-pagos')
    ->middleware(['auth', 'permission:administrar pagos'])
    ->name('gestion-pagos');
Route::get('gestion-pagos/data', [
    App\Http\Controllers\administrador\GestionPagosController::class,
    'data',
])
    ->middleware(['auth', 'permission:administrar pagos'])
    ->name('gestion-pagos.data');

Route::post('gestion-pagos/change-state/{id}/{tipo}', [
    App\Http\Controllers\administrador\GestionPagosController::class,
    'cambiarEstadoPago',
])
    ->whereNumber('id')
    ->middleware(['auth', 'permission:administrar pagos'])
    ->name('gestion-pagos.change-state');

Route::view('landing', 'landing')->name('landing');

Route::view('fotos', 'fotos')->name('fotos');

Route::get('tabla-prueba/{materia}/{periodo}/{competencia}', [
    App\Http\Controllers\ActividadesController::class,
    'data',
])
    ->whereNumber(['materia', 'periodo', 'competencia'])
    ->middleware(['auth'])
    ->name('tabla-prueba');

Route::get('tabla-notas', [
    App\Http\Controllers\NotasController::class,
    'table',
])
    ->middleware(['auth', 'role_or_permission:administrador|administrar notas'])
    ->name('tabla-notas');

// rutas para importacion de usuarios
Route::get('usuarios/import', [
    App\Http\Controllers\UsuariosController::class,
    'importForm',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.import.form');
Route::post('usuarios/import', [
    App\Http\Controllers\UsuariosController::class,
    'import',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.import');

Route::post('usuarios/import-change-password', [
    App\Http\Controllers\UsuariosController::class,
    'importChangePassword',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.import.change-password');

Route::post('usuarios/import-teachers', [
    App\Http\Controllers\UsuariosController::class,
    'importTeachers',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.import.teachers');

Route::post('usuarios/import-grades', [
    App\Http\Controllers\UsuariosController::class,
    'importGrades',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.import.grades');

// rutas para template de importacion de usuarios
Route::get('users/template', [
    App\Http\Controllers\UsuariosController::class,
    'template',
])
    ->middleware(['auth', 'can:create,'.App\Models\Usuario::class])
    ->name('users.template');

Route::get(
    'informes/generarInforme/{grado?}/{grupo?}/{materia?}/{periodoId?}/{tipoInforme?}',
    [
        App\Http\Controllers\administrador\informesController::class,
        'generarInforme',
    ],
)
    ->middleware(['auth', 'role_or_permission:administrador|administrar materias'])
    ->name('informes.generarInforme');

Route::get(
    'informes/exportar/{grado?}/{grupo?}/{materia?}/{periodo?}',
    [
        App\Http\Controllers\administrador\informesController::class,
        'exportarInforme',
    ],
)
    ->middleware(['auth', 'role_or_permission:administrador|administrar materias'])
    ->name('informes.exportar');

Route::get('informes/facturacion-electronica/export', [
    App\Http\Controllers\administrador\informesController::class,
    'exportarFacturacion',
])
    ->middleware(['auth', 'role_or_permission:administrador|administrar facturacion'])
    ->name('informes.facturacion-electronica.export');

Route::get('informes/facturacion-electronica', [
    App\Http\Controllers\administrador\informesController::class,
    'informeFacturacionElectronica',
])
    ->middleware(['auth', 'role_or_permission:administrador|administrar facturacion'])
    ->name('informes.facturacion-electronica');

Route::view(
    'informes/facturacion-electronica/data',
    'pages.administrador.informe-facturacion-electronica',
)
    ->middleware(['auth', 'role_or_permission:administrador|administrar facturacion'])
    ->name('informes.facturacion-electronica.data');

Route::view('informes', 'pages.administrador.informe')
    ->middleware(['auth', 'role_or_permission:administrador|administrar materias'])
    ->name('informes');

Route::view(
    'dashboard-estudiantes/{estudianteId?}',
    'pages.estudiantes.dashboard-estudiantes',
)
    ->middleware(['auth'])
    ->name('dashboard-estudiantes');

Route::get('matricula/{estudianteId?}', function ($estudianteId = null) {
    $usuario = request()->user();
    $estudianteId = app(App\Services\MatriculaAuthorizationService::class)
        ->resolveRouteEstudianteId($usuario, $estudianteId);

    return view('pages.estudiantes.matriculas', compact('estudianteId'));
})
    ->whereNumber('estudianteId')
    ->middleware(['auth', 'paymentStatus'])
    ->name('matricula');
Route::get('documento/{path}/{ver}', [
    App\Http\Controllers\archivos\MostrarArchivosController::class,
    'mostrar',
])
    ->middleware(['auth'])
    ->name('documentos.show')
    ->where('path', '.*');

Route::get('certificados/{usuarioId}', [
    App\Http\Controllers\administrador\certificadosController::class,
    'render',
])
    ->whereNumber('usuarioId')
    ->middleware(['auth', 'role_or_permission:administrador|administrar materias'])
    ->name('certificados');

Route::get('/documentos/ver/{tipo}/{estudianteId}', [
    App\Http\Controllers\Matriculas\MostrarContratosController::class,
    'mostrar',
])
    ->whereNumber('estudianteId')
    ->middleware(['auth'])
    ->name('documentos.ver');

require __DIR__.'/auth.php';
