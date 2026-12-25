<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Services\getUserDataService;
use App\Models\NotaFinalMateria;
use Illuminate\Support\Facades\Session;

Route::get("pruebaServicio", function () {
    $service = new App\Services\CambiarGradoUsuarioService();
    $service->changeGradeUser(953, 10, 3, 10, 2, 1);
})->middleware(["auth", "verified", "role:Super-Admin"]);

Route::get("/", [App\Http\Controllers\MateriasController::class, "render"])
    ->middleware(["auth", "paymentStatus"])
    ->name("home");

#crear nuevo ciclo y promover estudiantes
Route::post("crear-ciclo", [
    App\Http\Controllers\administrador\SistemaController::class,
    "crearNuevoCiclo",
])
    ->middleware(["auth", "verified", "role:Super-Admin"])
    ->name("crear.ciclo");

#cambiar año escolar
Route::get("change-year/{year}", function ($year) {
    $year = intval($year);
    session()->put("school_year", $year);
    return redirect()
        ->back()
        ->with("success", "Año escolar cambiado correctamente a $year");
})
    ->middleware(["auth", "verified", "permission:administracion general"])
    ->name("change-year");

Route::get("dashboard", [
    App\Http\Controllers\MateriasController::class,
    "render",
])
    ->middleware(["auth", "paymentStatus"])
    ->name("dashboard");

Route::get("usuarios", [
    App\Http\Controllers\UsuariosController::class,
    "render",
])
    ->middleware(["auth", "permission:administrar usuarios|ver usuarios"])
    ->name("usuarios");

Route::get("competencias", [
    App\Http\Controllers\CompetenciasController::class,
    "render",
])
    ->middleware(["auth", "verified", "permission:administrar competencias"])
    ->name("competencias");

# boletines
Route::get("boletin/{estudianteID?}", [
    App\Http\Controllers\estudiantes\boletinesController::class,
    "render",
])
    ->middleware(["auth", "paymentStatus"])
    ->name("boletin");

Route::view("buscar-boletin", "pages.profesores.buscar-boletin")
    ->middleware(["auth", "permission:administrar materias"])
    ->name("buscar-boletin");

#competencias de materias
Route::get("materia/{materia}", [
    App\Http\Controllers\MateriasCompetenciasController::class,
    "render",
])
    ->middleware(["auth"])
    ->name("materia");

Route::get("actividades/{materia}/{periodo}/{competencia}", [
    App\Http\Controllers\ActividadesController::class,
    "render",
])
    ->middleware(["auth"])
    ->name("actividades");

Route::view("profile", "profile")
    ->middleware(["auth"])
    ->name("profile");

#periodos
Route::view("periodos", "periodos")
    ->middleware(["auth", "permission:administrar periodos"])
    ->name("periodos");

#rutas para mostrar datatables

#usuarios
Route::get("usuarios/data", [
    App\Http\Controllers\UsuariosController::class,
    "userData",
])
    ->middleware(["auth", "permission:administrar usuarios|ver usuarios"])
    ->name("user.data");

#materias
Route::get("materias/data", [
    App\Http\Controllers\MateriasController::class,
    "data",
])
    ->middleware(["auth", "paymentStatus", "permission:administrar materias|ver materias|ver notas"])
    ->name("materias.data");

#competencias
Route::get("competencias/data", [
    App\Http\Controllers\CompetenciasController::class,
    "data",
])
    ->middleware(["auth", "verified", "permission:administrar competencias"])
    ->name("competencias.data");

#competencias de materia
Route::get("competenciasMateria", [
    App\Http\Controllers\MateriasCompetenciasController::class,
    "data",
])
    ->middleware(["auth"])
    ->name("competenciasMateria");

#notas por materia y periodo para profesores
Route::get("notas-estudiantes", [
    App\Http\Controllers\profesores\NotasEstudiantes::class,
    "dataOfEstudiante",
])
    ->middleware(["auth", "permission:administrar notas"])
    ->name("notas-estudiantes");

