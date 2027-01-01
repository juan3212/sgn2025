# Módulo 2 (Fix) — Corrección de `<div>` sin cerrar en `competencias-form.blade.php`

## 1. Metadatos
- **Módulo:** Módulo 2 — Corrección post-prueba en navegador (Plan de Acción — Rol Profesor)
- **Rama Git:** `fix/profesor-m2-planillas-guardado`
- **Fecha:** 2026-12-31
- **Mensaje de commit:** `fix(profesor): eliminar div duplicado sin cerrar en competencias-form`
- **Fallas relacionadas:** `P-01`, `P-35` (parcial — `competencias-form.blade.php`)

---

## 2. Causa Raíz
En `resources/views/livewire/forms/competencias-form.blade.php` (líneas 79–80) existía una etiqueta `<div class="space-y-4">` duplicada sin cierre (`14` `<div` abiertos vs `13` `</div>` cerrados).

Al renderizarse `<livewire:forms.competencias-form>` dentro del modal `<div x-show="competenciaForm" x-cloak style="display: none;">` en `notas-periodo.blade.php`, esa etiqueta abierta consumía el `</div>` de cierre del modal oculto, haciendo que el parser HTML del navegador incluyera la tabla de competencias, la barra de botones y toda la tabla `#notasPeriodo` dentro del contenedor con `style="display: none;"`, dejando `/calificaciones/{materia}/{periodo}` completamente en blanco.

---

## 3. Resumen de Cambios por Archivo
- **`resources/views/livewire/forms/competencias-form.blade.php`**:
  - Eliminada la apertura duplicada `<div class="space-y-4">`, restaurando el balance exacto (`13` `<div` / `13` `</div>`).
- **`tests/Unit/Livewire/NotasPeriodoTest.php`**:
  - Agregado el test `notas-periodo renderizado completo mantiene balance exacto de divs y mantiene visibles botones y tabla fuera de modales ocultos`, validando balance exacto de `<div>`/`</div>` sobre el HTML renderizado completo (incluyendo subcomponentes Livewire) y verificando mediante `DOMDocument`/`DOMXPath` que los botones (*Agregar Competencia*, *Agregar Actividad*, *Guardar Notas*) y la tabla `#notasPeriodo` no tienen ancestros con `x-show` ni `display: none`.

---

## 4. Pruebas Ejecutadas y Resultados
```powershell
php artisan test tests/Unit/Livewire/NotasPeriodoTest.php tests/Unit/Views/ProfesorModulo2PlanillasTest.php
```
- **Implementador:** `Tests: 12 passed (183 assertions)` — `Duration: 1.88s`.
- **Revisor:** `Tests: 12 passed (183 assertions)` — `Duration: 1.65s` (0 fallos, 0 regresiones).

---

## 5. Dictamen del Agente Revisor
- **`VEREDICTO: APROBADO`** — Balance HTML confirmado en ambos formularios embebidos (`13/13` en `competencias-form` y `13/13` en `actividades-form`), test estructural en verde y alcance limpio.
