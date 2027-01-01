<?php

use App\Exports\PlanillaNotasPeriodoExport;
use App\Livewire\Pages\Profesores\NotasPeriodo;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\PermissionRegistrar;

uses(Tests\TestCase::class);

function setupNotasPeriodoSqliteSchema(): void
{
    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => ':memory:',
    ]);

    DB::purge('sqlite');
    DB::reconnect('sqlite');

    $schema = Schema::connection('sqlite');

    $schema->create('base_materia', function (Blueprint $table) {
        $table->id();
        $table->string('nombre_materia');
        $table->timestamps();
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

    $schema->create('tipos_notas', function (Blueprint $table) {
        $table->id();
        $table->string('tipo');
        $table->timestamps();
    });

    $schema->create('usuarios', function (Blueprint $table) {
        $table->id();
        $table->string('nombre');
        $table->string('apellido');
        $table->string('nuip')->unique();
        $table->string('correo')->unique();
        $table->string('password_hash');
        $table->boolean('retirado')->default(false);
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

    $schema->create('comentarios_estudiante_periodo', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('estudiante_id');
        $table->unsignedBigInteger('periodo_id');
        $table->text('comentario')->nullable();
        $table->timestamps();
    });
}

function seedNotasPeriodoFixture(): void
{
    DB::table('roles')->insert([
        ['id' => 1, 'name' => 'profesor', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'estudiante', 'guard_name' => 'web'],
    ]);

    DB::table('permissions')->insert([
        ['id' => 1, 'name' => 'administrar actividades', 'guard_name' => 'web'],
        ['id' => 2, 'name' => 'administrar competencias', 'guard_name' => 'web'],
    ]);

    DB::table('role_has_permissions')->insert([
        ['permission_id' => 1, 'role_id' => 1],
        ['permission_id' => 2, 'role_id' => 1],
    ]);

    DB::table('periodos')->insert([
        ['id' => 1, 'periodo' => 'Periodo 1'],
        ['id' => 2, 'periodo' => 'Periodo 2'],
    ]);

    DB::table('tipos_notas')->insert([
        ['id' => 1, 'tipo' => 'Taller'],
    ]);

    DB::table('grados')->insert([
        ['id' => 1, 'grado' => '10'],
    ]);

    DB::table('grupos')->insert([
        ['id' => 1, 'grupo' => 'A'],
    ]);

    DB::table('base_materia')->insert([
        ['id' => 1, 'nombre_materia' => 'MATH'],
        ['id' => 2, 'nombre_materia' => 'SCIENCE'],
    ]);

    DB::table('usuarios')->insert([
        [
            'id' => 1,
            'nombre' => 'Docente',
            'apellido' => 'Prueba',
            'nuip' => '90000001',
            'correo' => 'docente@example.test',
            'password_hash' => bcrypt('secret'),
        ],
        [
            'id' => 2,
            'nombre' => 'Ana',
            'apellido' => 'Gomez',
            'nuip' => '10000002',
            'correo' => 'ana@example.test',
            'password_hash' => bcrypt('secret'),
        ],
    ]);

    DB::table('model_has_roles')->insert([
        ['role_id' => 1, 'model_type' => Usuario::class, 'model_id' => 1],
        ['role_id' => 2, 'model_type' => Usuario::class, 'model_id' => 2],
    ]);

    DB::table('usuario_grado')->insert([
        ['usuario_id' => 2, 'grado_id' => 1, 'grupo_id' => 1],
    ]);

    DB::table('materias')->insert([
        ['id' => 10, 'materia_id' => 1, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
        ['id' => 20, 'materia_id' => 2, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
    ]);

    DB::table('competencias')->insert([
        [
            'id' => 100,
            'nombre' => 'Comp Algebra',
            'descripcion' => 'Resolucion de ecuaciones',
            'porcentaje' => 100,
            'periodo_id' => 1,
            'profesor_id' => 1,
        ],
        [
            'id' => 200,
            'nombre' => 'Comp Otra Materia',
            'descripcion' => 'Competencia ajena',
            'porcentaje' => 100,
            'periodo_id' => 1,
            'profesor_id' => 1,
        ],
    ]);

    DB::table('materia_has_competencia')->insert([
        ['materia_id' => 10, 'competencia_id' => 100],
        ['materia_id' => 20, 'competencia_id' => 200],
    ]);

    DB::table('actividades')->insert([
        [
            'id' => 1000,
            'nombre' => 'Taller 1',
            'descripcion' => 'Ejercicios base',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1001,
            'nombre' => 'Taller Otra Materia',
            'descripcion' => 'No debe aparecer',
            'tipo_nota' => 1,
            'materia_id' => 20,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1002,
            'nombre' => 'Taller Otro Periodo',
            'descripcion' => 'No debe aparecer',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 2,
        ],
    ]);

    DB::table('notas')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'actividad_id' => 1000, 'valor' => 9.5, 'observacion' => null],
        ['id' => 2, 'estudiante_id' => 2, 'actividad_id' => 1001, 'valor' => 1.5, 'observacion' => null],
    ]);

    // Insertamos notas de otra materia y otro periodo ANTES que la nota objetivo
    // para garantizar que notasMateria[0] falle si se pierde el filtro del eager loading.
    DB::table('notas_finales_materias')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'materia_id' => 20, 'periodo_id' => 1, 'nota_final' => 2.55],
        ['id' => 2, 'estudiante_id' => 2, 'materia_id' => 10, 'periodo_id' => 2, 'nota_final' => 3.15],
        ['id' => 3, 'estudiante_id' => 2, 'materia_id' => 10, 'periodo_id' => 1, 'nota_final' => 9.45],
    ]);

    DB::table('comentarios_estudiante_periodo')->insert([
        ['id' => 1, 'estudiante_id' => 2, 'periodo_id' => 2, 'comentario' => 'Comentario otro periodo'],
        ['id' => 2, 'estudiante_id' => 2, 'periodo_id' => 1, 'comentario' => 'Comentario periodo actual'],
    ]);
}

