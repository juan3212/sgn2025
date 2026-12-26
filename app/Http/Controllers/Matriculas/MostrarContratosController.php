<?php

namespace App\Http\Controllers\Matriculas;

use App\Http\Controllers\Controller;
use App\Services\MatriculaAuthorizationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MostrarContratosController extends Controller
{
    private const TIPOS_PERMITIDOS = ['contrato', 'carta', 'pagare', 'autorizacion'];

    public function mostrar($tipo, $estudianteId)
    {
        $this->validatePermission((int) $estudianteId);

        if (! in_array((string) $tipo, self::TIPOS_PERMITIDOS, true)) {
            abort(404, 'Documento no encontrado');
        }

        $grados = DB::table('grados')
            ->select('grados.*')
            ->get();

        $estudiante = DB::table('usuarios')
            ->select('usuarios.*', 'usuario_grado.grado_id', 'grados.grado')
            ->join('usuario_grado', 'usuario_grado.usuario_id', '=', 'usuarios.id')
            ->join('grados', 'grados.id', '=', 'usuario_grado.grado_id')
            ->where('usuarios.id', $estudianteId)
            ->first();

        if (! $estudiante) {
            abort(404, 'Estudiante no encontrado');
        }

        $padres = DB::table('usuario_has_child')
            ->select('usuario_has_child.parentesco', 'usuarios.nombre', 'usuarios.apellido', 'usuarios.nuip', 'usuario_contacto.email', 'usuario_contacto.telefono', 'usuario_contacto.direccion')
            ->where('child_id', $estudianteId)
            ->join('usuarios', 'usuarios.id', '=', 'usuario_has_child.parent_id')
            ->leftJoin('usuario_contacto', 'usuario_contacto.usuario_id', '=', 'usuarios.id')
            ->get();

        $acudienteFacturacion = DB::table('usuario_facturacion')
            ->select('usuarios.nombre', 'usuarios.apellido', 'usuarios.nuip', 'usuario_contacto.email', 'usuario_contacto.telefono', 'usuario_contacto.direccion')
            ->where('estudiante_id', $estudianteId)
            ->join('usuarios', 'usuarios.id', '=', 'usuario_facturacion.acudiente_id')
            ->leftJoin('usuario_contacto', 'usuario_contacto.usuario_id', '=', 'usuarios.id')
            ->first();

        $valores = DB::table('usuario_valores_matricula_pension')
            ->select('*')
            ->where('usuario_id', $estudianteId)
            ->first();

        $promovido = DB::table('usuarios_promovidos')
            ->select('*')
            ->where('usuario_id', $estudianteId)
            ->first();

        $padre = $padres->where('parentesco', 'Padre')->first();
        $madre = $padres->where('parentesco', 'Madre')->first();
        $padreMadre = $padres->where('parentesco', 'Padre/Madre_cabeza_de_familia')->first();

        $gradoDestinoId = $promovido ? $promovido->grado_destino : ($estudiante->grado_id + 1);
        $gradoDestino = $grados->where('id', $gradoDestinoId)->first();

        $father = $padreMadre ?? $padre;
        $mother = $padreMadre ?? $madre;

        $billedFullName = trim(($acudienteFacturacion?->nombre ?? '').' '.($acudienteFacturacion?->apellido ?? ''));

        $datos = [
            'studentName' => trim(($estudiante->nombre ?? '').' '.($estudiante->apellido ?? '')),
            'studentGrade' => $gradoDestino?->grado ?? ($estudiante->grado ?? ''),
            'matricula' => number_format((float) ($valores?->valor_matricula ?? 0), 0, ',', '.'),
            'pension' => number_format((float) ($valores?->valor_pension ?? 0), 0, ',', '.'),
            'fatherName' => trim(($father?->nombre ?? '').' '.($father?->apellido ?? '')),
            'fatherCc' => $father?->nuip ?? '',
            'fatherEmail' => $father?->email ?? '',
            'fatherPhone' => $father?->telefono ?? '',
            'motherName' => trim(($mother?->nombre ?? '').' '.($mother?->apellido ?? '')),
            'motherCc' => $mother?->nuip ?? '',
            'motherEmail' => $mother?->email ?? '',
            'motherPhone' => $mother?->telefono ?? '',
            'parentName' => $billedFullName,
            'parentId' => $acudienteFacturacion?->nuip ?? '',
            'parentIdCity' => 'Bogotá',
            'billedName' => $billedFullName,
            'billedId' => $acudienteFacturacion?->nuip ?? '',
            'billedEmail' => $acudienteFacturacion?->email ?? '',
            'billedAddress' => $acudienteFacturacion?->direccion ?? '',
            'billedPhone' => $acudienteFacturacion?->telefono ?? '',
        ];

        return view('matriculas.mostrar-contrato', [
            'tipo' => $tipo,
            'datos' => $datos,
        ]);
    }

    private function validatePermission(int $estudianteId): bool
    {
        $usuarioActual = Auth::user();
        if (! $usuarioActual) {
            abort(401, 'No autenticado');
        }

        if (app(MatriculaAuthorizationService::class)->canAccessEstudiante($usuarioActual, $estudianteId)) {
            return true;
        }

        abort(404, 'Archivo no encontrado');
    }
}
