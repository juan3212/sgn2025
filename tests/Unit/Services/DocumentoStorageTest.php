<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\archivos\MostrarArchivosController;
use App\Http\Middleware\SetDatabaseConnection;
use App\Models\Usuario;
use App\Services\DocumentoStorageService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config as FlysystemConfig;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemAdapter as FlysystemAdapterContract;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(Tests\TestCase::class);

function setupB6SqliteSchema(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('usuarios', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->string('apellido');
        $table->bigInteger('nuip')->unique();
        $table->string('correo')->nullable();
        $table->string('password_hash');
        $table->boolean('retirado')->default(false);
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('usuario_retirado', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('usuario_id')->unique();
        $table->string('motivo_retiro')->nullable();
        $table->timestamps();
    });

    Schema::create('usuario_has_child', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('parent_id');
        $table->unsignedBigInteger('child_id');
        $table->string('parentesco')->nullable();
        $table->timestamps();
    });

    $tableNames = config('permission.table_names');
    $columnNames = config('permission.column_names');
    $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';
    $pivotPermission = $columnNames['permission_pivot_key'] ?? 'permission_id';

    Schema::create($tableNames['permissions'], function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    Schema::create($tableNames['roles'], function (Blueprint $table) {
        $table->bigIncrements('id');
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
        $table->unique(['name', 'guard_name']);
    });

    Schema::create($tableNames['model_has_permissions'], function (Blueprint $table) use ($columnNames, $pivotPermission) {
        $table->unsignedBigInteger($pivotPermission);
        $table->string('model_type');
        $table->unsignedBigInteger($columnNames['model_morph_key']);
        $table->primary([$pivotPermission, $columnNames['model_morph_key'], 'model_type']);
    });

    Schema::create($tableNames['model_has_roles'], function (Blueprint $table) use ($columnNames, $pivotRole) {
        $table->unsignedBigInteger($pivotRole);
        $table->string('model_type');
        $table->unsignedBigInteger($columnNames['model_morph_key']);
        $table->primary([$pivotRole, $columnNames['model_morph_key'], 'model_type']);
    });

    Schema::create($tableNames['role_has_permissions'], function (Blueprint $table) use ($pivotPermission, $pivotRole) {
        $table->unsignedBigInteger($pivotPermission);
        $table->unsignedBigInteger($pivotRole);
        $table->primary([$pivotPermission, $pivotRole]);
    });

    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

function b6CrearUsuario(string $nombre, int $nuip, ?string $role = null): Usuario
{
    $usuario = Usuario::create([
        'nombre' => $nombre,
        'apellido' => 'Prueba',
        'nuip' => $nuip,
        'correo' => "b6_{$nuip}@example.test",
        'password_hash' => Hash::make('secret123'),
    ]);

    if ($role !== null) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $usuario->assignRole($role);
    }

    return $usuario;
}

function b6RegisterInMemoryDisk(string $diskName, array $initialFiles = []): void
{
    $adapter = new class($initialFiles) implements FlysystemAdapterContract
    {
        /** @var array<string, string> */
        private array $files;

        /** @param array<string, string> $files */
        public function __construct(array $files = [])
        {
            $this->files = $files;
        }

        public function fileExists(string $path): bool
        {
            return array_key_exists(ltrim($path, '/'), $this->files);
        }

        public function directoryExists(string $path): bool
        {
            $prefix = rtrim(ltrim($path, '/'), '/').'/';
            foreach (array_keys($this->files) as $key) {
                if (str_starts_with($key, $prefix)) {
                    return true;
                }
            }

            return false;
        }

        public function write(string $path, string $contents, FlysystemConfig $config): void
        {
            $this->files[ltrim($path, '/')] = $contents;
        }

        public function writeStream(string $path, $contents, FlysystemConfig $config): void
        {
            $this->files[ltrim($path, '/')] = (string) stream_get_contents($contents);
        }

        public function read(string $path): string
        {
            $key = ltrim($path, '/');
            if (! array_key_exists($key, $this->files)) {
                throw UnableToReadFile::fromLocation($path);
            }

            return $this->files[$key];
        }

        public function readStream(string $path)
        {
            $content = $this->read($path);
            $stream = fopen('php://temp', 'r+b');
            fwrite($stream, $content);
            rewind($stream);

            return $stream;
        }

        public function delete(string $path): void
        {
            unset($this->files[ltrim($path, '/')]);
        }

        public function deleteDirectory(string $path): void {}

        public function createDirectory(string $path, FlysystemConfig $config): void {}

        public function setVisibility(string $path, string $visibility): void {}

        public function visibility(string $path): FileAttributes
        {
            return new FileAttributes($path, null, 'private');
        }

        public function mimeType(string $path): FileAttributes
        {
            $key = ltrim($path, '/');
            if (! array_key_exists($key, $this->files)) {
                throw UnableToRetrieveMetadata::mimeType($path);
            }

            $mime = str_ends_with(strtolower($key), '.pdf') ? 'application/pdf' : 'application/octet-stream';

            return new FileAttributes($path, null, null, null, $mime);
        }

        public function lastModified(string $path): FileAttributes
        {
            return new FileAttributes($path, null, null, time());
        }

        public function fileSize(string $path): FileAttributes
        {
            return new FileAttributes($path, strlen($this->read($path)));
        }

        public function listContents(string $path, bool $deep): iterable
        {
            return [];
        }

        public function move(string $source, string $destination, FlysystemConfig $config): void
        {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        }

        public function copy(string $source, string $destination, FlysystemConfig $config): void
        {
            $this->files[ltrim($destination, '/')] = $this->read($source);
        }
    };

    $flysystem = new Flysystem($adapter);
    Storage::set($diskName, new FilesystemAdapter($flysystem, $adapter, ['driver' => 'memory_docs']));
}

