<?php

// Ubicado intencionalmente en tests/Unit/ (convencion del repo)
// para evitar el RefreshDatabase global que tests/Pest.php aplica a tests/Feature/.

use App\Http\Controllers\archivos\MostrarArchivosController;
use App\Http\Middleware\SetDatabaseConnection;
use App\Models\Usuario;
use App\Services\DocumentoStorageService;
use Illuminate\Contracts\Filesystem\Filesystem as FilesystemContract;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config as FlysystemConfig;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\FilesystemAdapter as FlysystemAdapterContract;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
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
        $table->bigInteger('nuip')->nullable()->unique();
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

function b6CrearUsuario(string $nombre, ?int $nuip, ?string $role = null): Usuario
{
    $usuario = Usuario::create([
        'nombre' => $nombre,
        'apellido' => 'Prueba',
        'nuip' => $nuip,
        'correo' => 'b6_'.($nuip ?? uniqid('nonuip_', true)).'@example.test',
        'password_hash' => Hash::make('secret123'),
    ]);

    if ($role !== null) {
        Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $usuario->assignRole($role);
    }

    return $usuario;
}

/**
 * Registra un adaptador Flysystem en memoria (no local) instrumentado para contar llamadas y simular fallos remotos.
 *
 * @param  array<string, string>  $initialFiles
 * @param  array<string, bool>  $options
 */