#notas completas por materia y periodo para profesores
Route::get("calificaciones/{materia_id}/{periodo_id}", function (
    $materia_id,
    $periodo_id,
) {
    $usuario = request()->user();
    if (!$usuario) {
        abort(401, "No autenticado");
    }
    $materia = App\Models\Materia::find($materia_id);
    if (!$materia) {
        abort(404, "Materia no encontrada");
    }
    if (!$usuario->hasRole(["Super-Admin", "administrador"]) && (int) $materia->profesor_id !== (int) $usuario->id) {
        abort(403, "No autorizado para acceder a las calificaciones de esta materia");
    }

    return view("pages.profesores.administrar-notas", [
        "materiaId" => $materia_id,
        "periodoId" => $periodo_id,
    ]);
})
    ->middleware(["auth", "permission:administrar notas"])
    ->name("calificaciones");

#actividades
Route::get("actividades/data", [
    App\Http\Controllers\ActividadesController::class,
    "data",
])
    ->middleware(["auth", "permission:administrar actividades|ver materias|ver notas"])
    ->name("actividades.data");
#notas
Route::get("notas/{actividad_id}", [
    App\Http\Controllers\NotasController::class,
    "render",
])
    ->middleware(["auth", "permission:administrar notas"])
    ->name("notas.data");

#notas actividades
Route::get("notas-actividades/{materia_id}/{competencia_id}", [
    App\Http\Controllers\notasActividadesController::class,
    "render",
])
    ->middleware(["auth", "permission:administrar notas"])
    ->name("notas-actividades");

#periodos
Route::get("periodos/data", [
    App\Http\Controllers\PeriodosController::class,
    "getPeriodos",
])
    ->middleware(["auth", "permission:administrar periodos"])
    ->name("periodos.data");

#guardar notas
Route::post("notas/save", [
    App\Http\Controllers\NotasController::class,
    "save",
])->middleware(["auth", "permission:administrar notas"]);

#guardar notas de varias actividades
Route::post("notas/saveNotasActividades", [
    App\Http\Controllers\notasActividadesController::class,
    "saveNotasActividades",
])->middleware(["auth", "permission:administrar notas"]);

#guardar comentarios de periodo
Route::post("notas/saveComentarios", [
    App\Http\Controllers\Notas\ComentariosController::class,
    "saveComentarios",
])->middleware(["auth", "permission:administrar notas"]);

#edit usuarios
Route::get("edit-user/{userId?}", function ($userId = null) {
    return view("form-template", [
        "formComponent" => "forms.usuario-form",
        "formTitle" => "Editar usuarios",
        "params" => ["usuarioId" => $userId],
    ]);
})->middleware(["auth", "permission:administrar usuarios"]);

#edit competencias
Route::get("tablaCompetenciasEdit/{id}", [
    App\Livewire\Pages\Edit\Competencias::class,
    "createTable",
])
    ->middleware(["auth", "permission:administrar competencias"])
    ->name("tablaCompetenciasEdit");

#edit materias
Route::get("/edit/materias/{id}", function ($id) {
    return view("edit.materias", ["id" => $id]);
})
    ->middleware(["auth", "permission:administrar materias"])
    ->name("materias.edit");

#edit actividades
Route::get("/edit/actividades/{id}", function ($id) {
    return view("edit.actividades", ["id" => $id]);
})
    ->middleware(["auth", "permission:administrar actividades"])
    ->name("actividades.edit");

#vistas tipo edit
Route::get("/edit/competencias/{id}", function ($id) {
    return view("edit.competencias", ["id" => $id]);
})
    ->middleware(["auth", "permission:administrar competencias"])
    ->name("competencias.edit");

#mostrar formularios dinamicamente
Route::get("create-user", function () {
    return view("form-template", [
        "formComponent" => "forms.usuario-form",
        "formTitle" => "Agregar usuarios",
    ]);
})
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("create-user");

Route::get("create-materia", function () {
    return view("form-template", [
        "formComponent" => "forms.materias-form",
        "formTitle" => "Agregar materias",
    ]);
})
    ->middleware(["auth", "permission:administrar materias"])
    ->name("create-materia");

