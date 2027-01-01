<?php

namespace Tests\Unit\Views;

use Tests\TestCase;

class ProfesorModulo2PlanillasTest extends TestCase
{
    public function test_notas_actividades_corrige_reload_en_finally_error_catch_mensaje_oculto_y_reglas_de_notas(): void
    {
        $source = file_get_contents(resource_path('views/notasActividades.blade.php'));
        $this->assertNotFalse($source);

        // P-02: NO debe ejecutar location.reload() dentro de finally
        $this->assertMatchesRegularExpression('/finally\s*\{[^}]*\}/s', $source);
        preg_match('/finally\s*\{([^}]*)\}/s', $source, $finallyMatch);
        $this->assertStringNotContainsString('location.reload', $finallyMatch[1]);

        // Debe recargar solo dentro de la rama exitosa (response.ok && data.success) y en ningún otro sitio
        $this->assertSame(1, substr_count($source, 'location.reload()'));
        $this->assertMatchesRegularExpression(
            '/if\s*\(\s*response\.ok\s*&&\s*data\.success\s*\)\s*\{.*?location\.reload\(\);\s*\}\s*else/s',
            $source
        );

        // P-03: NO debe referenciar data.message dentro del bloque catch
        preg_match('/catch\s*\(\s*error\s*\)\s*\{([^}]*)\}/s', $source, $catchMatch);
        $this->assertNotEmpty($catchMatch);
        $this->assertStringNotContainsString('data.message', $catchMatch[1]);
        $this->assertStringContainsString('error.message', $catchMatch[1]);

        // P-11: #messageContent quita 'hidden' al mostrar error y lo añade cuando no hay errores
        $this->assertStringContainsString("messageContent.classList.remove('hidden')", $source);
        $this->assertStringContainsString("messageContent.classList.add('hidden')", $source);

        // P-08 / P-09 / P-12: rango 0.1–10 + NA, validación síncrona sin debounce global, dirty tracking y P-18
        $this->assertStringContainsString('La nota debe ser un número entre 0.1 y 10 o NA', $source);
        $this->assertStringNotContainsString('entre 0 y 10', $source);
        $this->assertStringContainsString('sgn:cell-updated', $source);
        $this->assertStringContainsString('data-initial-value', $source);
        $this->assertStringContainsString('data-initial-observacion', $source);
        $this->assertStringContainsString('El estudiante debe tener al menos una nota', $source);

        // P-12: no bloquea celdas no modificadas con observación preexistente no-NA y usa textContent (sin innerText)
        $this->assertStringContainsString('function isUnmodifiedNonNaObservation(', $source);
        $this->assertStringContainsString('if (isUnmodifiedNonNaObservation(cell, textVal))', $source);
        $this->assertStringContainsString('cell.textContent', $source);
        $this->assertStringNotContainsString('cell.innerText', $source);
    }

    public function test_notas_blade_corrige_catch_nota_for_all_apply_to_all_y_rango_oficial(): void
    {
        $source = file_get_contents(resource_path('views/notas.blade.php'));
        $this->assertNotFalse($source);

        // P-03: ningún bloque catch debe referenciar data.message
        preg_match_all('/catch\s*\(\s*error\s*\)\s*\{([^}]*)\}/s', $source, $catchMatches);
        $this->assertNotEmpty($catchMatches[1]);
        foreach ($catchMatches[1] as $catchBody) {
            $this->assertStringNotContainsString('data.message', $catchBody);
            $this->assertStringContainsString('error.message', $catchBody);
        }

        // P-10: el listener click de notaForAllButton se registra una sola vez fuera del listener input
        $this->assertMatchesRegularExpression(
            '/notaForAllInput\.addEventListener\(\s*[\'"]input[\'"]\s*,\s*\(\)\s*=>\s*\{([^}]*)\}\s*\)/s',
            $source
        );
        preg_match(
            '/notaForAllInput\.addEventListener\(\s*[\'"]input[\'"]\s*,\s*\(\)\s*=>\s*\{([^}]*)\}\s*\)/s',
            $source,
            $inputListenerMatch
        );
        $this->assertStringNotContainsString('addEventListener', $inputListenerMatch[1]);
        $this->assertSame(1, substr_count($source, "notaForAllButton.addEventListener('click', notasForAll)"));

        // P-10: rango 0.1–10 en notaForAll y envío con apply_to_all + valor_para_todos + ajax.reload
        $this->assertStringContainsString('La nota debe ser un número entre 0.1 y 10', $source);
        $this->assertStringNotContainsString('entre 1 y 10', $source);
        $this->assertStringNotContainsString('entre 0 y 10', $source);
        $this->assertStringContainsString('apply_to_all: true', $source);
        $this->assertStringContainsString('valor_para_todos: valorParaTodos', $source);
        $this->assertStringContainsString('table.ajax.reload(null, false)', $source);

        // P-08 / P-12: escucha sgn:cell-updated y preserva observaciones omitiendo clave si no aplica
        $this->assertStringContainsString('sgn:cell-updated', $source);
        $this->assertStringContainsString('cell.dataset.initialValue', $source);
        $this->assertStringContainsString('cell.dataset.initialObservacion', $source);
        $this->assertStringContainsString('if (entry.hasObservacion)', $source);
        $this->assertStringContainsString('function isUnmodifiedNonNaObservation(', $source);
        $this->assertStringContainsString('if (isUnmodifiedNonNaObservation(cell, rawText))', $source);
        $this->assertStringContainsString('invalidCells.delete(id);', $source);
        $this->assertStringContainsString('pendingChanges.delete(id);', $source);

        // El controlador NotasController::table() emite data-initial-value y data-initial-observacion
        $controllerSource = file_get_contents(app_path('Http/Controllers/NotasController.php'));
        $this->assertNotFalse($controllerSource);
        $this->assertStringContainsString('data-initial-value=', $controllerSource);
        $this->assertStringContainsString('data-initial-observacion=', $controllerSource);
    }