function countQueriesMatching(array $queries, string $needle): int
{
    return collect($queries)
        ->filter(fn (string $sql) => str_contains($sql, $needle))
        ->count();
}

beforeEach(function () {
    setupNotasPeriodoSqliteSchema();
    seedNotasPeriodoFixture();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs(Usuario::findOrFail(1));
});

test('el render inicial de NotasPeriodo ejecuta getData una sola vez y filtra los datos al periodo y materia', function () {
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000])
        ->and($component->get('estudiantes'))->toHaveCount(1);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('call($refresh) recarga las relaciones filtradas sin exponer notasMateria de otra materia o periodo', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->call('$refresh');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('exportarPlanilla ejecuta getData una sola vez y mantiene competencias, actividades y notasMateria filtradas', function () {
    Excel::fake();
    Excel::matchByRegex();

    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->call('exportarPlanilla');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    Excel::assertDownloaded('/^Planilla_MATH_10_A_P1_\d{8}_\d{6}\.xlsx$/', function (PlanillaNotasPeriodoExport $export) {
        $rows = $export->array();

        return count($rows) === 3
            && count($rows[2]) === 3
            && $rows[2][0] === 'Ana'
            && (float) $rows[2][2] === 9.5;
    });

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('actividad-competencia-guardada ejecuta getData una sola vez y refresca actividades sin perder filtros', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    DB::table('actividades')->insert([
        [
            'id' => 1003,
            'nombre' => 'Taller 2',
            'descripcion' => 'Nueva actividad en materia y periodo',
            'tipo_nota' => 1,
            'materia_id' => 10,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1004,
            'nombre' => 'Taller Ajeno',
            'descripcion' => 'No debe incluirse',
            'tipo_nota' => 1,
            'materia_id' => 20,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
    ]);

    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    $component->dispatch('actividad-competencia-guardada');

    expect(countQueriesMatching($queries, 'base_materia'))->toBe(1)
        ->and(countQueriesMatching($queries, 'notas_finales_materias'))->toBe(1)
        ->and($component->get('competencias')->pluck('id')->all())->toBe([100])
        ->and($component->get('actividades')->pluck('id')->all())->toBe([1000, 1003]);

    $estudiante = $component->get('estudiantes')->first();
    expect($estudiante->notasMateria)->toHaveCount(1)
        ->and((float) $estudiante->notasMateria[0]->nota_final)->toBe(9.45);

    $component->assertSee('9.45')
        ->assertDontSee('2.55')
        ->assertDontSee('3.15');
});

test('NotasPeriodo retorna 404 cuando la materia no existe', function () {
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 999999,
    ])->assertStatus(404);
});

test('notas-periodo envuelve modales y botones en el mismo x-data, sin wire:key duplicado, con atributos P-12/P-18 y guardado async/await coordinado', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $html = $component->html();
    $bladeSource = file_get_contents(resource_path('views/livewire/pages/profesores/notas-periodo.blade.php'));

    // P-01: verificar con DOMXPath que el contenedor x-data="{ open: false, competenciaForm: false }"
    // envuelve tanto los dos modales como los botones "Agregar Competencia" y "Agregar Actividad"
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    $scopeNodes = $xpath->query("//*[@x-data='{ open: false, competenciaForm: false }']");
    expect($scopeNodes->length)->toBe(1);

    $scope = $scopeNodes->item(0);
    $modalOpen = $xpath->query(".//*[@x-show='open']", $scope);
    $modalComp = $xpath->query(".//*[@x-show='competenciaForm']", $scope);
    $btnComp = $xpath->query(".//button[contains(normalize-space(.), 'Agregar Competencia')]", $scope);
    $btnAct = $xpath->query(".//button[contains(normalize-space(.), 'Agregar Actividad')]", $scope);

    expect($modalOpen->length)->toBe(1)
        ->and($modalComp->length)->toBe(1)
        ->and($btnComp->length)->toBe(1)
        ->and($btnAct->length)->toBe(1);

    // Ambos modales deben tener x-cloak para evitar parpadeo inicial
    expect($modalOpen->item(0)->hasAttribute('x-cloak'))->toBeTrue()
        ->and($modalComp->item(0)->hasAttribute('x-cloak'))->toBeTrue();

    // Sin wire:key duplicado en <livewire:forms.actividades-form ...>
    expect($bladeSource)->not->toContain('wire:key="actividad-form"')
        ->and(preg_match_all('/<livewire:forms\.actividades-form\b[^>]*>/', $bladeSource, $matches))->toBe(1);
    expect(substr_count($matches[0][0], 'wire:key='))->toBe(1);

    // Celdas editables incluyen data-competencia_id, data-initial-value y data-initial-observacion
    $editableCells = $xpath->query("//span[contains(@class, 'editable-cell')]");
    expect($editableCells->length)->toBeGreaterThan(0);

    $firstCell = $editableCells->item(0);
    expect($firstCell->getAttribute('data-competencia_id'))->toBe('100')
        ->and($firstCell->getAttribute('data-actividad_id'))->toBe('1000')
        ->and($firstCell->getAttribute('data-estudiante_id'))->toBe('2')
        ->and($firstCell->getAttribute('data-initial-value'))->toBe('9.5')
        ->and($firstCell->hasAttribute('data-initial-observacion'))->toBeTrue();

    // P-04: saveNotas y saveComentarios coordinados con async/await y validación preventiva P-18
    expect($bladeSource)
        ->toContain('async function saveComentarios(')
        ->toContain('async function saveNotas()')
        ->toContain('await saveComentarios(')
        ->toContain('El estudiante debe tener al menos una nota')
        ->toContain('data-initial-comment');

    // Inicialización segura fuera de DOMContentLoaded, livewire:navigated, protección de window.Livewire,
    // uso de textContent (sin innerText) y preservación sin bloqueo de observaciones no-NA sin modificar
    expect($bladeSource)
        ->toContain('function initNotasPeriodo()')
        ->toContain("document.readyState === 'loading'")
        ->toContain("document.addEventListener('livewire:navigated', initNotasPeriodo)")
        ->toContain('window.Livewire && typeof window.Livewire.on')
        ->toContain('function isUnmodifiedNonNaObservation(')
        ->toContain('cell.textContent')
        ->not->toContain('cell.innerText');
});

