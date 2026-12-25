<?php

namespace App\Services;

use App\Exports\FacturacionExport;
use App\Exports\InformeMateriasReprobadasExport;
use App\Exports\PlanillaNotasPeriodoExport;
use App\Exports\UsersExport;
use App\Http\Controllers\administrador\informesController;
use App\Imports\ChangeGradeImport;
use App\Imports\ChangePasswordImport;
use App\Imports\UsersImport;
use App\Imports\UsersImportTeachers;
use App\Jobs\ExportarArchivoJob;
use App\Jobs\ImportarArchivoJob;
use App\Models\Competencia;
use App\Models\Materia;
use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class ImportExportQueueService
{
    public const IMPORT_USUARIOS = 'usuarios';

    public const IMPORT_DOCENTES = 'docentes';

    public const IMPORT_GRADOS = 'grados';

    public const IMPORT_CONTRASENAS = 'contrasenas';

    public const EXPORT_USUARIOS = 'usuarios';

    public const EXPORT_FACTURACION = 'facturacion';

    public const EXPORT_INFORME_MATERIAS = 'informe_materias';

    public const EXPORT_PLANILLA_NOTAS = 'planilla_notas';

    public const DEFAULT_DISK = 'local';

    private SchoolDatabaseManager $databaseManager;

    public function __construct(?SchoolDatabaseManager $databaseManager = null)
    {
        $this->databaseManager = $databaseManager ?? app(SchoolDatabaseManager::class);
    }

    /**
     * Stage uploaded file (if needed) and enqueue an Excel/CSV import job with school DB context.
     *
     * @return array{queued: bool, tipo: string, path: string, disk: string, school_database: ?string}
     */
    public function encolarImportacion(
        string $tipo,
        UploadedFile|string $file,
        ?string $disk = null,
        ?int $requestedBy = null,
        ?bool $deleteAfterProcess = null,
    ): array {
        $this->assertValidImportType($tipo);

        $targetDisk = ($disk !== null && $disk !== '') ? $disk : self::DEFAULT_DISK;

        if ($file instanceof UploadedFile) {
            $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension() ?: 'xlsx'));
            if (! in_array($extension, ['xlsx', 'csv'], true)) {
                throw new InvalidArgumentException("Extensión de archivo no permitida para importación: {$extension}");
            }

            $filename = Str::uuid()->toString().'.'.$extension;
            $storedPath = Storage::disk($targetDisk)->putFileAs('imports/queued', $file, $filename);

            if (! is_string($storedPath) || $storedPath === '') {
                throw new RuntimeException('No se pudo almacenar el archivo temporal para la importación en cola.');
            }

            $shouldDelete = $deleteAfterProcess ?? true;
        } else {
            $storedPath = $file;
            $shouldDelete = $deleteAfterProcess ?? false;
        }

        $context = $this->resolveDatabaseContext();

        $this->databaseManager->dispatchOnQueueDatabase(
            static function () use ($tipo, $storedPath, $targetDisk, $context, $requestedBy, $shouldDelete): void {
                ImportarArchivoJob::dispatch(
                    $tipo,
                    $storedPath,
                    $targetDisk,
                    $context['database'],
                    $context['connection'],
                    $requestedBy,
                    $shouldDelete,
                );
            },
            $context['connection'],
        );

        return [
            'queued' => true,
            'tipo' => $tipo,
            'path' => $storedPath,
            'disk' => $targetDisk,
            'school_database' => $context['database'],
        ];
    }

    /**
     * Enqueue an Excel/CSV export job using only serializable filter payloads and school DB context.
     *
     * @param  array<string, mixed>  $filters
     * @return array{queued: bool, tipo: string, path: string, formato: string, disk: string, school_database: ?string}
     */
    public function encolarExportacion(
        string $tipo,
        array $filters = [],
        string $formato = 'xlsx',
        ?string $disk = null,
        ?int $requestedBy = null,
        ?string $outputPath = null,
    ): array {
        $this->assertValidExportType($tipo);

        $normalizedFormat = strtolower($formato) === 'csv' ? 'csv' : 'xlsx';
        $targetDisk = ($disk !== null && $disk !== '') ? $disk : self::DEFAULT_DISK;
        $path = ($outputPath !== null && $outputPath !== '')
            ? $outputPath
            : sprintf(
                'exports/queued/%s_%s_%s.%s',
                $tipo,
                date('Ymd_His'),
                substr(Str::uuid()->toString(), 0, 8),
                $normalizedFormat
            );

        $context = $this->resolveDatabaseContext();

        $this->databaseManager->dispatchOnQueueDatabase(
            static function () use ($tipo, $filters, $path, $normalizedFormat, $targetDisk, $context, $requestedBy): void {
                ExportarArchivoJob::dispatch(
                    $tipo,
                    $filters,
                    $path,
                    $normalizedFormat,
                    $targetDisk,
                    $context['database'],
                    $context['connection'],
                    $requestedBy,
                );
            },
            $context['connection'],
        );

        return [
            'queued' => true,
            'tipo' => $tipo,
            'path' => $path,
            'formato' => $normalizedFormat,
            'disk' => $targetDisk,
            'school_database' => $context['database'],
        ];
    }

    public function ejecutarImportacion(string $tipo, string $filePath, string $disk = self::DEFAULT_DISK): void
    {
        $this->assertValidImportType($tipo);

        if (! Storage::disk($disk)->exists($filePath)) {
            throw new RuntimeException("El archivo de importación no existe en el disco {$disk}: {$filePath}");
        }

        $import = $this->buildImport($tipo);
        Excel::import($import, $filePath, $disk);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function ejecutarExportacion(
        string $tipo,
        array $filters,
        string $outputPath,
        string $formato = 'xlsx',
        string $disk = self::DEFAULT_DISK,
    ): string {
        $this->assertValidExportType($tipo);

        $writerType = strtolower($formato) === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX;
        $export = $this->buildExport($tipo, $filters);

        $stored = Excel::store($export, $outputPath, $disk, $writerType);

        if ($stored === false) {
            throw new RuntimeException("No se pudo guardar el archivo de exportación en {$disk}:{$outputPath}");
        }

        return $outputPath;
    }

    public function buildImport(string $tipo): object
    {
        return match ($tipo) {
            self::IMPORT_USUARIOS => new UsersImport,
            self::IMPORT_DOCENTES => new UsersImportTeachers,
            self::IMPORT_GRADOS => new ChangeGradeImport(
                app(CambiarGradoUsuarioService::class),
                app(getPeriodoService::class),
            ),
            self::IMPORT_CONTRASENAS => new ChangePasswordImport,
            default => throw new InvalidArgumentException("Tipo de importación no soportado: {$tipo}"),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildExport(string $tipo, array $filters = []): object
    {
        return match ($tipo) {
            self::EXPORT_USUARIOS => new UsersExport($this->buildUsuariosExportQuery($filters)),
            self::EXPORT_FACTURACION => new FacturacionExport($this->buildFacturacionExportQuery()),
            self::EXPORT_INFORME_MATERIAS => $this->buildInformeMateriasExport($filters),
            self::EXPORT_PLANILLA_NOTAS => $this->buildPlanillaNotasExport($filters),
            default => throw new InvalidArgumentException("Tipo de exportación no soportado: {$tipo}"),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildUsuariosExportQuery(array $filters): EloquentBuilder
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

        if (! empty($filters['role'])) {
            $query->where('roles.id', $filters['role']);
        }

        if (! empty($filters['solo_estudiantes'])) {
            $query->where('roles.id', 2);
        }

        return $query;
    }

    private function buildFacturacionExportQuery(): QueryBuilder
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
     * @param  array<string, mixed>  $filters
     */
    private function buildInformeMateriasExport(array $filters): InformeMateriasReprobadasExport
    {
        if (isset($filters['informe']) && is_array($filters['informe'])) {
            return new InformeMateriasReprobadasExport($filters['informe']);
        }

        $informe = app(informesController::class)->generarInforme(
            $filters['grado'] ?? null,
            $filters['grupo'] ?? null,
            $filters['materia'] ?? null,
            $filters['periodo_id'] ?? null,
            (string) ($filters['tipo_informe'] ?? 'materia'),
            (bool) ($filters['incluir_periodo_actual'] ?? true),
        );

        return new InformeMateriasReprobadasExport($informe);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildPlanillaNotasExport(array $filters): PlanillaNotasPeriodoExport
    {
        $materiaId = $filters['materia_id'] ?? null;
        $periodoId = $filters['periodo_id'] ?? null;

        if (! $materiaId || ! $periodoId) {
            throw new InvalidArgumentException('Se requieren materia_id y periodo_id para exportar la planilla de notas.');
        }

        $materiaInfo = Materia::select(
            'materias.materia_id',
            'materias.grado_id',
            'materias.grupo_id',
            'grados.grado',
            'grupos.grupo',
            'bm.nombre_materia',
        )
            ->join('base_materia as bm', 'materias.materia_id', '=', 'bm.id')
            ->join('grados', 'materias.grado_id', '=', 'grados.id')
            ->join('grupos', 'materias.grupo_id', '=', 'grupos.id')
            ->where('materias.id', $materiaId)
            ->first();

        if (! $materiaInfo) {
            throw new RuntimeException("Materia {$materiaId} no encontrada para exportar la planilla de notas.");
        }

        $competencias = Competencia::select('competencias.*')
            ->distinct()
            ->with([
                'actividades' => function ($query) use ($materiaId, $periodoId) {
                    $query->where('materia_id', $materiaId)
                        ->where('periodo_id', $periodoId);
                },
            ])
            ->whereHas('materias', function ($query) use ($materiaId) {
                $query->where('materias.id', $materiaId);
            })
            ->where('competencias.periodo_id', $periodoId)
            ->get()
            ->unique('id');

        foreach ($competencias as $comp) {
            if ($comp->actividades) {
                $filtradas = $comp->actividades
                    ->filter(fn ($act) => (int) $act->materia_id === (int) $materiaId && (int) $act->periodo_id === (int) $periodoId)
                    ->unique('id')
                    ->values();
                $comp->setRelation('actividades', $filtradas);
            }
        }

        $actividades = $competencias->pluck('actividades')->collapse()->unique('id')->values();

        $estudiantes = Usuario::with([
            'grupos',
            'grados',
            'roles',
            'notas' => function ($query) use ($actividades) {
                $query->whereIn('actividad_id', $actividades->pluck('id'));
            },
            'notasMateria' => function ($query) use ($materiaId, $periodoId) {
                $query->where('materia_id', $materiaId)
                    ->where('periodo_id', $periodoId);
            },
            'comentariosPeriodo' => function ($query) use ($periodoId) {
                $query->where('periodo_id', $periodoId);
            },
        ])
            ->whereHas('grados', function ($query) use ($materiaInfo) {
                $query->where('grado_id', $materiaInfo->grado_id);
            })
            ->whereHas('grupos', function ($query) use ($materiaInfo) {
                $query->where('grupo_id', $materiaInfo->grupo_id);
            })
            ->whereHas('roles', function ($query) {
                $query->where('role_id', 2);
            })
            ->orderBy('apellido', 'asc')
            ->orderBy('nombre', 'asc')
            ->get();

        return new PlanillaNotasPeriodoExport(
            $materiaId,
            (string) $materiaInfo->nombre_materia,
            (string) $materiaInfo->grado,
            (string) $materiaInfo->grupo,
            $periodoId,
            $competencias,
            $estudiantes,
        );
    }

    /**
     * @return array{connection: ?string, database: ?string}
     */
    private function resolveDatabaseContext(): array
    {
        if (! $this->databaseManager->isSchoolConnection()) {
            return [
                'connection' => null,
                'database' => null,
            ];
        }

        $connection = $this->databaseManager->resolveConnectionName();

        return [
            'connection' => $connection,
            'database' => $this->databaseManager->resolveCurrentDatabase($connection),
        ];
    }

    private function assertValidImportType(string $tipo): void
    {
        if (! in_array($tipo, [
            self::IMPORT_USUARIOS,
            self::IMPORT_DOCENTES,
            self::IMPORT_GRADOS,
            self::IMPORT_CONTRASENAS,
        ], true)) {
            throw new InvalidArgumentException("Tipo de importación no soportado: {$tipo}");
        }
    }

    private function assertValidExportType(string $tipo): void
    {
        if (! in_array($tipo, [
            self::EXPORT_USUARIOS,
            self::EXPORT_FACTURACION,
            self::EXPORT_INFORME_MATERIAS,
            self::EXPORT_PLANILLA_NOTAS,
        ], true)) {
            throw new InvalidArgumentException("Tipo de exportación no soportado: {$tipo}");
        }
    }
}