test('configuracion de filesystems define disco de documentos compatible con storage/app/private y disco S3 privado', function () {
    expect(config('filesystems.documentos_disk'))->toBe('documentos')
        ->and(config('filesystems.disks.documentos.driver'))->toBe('local')
        ->and(config('filesystems.disks.documentos.root'))->toBe(storage_path('app/private'))
        ->and(config('filesystems.disks.documentos.visibility'))->toBe('private')
        ->and(config('filesystems.disks.documentos_s3.driver'))->toBe('s3')
        ->and(config('filesystems.disks.documentos_s3.visibility'))->toBe('private');
});

test('DocumentoStorageService resuelve discos configurables y sanitiza rutas inseguras', function () {
    $service = app(DocumentoStorageService::class);

    expect($service->resolveDiskName())->toBe('documentos')
        ->and($service->resolveDiskName('s3'))->toBe('s3');

    config(['filesystems.documentos_disk' => 'documentos_s3']);
    expect($service->resolveDiskName())->toBe('documentos_s3');

    config(['filesystems.documentos_disk' => '']);
    expect($service->resolveDiskName())->toBe(config('filesystems.default'));

    // Normalizacion segura
    expect($service->normalizePath('/documentos/estudiantes/12345/documentos/doc.pdf'))
        ->toBe('documentos/estudiantes/12345/documentos/doc.pdf')
        ->and($service->normalizePath('documentos\\estudiantes\\12345\\doc.pdf'))
        ->toBe('documentos/estudiantes/12345/doc.pdf');

    // Rutas peligrosas o invalidas rechazadas
    expect($service->normalizePath('../secret.pdf'))->toBeNull()
        ->and($service->normalizePath('documentos/../.env'))->toBeNull()
        ->and($service->normalizePath('documentos/./doc.pdf'))->toBeNull()
        ->and($service->normalizePath("documentos/doc.pdf\0.jpg"))->toBeNull()
        ->and($service->normalizePath('documentos/estudiantes/12345/'))->toBeNull()
        ->and($service->normalizePath('documentos//doc.pdf'))->toBeNull()
        ->and($service->normalizePath('C:/Windows/win.ini'))->toBeNull()
        ->and($service->normalizePath('phar://archive.phar/file.pdf'))->toBeNull()
        ->and($service->normalizePath(''))->toBeNull();
});

