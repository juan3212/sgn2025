<?php

namespace App\Http\Controllers\archivos;

use App\Http\Controllers\Controller;
use App\Services\DocumentoStorageService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MostrarArchivosController extends Controller
{
    private DocumentoStorageService $documentoStorage;

    public function __construct(?DocumentoStorageService $documentoStorage = null)
    {
        $this->documentoStorage = $documentoStorage ?? app(DocumentoStorageService::class);
    }

    public function mostrar($path, $ver)
    {
        $usuarioActual = Auth::user();
        if (! $usuarioActual) {
            abort(401, 'No autenticado');
        }

        $cleanPath = $this->documentoStorage->normalizePath((string) $path);
        if ($cleanPath === null) {
            abort(404, 'Archivo no encontrado');
        }

        if (! $this->usuarioPuedeAcceder($usuarioActual, $cleanPath)) {
            abort(403, 'No tiene permisos para acceder a este archivo');
        }

        $response = $this->documentoStorage->response($cleanPath);
        if ($response === null) {
            abort(404, 'Archivo no encontrado');
        }

        return $response;
    }

    private function usuarioPuedeAcceder(Authenticatable $usuarioActual, string $cleanPath): bool
    {
        if (method_exists($usuarioActual, 'hasRole') && $usuarioActual->hasRole(['administrador', 'profesor', 'Super-Admin'])) {
            return true;
        }

        $pathSegments = explode('/', $cleanPath);
        $userNuip = trim((string) ($usuarioActual->nuip ?? ''));

        if ($userNuip !== '' && in_array($userNuip, $pathSegments, true)) {
            return true;
        }

        $userId = $usuarioActual->getAuthIdentifier();
        if ($userId === null) {
            return false;
        }

        // Si es acudiente/padre, permitir también los documentos de sus hijos a cargo
        $childrenNuips = DB::table('usuario_has_child')
            ->join('usuarios', 'usuarios.id', '=', 'usuario_has_child.child_id')
            ->where('usuario_has_child.parent_id', $userId)
            ->pluck('usuarios.nuip')
            ->map(fn ($n) => trim((string) $n))
            ->filter(fn ($n) => $n !== '')
            ->toArray();

        foreach ($childrenNuips as $nuip) {
            if (in_array($nuip, $pathSegments, true)) {
                return true;
            }
        }

        // Si es estudiante, permitir también los documentos de sus padres/acudientes vinculados
        $parentsNuips = DB::table('usuario_has_child')
            ->join('usuarios', 'usuarios.id', '=', 'usuario_has_child.parent_id')
            ->where('usuario_has_child.child_id', $userId)
            ->pluck('usuarios.nuip')
            ->map(fn ($n) => trim((string) $n))
            ->filter(fn ($n) => $n !== '')
            ->toArray();

        foreach ($parentsNuips as $nuip) {
            if (in_array($nuip, $pathSegments, true)) {
                return true;
            }
        }

        return false;
    }
}
