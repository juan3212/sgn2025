<?php

namespace Tests\Unit\Jobs;

use App\Exports\FacturacionExport;
use App\Exports\InformeMateriasReprobadasExport;
use App\Exports\UsersExport;
use App\Http\Controllers\administrador\informesController;
use App\Http\Controllers\administrador\SistemaController;
use App\Http\Controllers\UsuariosController;
use App\Jobs\CrearNuevoCicloJob;
use App\Jobs\ExportarArchivoJob;
use App\Jobs\ImportarArchivoJob;
use App\Jobs\Middleware\SetSchoolDatabaseConnection;
use App\Models\Usuario;
use App\Services\ImportExportQueueService;
use App\Services\SchoolDatabaseManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ImportExportQueueTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('cache.default', 'array');
        Config::set('database.schema_cache_store', 'array');
        Cache::store('array')->flush();
    }

    public function test_set_school_database_middleware_switches_scopes_spatie_key_without_global_purge_and_restores(): void
    {
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);

        $fakeDb = new FakeWorkerDbManager(['sgn2026', 'sgn2025']);
        DB::swap($fakeDb);
        $fakeDb->connection('mysql');

        $registrar = app(PermissionRegistrar::class);
        $originalKey = $registrar->cacheKey;
        Cache::store('array')->put($originalKey, ['tenant' => 'sgn2026'], 300);

        $job = new ExportarArchivoJob(
            ImportExportQueueService::EXPORT_FACTURACION,
            [],
            'exports/queued/test.xlsx',
            'xlsx',
            'local',
            'sgn2025',
            'mysql',
            1,
        );

        $seenDatabase = null;
        $seenCacheKey = null;
        $job->middleware()[0]->handle($job, function () use (&$seenDatabase, &$seenCacheKey, $registrar): void {
            $seenDatabase = Config::get('database.connections.mysql.database');
            $seenCacheKey = $registrar->cacheKey;
        });

        $this->assertSame('sgn2025', $seenDatabase);
        $this->assertStringEndsWith(':sgn2025', (string) $seenCacheKey);
        $this->assertSame($originalKey, $registrar->cacheKey);
        $this->assertSame(['tenant' => 'sgn2026'], Cache::store('array')->get($originalKey));
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $fakeDb->connection('mysql')->getDatabaseName());

        // Must also restore DB and Spatie cacheKey on exception
        $caught = false;
        try {
            $job->middleware()[0]->handle($job, function () use ($registrar): void {
                $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
                $this->assertStringEndsWith(':sgn2025', $registrar->cacheKey);
                throw new RuntimeException('boom inside worker');
            });
        } catch (RuntimeException $e) {
            $caught = $e->getMessage() === 'boom inside worker';
        }

        $this->assertTrue($caught);
        $this->assertSame($originalKey, $registrar->cacheKey);
        $this->assertSame(['tenant' => 'sgn2026'], Cache::store('array')->get($originalKey));
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $fakeDb->connection('mysql')->getDatabaseName());
    }

    public function test_set_school_database_middleware_rejects_missing_and_invalid_schemas(): void
    {
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);

        $fakeDb = new FakeWorkerDbManager(['sgn2026']);
        DB::swap($fakeDb);
        $fakeDb->connection('mysql');

        $missingMiddleware = new SetSchoolDatabaseConnection('sgn2099', 'mysql');
        $missingCaught = false;
        try {
            $missingMiddleware->handle(new \stdClass, static function (): void {});
        } catch (RuntimeException) {
            $missingCaught = true;
        }
        $this->assertTrue($missingCaught);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));

        $invalidMiddleware = new SetSchoolDatabaseConnection('sgn2025; DROP TABLE usuarios', 'mysql');
        $invalidCaught = false;
        try {
            $invalidMiddleware->handle(new \stdClass, static function (): void {});
        } catch (InvalidArgumentException) {
            $invalidCaught = true;
        }
        $this->assertTrue($invalidCaught);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
    }

    public function test_heavy_queue_config_has_retry_after_strictly_greater_than_all_job_timeouts_and_single_try(): void
    {
        $retryAfter = (int) Config::get('queue.connections.database_long.retry_after');

        $importJob = new ImportarArchivoJob(ImportExportQueueService::IMPORT_USUARIOS, 'imports/queued/a.csv');
        $exportJob = new ExportarArchivoJob(ImportExportQueueService::EXPORT_USUARIOS, [], 'exports/queued/a.xlsx');
        $cicloJob = new CrearNuevoCicloJob('2027');

        $this->assertSame(1, $importJob->tries);
        $this->assertSame(1, $exportJob->tries);
        $this->assertSame(1, $cicloJob->tries);

        $this->assertGreaterThan(0, $importJob->timeout);
        $this->assertGreaterThan(0, $exportJob->timeout);
        $this->assertGreaterThan(0, $cicloJob->timeout);

        $this->assertGreaterThan($importJob->timeout, $retryAfter);
        $this->assertGreaterThan($exportJob->timeout, $retryAfter);
        $this->assertGreaterThan($cicloJob->timeout, $retryAfter);

        // Redis fallback also resolves to dedicated redis_long with retry_after > max timeout
        Config::set('queue.default', 'redis');
        $redisTarget = (new SchoolDatabaseManager)->resolveHeavyQueueTarget();
        $this->assertSame('redis_long', $redisTarget['connection']);
        $this->assertSame('heavy', $redisTarget['queue']);
        $this->assertGreaterThan($cicloJob->timeout, (int) Config::get('queue.connections.redis_long.retry_after'));
    }

    public function test_no_global_env_calls_exist_in_new_and_updated_queue_classes(): void
    {
        $paths = [
            app_path('Services/SchoolDatabaseManager.php'),
            app_path('Services/CrearNuevoCicloService.php'),
            app_path('Services/ExportDataService.php'),
            app_path('Services/ImportExportQueueService.php'),
            app_path('Jobs/Middleware/SetSchoolDatabaseConnection.php'),
            app_path('Jobs/Middleware/WithoutSchoolCycleOverlapping.php'),
            app_path('Jobs/CrearNuevoCicloJob.php'),
            app_path('Jobs/ImportarArchivoJob.php'),
            app_path('Jobs/ExportarArchivoJob.php'),
            app_path('Console/Commands/CrearNuevoCiclo.php'),
        ];

        foreach ($paths as $path) {
            $this->assertSame(
                0,
                preg_match('/(?<!->|::)\benv\s*\(/', (string) file_get_contents($path)),
                "Unexpected global env() call in {$path}"
            );
        }
    }

    public function test_import_export_queue_service_rejects_path_traversal_wrong_prefix_and_invalid_extensions(): void
    {
        Storage::fake('local');
        Queue::fake();

        $service = new ImportExportQueueService;

        $badImportPaths = [
            '../secret.csv',
            '/etc/passwd.csv',
            'C:\\Windows\\system.csv',
            'exports/queued/wrong.csv',
            'imports/queued/nested/file.csv',
            'imports/queued/script.php',
        ];

        foreach ($badImportPaths as $badPath) {
            $caught = false;
            try {
                $service->encolarImportacion(ImportExportQueueService::IMPORT_USUARIOS, $badPath);
            } catch (InvalidArgumentException) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected rejection for import path: {$badPath}");
        }

        $badUpload = UploadedFile::fake()->create('malicious.txt', 2, 'text/plain');
        $uploadRejected = false;
        try {
            $service->encolarImportacion(ImportExportQueueService::IMPORT_USUARIOS, $badUpload);
        } catch (InvalidArgumentException) {
            $uploadRejected = true;
        }
        $this->assertTrue($uploadRejected);

        $badExportPaths = [
            '../escape.xlsx',
            '/tmp/out.xlsx',
            'imports/queued/out.xlsx',
            'exports/queued/out.exe',
        ];

        foreach ($badExportPaths as $badPath) {
            $caught = false;
            try {
                $service->encolarExportacion(ImportExportQueueService::EXPORT_USUARIOS, [], 'xlsx', 'local', 1, $badPath);
            } catch (InvalidArgumentException) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected rejection for export path: {$badPath}");
        }

        Queue::assertNothingPushed();
    }

    public function test_encolar_importacion_stages_file_on_private_disk_tracks_opaque_id_and_dispatches_on_heavy_queue(): void
    {
        Storage::fake('local');
        Queue::fake();

        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2025');
        Config::set('database.connections.mysql.url', null);
        Config::set('queue.default', 'database');

        DB::swap(new FakeWorkerDbManager(['sgn2026', 'sgn2025']));

        $service = new ImportExportQueueService(new SchoolDatabaseManager);

        foreach ([
            ImportExportQueueService::IMPORT_USUARIOS,
            ImportExportQueueService::IMPORT_DOCENTES,
            ImportExportQueueService::IMPORT_GRADOS,
            ImportExportQueueService::IMPORT_CONTRASENAS,
        ] as $tipo) {
            $upload = UploadedFile::fake()->create("{$tipo}.csv", 2, 'text/csv');
            $result = $service->encolarImportacion($tipo, $upload, requestedBy: 99);

            $this->assertTrue($result['queued']);
            $this->assertNotEmpty($result['id']);
            $this->assertSame($tipo, $result['tipo']);
            $this->assertSame('sgn2025', $result['school_database']);
            Storage::disk('local')->assertExists($result['path']);

            // Public transfer status must NOT leak internal path and must enforce requestedBy ownership
            $status = $service->obtenerEstadoTransferencia($result['id'], 99);
            $this->assertNotNull($status);
            $this->assertSame('queued', $status['status']);
            $this->assertArrayNotHasKey('path', $status);
            $this->assertNull($service->obtenerEstadoTransferencia($result['id'], 100));

            Queue::assertPushedOn('heavy', ImportarArchivoJob::class, function (ImportarArchivoJob $job) use ($tipo, $result): bool {
                $serialized = serialize($job);

                return $job->tipo === $tipo
                    && $job->filePath === $result['path']
                    && $job->schoolDatabase === 'sgn2025'
                    && $job->databaseConnection === 'mysql'
                    && $job->connection === 'database_long'
                    && $job->requestedBy === 99
                    && $job->transferId === $result['id']
                    && $job->tries === 1
                    && $serialized !== '';
            });
        }
    }

    public function test_importar_archivo_job_executes_all_four_import_types_and_preserves_failed_files(): void
    {
        $this->setupSqliteSchema();
        Storage::fake('local');
        Config::set('queue.default', 'sync');

        $service = new ImportExportQueueService;

        // 1. UsersImport
        $usersCsv = implode("\n", [
            'documento_estudiante,nombre_estudiante,apellido_estudiante,email_estudiante,contrasena_estudiante,grado,grupo,telefono_estudiante,direccion_estudiante,fecha_de_nacimiento_estudiante,sexo_estudiante,documento_padre,nombre_padre,apellido_padre,email_padre,contrasena_padre,telefono_padre,direccion_padre',
            '1001,Carlos,Perez,carlos@example.test,clave123,10,A,3001112222,Calle 1,2010-05-10,M,2001,Luis,Perez,luis@example.test,padre123,3003334444,Calle 1',
        ]);
        Storage::disk('local')->put('imports/queued/users.csv', $usersCsv);
        $usersInfo = $service->encolarImportacion(ImportExportQueueService::IMPORT_USUARIOS, 'imports/queued/users.csv', 'local', 1, true);

        Storage::disk('local')->assertMissing('imports/queued/users.csv');
        $this->assertSame('completed', $service->obtenerEstadoTransferencia($usersInfo['id'], 1)['status']);

        $estudiante = Usuario::where('nuip', '1001')->first();
        $padre = Usuario::where('nuip', '2001')->first();
        $this->assertNotNull($estudiante);
        $this->assertNotNull($padre);
        $this->assertTrue($estudiante->hasRole('estudiante'));
        $this->assertTrue($padre->hasRole('padre'));
        $this->assertDatabaseHas('usuario_grado', ['usuario_id' => $estudiante->id, 'grado_id' => 1, 'grupo_id' => 1]);
        $this->assertDatabaseHas('usuario_has_child', ['parent_id' => $padre->id, 'child_id' => $estudiante->id, 'parentesco' => 'Padre']);

        // 2. UsersImportTeachers
        $teachersCsv = implode("\n", [
            'nuip,nombre,apellido,correo,password',
            '3001,Marta,Gomez,marta@example.test,docente123',
        ]);
        Storage::disk('local')->put('imports/queued/teachers.csv', $teachersCsv);
        $service->encolarImportacion(ImportExportQueueService::IMPORT_DOCENTES, 'imports/queued/teachers.csv', 'local', 1, true);

        Storage::disk('local')->assertMissing('imports/queued/teachers.csv');
        $docente = Usuario::where('nuip', '3001')->first();
        $this->assertNotNull($docente);
        $this->assertTrue($docente->hasRole('profesor'));

        // 3. ChangePasswordImport
        $passwordCsv = implode("\n", [
            'nuip,password',
            '1001,nuevaClave999',
        ]);
        Storage::disk('local')->put('imports/queued/passwords.csv', $passwordCsv);
        $service->encolarImportacion(ImportExportQueueService::IMPORT_CONTRASENAS, 'imports/queued/passwords.csv', 'local', 1, true);

        Storage::disk('local')->assertMissing('imports/queued/passwords.csv');
        $estudiante->refresh();
        $this->assertTrue(Hash::check('nuevaClave999', $estudiante->password_hash));

        // 4. ChangeGradeImport (IMPORT_GRADOS)
        DB::table('periodos')->insert([
            ['id' => 1, 'periodo' => 'Periodo 1', 'fecha_inicio' => date('Y-m-d', strtotime('-30 days')), 'fecha_fin' => date('Y-m-d', strtotime('+30 days'))],
        ]);
        $gradesCsv = implode("\n", [
            'nuip,grado,grupo',
            '1001,11,A',
        ]);
        Storage::disk('local')->put('imports/queued/grades.csv', $gradesCsv);
        $service->encolarImportacion(ImportExportQueueService::IMPORT_GRADOS, 'imports/queued/grades.csv', 'local', 1, true);

        Storage::disk('local')->assertMissing('imports/queued/grades.csv');
        $this->assertDatabaseHas('usuario_grado', ['usuario_id' => $estudiante->id, 'grado_id' => 2, 'grupo_id' => 1]);

        // 5. Permanent failure MUST preserve file under imports/failed/ and update transfer status
        Storage::disk('local')->put('imports/queued/broken.csv', 'bad');
        Config::set('queue.default', 'database');
        Queue::fake();
        $failedInfo = $service->encolarImportacion(ImportExportQueueService::IMPORT_USUARIOS, 'imports/queued/broken.csv', 'local', 1, true);

        $failedJob = new ImportarArchivoJob(
            ImportExportQueueService::IMPORT_USUARIOS,
            'imports/queued/broken.csv',
            'local',
            null,
            null,
            1,
            true,
            $failedInfo['id'],
        );
        $failedJob->failed(new RuntimeException('parse error'));

        Storage::disk('local')->assertMissing('imports/queued/broken.csv');
        Storage::disk('local')->assertExists('imports/failed/broken.csv');

        $failedStatus = $service->obtenerEstadoTransferencia($failedInfo['id'], 1);
        $this->assertSame('failed', $failedStatus['status']);
        $this->assertSame('parse error', $failedStatus['error']);
        $this->assertArrayNotHasKey('path', $failedStatus);
    }

    public function test_exportar_archivo_job_is_serializable_stores_supported_exports_and_handles_failed_and_ttl_cleanup(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');

        $service = new ImportExportQueueService;

        $cases = [
            [ImportExportQueueService::EXPORT_USUARIOS, ['grado' => 1, 'grupo' => 1], 'exports/queued/usuarios.xlsx', 'xlsx'],
            [ImportExportQueueService::EXPORT_FACTURACION, [], 'exports/queued/facturacion.xlsx', 'xlsx'],
            [ImportExportQueueService::EXPORT_INFORME_MATERIAS, ['grado' => 1, 'periodo_id' => 1], 'exports/queued/informe.xlsx', 'xlsx'],
            [ImportExportQueueService::EXPORT_INFORME_MATERIAS, ['grado' => 1, 'periodo_id' => 1], 'exports/queued/informe.csv', 'csv'],
        ];

        foreach ($cases as [$tipo, $filters, $path, $formato]) {
            $job = new ExportarArchivoJob($tipo, $filters, $path, $formato, 'local', null, null, 1);

            $unserialized = unserialize(serialize($job));
            $this->assertInstanceOf(ExportarArchivoJob::class, $unserialized);

            $unserialized->handle($service);

            Storage::disk('local')->assertExists($path);
            $this->assertGreaterThan(0, Storage::disk('local')->size($path));
        }

        // ExportarArchivoJob::failed updates status and logs error
        Config::set('queue.default', 'database');
        Queue::fake();
        $exportInfo = $service->encolarExportacion(ImportExportQueueService::EXPORT_FACTURACION, [], 'xlsx', 'local', 1, 'exports/queued/failing.xlsx');

        Log::shouldReceive('error')->once();
        $failingJob = new ExportarArchivoJob(
            ImportExportQueueService::EXPORT_FACTURACION,
            [],
            'exports/queued/failing.xlsx',
            'xlsx',
            'local',
            null,
            null,
            1,
            $exportInfo['id'],
        );
        $failingJob->failed(new RuntimeException('disk full'));

        $failedStatus = $service->obtenerEstadoTransferencia($exportInfo['id'], 1);
        $this->assertSame('failed', $failedStatus['status']);
        $this->assertSame('disk full', $failedStatus['error']);

        // TTL cleanup removes files older than TTL
        Storage::disk('local')->put('exports/queued/expired.xlsx', 'old');
        $expiredFullPath = Storage::disk('local')->path('exports/queued/expired.xlsx');
        touch($expiredFullPath, time() - 7200);

        $deletedCount = $service->limpiarArchivosExpirados('local', 3600);
        $this->assertGreaterThanOrEqual(1, $deletedCount);
        Storage::disk('local')->assertMissing('exports/queued/expired.xlsx');
    }

    public function test_profesor_cannot_export_non_student_users_even_when_manipulating_role_parameter(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Excel::fake();

        $profesor = Usuario::findOrFail(1);
        $this->actingAs($profesor);

        $controller = new UsuariosController;
        // Profesor attempts to pass role=4 (Super-Admin) or role=1 (profesor) via query params
        $request = Request::create('/usuarios/data', 'GET', [
            'action' => 'export',
            'role' => 1,
        ]);

        $controller->userData($request);

        Excel::assertDownloaded('usuarios.xlsx', function (UsersExport $export): bool {
            $rows = $export->query()->get();

            return $rows->count() === 1
                && $rows->first()->nuip === '10000002'
                && $rows->first()->role === 'estudiante';
        });
    }

    public function test_controllers_preserve_sync_downloads_enqueue_imports_and_enforce_ciclo_authorization(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');
        Queue::fake();
        Excel::fake();
        Config::set('queue.default', 'database');

        $admin = Usuario::create([
            'nombre' => 'Super',
            'apellido' => 'Admin',
            'nuip' => '9999',
            'correo' => 'admin@example.test',
            'password_hash' => Hash::make('secret'),
        ]);
        $admin->assignRole('Super-Admin');
        $this->actingAs($admin);

        // 1. UsuariosController imports enqueue on heavy queue
        $usuariosController = new UsuariosController;
        $this->assertSame(302, $usuariosController->import(Request::create('/usuarios/import', 'POST', [], [], ['file' => UploadedFile::fake()->create('data.csv', 2, 'text/csv')]))->getStatusCode());
        $this->assertSame(302, $usuariosController->importTeachers(Request::create('/usuarios/import-teachers', 'POST', [], [], ['file' => UploadedFile::fake()->create('t.csv', 2, 'text/csv')]))->getStatusCode());
        $this->assertSame(302, $usuariosController->importGrades(Request::create('/usuarios/import-grades', 'POST', [], [], ['file' => UploadedFile::fake()->create('g.csv', 2, 'text/csv')]))->getStatusCode());
        $this->assertSame(302, $usuariosController->importChangePassword(Request::create('/usuarios/import-change-password', 'POST', [], [], ['file' => UploadedFile::fake()->create('p.csv', 2, 'text/csv')]))->getStatusCode());

        Queue::assertPushed(ImportarArchivoJob::class, 4);

        // 2. Synchronous downloads remain intact (no functional regression for existing UI)
        $usuariosController->userData(Request::create('/usuarios/data', 'GET', ['action' => 'export']));
        Excel::assertDownloaded('usuarios.xlsx');

        $informesController = new informesController;
        $informesController->exportarFacturacion();
        Excel::assertDownloaded('facturacion_electronica.xlsx', fn (FacturacionExport $export): bool => $export->query()->get()->count() === 1);

        // exportarInforme keeps empty-report validation
        $emptyResponse = $informesController->exportarInforme(Request::create('/informes/exportar/99/99', 'GET'), 99, 99);
        $this->assertSame(302, $emptyResponse->getStatusCode());
        $this->assertNotEmpty($emptyResponse->getSession()->get('error'));

        // exportarInforme downloads non-empty report
        $informesController->exportarInforme(Request::create('/informes/exportar/1/1?formato=csv', 'GET', ['formato' => 'csv']), 1, 1, null, 1);
        Excel::matchByRegex();
        Excel::assertDownloaded('/^informe_materias_reprobadas_\d{8}_\d{6}\.csv$/', fn (InformeMateriasReprobadasExport $export): bool => count($export->array()) === 1);

        // 3. SistemaController::crearNuevoCiclo authorization (403 for non-Super-Admin)
        $profesor = Usuario::findOrFail(1);
        $this->actingAs($profesor);
        $sistemaController = new SistemaController;
        $forbidden = false;
        try {
            $sistemaController->crearNuevoCiclo(Request::create('/crear-ciclo', 'POST', ['anio_destino' => '2027']));
        } catch (HttpException $e) {
            $forbidden = $e->getStatusCode() === 403;
        }
        $this->assertTrue($forbidden);

        // 4. SistemaController::crearNuevoCiclo executes synchronously (--sync) and handles exitCode !== 0
        $this->actingAs($admin);
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.password', 's3cr3t!');
        Config::set('database.connections.mysql.url', null);
        DB::swap(new FakeWorkerDbManager(['sgn2026']));
        Process::fake(fn () => Process::result(output: '', exitCode: 0));

        // Existing year -> exitCode 1 -> error flash (NOT success)
        Session::flush();
        $existingResponse = $sistemaController->crearNuevoCiclo(Request::create('/crear-ciclo', 'POST', ['anio_destino' => '2026']));
        $this->assertSame(302, $existingResponse->getStatusCode());
        $this->assertNotEmpty($existingResponse->getSession()->get('error'));
        $this->assertNull($existingResponse->getSession()->get('success'));
        Process::assertNothingRan();

        // New year -> executes synchronously via Process with MYSQL_PWD, sets ignore_user_abort(true) during run, and restores it
        Session::flush();
        $previousAbort = (bool) ignore_user_abort(false);
        $abortDuringProcess = null;
        Process::fake(function () use (&$abortDuringProcess) {
            $abortDuringProcess = (bool) ignore_user_abort();

            return Process::result(output: '', exitCode: 0);
        });

        $okResponse = $sistemaController->crearNuevoCiclo(Request::create('/crear-ciclo', 'POST', ['anio_destino' => '2027']));
        $this->assertSame(302, $okResponse->getStatusCode());
        $this->assertStringContainsString('creado exitosamente', (string) $okResponse->getSession()->get('success'));
        $this->assertStringContainsString('PROCESO COMPLETADO', (string) $okResponse->getSession()->get('console_output'));
        $this->assertTrue($abortDuringProcess);
        $this->assertFalse((bool) ignore_user_abort());
        ignore_user_abort($previousAbort);
        Queue::assertNotPushed(CrearNuevoCicloJob::class);

        Process::assertRan(fn ($process): bool => is_array($process->command)
            && $process->command[0] === 'mysqldump'
            && ($process->environment['MYSQL_PWD'] ?? null) === 's3cr3t!');
        Process::assertRan(fn ($process): bool => is_array($process->command)
            && $process->command[0] === 'mysql'
            && ($process->environment['MYSQL_PWD'] ?? null) === 's3cr3t!');
    }

    public function test_http_routes_execute_with_set_database_connection_middleware_and_preserve_school_year_context(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');
        Queue::fake();
        Config::set('queue.default', 'database');

        $admin = Usuario::create([
            'nombre' => 'Super',
            'apellido' => 'Admin',
            'nuip' => '99999',
            'correo' => 'super@example.test',
            'password_hash' => Hash::make('secret'),
        ]);
        $admin->assignRole('Super-Admin');

        // Pre-warm schema cache for sgn2025 so SetDatabaseConnection accepts school_year=2025 without hitting real MySQL
        $manager = app(SchoolDatabaseManager::class);
        Cache::store('array')->put($manager->schemaCacheKey('sgn2025', 'mysql'), true, 300);

        $response = $this->actingAs($admin)
            ->withSession(['school_year' => '2025'])
            ->post(route('users.import'), [
                'file' => UploadedFile::fake()->create('http_import.csv', 2, 'text/csv'),
            ]);

        $response->assertRedirect(route('usuarios'));
        $response->assertSessionHas('success');
        $response->assertSessionHas('transfer_id');
        $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));

        Queue::assertPushedOn('heavy', ImportarArchivoJob::class, fn (ImportarArchivoJob $job): bool => $job->tipo === ImportExportQueueService::IMPORT_USUARIOS
            && $job->requestedBy === $admin->id);
    }

    public function test_real_queue_work_once_executes_heavy_queue_import_and_export_jobs(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');

        Config::set('queue.default', 'database');
        Config::set('queue.connections.database_long.connection', 'sqlite');
        Config::set('queue.connections.database_long.table', 'jobs');
        Config::set('queue.connections.database_long.queue', 'heavy');
        Config::set('queue.failed.database', 'sqlite');

        $service = new ImportExportQueueService;

        $passwordCsv = "nuip,password\n10000002,workerPass2026\n";
        Storage::disk('local')->put('imports/queued/worker_passwords.csv', $passwordCsv);

        $importInfo = $service->encolarImportacion(
            ImportExportQueueService::IMPORT_CONTRASENAS,
            'imports/queued/worker_passwords.csv',
            'local',
            1,
            true,
        );

        $exportInfo = $service->encolarExportacion(
            ImportExportQueueService::EXPORT_USUARIOS,
            ['grado' => 1],
            'xlsx',
            'local',
            1,
            'exports/queued/worker_usuarios.xlsx',
        );

        $this->assertSame(2, DB::table('jobs')->where('queue', 'heavy')->count());

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database_long',
            '--queue' => 'heavy',
            '--once' => true,
            '--tries' => 1,
        ]));

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database_long',
            '--queue' => 'heavy',
            '--once' => true,
            '--tries' => 1,
        ]));

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());

        $updatedStudent = Usuario::where('nuip', '10000002')->firstOrFail();
        $this->assertTrue(Hash::check('workerPass2026', $updatedStudent->password_hash));
        Storage::disk('local')->assertMissing('imports/queued/worker_passwords.csv');

        Storage::disk('local')->assertExists($exportInfo['path']);
        $this->assertGreaterThan(0, Storage::disk('local')->size($exportInfo['path']));
        $this->assertSame('completed', $service->obtenerEstadoTransferencia($importInfo['id'], 1)['status']);
        $this->assertSame('completed', $service->obtenerEstadoTransferencia($exportInfo['id'], 1)['status']);
    }

    public function test_real_queue_work_once_activates_set_school_database_connection_middleware_and_restores_worker_db(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');

        Config::set('queue.default', 'database');
        Config::set('queue.connections.database_long.connection', 'sqlite');
        Config::set('queue.connections.database_long.table', 'jobs');
        Config::set('queue.connections.database_long.queue', 'heavy');
        Config::set('queue.failed.database', 'sqlite');

        // Configure mysql school connection starting at sgn2026 and pre-warm schema cache for sgn2025
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);

        $manager = app(SchoolDatabaseManager::class);
        Cache::store('array')->put($manager->schemaCacheKey('sgn2025', 'mysql'), true, 300);

        $observedMysqlDbDuringExecution = null;
        $realService = new ImportExportQueueService($manager);
        $this->app->instance(ImportExportQueueService::class, new class($manager, $realService, $observedMysqlDbDuringExecution) extends ImportExportQueueService
        {
            public function __construct(
                SchoolDatabaseManager $manager,
                private ImportExportQueueService $inner,
                private mixed &$observedDb,
            ) {
                parent::__construct($manager);
            }

            public function ejecutarExportacion(
                string $tipo,
                array $filters,
                string $outputPath,
                string $formato = 'xlsx',
                string $disk = self::DEFAULT_DISK,
            ): string {
                $this->observedDb = Config::get('database.connections.mysql.database');

                return $this->inner->ejecutarExportacion($tipo, $filters, $outputPath, $formato, $disk);
            }
        });

        ExportarArchivoJob::dispatch(
            ImportExportQueueService::EXPORT_USUARIOS,
            ['grado' => 1],
            'exports/queued/worker_switched.xlsx',
            'xlsx',
            'local',
            'sgn2025',
            'mysql',
            1,
        )->onConnection('database_long')->onQueue('heavy');

        $this->assertSame(1, DB::table('jobs')->where('queue', 'heavy')->count());

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database_long',
            '--queue' => 'heavy',
            '--once' => true,
            '--tries' => 1,
        ]));

        // Middleware switched mysql to sgn2025 during job execution and restored it to sgn2026 afterwards
        $this->assertSame('sgn2025', $observedMysqlDbDuringExecution);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
        Storage::disk('local')->assertExists('exports/queued/worker_switched.xlsx');
    }

    public function test_encolar_importacion_cleans_up_staged_file_and_marks_transfer_failed_when_dispatch_throws(): void
    {
        Storage::fake('local');

        $failingDbManager = new class extends SchoolDatabaseManager
        {
            public function dispatchOnQueueDatabase(callable $dispatcher, ?string $connection = null, ?string $queueConnection = null): mixed
            {
                throw new RuntimeException('queue insert failed');
            }
        };

        $service = new ImportExportQueueService($failingDbManager);
        $upload = UploadedFile::fake()->create('orphan_test.csv', 2, 'text/csv');

        $caught = false;
        try {
            $service->encolarImportacion(ImportExportQueueService::IMPORT_USUARIOS, $upload, 'local', 15);
        } catch (RuntimeException $e) {
            $caught = $e->getMessage() === 'queue insert failed';
        }

        $this->assertTrue($caught);
        $this->assertEmpty(Storage::disk('local')->files('imports/queued'));
    }

    private function setupSqliteSchema(): void
    {
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');

        DB::purge('sqlite');
        DB::reconnect('sqlite');

        $schema = Schema::connection('sqlite');

        $schema->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        $schema->create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        $schema->create('roles', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        $schema->create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });

        $schema->create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        $schema->create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });

        $schema->create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        $schema->create('grados', function (Blueprint $table) {
            $table->id();
            $table->string('grado');
            $table->timestamps();
        });

        $schema->create('grupos', function (Blueprint $table) {
            $table->id();
            $table->string('grupo');
            $table->timestamps();
        });

        $schema->create('periodos', function (Blueprint $table) {
            $table->id();
            $table->string('periodo');
            $table->date('fecha_inicio')->nullable();
            $table->date('fecha_fin')->nullable();
            $table->timestamps();
        });

        $schema->create('base_materia', function (Blueprint $table) {
            $table->id();
            $table->string('nombre_materia');
            $table->timestamps();
        });

        $schema->create('usuarios', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->string('apellido');
            $table->string('nuip')->unique();
            $table->string('correo')->unique();
            $table->string('password_hash');
            $table->rememberToken();
            $table->timestamps();
        });

        $schema->create('usuario_retirado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->string('motivo_retiro')->nullable();
            $table->timestamps();
        });

        $schema->create('usuario_grado', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->unsignedBigInteger('grado_id');
            $table->unsignedBigInteger('grupo_id');
            $table->timestamps();
        });

        $schema->create('usuario_contacto', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->string('telefono')->nullable();
            $table->string('direccion')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });

        $schema->create('usuario_informacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('usuario_id');
            $table->string('fecha_nacimiento')->nullable();
            $table->string('departamento_nacimiento')->nullable();
            $table->string('municipio_nacimiento')->nullable();
            $table->string('sexo')->nullable();
            $table->timestamps();
        });

        $schema->create('usuario_has_child', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id');
            $table->unsignedBigInteger('child_id');
            $table->string('parentesco')->nullable();
            $table->timestamps();
        });

        $schema->create('matricula_completada_info', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->timestamps();
        });

        $schema->create('usuario_facturacion', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('acudiente_id');
            $table->timestamps();
        });

        $schema->create('materias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('grado_id');
            $table->unsignedBigInteger('grupo_id');
            $table->integer('intensidad_horaria')->default(4);
            $table->unsignedBigInteger('profesor_id')->nullable();
            $table->timestamps();
        });

        $schema->create('competencias', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->integer('porcentaje')->default(100);
            $table->unsignedBigInteger('periodo_id');
            $table->unsignedBigInteger('profesor_id')->nullable();
            $table->timestamps();
        });

        $schema->create('materia_has_competencia', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->timestamps();
        });

        $schema->create('actividades', function (Blueprint $table) {
            $table->id();
            $table->string('nombre');
            $table->text('descripcion')->nullable();
            $table->unsignedBigInteger('tipo_nota')->nullable();
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->integer('porcentaje')->nullable();
            $table->timestamps();
        });

        $schema->create('notas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('actividad_id');
            $table->decimal('valor', 5, 2)->nullable();
            $table->string('observacion')->nullable();
            $table->timestamps();
        });

        $schema->create('notas_finales_materias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->decimal('nota_final', 5, 2);
            $table->timestamps();
        });

        $schema->create('notas_finales_competencias', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('competencia_id');
            $table->unsignedBigInteger('periodo_id')->nullable();
            $table->decimal('nota_final', 5, 2);
            $table->timestamps();
        });

        $schema->create('notas_recuperaciones', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('materia_id');
            $table->unsignedBigInteger('periodo_id');
            $table->decimal('nota_final', 5, 2);
            $table->timestamps();
        });

        $schema->create('comentarios_estudiante_periodo', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('estudiante_id');
            $table->unsignedBigInteger('periodo_id');
            $table->text('comentario')->nullable();
            $table->timestamps();
        });

        DB::table('roles')->insert([
            ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
            ['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web'],
            ['id' => 3, 'name' => 'padre', 'guard_name' => 'web'],
            ['id' => 4, 'name' => 'Super-Admin', 'guard_name' => 'web'],
        ]);

        DB::table('grados')->insert([
            ['id' => 1, 'grado' => '10'],
            ['id' => 2, 'grado' => '11'],
        ]);

        DB::table('grupos')->insert([
            ['id' => 1, 'grupo' => 'A'],
        ]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function seedExportFixtures(): void
    {
        DB::table('periodos')->insert([
            ['id' => 1, 'periodo' => 'Periodo 1', 'fecha_inicio' => '2026-01-01', 'fecha_fin' => '2026-12-31'],
        ]);

        DB::table('base_materia')->insert([
            ['id' => 1, 'nombre_materia' => 'MATH'],
        ]);

        DB::table('usuarios')->insert([
            [
                'id' => 1,
                'nombre' => 'Docente',
                'apellido' => 'Uno',
                'nuip' => '90000001',
                'correo' => 'docente1@example.test',
                'password_hash' => Hash::make('secret'),
            ],
            [
                'id' => 2,
                'nombre' => 'Ana',
                'apellido' => 'Gomez',
                'nuip' => '10000002',
                'correo' => 'ana2@example.test',
                'password_hash' => Hash::make('secret'),
            ],
            [
                'id' => 3,
                'nombre' => 'Pedro',
                'apellido' => 'Gomez',
                'nuip' => '20000003',
                'correo' => 'pedro3@example.test',
                'password_hash' => Hash::make('secret'),
            ],
        ]);

        DB::table('model_has_roles')->insert([
            ['role_id' => 1, 'model_type' => Usuario::class, 'model_id' => 1],
            ['role_id' => 2, 'model_type' => Usuario::class, 'model_id' => 2],
            ['role_id' => 3, 'model_type' => Usuario::class, 'model_id' => 3],
        ]);

        DB::table('usuario_grado')->insert([
            ['usuario_id' => 2, 'grado_id' => 1, 'grupo_id' => 1],
        ]);

        DB::table('usuario_contacto')->insert([
            ['usuario_id' => 3, 'telefono' => '3000000000', 'direccion' => 'Cra 1', 'email' => 'pedro3@example.test'],
        ]);

        DB::table('matricula_completada_info')->insert([
            ['estudiante_id' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('usuario_facturacion')->insert([
            ['estudiante_id' => 2, 'acudiente_id' => 3, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('materias')->insert([
            ['id' => 10, 'materia_id' => 1, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
        ]);

        DB::table('competencias')->insert([
            ['id' => 100, 'nombre' => 'Algebra', 'porcentaje' => 100, 'periodo_id' => 1, 'profesor_id' => 1],
        ]);

        DB::table('materia_has_competencia')->insert([
            ['materia_id' => 10, 'competencia_id' => 100],
        ]);

        DB::table('actividades')->insert([
            ['id' => 1000, 'nombre' => 'Taller 1', 'materia_id' => 10, 'competencia_id' => 100, 'periodo_id' => 1],
        ]);

        DB::table('notas')->insert([
            ['estudiante_id' => 2, 'actividad_id' => 1000, 'valor' => 4.5, 'observacion' => null],
        ]);

        DB::table('notas_finales_materias')->insert([
            ['estudiante_id' => 2, 'materia_id' => 10, 'periodo_id' => 1, 'nota_final' => 4.5],
        ]);
    }
}

class FakeWorkerConnection
{
    public function __construct(
        private string $database,
        private FakeWorkerDbManager $manager,
    ) {}

    public function getDatabaseName(): string
    {
        return $this->database;
    }

    public function select(string $query, array $bindings = []): array
    {
        $schema = $bindings[0] ?? '';

        return in_array($schema, $this->manager->existingSchemas, true)
            ? [(object) ['SCHEMA_NAME' => $schema]]
            : [];
    }

    public function statement(string $sql): bool
    {
        return true;
    }

    public function getSchemaBuilder(): object
    {
        return new class
        {
            public function hasTable(string $table): bool
            {
                return false;
            }
        };
    }

    public function table(string $table): object
    {
        return new class
        {
            public function max(string $column): int
            {
                return 11;
            }

            public function pluck(string $column, ?string $key = null): \Illuminate\Support\Collection
            {
                return collect([]);
            }

            public function get(): \Illuminate\Support\Collection
            {
                return collect([]);
            }
        };
    }
}

class FakeWorkerDbManager
{
    /** @var array<string, FakeWorkerConnection> */
    private array $connections = [];

    /**
     * @param  array<int, string>  $existingSchemas
     */
    public function __construct(
        public array $existingSchemas,
    ) {}

    public function connection(?string $name = null): FakeWorkerConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');

        if (! isset($this->connections[$name])) {
            $db = (string) Config::get("database.connections.{$name}.database", '');
            $this->connections[$name] = new FakeWorkerConnection($db, $this);
        }

        return $this->connections[$name];
    }

    public function getConnections(): array
    {
        return $this->connections;
    }

    public function purge(?string $name = null): void
    {
        $name ??= (string) Config::get('database.default', 'mysql');
        unset($this->connections[$name]);
    }

    public function reconnect(?string $name = null): FakeWorkerConnection
    {
        $name ??= (string) Config::get('database.default', 'mysql');
        unset($this->connections[$name]);

        return $this->connection($name);
    }
}