test('DocumentoStorageService soporta operaciones CRUD, inline response y download en discos configurables locales y no locales', function () {
    Storage::fake('documentos');
    Storage::fake('documentos_alt');
    config(['filesystems.documentos_disk' => 'documentos']);

    $service = app(DocumentoStorageService::class);
    $path = 'documentos/estudiantes/10001/documentos/documento_identidad.pdf';

    $uploaded = UploadedFile::fake()->createWithContent('documento_identidad.pdf', '%PDF-1.4 contenido local');
    $storedPath = $service->putFileAs('documentos/estudiantes/10001/documentos', $uploaded, 'documento_identidad.pdf');

    expect($storedPath)->toBe($path)
        ->and($service->exists($path))->toBeTrue()
        ->and($service->exists('documentos/estudiantes/10001/documentos'))->toBeFalse()
        ->and($service->get($path))->toBe('%PDF-1.4 contenido local');

    $inline = $service->response($path);
    expect($inline)->not->toBeNull()
        ->and($inline->headers->get('Content-Disposition'))->toContain('inline')
        ->and($inline->headers->get('X-Content-Type-Options'))->toBe('nosniff');

    $download = $service->download($path, 'id_estudiante.pdf', ['content-type' => 'application/pdf']);
    expect($download)->not->toBeNull()
        ->and($download->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($download->headers->get('Content-Disposition'))->toContain('id_estudiante.pdf')
        ->and($download->headers->get('Content-Type'))->toBe('application/pdf');

    // Cambiar de disco configurado aisla el almacenamiento
    config(['filesystems.documentos_disk' => 'documentos_alt']);
    expect($service->exists($path))->toBeFalse()
        ->and($service->response($path))->toBeNull();

    expect($service->put($path, '%PDF-1.4 disco alternativo'))->toBeTrue()
        ->and($service->get($path))->toBe('%PDF-1.4 disco alternativo')
        ->and($service->delete($path))->toBeTrue()
        ->and($service->exists($path))->toBeFalse();

    // Disco no local (adaptador Flysystem en memoria, simula S3/remoto sin tocar sistema de archivos local)
    b6RegisterInMemoryDisk('remote_docs', [
        $path => '%PDF-1.4 remoto s3',
    ]);
    config(['filesystems.documentos_disk' => 'remote_docs']);

    expect($service->exists($path))->toBeTrue()
        ->and($service->get($path))->toBe('%PDF-1.4 remoto s3');

    $remoteResponse = $service->response($path);
    expect($remoteResponse)->not->toBeNull()
        ->and($remoteResponse->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($remoteResponse->headers->get('Content-Disposition'))->toContain('inline')
        ->and($remoteResponse->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

test('ruta /documento/{path}/{ver} mantiene firma, autorizacion y respuesta en disco local y disco remoto configurable', function () {
    setupB6SqliteSchema();
    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Verificar que la firma publica y la instanciacion sin argumentos no cambiaron
    $controller = new MostrarArchivosController;
    $reflection = new ReflectionMethod($controller, 'mostrar');
    expect($reflection->getNumberOfParameters())->toBe(2);

    $admin = b6CrearUsuario('Admin', 99000001, 'administrador');
    $estudiante = b6CrearUsuario('Estudiante', 99000010, 'estudiante');
    $padre = b6CrearUsuario('Padre', 99000020, 'Padre');
    $otroEstudiante = b6CrearUsuario('Otro', 99000099, 'estudiante');

    DB::table('usuario_has_child')->insert([
        'parent_id' => $padre->id,
        'child_id' => $estudiante->id,
        'parentesco' => 'Padre',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Storage::fake('documentos');
    config(['filesystems.documentos_disk' => 'documentos']);

    $docEstudiante = 'documentos/estudiantes/99000010/documentos/registro_civil.pdf';
    $docPadre = 'documentos/estudiantes/99000020/documentos/documento_identidad.pdf';
    $docOtro = 'documentos/estudiantes/99000099/documentos/registro_civil.pdf';

    Storage::disk('documentos')->put($docEstudiante, '%PDF-1.4 estudiante');
    Storage::disk('documentos')->put($docPadre, '%PDF-1.4 padre');
    Storage::disk('documentos')->put($docOtro, '%PDF-1.4 otro');

    // Nombre y formato de ruta intactos
    $urlEstudiante = route('documentos.show', [$docEstudiante, 1700000001], false);
    expect($urlEstudiante)->toBe('/documento/'.$docEstudiante.'/1700000001');

    // Sin autenticacion: ruta redirige a login y llamada directa al controlador retorna 401
    $this->get($urlEstudiante)->assertRedirect();
    Auth::logout();
    expect(fn () => $controller->mostrar($docEstudiante, '1'))->toThrow(HttpException::class);

    // Estudiante accede a su documento y al de su padre, pero no al de otro estudiante (ni existente ni inexistente)
    $respPropio = $this->actingAs($estudiante)->get($urlEstudiante);
    $respPropio->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($respPropio->streamedContent())->toBe('%PDF-1.4 estudiante')
        ->and($respPropio->headers->get('Content-Disposition'))->toContain('inline');

    $respDocPadre = $this->actingAs($estudiante)->get(route('documentos.show', [$docPadre, 1700000002], false));
    $respDocPadre->assertOk();
    expect($respDocPadre->streamedContent())->toBe('%PDF-1.4 padre');

    $this->actingAs($estudiante)
        ->get(route('documentos.show', [$docOtro, 1700000003], false))
        ->assertForbidden();

    $this->actingAs($estudiante)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos/inexistente.pdf', 1700000004], false))
        ->assertForbidden();

    // Padre accede al documento de su hijo y al propio, pero no al de otro estudiante
    $respHijo = $this->actingAs($padre)->get($urlEstudiante);
    $respHijo->assertOk();
    expect($respHijo->streamedContent())->toBe('%PDF-1.4 estudiante');

    $this->actingAs($padre)
        ->get(route('documentos.show', [$docOtro, 1700000005], false))
        ->assertForbidden();

    // Administrador accede a cualquier documento existente y recibe 404 para inexistentes o directorios
    $respAdmin = $this->actingAs($admin)->get(route('documentos.show', [$docOtro, 1700000006], false));
    $respAdmin->assertOk();
    expect($respAdmin->streamedContent())->toBe('%PDF-1.4 otro');

    $this->actingAs($admin)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos/no_existe.pdf', 1700000007], false))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos', 1700000008], false))
        ->assertNotFound();

    // Traversal bloqueado con 404
    $this->actingAs($admin)
        ->get('/documento/documentos/estudiantes/99000010/..%2F99000099/documentos/registro_civil.pdf/1700000009')
        ->assertNotFound();

    // Cambiar el disco configurado a un disco remoto (no local) sirve /documento/... sin cambiar rutas ni controlador
    b6RegisterInMemoryDisk('remote_docs', [
        $docEstudiante => '%PDF-1.4 desde-s3',
    ]);
    config(['filesystems.documentos_disk' => 'remote_docs']);

    $respRemoto = $this->actingAs($estudiante)->get($urlEstudiante);
    $respRemoto->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($respRemoto->streamedContent())->toBe('%PDF-1.4 desde-s3');
});