function b6RegisterInMemoryDisk(string $diskName, array $initialFiles = [], array $options = []): object
{
    $state = (object) [
        'calls' => [
            'fileExists' => 0,
            'fileSize' => 0,
            'mimeType' => 0,
            'readStream' => 0,
        ],
    ];

    $adapter = new class($initialFiles, $options, $state) implements FlysystemAdapterContract
    {
        /** @var array<string, string> */
        private array $files;

        /** @var array<string, bool> */
        private array $options;

        private object $state;

        /**
         * @param  array<string, string>  $files
         * @param  array<string, bool>  $options
         */
        public function __construct(array $files, array $options, object $state)
        {
            $this->files = $files;
            $this->options = $options;
            $this->state = $state;
        }

        public function fileExists(string $path): bool
        {
            $this->state->calls['fileExists']++;

            if ($this->options['failExists'] ?? false) {
                throw UnableToCheckFileExistence::forLocation($path);
            }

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
            $this->state->calls['readStream']++;

            if ($this->options['failReadStream'] ?? false) {
                throw UnableToReadFile::fromLocation($path);
            }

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
            $this->state->calls['mimeType']++;

            if ($this->options['failMimeType'] ?? false) {
                throw UnableToRetrieveMetadata::mimeType($path);
            }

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
            $this->state->calls['fileSize']++;

            if ($this->options['failSize'] ?? false) {
                throw UnableToRetrieveMetadata::fileSize($path);
            }

            $key = ltrim($path, '/');
            if (! array_key_exists($key, $this->files)) {
                throw UnableToRetrieveMetadata::fileSize($path);
            }

            return new FileAttributes($path, strlen($this->files[$key]));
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
    Storage::set($diskName, new FilesystemAdapter($flysystem, $adapter, [
        'driver' => 'memory_docs',
        'throw' => false,
    ]));

    return $state;
}

test('configuracion de filesystems define disco de documentos sin colisionar con storage.local y resguarda env vacias', function () {
    expect(config('filesystems.documentos_disk'))->toBe('documentos')
        ->and(config('filesystems.disks.documentos.driver'))->toBe('local')
        ->and(config('filesystems.disks.documentos.root'))->toBe(storage_path('app/private'))
        ->and(config('filesystems.disks.documentos.visibility'))->toBe('private')
        ->and(config('filesystems.disks.documentos.serve'))->toBeFalse()
        ->and(config('filesystems.disks.documentos_s3.driver'))->toBe('s3')
        ->and(config('filesystems.disks.documentos_s3.visibility'))->toBe('private')
        ->and(Route::has('storage.documentos'))->toBeFalse()
        ->and(Route::has('storage.local'))->toBeTrue();

    // Evaluar config/filesystems.php con variables vacias en entorno
    $repo = Env::getRepository();
    $vars = [
        'DOCUMENTOS_DISK',
        'DOCUMENTOS_ROOT',
        'DOCUMENTOS_AWS_BUCKET',
        'DOCUMENTOS_AWS_USE_PATH_STYLE_ENDPOINT',
        'AWS_BUCKET',
        'AWS_USE_PATH_STYLE_ENDPOINT',
    ];
    $backup = [];
    foreach ($vars as $var) {
        $backup[$var] = [
            'has' => $repo->has($var),
            'value' => $repo->get($var),
        ];
    }

    try {
        $repo->set('DOCUMENTOS_DISK', '');
        $repo->set('DOCUMENTOS_ROOT', '');
        $repo->set('AWS_BUCKET', 'bucket-principal');
        $repo->set('DOCUMENTOS_AWS_BUCKET', '');
        $repo->set('AWS_USE_PATH_STYLE_ENDPOINT', 'true');
        $repo->set('DOCUMENTOS_AWS_USE_PATH_STYLE_ENDPOINT', '');

        $evaluated = require config_path('filesystems.php');

        expect($evaluated['documentos_disk'])->toBe('documentos')
            ->and($evaluated['disks']['documentos']['root'])->toBe(storage_path('app/private'))
            ->and($evaluated['disks']['documentos']['serve'])->toBeFalse()
            ->and($evaluated['disks']['documentos_s3']['bucket'])->toBe('bucket-principal')
            ->and($evaluated['disks']['documentos_s3']['use_path_style_endpoint'])->toBeTrue();

        $repo->set('DOCUMENTOS_AWS_USE_PATH_STYLE_ENDPOINT', 'false');
        $evaluatedFalse = require config_path('filesystems.php');
        expect($evaluatedFalse['disks']['documentos_s3']['use_path_style_endpoint'])->toBeFalse();
    } finally {
        foreach ($backup as $var => $entry) {
            if ($entry['has']) {
                $repo->set($var, (string) $entry['value']);
            } else {
                $repo->clear($var);
            }
        }
    }
});

test('DocumentoStorageService hace fallback seguro a documentos incluso si filesystems.default es public y sanitiza rutas y directorios', function () {
    $service = app(DocumentoStorageService::class);

    expect($service->resolveDiskName())->toBe('documentos')
        ->and($service->resolveDiskName('s3'))->toBe('s3');

    config([
        'filesystems.default' => 'public',
        'filesystems.documentos_disk' => '',
    ]);
    expect($service->resolveDiskName())->toBe('documentos');

    config(['filesystems.documentos_disk' => null]);
    expect($service->resolveDiskName())->toBe('documentos');

    config(['filesystems.documentos_disk' => 'documentos_s3']);
    expect($service->resolveDiskName())->toBe('documentos_s3');

    // Normalizacion segura de archivos y directorios
    expect($service->normalizePath('/documentos/estudiantes/12345/documentos/doc.pdf'))
        ->toBe('documentos/estudiantes/12345/documentos/doc.pdf')
        ->and($service->normalizePath('documentos\\estudiantes\\12345\\doc.pdf'))
        ->toBe('documentos/estudiantes/12345/doc.pdf')
        ->and($service->normalizeDirectory('documentos/estudiantes/12345/'))
        ->toBe('documentos/estudiantes/12345')
        ->and($service->normalizeDirectory(''))
        ->toBe('')
        ->and($service->normalizeDirectory('/'))
        ->toBe('');

    // Rutas y directorios peligrosos rechazados
    expect($service->normalizePath('../secret.pdf'))->toBeNull()
        ->and($service->normalizePath('documentos/../.env'))->toBeNull()
        ->and($service->normalizePath('documentos/./doc.pdf'))->toBeNull()
        ->and($service->normalizePath("documentos/doc.pdf\0.jpg"))->toBeNull()
        ->and($service->normalizePath('documentos/estudiantes/12345/'))->toBeNull()
        ->and($service->normalizePath('documentos//doc.pdf'))->toBeNull()
        ->and($service->normalizePath('C:/Windows/win.ini'))->toBeNull()
        ->and($service->normalizePath('phar://archive.phar/file.pdf'))->toBeNull()
        ->and($service->normalizePath(''))->toBeNull()
        ->and($service->normalizeDirectory('documentos/../privado'))->toBeNull()
        ->and($service->normalizeDirectory('documentos/./privado'))->toBeNull()
        ->and($service->normalizeDirectory('C:/Windows'))->toBeNull();
});

test('DocumentoStorageService en disco local retorna BinaryFileResponse con cabeceras seguras, valida putFileAs/CRUD y bloquea XSS/symlinks', function () {
    Storage::fake('documentos');
    Storage::fake('documentos_alt');
    config(['filesystems.documentos_disk' => 'documentos']);

    $service = app(DocumentoStorageService::class);
    $path = 'documentos/estudiantes/10001/documentos/documento_identidad.pdf';

    // putFileAs acepta directorio con '/' final y raiz ''
    $uploaded = UploadedFile::fake()->createWithContent('documento_identidad.pdf', "%PDF-1.4\ncontenido local");
    $storedPath = $service->putFileAs('documentos/estudiantes/10001/documentos/', $uploaded, 'documento_identidad.pdf');
    expect($storedPath)->toBe($path);

    $uploadedRoot = UploadedFile::fake()->createWithContent('raiz.pdf', "%PDF-1.4\nraiz");
    expect($service->putFileAs('', $uploadedRoot, 'raiz.pdf'))->toBe('raiz.pdf')
        ->and($service->exists('raiz.pdf'))->toBeTrue();

    // putFileAs rechaza barras en $name y traversal; put rechaza rutas invalidas
    expect(fn () => $service->putFileAs('documentos/10001', $uploaded, '/doc.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->putFileAs('documentos/10001', $uploaded, 'sub/doc.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->putFileAs('documentos/10001', $uploaded, '\\doc.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->putFileAs('documentos/../escape', $uploaded, 'doc.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $service->put('../escape.pdf', 'data'))->toThrow(InvalidArgumentException::class);

    // Existencia, lectura y respuesta local (BinaryFileResponse con private/no-store y nosniff)
    expect($service->exists($path))->toBeTrue()
        ->and($service->exists('documentos/estudiantes/10001/documentos'))->toBeFalse()
        ->and($service->get($path))->toBe("%PDF-1.4\ncontenido local")
        ->and($service->get('documentos/no-existe.pdf'))->toBeNull()
        ->and($service->delete('documentos/no-existe.pdf'))->toBeFalse()
        ->and($service->download('documentos/no-existe.pdf'))->toBeNull();

    $inline = $service->response($path);
    expect($inline)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($inline->headers->get('Content-Disposition'))->toContain('inline')
        ->and($inline->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($inline->headers->get('Cache-Control'))->toContain('private')
        ->and($inline->headers->get('Cache-Control'))->toContain('no-store')
        ->and($inline->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")
        ->and($inline->getFile()->getContent())->toBe("%PDF-1.4\ncontenido local");

    // Descarga verifica cabeceras y contenido real
    $download = $service->download($path, 'id_estudiante.pdf', ['content-type' => 'application/pdf']);
    expect($download)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($download->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($download->headers->get('Content-Disposition'))->toContain('id_estudiante.pdf')
        ->and($download->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($download->getFile()->getContent())->toBe("%PDF-1.4\ncontenido local");

    // Proteccion Stored XSS: SVG y HTML forzados a attachment + CSP sandbox aun cuando se solicite inline
    $svgPath = 'documentos/estudiantes/10001/documentos/vector.svg';
    $service->put($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');
    $svgResponse = $service->response($svgPath);
    expect($svgResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($svgResponse->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($svgResponse->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox");

    // Aislamiento al cambiar disco configurado
    config(['filesystems.documentos_disk' => 'documentos_alt']);
    expect($service->exists($path))->toBeFalse()
        ->and($service->response($path))->toBeNull()
        ->and($service->put($path, "%PDF-1.4\ndisco alternativo"))->toBeTrue()
        ->and($service->get($path))->toBe("%PDF-1.4\ndisco alternativo")
        ->and($service->delete($path))->toBeTrue()
        ->and($service->exists($path))->toBeFalse();

    // Symlink fuera del root local rechazado por exists() y response() (si el SO permite crear symlinks)
    config(['filesystems.documentos_disk' => 'documentos']);
    $outsideFile = tempnam(sys_get_temp_dir(), 'b6_outside_');
    file_put_contents($outsideFile, 'secreto fuera del root');
    $symlinkPath = Storage::disk('documentos')->path('documentos/estudiantes/10001/documentos/enlace.pdf');

    try {
        if (@symlink($outsideFile, $symlinkPath)) {
            expect($service->exists('documentos/estudiantes/10001/documentos/enlace.pdf'))->toBeFalse()
                ->and($service->response('documentos/estudiantes/10001/documentos/enlace.pdf'))->toBeNull();
        }
    } finally {
        if (is_link($symlinkPath) || file_exists($symlinkPath)) {
            @unlink($symlinkPath);
        }
        if ($outsideFile && file_exists($outsideFile)) {
            @unlink($outsideFile);
        }
    }
});

test('DocumentoStorageService en discos remotos minimiza llamadas de red, maneja errores sin 500/TypeError y abre stream perezosamente', function () {
    $service = app(DocumentoStorageService::class);
    $path = 'documentos/estudiantes/10001/documentos/documento_identidad.pdf';

    // 1. Disco remoto sano: maximo 2 llamadas (1 fileSize + 1 readStream, sin fileExists ni mimeType redundantes)
    $state = b6RegisterInMemoryDisk('remote_docs', [
        $path => '%PDF-1.4 remoto s3',
    ]);
    config(['filesystems.documentos_disk' => 'remote_docs']);

    $remoteResponse = $service->response($path);
    expect($remoteResponse)->toBeInstanceOf(StreamedResponse::class)
        ->and($remoteResponse->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($remoteResponse->headers->get('Content-Length'))->toBe((string) strlen('%PDF-1.4 remoto s3'))
        ->and($remoteResponse->headers->get('Content-Disposition'))->toContain('inline')
        ->and($remoteResponse->headers->get('Cache-Control'))->toContain('private')
        ->and($remoteResponse->headers->get('Cache-Control'))->toContain('no-store')
        ->and($remoteResponse->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($state->calls['readStream'])->toBe(0); // stream perezoso: aun no abierto

    ob_start();
    $remoteResponse->sendContent();
    $streamedBody = ob_get_clean();

    expect($streamedBody)->toBe('%PDF-1.4 remoto s3')
        ->and($state->calls['fileSize'])->toBe(1)
        ->and($state->calls['fileExists'])->toBe(0)
        ->and($state->calls['mimeType'])->toBe(0)
        ->and($state->calls['readStream'])->toBe(1);

    // 2. Fallo de size() y mimeType() en archivo con extension desconocida -> fallback seguro sin 500
    $unknownPath = 'documentos/estudiantes/10001/documentos/archivo.desconocido';
    b6RegisterInMemoryDisk('remote_flaky_meta', [
        $unknownPath => 'datos-binarios',
    ], [
        'failSize' => true,
        'failMimeType' => true,
    ]);
    config(['filesystems.documentos_disk' => 'remote_flaky_meta']);

    $fallbackResp = $service->response($unknownPath);
    expect($fallbackResp)->toBeInstanceOf(StreamedResponse::class)
        ->and($fallbackResp->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($fallbackResp->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($fallbackResp->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox");

    ob_start();
    $fallbackResp->sendContent();
    expect(ob_get_clean())->toBe('datos-binarios');

    // 3. Fallo de readStream() con throw=false no dispara TypeError durante sendContent()
    b6RegisterInMemoryDisk('remote_fail_stream', [
        $path => '%PDF-1.4 roto',
    ], [
        'failReadStream' => true,
    ]);
    config(['filesystems.documentos_disk' => 'remote_fail_stream']);

    $brokenResp = $service->response($path);
    expect($brokenResp)->toBeInstanceOf(StreamedResponse::class);
    ob_start();
    $brokenResp->sendContent();
    expect(ob_get_clean())->toBe('');

    // 4. FilesystemException en exists() retorna false sin propagar excepcion
    b6RegisterInMemoryDisk('remote_fail_exists', [], ['failExists' => true]);
    config(['filesystems.documentos_disk' => 'remote_fail_exists']);
    expect($service->exists($path))->toBeFalse();

    // 5. Contrato generico Filesystem (no FilesystemAdapter): apertura perezosa y descarga valida
    $readStreamCalls = 0;
    $genericFs = Mockery::mock(FilesystemContract::class);
    $genericFs->shouldReceive('exists')->with($path)->once()->andReturn(true);
    $genericFs->shouldReceive('size')->with($path)->once()->andReturn(12);
    $genericFs->shouldReceive('readStream')->with($path)->once()->andReturnUsing(function () use (&$readStreamCalls) {
        $readStreamCalls++;
        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, 'generic-body');
        rewind($stream);

        return $stream;
    });

    Storage::set('generic_contract', $genericFs);
    config(['filesystems.documentos_disk' => 'generic_contract']);

    $genericResp = $service->download($path, 'descarga.pdf');
    expect($genericResp)->toBeInstanceOf(StreamedResponse::class)
        ->and($readStreamCalls)->toBe(0)
        ->and($genericResp->headers->get('Content-Disposition'))->toContain('attachment');

    ob_start();
    $genericResp->sendContent();
    expect(ob_get_clean())->toBe('generic-body')
        ->and($readStreamCalls)->toBe(1);
});

test('ruta /documento/{path}/{ver} mantiene firma, roles, cortocircuito de queries y soporte local/remoto', function () {
    setupB6SqliteSchema();
    $this->withoutMiddleware(SetDatabaseConnection::class);

    // Firma publica e instanciacion sin argumentos intactas
    $controller = new MostrarArchivosController;
    $reflection = new ReflectionMethod($controller, 'mostrar');
    expect($reflection->getNumberOfParameters())->toBe(2);

    $admin = b6CrearUsuario('Admin', 99000001, 'administrador');
    $profesor = b6CrearUsuario('Profesor', 99000002, 'profesor');
    $superAdmin = b6CrearUsuario('SuperAdmin', 99000003, 'Super-Admin');
    $estudiante = b6CrearUsuario('Estudiante', 99000010, 'estudiante');
    $padre = b6CrearUsuario('Padre', 99000020, 'Padre');
    $otroEstudiante = b6CrearUsuario('Otro', 99000099, 'estudiante');
    $sinNuip = b6CrearUsuario('SinNuip', null, 'estudiante');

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

    Storage::disk('documentos')->put($docEstudiante, "%PDF-1.4\nestudiante");
    Storage::disk('documentos')->put($docPadre, "%PDF-1.4\npadre");
    Storage::disk('documentos')->put($docOtro, "%PDF-1.4\notro");

    // Nombre y formato de ruta intactos
    $urlEstudiante = route('documentos.show', [$docEstudiante, 1700000001], false);
    expect($urlEstudiante)->toBe('/documento/'.$docEstudiante.'/1700000001');

    // Sin autenticacion: ruta redirige a login y llamada directa al controlador retorna exactamente 401
    $this->get($urlEstudiante)->assertRedirect();
    Auth::logout();
    $caughtStatus = null;
    try {
        $controller->mostrar($docEstudiante, '1');
    } catch (HttpException $e) {
        $caughtStatus = $e->getStatusCode();
    }
    expect($caughtStatus)->toBe(401);

    // Estudiante accede a su documento SIN consultar usuario_has_child (cortocircuito por nuip propio)
    DB::flushQueryLog();
    DB::enableQueryLog();
    $respPropio = $this->actingAs($estudiante)->get($urlEstudiante);
    $queriesPropio = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $sql) => str_contains($sql, 'usuario_has_child'))
        ->all();
    DB::disableQueryLog();

    $respPropio->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($respPropio->baseResponse)->toBeInstanceOf(BinaryFileResponse::class)
        ->and($respPropio->baseResponse->getFile()->getContent())->toBe("%PDF-1.4\nestudiante")
        ->and($respPropio->headers->get('Content-Disposition'))->toContain('inline')
        ->and($respPropio->headers->get('Cache-Control'))->toContain('private')
        ->and($respPropio->headers->get('Cache-Control'))->toContain('no-store')
        ->and($queriesPropio)->toBeEmpty();

    // Estudiante accede al documento de su padre, pero recibe 403 en otro estudiante (existente e inexistente)
    $respDocPadre = $this->actingAs($estudiante)->get(route('documentos.show', [$docPadre, 1700000002], false));
    $respDocPadre->assertOk();
    expect($respDocPadre->baseResponse->getFile()->getContent())->toBe("%PDF-1.4\npadre");

    $this->actingAs($estudiante)
        ->get(route('documentos.show', [$docOtro, 1700000003], false))
        ->assertForbidden();

    $this->actingAs($estudiante)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos/inexistente.pdf', 1700000004], false))
        ->assertForbidden();

    // Usuario sin NUIP ni relaciones recibe 403
    $this->actingAs($sinNuip)
        ->get($urlEstudiante)
        ->assertForbidden();

    // Padre accede al documento de su hijo, pero no al de otro estudiante
    $respHijo = $this->actingAs($padre)->get($urlEstudiante);
    $respHijo->assertOk();
    expect($respHijo->baseResponse->getFile()->getContent())->toBe("%PDF-1.4\nestudiante");

    $this->actingAs($padre)
        ->get(route('documentos.show', [$docOtro, 1700000005], false))
        ->assertForbidden();

    // Roles privilegiados: administrador, profesor y Super-Admin acceden a cualquier documento
    foreach ([$admin, $profesor, $superAdmin] as $privileged) {
        $respPriv = $this->actingAs($privileged)->get(route('documentos.show', [$docOtro, 1700000006], false));
        $respPriv->assertOk();
        expect($respPriv->baseResponse->getFile()->getContent())->toBe("%PDF-1.4\notro");
    }

    // Inexistentes, directorios y traversal retornan 404 para usuario autorizado
    $this->actingAs($admin)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos/no_existe.pdf', 1700000007], false))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get(route('documentos.show', ['documentos/estudiantes/99000099/documentos', 1700000008], false))
        ->assertNotFound();

    $this->actingAs($admin)
        ->get('/documento/documentos/estudiantes/99000010/..%2F99000099/documentos/registro_civil.pdf/1700000009')
        ->assertNotFound();

    // Cambiar a disco remoto sirve /documento/... con StreamedResponse sin cambiar rutas ni controlador
    b6RegisterInMemoryDisk('remote_docs', [
        $docEstudiante => '%PDF-1.4 desde-s3',
    ]);
    config(['filesystems.documentos_disk' => 'remote_docs']);

    $respRemoto = $this->actingAs($estudiante)->get($urlEstudiante);
    $respRemoto->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($respRemoto->baseResponse)->toBeInstanceOf(StreamedResponse::class)
        ->and($respRemoto->headers->get('Cache-Control'))->toContain('private')
        ->and($respRemoto->headers->get('Cache-Control'))->toContain('no-store')
        ->and($respRemoto->streamedContent())->toBe('%PDF-1.4 desde-s3');
});