    public function test_notas_periodo_inicializa_fuera_de_domcontentloaded_y_no_bloquea_observacion_no_na_sin_modificar(): void
    {
        $source = file_get_contents(resource_path('views/livewire/pages/profesores/notas-periodo.blade.php'));
        $this->assertNotFalse($source);

        // Inicialización segura sin depender únicamente de DOMContentLoaded
        $this->assertStringContainsString('function initNotasPeriodo()', $source);
        $this->assertStringContainsString("if (document.readyState === 'loading')", $source);
        $this->assertStringContainsString("document.addEventListener('DOMContentLoaded', initNotasPeriodo, { once: true })", $source);
        $this->assertStringContainsString("document.addEventListener('livewire:navigated', initNotasPeriodo)", $source);
        $this->assertStringContainsString('tableEl.dataset.sgnDataTableInit', $source);
        $this->assertStringContainsString('saveButton.dataset.sgnSaveInit', $source);
        $this->assertStringContainsString('window.__sgnNotasPeriodoDocListeners', $source);
        $this->assertStringContainsString('window.Livewire && typeof window.Livewire.on', $source);

        // P-12: preservación de observaciones no-NA sin modificar y paridad con textContent
        $this->assertStringContainsString('function isUnmodifiedNonNaObservation(', $source);
        $this->assertStringContainsString('if (isUnmodifiedNonNaObservation(cell, textVal))', $source);
        $this->assertStringContainsString('cell.textContent', $source);
        $this->assertStringNotContainsString('cell.innerText', $source);
    }

    public function test_public_js_notas_tiene_null_safety_menu_contextual_personalizado_flechas_y_validacion_estricta(): void
    {
        $source = file_get_contents(public_path('js/notas.js'));
        $this->assertNotFalse($source);

        // P-07: null-safety de table y sin llamadas inseguras a this.addComments()
        $this->assertStringNotContainsString('this.addComments()', $source);
        $this->assertGreaterThanOrEqual(3, substr_count($source, 'if (!table) return;'));

        // Helper global window.SgnNotas con validación estricta 0.1–10 + NA y pegado masivo reutilizable
        $this->assertStringContainsString('window.SgnNotas =', $source);
        $this->assertStringContainsString('parseGradeValue', $source);
        $this->assertStringContainsString('validateGradeCell', $source);
        $this->assertStringContainsString('applyPastedTextToCell', $source);
        $this->assertStringContainsString('initNotasTable', $source);
        $this->assertStringContainsString('/^-?\\d+([.,]\\d+)?$/', $source);
        $this->assertStringContainsString('sgn:cell-updated', $source);
        $this->assertStringContainsString('livewire:navigated', $source);

        // P-23: menú contextual personalizado con Copiar, Pegar y Marcar como NA restringido a span.editable-cell
        $this->assertStringContainsString("closest('span.editable-cell')", $source);
        $this->assertStringContainsString("label: 'Copiar'", $source);
        $this->assertStringContainsString("label: 'Pegar'", $source);
        $this->assertStringContainsString("label: 'Marcar como NA'", $source);

        // P-24: conserva navegación con flechas en celdas de nota y no la captura en .comentario-periodo
        $this->assertStringContainsString('ArrowLeft', $source);
        $this->assertStringContainsString('ArrowUp', $source);
        $this->assertStringContainsString('ArrowRight', $source);
        $this->assertStringContainsString('ArrowDown', $source);
        $this->assertStringContainsString("cell.classList.contains('comentario-periodo')", $source);
    }
}