test('notas-periodo no emite x-bind vacio y aplica disabled correctamente con y sin competencias o actividades', function () {
    $assertButtonsState = function (string $html, bool $actividadDisabled, bool $exportarDisabled, bool $guardarDisabled): void {
        expect($html)->not->toContain('x-bind:disabled=""')
            ->and(preg_match('/x-bind:[a-z-]+=""/i', $html))->toBe(0);

        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        $xpath = new DOMXPath($dom);

        $btnAgregarAct = $xpath->query("//button[contains(normalize-space(.), 'Agregar Actividad')]")->item(0);
        $btnExportar = $xpath->query("//button[contains(normalize-space(.), 'Exportar a Excel')]")->item(0);
        $btnGuardar = $xpath->query("//button[@id='saveNotas']")->item(0);

        expect($btnAgregarAct)->not->toBeNull()
            ->and($btnExportar)->not->toBeNull()
            ->and($btnGuardar)->not->toBeNull();

        expect($btnAgregarAct->hasAttribute('disabled'))->toBe($actividadDisabled)
            ->and($btnExportar->hasAttribute('disabled'))->toBe($exportarDisabled)
            ->and($btnGuardar->hasAttribute('disabled'))->toBe($guardarDisabled);
    };

    // Caso 1: Con competencias y actividades (isEmpty() === false)
    $conDatos = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);
    $assertButtonsState($conDatos->html(), false, false, false);

    // Caso 2: Sin competencias ni actividades (periodo 2 no tiene competencias asociadas a materia 10)
    $sinDatos = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 2,
        'materiaId' => 10,
    ]);
    $assertButtonsState($sinDatos->html(), true, true, true);

    // Caso 3: Con competencias pero sin actividades en ese periodo
    DB::table('actividades')->where('materia_id', 10)->where('periodo_id', 1)->delete();
    $soloCompetencias = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);
    $assertButtonsState($soloCompetencias->html(), false, true, true);
});