Route::get("create-competencia", function () {
    return view("form-template", [
        "formComponent" => "forms.competencias-form",
        "formTitle" => "Agregar competencias",
    ]);
})
    ->middleware(["auth", "permission:administrar competencias"])
    ->name("create-competencia");

Route::get("create-periodo/{id}", function ($id) {
    return view("form-template", [
        "formComponent" => "forms.periodos-form",
        "formTitle" => "Agregar periodos",
        "params" => [
            "id" => $id,
        ],
    ]);
})
    ->middleware(["auth", "permission:administrar periodos"])
    ->name("create-periodo");

Route::get("create-actividad/{materia}/{periodo}/{competencia}", function (
    $materia,
    $periodo,
    $competencia,
) {
    return view("form-template", [
        "formComponent" => "forms.actividades-form",
        "formTitle" => "Agregar actividades",
        "params" => [
            "materia" => $materia,
            "periodo" => $periodo,
            "competencia" => $competencia,
        ],
    ]);
})
    ->middleware(["auth", "permission:administrar actividades"])
    ->name("create-actividad");

#Rutas tipo DELETE
Route::post("generic-delete", [
    App\Http\Controllers\DeleteController::class,
    "delete",
])
    ->middleware(["auth", "permission:administrar materias|administrar usuarios|administrar competencias|administrar actividades|administrar grados|administrar roles|administrar permisos"])
    ->name("generic-delete");

Route::post("bulk-delete", [
    App\Http\Controllers\DeleteController::class,
    "bulkDelete",
])
    ->middleware(["auth", "permission:administrar materias|administrar usuarios|administrar competencias|administrar actividades|administrar grados"])
    ->name("bulk-delete");

#rutas Prueba
Route::view("prueba", "pruebas")
    ->middleware(["auth", "role:Super-Admin"])
    ->name("prueba");

# Dashboard Administrador
Route::view("dashboard-administrador", "pages.administrador.dashboard")
    ->middleware(["auth", "permission:administracion general"])
    ->name("dashboard-administrador");

#rutas Gestion Roles y Permisos
Route::get("gestion-roles/data", [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    "rolesTable",
])
    ->middleware(["auth", "permission:administrar roles"])
    ->name("gestion-roles.data");

Route::get("gestion-permisos/data", [
    App\Http\Controllers\administrador\RolesyPermisosController::class,
    "permissionTable",
])
    ->middleware(["auth", "permission:administrar roles|administrar permisos"])
    ->name("gestion-permisos.data");

Route::view("gestion-roles", "pages.administrador.gestion-roles")
    ->middleware(["auth", "permission:administrar roles"])
    ->name("gestion-roles");

Route::view("gestion-permisos", "pages.administrador.gestion-permisos")
    ->middleware(["auth", "permission:administrar roles|administrar permisos"])
    ->name("gestion-permisos");

Route::get("create-role/{role?}", function ($role = null) {
    return view("form-template", [
        "formComponent" => "forms.administrador.roles-form",
        "formTitle" => "Agregar roles",
        "params" => [
            "role" => $role,
        ],
    ]);
})
    ->middleware(["auth", "permission:administrar roles"])
    ->name("create-role");

#rutas Gestion Pagos
Route::view("gestion-pagos", "pages.administrador.gestion-pagos")
    ->middleware(["auth", "permission:administrar pagos"])
    ->name("gestion-pagos");
Route::get("gestion-pagos/data", [
    App\Http\Controllers\administrador\GestionPagosController::class,
    "data",
])
    ->middleware(["auth", "permission:administrar pagos"])
    ->name("gestion-pagos.data");

Route::get("gestion-pagos/change-state/{id}/{tipo}", [
    App\Http\Controllers\administrador\GestionPagosController::class,
    "cambiarEstadoPago",
])
    ->middleware(["auth", "permission:administrar pagos"])
    ->name("gestion-pagos.change-state");

Route::view("landing", "landing")->name("landing");

Route::view("fotos", "fotos")->name("fotos");

Route::get("tabla-prueba/{materia}/{periodo}/{competencia}", [
    App\Http\Controllers\ActividadesController::class,
    "data",
])
    ->middleware(["auth", "permission:administrar actividades|ver materias|ver notas"])
    ->name("tabla-prueba");

