<?php

namespace App\Services;

use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class ExportDataService
{
    public const ROLE_ESTUDIANTE_ID = 2;

    private ?InformeNotasService $informeNotasService;

    public function __construct(?InformeNotasService $informeNotasService = null)
    {
        $this->informeNotasService = $informeNotasService;
    }

    /**
     * Build the base/filtered query for users DataTable and Excel export.
     *
     * @param  array<string, mixed>  $filters
     */
    public function buildUsuariosQuery(array $filters = []): EloquentBuilder
    {
        $query = Usuario::withoutGlobalScope('usuarioRetirado')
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
            ->leftJoin('usuario_grado', 'usuario_grado.usuario_id', '=', 'usuarios.id')
            ->leftJoin('grados', 'grados.id', '=', 'usuario_grado.grado_id')
            ->leftJoin('grupos', 'grupos.id', '=', 'usuario_grado.grupo_id')
            ->leftJoin('model_has_roles', 'model_has_roles.model_id', '=', 'usuarios.id')
            ->leftJoin('roles', 'roles.id', '=', 'model_has_roles.role_id');

        if (! empty($filters['grado'])) {
            $query->where('grados.id', $filters['grado']);
        }

        if (! empty($filters['grupo'])) {
            $query->where('grupos.id', $filters['grupo']);
        }

        if (! empty($filters['solo_estudiantes'])) {
            $query->where('roles.id', self::ROLE_ESTUDIANTE_ID);
        } elseif (! empty($filters['role'])) {
            $query->where('roles.id', $filters['role']);
        }

        return $query;
    }

    /**
     * Build the electronic billing query shared by DataTable and Excel export.
     */
    public function buildFacturacionQuery(): QueryBuilder
    {
        return DB::table('matricula_completada_info as info')
            ->join('usuario_facturacion as fact', 'fact.estudiante_id', '=', 'info.estudiante_id')
            ->join('usuarios', 'usuarios.id', '=', 'fact.acudiente_id')
            ->join('usuarios as estudiantes', 'estudiantes.id', '=', 'fact.estudiante_id')
            ->join('usuario_grado', 'usuario_grado.usuario_id', '=', 'estudiantes.id')
            ->join('grados', 'grados.id', '=', DB::raw('(usuario_grado.grado_id)+1'))
            ->leftJoin('usuario_contacto as contacto', function ($join) {
                $join->on('contacto.id', '=', DB::raw('(SELECT id FROM usuario_contacto WHERE usuario_id = usuarios.id ORDER BY id ASC LIMIT 1)'));
            })
            ->select(
                'info.estudiante_id',
                'info.updated_at as fecha_facturacion',
                'fact.*',
                'usuarios.nombre as nombre_acudiente',
                'usuarios.apellido as apellido_acudiente',
                'usuarios.nuip as nuip_acudiente',
                'estudiantes.*',
                'usuario_grado.*',
                'grados.*',
                'contacto.*'
            )
            ->orderBy('info.estudiante_id');
    }

    /**
     * Generate the failing subjects report shared by informesController and queued exports.
     *
     * @return array<int, array<string, mixed>>
     */
    public function generarInformeMaterias(
        $grado = null,
        $grupo = null,
        $materia = null,
        $periodoId = null,
        string $tipoInforme = 'reprobados',
        bool $incluirPeriodoActual = true,
    ): array {
        return ($this->informeNotasService ?? app(InformeNotasService::class))->generarInforme(
            $grado,
            $grupo,
            $materia,
            $periodoId,
            $tipoInforme,
            $incluirPeriodoActual,
        );
    }
}