test('notas-periodo renderizado completo mantiene balance exacto de divs y mantiene visibles botones y tabla fuera de modales ocultos', function () {
    $component = Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ]);

    $html = $component->html();

    // Balance exacto entre aperturas <div y cierres </div> en el HTML renderizado completo (incluyendo subcomponentes)
    $htmlWithoutScripts = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $html);
    $openDivs = preg_match_all('/<div\b/i', $htmlWithoutScripts);
    $closeDivs = preg_match_all('/<\/div>/i', $htmlWithoutScripts);

    expect($openDivs)->toBeGreaterThan(0)
        ->and($openDivs)->toBe($closeDivs);

    // Verificar vía DOMDocument/DOMXPath que botones y tabla #notasPeriodo NO queden dentro de ancestros ocultos (x-show o display:none)
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($dom);

    $targets = [
        'Agregar Competencia' => "//button[contains(normalize-space(.), 'Agregar Competencia')]",
        'Agregar Actividad' => "//button[contains(normalize-space(.), 'Agregar Actividad')]",
        'Guardar Notas' => "//button[@id='saveNotas']",
        'Tabla #notasPeriodo' => "//table[@id='notasPeriodo']",
    ];

    foreach ($targets as $label => $query) {
        $nodes = $xpath->query($query);
        expect($nodes->length)->toBe(1, "Debe existir exactamente un nodo para {$label}");

        $hiddenAncestors = $xpath->query(
            "ancestor::*[@x-show or contains(translate(@style, ' ', ''), 'display:none')]",
            $nodes->item(0)
        );
        expect($hiddenAncestors->length)->toBe(
            0,
            "{$label} no debe quedar anidado dentro de un modal oculto con x-show o display:none"
        );
    }
});