Route::get("tabla-notas", [
    App\Http\Controllers\NotasController::class,
    "table",
])
    ->middleware(["auth", "permission:administrar notas"])
    ->name("tabla-notas");

# rutas para importacion de usuarios
Route::get("usuarios/import", [
    App\Http\Controllers\UsuariosController::class,
    "importForm",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.import.form");
Route::post("usuarios/import", [
    App\Http\Controllers\UsuariosController::class,
    "import",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.import");

Route::post("usuarios/import-change-password", [
    App\Http\Controllers\UsuariosController::class,
    "importChangePassword",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.import.change-password");

Route::post("usuarios/import-teachers", [
    App\Http\Controllers\UsuariosController::class,
    "importTeachers",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.import.teachers");

Route::post("usuarios/import-grades", [
    App\Http\Controllers\UsuariosController::class,
    "importGrades",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.import.grades");

# rutas para template de importacion de usuarios
Route::get("users/template", [
    App\Http\Controllers\UsuariosController::class,
    "template",
])
    ->middleware(["auth", "permission:administrar usuarios"])
    ->name("users.template");

Route::get(
    "informes/generarInforme/{grado?}/{grupo?}/{materia?}/{tipoInforme?}",
    [
        App\Http\Controllers\administrador\informesController::class,
        "generarInforme",
    ],
)
    ->middleware(["auth", "permission:administrar materias|administracion general"])
    ->name("informes.generarInforme");

Route::get(
    "informes/exportar/{grado?}/{grupo?}/{materia?}/{periodo?}",
    [
        App\Http\Controllers\administrador\informesController::class,
        "exportarInforme",
    ],
)
    ->middleware(["auth", "permission:administrar materias|administracion general"])
    ->name("informes.exportar");

Route::get("informes/facturacion-electronica/export", [
    App\Http\Controllers\administrador\informesController::class,
    "exportarFacturacion",
])
    ->middleware(["auth", "permission:administrar facturacion"])
    ->name("informes.facturacion-electronica.export");

Route::get("informes/facturacion-electronica", [
    App\Http\Controllers\administrador\informesController::class,
    "informeFacturacionElectronica",
])
    ->middleware(["auth", "permission:administrar facturacion"])
    ->name("informes.facturacion-electronica");

Route::view(
    "informes/facturacion-electronica/data",
    "pages.administrador.informe-facturacion-electronica",
)
    ->middleware(["auth", "permission:administrar facturacion"])
    ->name("informes.facturacion-electronica.data");

Route::view("informes", "pages.administrador.informe")
    ->middleware(["auth", "permission:administrar materias|administracion general"])
    ->name("informes");

Route::view(
    "dashboard-estudiantes/{estudianteId?}",
    "pages.estudiantes.dashboard-estudiantes",
)
    ->middleware(["auth"])
    ->name("dashboard-estudiantes");

Route::get("matricula/{estudianteId?}", function ($estudianteId = null) {
    $usuario = request()->user();
    if (!$usuario) {
        abort(401, "No autenticado");
    }
    if (!$usuario->hasRole(["administrador", "Super-Admin"])) {
        $estudianteId = $usuario->id;
    }

    return view("pages.estudiantes.matriculas", compact("estudianteId"));
})
    ->middleware(["auth", "paymentStatus"])
    ->name("matricula");
Route::get("documento/{path}/{ver}", [
    App\Http\Controllers\archivos\MostrarArchivosController::class,
    "mostrar",
])
    ->middleware(["auth"])
    ->name("documentos.show")
    ->where("path", ".*");

Route::get("certificados/{usuarioId}", [
    App\Http\Controllers\administrador\certificadosController::class,
    "render",
])
    ->middleware(["auth", "permission:administracion general"])
    ->name("certificados");

Route::get("/documentos/ver/{tipo}/{estudianteId}", [
    App\Http\Controllers\Matriculas\MostrarContratosController::class,
    "mostrar",
])
    ->middleware(["auth"])
    ->whereNumber("estudianteId")
    ->name("documentos.ver");

require __DIR__ . "/auth.php";
