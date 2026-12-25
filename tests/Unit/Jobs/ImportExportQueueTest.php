<?php

namespace Tests\Unit\Jobs;

use App\Http\Controllers\administrador\informesController;
use App\Http\Controllers\administrador\SistemaController;
use App\Http\Controllers\UsuariosController;
use App\Jobs\CrearNuevoCicloJob;
use App\Jobs\ExportarArchivoJob;
use App\Jobs\ImportarArchivoJob;
use App\Jobs\Middleware\SetSchoolDatabaseConnection;
use App\Models\Usuario;
use App\Services\CambiarGradoUsuarioService;
use App\Services\getPeriodoService;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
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

    public function test_set_school_database_middleware_switches_and_always_restores_worker_connection(): void
    {
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);

        $fakeDb = new FakeWorkerDbManager(['sgn2026', 'sgn2025']);
        DB::swap($fakeDb);
        $fakeDb->connection('mysql');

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
        $job->middleware()[0]->handle($job, function () use (&$seenDatabase): void {
            $seenDatabase = Config::get('database.connections.mysql.database');
        });

        $this->assertSame('sgn2025', $seenDatabase);
        $this->assertSame('sgn2026', Config::get('database.connections.mysql.database'));
        $this->assertSame('sgn2026', $fakeDb->connection('mysql')->getDatabaseName());

        // Must also restore even when job throws an exception
        $caught = false;
        try {
            $job->middleware()[0]->handle($job, function (): void {
                $this->assertSame('sgn2025', Config::get('database.connections.mysql.database'));
                throw new RuntimeException('boom inside worker');
            });
        } catch (RuntimeException $e) {
            $caught = $e->getMessage() === 'boom inside worker';
        }

        $this->assertTrue($caught);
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

    public function test_no_global_env_calls_exist_in_new_and_updated_queue_classes(): void
    {
        $paths = [
            app_path('Services/SchoolDatabaseManager.php'),
            app_path('Services/CrearNuevoCicloService.php'),
            app_path('Services/ImportExportQueueService.php'),
            app_path('Jobs/Middleware/SetSchoolDatabaseConnection.php'),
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

    public function test_encolar_importacion_stages_file_on_private_disk_and_dispatches_job_for_all_types(): void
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
            $this->assertSame($tipo, $result['tipo']);
            $this->assertSame('sgn2025', $result['school_database']);
            Storage::disk('local')->assertExists($result['path']);

            Queue::assertPushed(ImportarArchivoJob::class, function (ImportarArchivoJob $job) use ($tipo, $result): bool {
                $serialized = serialize($job);

                return $job->tipo === $tipo
                    && $job->filePath === $result['path']
                    && $job->schoolDatabase === 'sgn2025'
                    && $job->databaseConnection === 'mysql'
                    && $job->requestedBy === 99
                    && $job->deleteAfterProcess === true
                    && $serialized !== '';
            });
        }
    }

    public function test_importar_archivo_job_executes_users_teachers_and_password_imports_and_cleans_staged_file(): void
    {
        $this->setupSqliteSchema();
        Storage::fake('local');
        Config::set('queue.default', 'sync');

        $service = new ImportExportQueueService;

        // 1. UsersImport (lazy lookup loading + student, parent, contacto, grado/grupo, roles)
        $usersCsv = implode("\n", [
            'documento_estudiante,nombre_estudiante,apellido_estudiante,email_estudiante,contrasena_estudiante,grado,grupo,telefono_estudiante,direccion_estudiante,fecha_de_nacimiento_estudiante,sexo_estudiante,documento_padre,nombre_padre,apellido_padre,email_padre,contrasena_padre,telefono_padre,direccion_padre',
            '1001,Carlos,Perez,carlos@example.test,clave123,10,A,3001112222,Calle 1,2010-05-10,M,2001,Luis,Perez,luis@example.test,padre123,3003334444,Calle 1',
        ]);
        Storage::disk('local')->put('imports/queued/users.csv', $usersCsv);

        $usersJob = new ImportarArchivoJob(
            ImportExportQueueService::IMPORT_USUARIOS,
            'imports/queued/users.csv',
            'local',
            null,
            null,
            1,
            true,
        );
        $usersJob->handle($service);

        Storage::disk('local')->assertMissing('imports/queued/users.csv');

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

        $teachersJob = new ImportarArchivoJob(
            ImportExportQueueService::IMPORT_DOCENTES,
            'imports/queued/teachers.csv',
            'local',
            null,
            null,
            1,
            true,
        );
        $teachersJob->handle($service);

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

        $passwordJob = new ImportarArchivoJob(
            ImportExportQueueService::IMPORT_CONTRASENAS,
            'imports/queued/passwords.csv',
            'local',
            null,
            null,
            1,
            true,
        );
        $passwordJob->handle($service);

        Storage::disk('local')->assertMissing('imports/queued/passwords.csv');
        $estudiante->refresh();
        $this->assertTrue(Hash::check('nuevaClave999', $estudiante->password_hash));

        // 4. Permanent failure cleans up staged file
        Storage::disk('local')->put('imports/queued/broken.csv', 'bad');
        $failedJob = new ImportarArchivoJob(
            ImportExportQueueService::IMPORT_USUARIOS,
            'imports/queued/broken.csv',
            'local',
            null,
            null,
            1,
            true,
        );
        $failedJob->failed(new RuntimeException('parse error'));
        Storage::disk('local')->assertMissing('imports/queued/broken.csv');
    }

    public function test_exportar_archivo_job_is_serializable_and_stores_all_supported_exports(): void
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
            [ImportExportQueueService::EXPORT_PLANILLA_NOTAS, ['materia_id' => 10, 'periodo_id' => 1], 'exports/queued/planilla.xlsx', 'xlsx'],
        ];

        foreach ($cases as [$tipo, $filters, $path, $formato]) {
            $job = new ExportarArchivoJob($tipo, $filters, $path, $formato, 'local', null, null, 1);

            // Verify job payload can be serialized/unserialized cleanly (no PDO/Closure errors)
            $unserialized = unserialize(serialize($job));
            $this->assertInstanceOf(ExportarArchivoJob::class, $unserialized);

            $unserialized->handle($service);

            Storage::disk('local')->assertExists($path);
            $this->assertGreaterThan(0, Storage::disk('local')->size($path));
        }
    }

    public function test_controllers_enqueue_imports_exports_and_crear_nuevo_ciclo(): void
    {
        $this->setupSqliteSchema();
        Storage::fake('local');
        Queue::fake();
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

        // 1. UsuariosController imports
        $usuariosController = new UsuariosController;
        $csvFile = UploadedFile::fake()->create('data.csv', 2, 'text/csv');

        $reqImport = Request::create('/usuarios/import', 'POST', [], [], ['file' => $csvFile]);
        $this->assertSame(302, $usuariosController->import($reqImport)->getStatusCode());

        $reqTeachers = Request::create('/usuarios/import-teachers', 'POST', [], [], ['file' => UploadedFile::fake()->create('t.csv', 2, 'text/csv')]);
        $this->assertSame(302, $usuariosController->importTeachers($reqTeachers)->getStatusCode());

        $reqGrades = Request::create('/usuarios/import-grades', 'POST', [], [], ['file' => UploadedFile::fake()->create('g.csv', 2, 'text/csv')]);
        $this->assertSame(302, $usuariosController->importGrades($reqGrades, new CambiarGradoUsuarioService, new getPeriodoService)->getStatusCode());

        $reqPass = Request::create('/usuarios/import-change-password', 'POST', [], [], ['file' => UploadedFile::fake()->create('p.csv', 2, 'text/csv')]);
        $this->assertSame(302, $usuariosController->importChangePassword($reqPass)->getStatusCode());

        Queue::assertPushed(ImportarArchivoJob::class, 4);

        // 2. UsuariosController export
        $reqExportUsers = Request::create('/usuarios/data?action=export&grado=1&grupo=1', 'GET', ['action' => 'export', 'grado' => 1, 'grupo' => 1]);
        $reqExportUsers->headers->set('Accept', 'application/json');
        $exportUsersResponse = $usuariosController->userData($reqExportUsers);
        $this->assertSame(202, $exportUsersResponse->getStatusCode());

        // 3. informesController exports
        $informesController = new informesController;
        $factResponse = $informesController->exportarFacturacion();
        $this->assertSame(302, $factResponse->getStatusCode());

        $reqInformeExport = Request::create('/informes/exportar/1/1?formato=csv', 'GET', ['formato' => 'csv']);
        $reqInformeExport->headers->set('Accept', 'application/json');
        $informeResponse = $informesController->exportarInforme($reqInformeExport, 1, 1);
        $this->assertSame(202, $informeResponse->getStatusCode());

        Queue::assertPushed(ExportarArchivoJob::class, 3);

        // 4. SistemaController::crearNuevoCiclo enqueues CrearNuevoCicloJob
        Config::set('database.default', 'mysql');
        Config::set('database.default_school_database', 'sgn2026');
        Config::set('database.connections.mysql.database', 'sgn2026');
        Config::set('database.connections.mysql.url', null);
        DB::swap(new FakeWorkerDbManager(['sgn2026']));

        $sistemaController = new SistemaController;
        $reqCiclo = Request::create('/crear-ciclo', 'POST', ['anio_destino' => '2027']);
        $cicloResponse = $sistemaController->crearNuevoCiclo($reqCiclo);
        $this->assertSame(302, $cicloResponse->getStatusCode());

        Queue::assertPushed(CrearNuevoCicloJob::class, fn (CrearNuevoCicloJob $job): bool => $job->year === '2027' && $job->schoolDatabase === 'sgn2026');
    }

    public function test_real_queue_work_once_executes_queued_import_and_export_jobs_from_database_queue(): void
    {
        $this->setupSqliteSchema();
        $this->seedExportFixtures();
        Storage::fake('local');

        Config::set('queue.default', 'database');
        Config::set('queue.connections.database.connection', 'sqlite');
        Config::set('queue.connections.database.table', 'jobs');
        Config::set('queue.failed.database', 'sqlite');

        $service = new ImportExportQueueService;

        $passwordCsv = "nuip,password\n10000002,workerPass2026\n";
        Storage::disk('local')->put('imports/queued/worker_passwords.csv', $passwordCsv);

        $service->encolarImportacion(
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

        $this->assertSame(2, DB::table('jobs')->count());

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--tries' => 1,
        ]));

        $this->assertSame(0, Artisan::call('queue:work', [
            'connection' => 'database',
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
