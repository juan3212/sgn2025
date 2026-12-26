<?php

namespace App\Http\Controllers;

use App\Exports\UsersExport;
use App\Models\Grado;
use App\Models\Grupo;
use App\Models\Usuario;
use App\Models\UsuarioRetirado;
use App\Policies\MateriaPolicy;
use App\Services\ExportDataService;
use App\Services\ImportExportQueueService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Role;
use Yajra\DataTables\DataTables;

class UsuariosController extends Controller
{
    protected $usersExport = UsersExport::class;

    public $grados;

    public $grupos;

    public $roles;

    public function __construct() {}

    public function getUserData()
    {
        return app(ExportDataService::class)->buildUsuariosQuery();
    }

    public function userData(Request $request)
    {
        Gate::authorize('viewAny', Usuario::class);

        $user = Auth::user();
        $isAdmin = $user instanceof Usuario && MateriaPolicy::isAdminUser($user);
        $isProfesor = (bool) ($user instanceof Usuario && ! $isAdmin && $user->hasRole('profesor'));

        $usuarios = app(ExportDataService::class)->buildUsuariosQuery([
            'grado' => $request->grado,
            'grupo' => $request->grupo,
            'role' => $isProfesor ? null : $request->role,
            'solo_estudiantes' => $isProfesor,
        ]);

        if ($request->action == 'export') {
            return $this->exportUsers($usuarios);
        }

        $usuarios->with(['roles.permissions', 'permissions']);

        $deleteAllowedCache = [];
        $canDeleteUsuario = static function (Usuario $usuario) use (&$deleteAllowedCache): bool {
            $id = (int) $usuario->id;
            if (! array_key_exists($id, $deleteAllowedCache)) {
                $deleteAllowedCache[$id] = Gate::allows('delete', $usuario);
            }

            return $deleteAllowedCache[$id];
        };

        $datatables = new DataTables;

        return $datatables
            ->eloquent($usuarios)
            ->addColumn('checkbox', function ($usuario) use ($canDeleteUsuario) {
                if (! $canDeleteUsuario($usuario)) {
                    return '';
                }

                return '<input type="checkbox" class="select-checkbox form-checkbox h-5 w-5 text-blue-600" data-id="'.
                    $usuario->id.
                    '">';
            })
            ->addColumn('action', function ($usuario) use ($canDeleteUsuario) {
                $buttons = '';

                if (Gate::allows('update', $usuario)) {
                    $buttons .= '<a href="/edit-user/'.$usuario->id.'" class="btn btn-xs btn-primary"><i class="glyphicon glyphicon-edit"></i> Edit</a>';
                }

                if ($canDeleteUsuario($usuario)) {
                    $buttons .= ($buttons !== '' ? "\n                        " : '').'<a href="#" class="btn btn-xs btn-danger delete" data-id="'.
                        $usuario->id.
                        '"><i class="glyphicon glyphicon-trash"></i> Delete</a>';
                }

                return $buttons;
            })
            ->removeColumn('roles')
            ->removeColumn('permissions')
            ->rawColumns(['action', 'checkbox'])
            ->toJson();
    }

    private function exportUsers($usuarios)
    {
        return Excel::download(new UsersExport($usuarios), 'usuarios.xlsx');
    }

    public function create()
    {
        Gate::authorize('create', Usuario::class);

        return view('form-template', [
            'formComponent' => 'forms.usuario-form',
            'formTitle' => 'Agregar usuarios',
        ]);
    }

    public function edit($userId = null)
    {
        if ($userId !== null) {
            $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with('roles')->findOrFail((int) $userId);
            Gate::authorize('update', $usuario);
        } else {
            Gate::authorize('create', Usuario::class);
        }

        return view('form-template', [
            'formComponent' => 'forms.usuario-form',
            'formTitle' => 'Editar usuarios',
            'params' => ['usuarioId' => $userId !== null ? (int) $userId : null],
        ]);
    }

