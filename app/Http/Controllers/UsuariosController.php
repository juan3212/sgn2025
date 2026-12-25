<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Usuario;
use Yajra\DataTables\DataTables;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\UsersImport;
use App\Imports\UsersImportTeachers;
use App\Imports\ChangeGradeImport;
use App\Imports\ChangePasswordImport;
use App\Services\CambiarGradoUsuarioService;
use App\Services\getPeriodoService;
use App\Models\Grado;
use App\Models\Grupo;
use Spatie\Permission\Models\Role;
use App\Exports\UsersExport;

class UsuariosController extends Controller
{
    //
    protected $usersExport = UsersExport::class;
    private $user;
    public $grados;
    public $grupos;
    public $roles;

    public function __construct()
    {
    }

    public function getUserData()
    {
        $usersQuery = Usuario::withoutGlobalScope("usuarioRetirado")
            ->select(
            "usuarios.id as id",
            "usuarios.nombre as nombre",
            "usuarios.apellido as apellido",
            "usuarios.nuip as nuip",
            "usuarios.correo as correo",
            "grados.grado as grado",
            "grupos.grupo as grupo",
            "roles.name as role",
        )
            ->leftjoin(
                "usuario_grado",
                "usuario_grado.usuario_id",
                "=",
                "usuarios.id",
            )
            ->leftjoin("grados", "grados.id", "=", "usuario_grado.grado_id")
            ->leftjoin("grupos", "grupos.id", "=", "usuario_grado.grupo_id")
            ->leftjoin(
                "model_has_roles",
                "model_has_roles.model_id",
                "=",
                "usuarios.id",
            )
            ->leftjoin("roles", "roles.id", "=", "model_has_roles.role_id");

        return $usersQuery;
    }

    public function userData(Request $request)
    {
        $user = auth()->user();
        if (! $user) {
            abort(401, 'No autenticado');
        }
        $this->user = $user;

        $usuarios = $this->getUserData();
        if ($request->grado) {
            $usuarios = $usuarios->where("grados.id", $request->grado);
        }
        if ($request->grupo) {
            $usuarios = $usuarios->where("grupos.id", $request->grupo);
        }
        if ($request->role) {
            $usuarios = $usuarios->where("roles.id", $request->role);
        }
        if ($this->user->hasRole('profesor') && ! $this->user->hasRole(['Super-Admin', 'administrador'])) {
            $usuarios = $usuarios->where("roles.id", 2);
        }
        if ($request->action == 'export') {
            if (! $this->user->can('administrar usuarios')) {
                abort(403, 'No autorizado para exportar usuarios');
            }

            return $this->exportUsers($usuarios);
        }
        $datatables = new DataTables();
        return $datatables
            ->eloquent($usuarios)
            ->addColumn("checkbox", function ($usuario) {
                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="' .
                    $usuario->id .
                    '">';
            })
            ->addColumn("action", function ($usuario) {
                return '<a href="#" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i> Edit</a>
                        <a href="#" class="btn btn-xs btn-danger delete" data-id="' .
                    $usuario->id .
                    '"><i class="glyphicon glyphicon-trash"></i> Delete</a>';
            })
            ->rawColumns(["action", "checkbox"])
            ->toJson();
    }

    private function exportUsers($usuarios)
    {
        return Excel::download(new UsersExport($usuarios), 'usuarios.xlsx');
    }

    public function delete($id)
    {
        $usuario = Usuario::find($id);
        $usuario->delete();
        return redirect()->route("dashboard");
    }

    public function importForm()
    {
        return view("usuarios.import");
    }

    public function import(Request $request)
    {
        set_time_limit(300); // Aumenta el limite a 5 minutos
        ini_set("memory_limit", "512M");
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        Excel::import(new UsersImport(), $request->file("file"));

        return redirect()
            ->route("usuarios")
            ->with("success", "Usuarios importados correctamente.");
    }

    public function importTeachers(Request $request)
    {
        set_time_limit(300);
        ini_set("memory_limit", "512M");
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        Excel::import(new UsersImportTeachers(), $request->file("file"));

        // return redirect()->route('usuarios')->with('success', 'Usuarios importados correctamente.');
    }

    public function retirarUsuario(Request $request)
    {
        $usuarioRetirado = UsuarioRetirado::updateOrCreate(
            [
                "usuario_id" => $request->usuario_id,
            ],
            [
                "motivo_retiro" => $request->motivo_retiro,
            ],
        );

        return redirect()
            ->route("usuarios")
            ->with("success", "Usuario retirado correctamente.");
    }
    public function importGrades(
        Request $request,
        CambiarGradoUsuarioService $cambiarGradoUsuarioService,
        getPeriodoService $getPeriodoService,
    ) {
        set_time_limit(300);
        ini_set("memory_limit", "512M");
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        Excel::import(
            new ChangeGradeImport(
                $cambiarGradoUsuarioService,
                $getPeriodoService,
            ),
            $request->file("file"),
        );

        //return redirect()
        //    ->route("usuarios")
        //    ->with("success", "Usuarios importados correctamente.");
    }

    public function importChangePassword(Request $request)
    {
        set_time_limit(300);
        ini_set("memory_limit", "512M");
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        Excel::import(new ChangePasswordImport(), $request->file("file"));

        return redirect()
            ->route("usuarios")
            ->with("success", "Usuarios importados correctamente.");
    }

    public function template()
    {
        return response()->download(
            storage_path(
                "app/public/templates/TEMPLATE_IMPORT_ESTUDIANTES_PADRES.xlsx",
            ),
        );
    }

    public function getFilterData()
    {
        $this->grados = Grado::all();
        $this->grupos = Grupo::all();
        $this->roles = Role::all();
    }

    public function render()
    {
        $this->getFilterData();
        return view("usuarios", [
            "grados" => $this->grados,
            "grupos" => $this->grupos,
            "roles" => $this->roles,
        ]);
    }
}