test('NotasPeriodo autoriza solo a titular y administradores, rechazando a otros profesores con 403 y sin autenticar con 401', function () {
    DB::table('roles')->insert([
        ['id' => 3, 'name' => 'administrador', 'guard_name' => 'web'],
        ['id' => 4, 'name' => 'Super-Admin', 'guard_name' => 'web'],
    ]);

    DB::table('usuarios')->insert([
        [
            'id' => 3,
            'nombre' => 'Otro',
            'apellido' => 'Docente',
            'nuip' => '90000003',
            'correo' => 'otro_docente@example.test',
            'password_hash' => bcrypt('secret'),
        ],
        [
            'id' => 4,
            'nombre' => 'Admin',
            'apellido' => 'Uno',
            'nuip' => '90000004',
            'correo' => 'admin_uno@example.test',
            'password_hash' => bcrypt('secret'),
        ],
        [
            'id' => 5,
            'nombre' => 'Super',
            'apellido' => 'Uno',
            'nuip' => '90000005',
            'correo' => 'super_uno@example.test',
            'password_hash' => bcrypt('secret'),
        ],
    ]);

    DB::table('model_has_roles')->insert([
        ['role_id' => 1, 'model_type' => Usuario::class, 'model_id' => 3],
        ['role_id' => 3, 'model_type' => Usuario::class, 'model_id' => 4],
        ['role_id' => 4, 'model_type' => Usuario::class, 'model_id' => 5],
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    // Otro profesor -> 403
    $this->actingAs(Usuario::findOrFail(3));
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ])->assertStatus(403);

    // Administrador -> 200
    $this->actingAs(Usuario::findOrFail(4));
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ])->assertOk();

    // Super-Admin -> 200
    $this->actingAs(Usuario::findOrFail(5));
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ])->assertOk();

    // Sin usuario autenticado -> 401
    auth()->logout();
    Livewire::test(NotasPeriodo::class, [
        'periodoId' => 1,
        'materiaId' => 10,
    ])->assertStatus(401);
});

