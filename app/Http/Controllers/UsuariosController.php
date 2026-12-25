<?php

namespace App\Http\Controllers;

use App\Exports\UsersExport;
use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Usuario;
use App\Services\CambiarGradoUsuarioService;
use App\Services\getPeriodoService;
use App\Services\ImportExportQueueService;
use Illuminate\Http\Request;
use Spatie\Permission\Models\Role;
use Yajra\DataTables\DataTables;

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
        $usersQuery = Usuario::withoutGlobalScope('usuarioRetirado')
            ->select(
                'usuarios.id as id',
                'usuarios.nombre as nombre',
                'usuarios.apellido as apellido',
                'usuarios.nuip as nuip',
                'usuarios.correo as correo',
                'grados.grado as grado',
                'grupos.grupo as grupo',
                'roles.name as role',
            )
            ->leftjoin(
                'usuario_grado',
                'usuario_grado.usuario_id',
                '=',
                'usuarios.id',
            )
            ->leftjoin('grados', 'grados.id', '=', 'usuario_grado.grado_id')
            ->leftjoin('grupos', 'grupos.id', '=', 'usuario_grado.grupo_id')
            ->leftjoin(
                'model_has_roles',
                'model_has_roles.model_id',
                '=',
                'usuarios.id',
            )
            ->leftjoin('roles', 'roles.id', '=', 'model_has_roles.role_id');

        return $usersQuery;
    }

    public function userData(Request $request)
    {
        $usuarios = $this->getUserData();
        if ($request->grado) {
            $usuarios = $usuarios->where('grados.id', $request->grado);
        }
        if ($request->grupo) {
            $usuarios = $usuarios->where('grupos.id', $request->grupo);
        }
        if ($request->role) {
            $usuarios = $usuarios->where('roles.id', $request->role);
        }
        if ($request->action == 'export') {
            return $this->exportUsers($request);
        }
        if ($this->user->hasRole('profesor')) {
            $usuarios = $usuarios->where('roles.id', 2);
        }
        $datatables = new DataTables;

        return $datatables
            ->eloquent($usuarios)
            ->addColumn('checkbox', function ($usuario) {
                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.
                    $usuario->id.
                    '">';
            })
            ->addColumn('action', function ($usuario) {
                return '<a href="#" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i> Edit</a>
                        <a href="#" class="btn btn-xs btn-danger delete" data-id="'.
                    $usuario->id.
                    '"><i class="glyphicon glyphicon-trash"></i> Delete</a>';
            })
            ->rawColumns(['action', 'checkbox'])
            ->toJson();
    }

    private function exportUsers(Request $request)
    {
        $result = app(ImportExportQueueService::class)->encolarExportacion(
            ImportExportQueueService::EXPORT_USUARIOS,
            [
                'grado' => $request->grado,
                'grupo' => $request->grupo,
                'role' => $request->role,
            ],
            'xlsx',
            requestedBy: auth()->id(),
        );

        if ($request->expectsJson()) {
            return response()->json([
                'queued' => true,
                'path' => $result['path'],
                'message' => 'Exportación de usuarios encolada correctamente.',
            ], 202);
        }

        return redirect()
            ->back()
            ->with('success', 'Exportación de usuarios encolada correctamente.');
    }

    public function delete($id)
    {
        $usuario = Usuario::find($id);
        $usuario->delete();

        return redirect()->route('dashboard');
    }

    public function importForm()
    {
        return view('usuarios.import');
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_USUARIOS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de usuarios encolada correctamente.');
    }

    public function importTeachers(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_DOCENTES,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de docentes encolada correctamente.');
    }

    public function retirarUsuario(Request $request)
    {
        $usuarioRetirado = UsuarioRetirado::updateOrCreate(
            [
                'usuario_id' => $request->usuario_id,
            ],
            [
                'motivo_retiro' => $request->motivo_retiro,
            ],
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Usuario retirado correctamente.');
    }

    public function importGrades(
        Request $request,
        CambiarGradoUsuarioService $cambiarGradoUsuarioService,
        getPeriodoService $getPeriodoService,
    ) {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_GRADOS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de grados encolada correctamente.');
    }

    public function importChangePassword(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_CONTRASENAS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de contraseñas encolada correctamente.');
    }

    public function template()
    {
        return response()->download(
            storage_path(
                'app/public/templates/TEMPLATE_IMPORT_ESTUDIANTES_PADRES.xlsx',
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

        return view('usuarios', [
            'grados' => $this->grados,
            'grupos' => $this->grupos,
            'roles' => $this->roles,
        ]);
    }
}