    public function delete($id)
    {
        $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with('roles')->findOrFail($id);
        $this->authorizeDeleteTarget($usuario);
        $usuario->delete();

        return response()->json(['success' => 'Usuario eliminado con éxito.']);
    }

    public function destroy(Usuario|int|string $usuario)
    {
        $model = $usuario instanceof Usuario
            ? $usuario->loadMissing('roles')
            : Usuario::withoutGlobalScope('usuarioRetirado')->with('roles')->findOrFail((int) $usuario);

        $this->authorizeDeleteTarget($model);
        $model->delete();

        return response()->json(['success' => 'Usuario eliminado con éxito.']);
    }

    public function bulkDestroy(Request $request)
    {
        Gate::authorize('deleteAny', Usuario::class);

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:200',
            'ids.*' => 'integer|min:1',
        ]);

        $ids = array_values(array_unique(array_map('intval', $validated['ids'])));

        $count = DB::transaction(function () use ($ids): int {
            $usuarios = Usuario::withoutGlobalScope('usuarioRetirado')
                ->with(['roles.permissions', 'permissions'])
                ->whereIn('id', $ids)
                ->lockForUpdate()
                ->get();

            foreach ($usuarios as $usuario) {
                $this->authorizeDeleteTarget($usuario);
            }

            if ($usuarios->isEmpty()) {
                return 0;
            }

            return Usuario::withoutGlobalScope('usuarioRetirado')
                ->whereIn('id', $usuarios->pluck('id')->all())
                ->delete();
        });

        return response()->json([
            'success' => "Se han eliminado {$count} elementos correctamente.",
            'count' => $count,
        ]);
    }

    public function importForm()
    {
        Gate::authorize('create', Usuario::class);

        return view('usuarios.import');
    }

    public function import(Request $request)
    {
        Gate::authorize('create', Usuario::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_USUARIOS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de usuarios encolada correctamente.')
            ->with('transfer_id', $transfer['id']);
    }

    public function importTeachers(Request $request)
    {
        Gate::authorize('create', Usuario::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_DOCENTES,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de docentes encolada correctamente.')
            ->with('transfer_id', $transfer['id']);
    }

    public function retirarUsuario(Request $request)
    {
        $validated = $request->validate([
            'usuario_id' => 'required|integer|min:1',
            'motivo_retiro' => 'required|string|max:500',
        ]);

        $usuario = Usuario::withoutGlobalScope('usuarioRetirado')->with('roles')->findOrFail((int) $validated['usuario_id']);

        if (Auth::id() !== null && (int) $usuario->id === (int) Auth::id()) {
            throw new AuthorizationException('No puedes retirar tu propio usuario.');
        }

        Gate::authorize('update', $usuario);

        UsuarioRetirado::updateOrCreate(
            [
                'usuario_id' => $usuario->id,
            ],
            [
                'motivo_retiro' => $validated['motivo_retiro'],
            ],
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Usuario retirado correctamente.');
    }

    public function importGrades(Request $request)
    {
        Gate::authorize('create', Usuario::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_GRADOS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de grados encolada correctamente.')
            ->with('transfer_id', $transfer['id']);
    }

    public function importChangePassword(Request $request)
    {
        Gate::authorize('create', Usuario::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,csv|max:10240',
        ]);

        $transfer = app(ImportExportQueueService::class)->encolarImportacion(
            ImportExportQueueService::IMPORT_CONTRASENAS,
            $request->file('file'),
            requestedBy: auth()->id(),
        );

        return redirect()
            ->route('usuarios')
            ->with('success', 'Importación de contraseñas encolada correctamente.')
            ->with('transfer_id', $transfer['id']);
    }

    public function template()
    {
        Gate::authorize('create', Usuario::class);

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
        Gate::authorize('viewAny', Usuario::class);

        $this->getFilterData();

        return view('usuarios', [
            'grados' => $this->grados,
            'grupos' => $this->grupos,
            'roles' => $this->roles,
        ]);
    }

    private function authorizeDeleteTarget(Usuario $usuario): void
    {
        Gate::authorize('delete', $usuario);
    }
}
