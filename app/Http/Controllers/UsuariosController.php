<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Usuario;
use Yajra\DataTables\DataTables;
use Maatwebsite\Excel\Facades\Excel;
use App\Services\CambiarGradoUsuarioService;
use App\Services\ExportDataService;
use App\Services\getPeriodoService;
use App\Services\ImportExportQueueService;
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
        $this->user = auth()->user();
    }

    public function getUserData()
    {
        return app(ExportDataService::class)->buildUsuariosQuery();
    }

    public function userData(Request $request)
    {
        $user = auth()->user() ?? $this->user;
        $isProfesor = (bool) ($user && $user->hasRole('profesor'));

        $usuarios = app(ExportDataService::class)->buildUsuariosQuery([
            'grado' => $request->grado,
            'grupo' => $request->grupo,
            'role' => $isProfesor ? null : $request->role,
            'solo_estudiantes' => $isProfesor,
        ]);

        if ($request->action == 'export') {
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
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_USUARIOS,
            $request->file("file"),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route("usuarios")
            ->with("success", "Importación de usuarios encolada correctamente.")
            ->with("transfer_id", $transfer['id']);
    }

    public function importTeachers(Request $request)
    {
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_DOCENTES,
            $request->file("file"),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route("usuarios")
            ->with("success", "Importación de docentes encolada correctamente.")
            ->with("transfer_id", $transfer['id']);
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
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_GRADOS,
            $request->file("file"),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route("usuarios")
            ->with("success", "Importación de grados encolada correctamente.")
            ->with("transfer_id", $transfer['id']);
    }

    public function importChangePassword(Request $request)
    {
        $request->validate([
            "file" => "required|file|mimes:xlsx,csv|max:10240",
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_CONTRASENAS,
            $request->file("file"),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route("usuarios")
            ->with("success", "Importación de contraseñas encolada correctamente.")
            ->with("transfer_id", $transfer['id']);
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
