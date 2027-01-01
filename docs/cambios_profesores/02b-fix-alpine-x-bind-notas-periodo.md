# Módulo 2 (Fix) — Corrección de `SyntaxError` de Alpine.js en `notas-periodo.blade.php`

## 1. Metadatos
- **Módulo:** Módulo 2 — Corrección post-prueba en navegador (Plan de Acción — Rol Profesor)
- **Rama Git:** `fix/profesor-m2-planillas-guardado`
- **Fecha:** 2026-12-31
- **Mensaje de commit:** `fix(profesor): reemplazar x-bind:disabled vacio por @disabled en notas-periodo`
- **Falla relacionada:** `P-01` (regresión de Alpine.js detectada al integrar los botones dentro de `x-data`)

---

## 2. Causa Raíz
Al mover los botones de acciones (*Agregar Competencia*, *Agregar Actividad*, *Exportar a Excel* y *Guardar Notas*) dentro del contenedor `<div x-data="{ open: false, competenciaForm: false }">` en `notas-periodo.blade.php`, Alpine.js pasó a evaluar las directivas preexistentes:
- `x-bind:disabled="{{ $competencias->isEmpty() }}"`
- `x-bind:disabled="{{ $actividades->isEmpty() }}"`
- `x-bind:disabled="{{ $actividades->isEmpty() }}"`

Cuando `$competencias->isEmpty()` o `$actividades->isEmpty()` era `false`, PHP renderizaba una cadena vacía (`x-bind:disabled=""`), causando que Alpine compilara `with (scope) { __self.result =  }` y lanzara `Uncaught SyntaxError: expected expression, got '}'` en `livewire.js` durante `initTree`.

---

## 3. Resumen de Cambios por Archivo
- **`resources/views/livewire/pages/profesores/notas-periodo.blade.php`**:
  - Reemplazado `x-bind:disabled="{{ $competencias->isEmpty() }}"` por `@disabled($competencias->isEmpty())` en el botón *Agregar Actividad*.
  - Reemplazados ambos `x-bind:disabled="{{ $actividades->isEmpty() }}"` por `@disabled($actividades->isEmpty())` en los botones *Exportar a Excel* y *Guardar Notas*.
  - Verificado que no quedan otras directivas `x-bind:*` con expresiones vacías o booleanos PHP sin serializar.
- **`tests/Unit/Livewire/NotasPeriodoTest.php`**:
  - Agregado el test `notas-periodo no emite x-bind vacio y aplica disabled correctamente con y sin competencias o actividades`, validando mediante `DOMDocument`/`DOMXPath` y regex los 3 estados posibles (con competencias y actividades, sin competencias ni actividades, y con competencias sin actividades).

---

## 4. Pruebas Ejecutadas y Resultados
```powershell
php artisan test tests/Unit/Livewire/NotasPeriodoTest.php tests/Unit/Views/ProfesorModulo2PlanillasTest.php
```
- **Implementador:** `Tests: 11 passed (173 assertions)` — `Duration: 2.05s`.
- **Revisor:** `Tests: 11 passed (173 assertions)` — `Duration: 1.47s` (0 fallos, 0 regresiones).

---

## 5. Dictamen del Agente Revisor
- **`VEREDICTO: APROBADO`** — Directivas Alpine limpias, 3 escenarios cubiertos con pruebas automatizadas y alcance acotado únicamente a los 2 archivos esperados.