test('NotasPeriodo desacopla la columna Comentarios mediante config academic.behavior_subject_names (P-37)', function () {
    // Agregar materia SCHOOL BEHAVIOR y CONVIVENCIA ESCOLAR con competencias y actividades
    DB::table('base_materia')->insert([
        ['id' => 3, 'nombre_materia' => 'school behavior'],
        ['id' => 4, 'nombre_materia' => 'Convivencia Escolar'],
    ]);

    DB::table('materias')->insert([
        ['id' => 30, 'materia_id' => 3, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
        ['id' => 40, 'materia_id' => 4, 'grado_id' => 1, 'grupo_id' => 1, 'profesor_id' => 1],
    ]);

    DB::table('materia_has_competencia')->insert([
        ['materia_id' => 30, 'competencia_id' => 100],
        ['materia_id' => 40, 'competencia_id' => 100],
    ]);

    DB::table('actividades')->insert([
        [
            'id' => 1030,
            'nombre' => 'Act Comportamiento',
            'descripcion' => 'Desc',
            'tipo_nota' => 1,
            'materia_id' => 30,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
        [
            'id' => 1040,
            'nombre' => 'Act Convivencia',
            'descripcion' => 'Desc',
            'tipo_nota' => 1,
            'materia_id' => 40,
            'competencia_id' => 100,
            'periodo_id' => 1,
        ],
    ]);

    // Por defecto (SCHOOL BEHAVIOR): MATH no muestra Comentarios, 'school behavior' sí (case-insensitive)
    $mathComp = Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 10]);
    expect($mathComp->instance()->esMateriaComentarios())->toBeFalse();
    $mathComp->assertDontSee('data-actividad_id="comentario_periodo"', false)
        ->assertDontSee('data-initial-comment=', false);

    $behaviorComp = Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 30]);
    expect($behaviorComp->instance()->esMateriaComentarios())->toBeTrue();
    $behaviorComp->assertSee('Comentarios')
        ->assertSee('data-actividad_id="comentario_periodo"', false)
        ->assertSee('Comentario periodo actual');

    // Cambio dinámico de configuración -> ahora solo CONVIVENCIA ESCOLAR habilita Comentarios
    config(['academic.behavior_subject_names' => ['CONVIVENCIA ESCOLAR']]);

    $behaviorAfter = Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 30]);
    expect($behaviorAfter->instance()->esMateriaComentarios())->toBeFalse();
    $behaviorAfter->assertDontSee('data-actividad_id="comentario_periodo"', false)
        ->assertDontSee('data-initial-comment=', false);

    $convivenciaComp = Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 40]);
    expect($convivenciaComp->instance()->esMateriaComentarios())->toBeTrue();
    $convivenciaComp->assertSee('Comentarios')
        ->assertSee('data-actividad_id="comentario_periodo"', false)
        ->assertSee('Comentario periodo actual');

    // Verificar en la vista Blade que no queda ninguna comparación literal a SCHOOL BEHAVIOR
    // y que collectComentarios permite enviar comentarios vaciados para borrar uno previo
    $bladeSource = file_get_contents(resource_path('views/livewire/pages/profesores/notas-periodo.blade.php'));
    expect($bladeSource)->not->toContain('SCHOOL BEHAVIOR')
        ->toContain('$this->esMateriaComentarios()')
        ->toContain("valorRaw !== initialComment && (valorRaw !== '' || initialComment !== '')");

    // Verificar que exportarPlanilla() incluye la columna Comentarios para el nombre configurado dinámicamente
    // (CONVIVENCIA ESCOLAR) y la omite cuando no coincide (school behavior)
    Excel::fake();
    Excel::matchByRegex();

    $convivenciaComp->call('exportarPlanilla');
    Excel::assertDownloaded('/^Planilla_Convivencia_Escolar_10_A_P1_\d{8}_\d{6}\.xlsx$/', function (PlanillaNotasPeriodoExport $export) {
        $rows = $export->array();

        return in_array('Comentarios', $rows[0], true)
            && in_array('Comentario Periodo 1', $rows[1], true)
            && in_array('Comentario periodo actual', $rows[2], true);
    });

    Excel::fake();
    Excel::matchByRegex();

    $behaviorAfter->call('exportarPlanilla');
    Excel::assertDownloaded('/^Planilla_school_behavior_10_A_P1_\d{8}_\d{6}\.xlsx$/', function (PlanillaNotasPeriodoExport $export) {
        $rows = $export->array();

        return ! in_array('Comentarios', $rows[0], true)
            && ! in_array('Comentario Periodo 1', $rows[1], true);
    });
});

test('NotasPeriodo bloquea manipulacion de propiedades Locked y oculta helpers internos del cliente Livewire', function () {
    expect(fn () => Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 10])
        ->set('materia_id', 20))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    expect(fn () => Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 10])
        ->set('periodo_id', 2))
        ->toThrow(CannotUpdateLockedPropertyException::class);

    foreach (['getData', 'getCompetencias', 'getEstudiantes'] as $metodoInterno) {
        expect(fn () => Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 10])
            ->call($metodoInterno))
            ->toThrow(MethodNotFoundException::class);
    }

    expect(fn () => Livewire::test(NotasPeriodo::class, ['periodoId' => 1, 'materiaId' => 10])
        ->call('getActividades', 100))
        ->toThrow(MethodNotFoundException::class);
});
