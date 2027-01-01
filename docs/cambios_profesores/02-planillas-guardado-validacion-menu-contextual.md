# Módulo 2 — Planillas de Calificación, Guardado Seguro, Validación `0.1`–`10`/`NA` y Menú Contextual

## 1. Metadatos
- **Módulo:** Módulo 2 (Plan de Acción — Rol Profesor)
- **Rama Git:** `fix/profesor-m2-planillas-guardado` (ramificada desde `fix/profesor-m1-reglas-notas-na`)
- **Fecha:** 2026-12-31
- **Mensaje de commit:** `fix(profesor): corregir planillas, guardado, pegado Excel y menu contextual (M2)`
- **Fallas cerradas:** `P-01`, `P-02`, `P-03`, `P-04`, `P-07`, `P-08`, `P-09` (frontend), `P-10`, `P-11`, `P-12`, `P-23`, `P-24` *(conservado por diseño)*

---

## 2. Decisiones y Reglas de Negocio Aplicadas
1. **Rango numérico oficial (`0.1` a `10`) y `NA` visual:** Helper compartido `window.SgnNotas` con parseo numérico estricto (`/^-?\d+([.,]\d+)?$/`) que acepta vacío, `NA` (cuando `allowNA: true`) o número entre `0.1` y `10`, rechazando `0`, negativos, `> 10` y texto inválido.
2. **Validación preventiva de invariante `P-18`:** En `notas-periodo.blade.php` (agrupado por `(estudiante_id, competencia_id)`) y `notasActividades.blade.php` (por `estudiante_id`), el frontend alerta con `"El estudiante debe tener al menos una nota"` si una competencia quedaría solo con `NA` sin ninguna nota numérica válida, manteniendo además la autoridad del backend (`422`).
3. **Menú contextual personalizado (`P-23`):** Al hacer clic derecho sobre `span.editable-cell` se abre un menú flotante propio con **Copiar**, **Pegar** y **Marcar como NA** (disparando validación al asignar `NA`), preservando el menú nativo del navegador en `.comentario-periodo` y fuera de celdas de notas.
4. **Flechas entre casillas (`P-24`):** Se mantiene intacta la navegación casilla a casilla con las flechas (`ArrowLeft`, `ArrowUp`, `ArrowRight`, `ArrowDown`) en `.editable-cell`; solo se excluye `.comentario-periodo` para permitir editar texto libre.
5. **Preservación de observaciones (`P-12`):** Dirty tracking por celda enviando únicamente celdas modificadas; celdas no modificadas con observaciones preexistentes distintas de `'NA'` (ej. `'Excusa'`) no bloquean el guardado del grupo ni sobrescriben la observación en BD.

---

## 3. Resumen de Cambios por Archivo

### Código de Producción
- **`public/js/notas.js`** (`P-07`, `P-08`, `P-09`, `P-23`, `P-24`):
  - Expone `window.SgnNotas` con `parseGradeValue()`, `validateGradeCell()`, `applyPastedTextToCell()` e `initNotasTable()` idempotente (registrado en `DOMContentLoaded` y `livewire:navigated` con guard `table.dataset.sgnNotasInit`).
  - Añade null-checks (`if (!table) return;`) en `moveToCell()`, `handlePaste()` e `initContextMenu()`, eliminando `this.addComments()`.
  - En pegado desde Excel (`applyPastedTextToCell`), despacha síncronamente `sgn:cell-updated` e `input` por cada celda pegada para validar inmediatamente todas las celdas sin perder errores intermedios.
  - Mantiene intactas las flechas entre celdas en `.editable-cell` (excluyendo `.comentario-periodo`).
  - Implementa menú contextual personalizado `#sgn-notas-context-menu` restringido a `span.editable-cell` con **Copiar**, **Pegar** y **Marcar como NA**, posicionado dentro del viewport y con cierre ante clic fuera, `Escape`, scroll o resize.
- **`resources/views/livewire/pages/profesores/notas-periodo.blade.php`** (`P-01`, `P-04`, `P-08`, `P-09`, `P-12`):
  - Envuelve modales (`x-cloak style="display: none;"`) y botones (*Agregar Competencia*, *Agregar Actividad*) dentro del mismo `x-data="{ open: false, competenciaForm: false }"` y elimina el atributo `wire:key="actividad-form"` duplicado.
  - Extrae inicialización segura `initNotasPeriodo()` ejecutada inmediatamente cuando `document.readyState !== 'loading'` (o en `DOMContentLoaded`), más `livewire:navigated` y protección de `window.Livewire.on('actividad-competencia-guardada', ...)`.
  - Coordina `saveNotas()` y `saveComentarios()` con `async/await` y `try/catch` (permite guardar solo comentarios, solo notas o ambos; muestra `data.message` exacto ante HTTP `422` y solo recarga si todas las peticiones tienen éxito).
  - Añade `data-competencia_id`, `data-initial-value`, `data-initial-observacion` y `data-initial-comment` para dirty tracking, validación preventiva `P-18`, preservación de observaciones no-`NA` sin modificar (`isUnmodifiedNonNaObservation`) y uso uniforme de `textContent`.
- **`resources/views/notasActividades.blade.php`** (`P-02`, `P-03`, `P-08`, `P-09`, `P-11`, `P-12`):
  - Elimina `location.reload()` del bloque `finally` (solo recarga dentro de `if (response.ok && data.success)`).
  - Corrige `ReferenceError: data is not defined` en `catch (error)` y parsea JSON ante respuestas `!response.ok` (`422`/`403`/`500`).
  - Muestra/oculta correctamente `#messageContent` alternando la clase `hidden`, valida síncronamente pegados masivos, aplica validación preventiva `P-18`, dirty tracking con `isUnmodifiedNonNaObservation` y uso uniforme de `textContent`.
- **`resources/views/notas.blade.php`** (`P-03`, `P-08`, `P-09`, `P-10`, `P-11`, `P-12`):
  - Corrige `data.message` en `catch (error)` y parsea JSON en errores HTTP.
  - Registra `notaForAllButton.addEventListener('click', notasForAll)` una sola vez fuera del evento `input`, valida rango estricto `0.1`–`10` (sin `NA`), y envía `apply_to_all: true` + `valor_para_todos` recargando DataTables con `table.ajax.reload(null, false)`.
  - Implementa dirty tracking persistente entre páginas de DataTables (`pendingChanges`, `invalidCells`), validación síncrona de pegado, visibilidad de `#messageContent` y preservación de observaciones no-`NA` sin modificar.
- **`app/Http/Controllers/NotasController.php`** (`P-10`, `P-12`):
  - En `table()` y `getStudents()`: selecciona también `notas.observacion` y expone `data-initial-value` y `data-initial-observacion` en `.editable-cell`.
  - En `save()`: agrega soporte para `apply_to_all: true` + `valor_para_todos` (`numeric|between:0.1,10`), autorizando vía `NotaFinalService::authorizeNotasPayload()`, aplicando la nota a **todos los estudiantes activos** del curso (superando la paginación de 30 filas y excluyendo retirados por global scope), limpiando `'NA'` previo y preservando otras observaciones.

### Pruebas Automatizadas (Creadas y Actualizadas)
- **`tests/Unit/Views/ProfesorModulo2PlanillasTest.php`** *(nuevo)*:
  - Verifica correcciones de `notasActividades.blade.php`, `notas.blade.php`, `notas-periodo.blade.php` (incluyendo `initNotasPeriodo`, `readyState`, `livewire:navigated`, `textContent` e `isUnmodifiedNonNaObservation`) y `public/js/notas.js` (null-safety, menú contextual Copiar/Pegar/NA, flechas conservadas y validación estricta).
- **`tests/Unit/Services/GuardarNotasBatchTest.php`** *(actualizado)*:
  - Agrega cobertura para `NotasController::save()` con `apply_to_all: true` (aplicación a todos los activos, exclusión de retirados, validación `0.1`–`10`, autorización `403`, y grupo sin estudiantes activos -> HTTP `200`, `count: 0`).
- **`tests/Unit/Livewire/NotasPeriodoTest.php`** *(actualizado)*:
  - Verifica el scope `x-data` envolviendo modales y botones (`P-01`), ausencia de `wire:key` duplicado, atributos `data-competencia_id` / `data-initial-value`, coordinación `async/await` de comentarios y registro seguro de inicialización.

---

## 4. Pruebas Ejecutadas y Resultados

### Validación de sintaxis y runtime JS (Node)
- `node --check public/js/notas.js` -> **exit 0**
- `node --input-type=module --check` sobre los bloques `<script type="module">` de `notas-periodo.blade.php`, `notasActividades.blade.php` y `notas.blade.php` -> **exit 0** en las 3 vistas.
- Verificación de 22 casos de `validateGradeCell` en Node -> **22/22 OK**.

### Pruebas PHPUnit / Pest
```powershell
php artisan test tests/Unit/Services/GuardarNotasBatchTest.php tests/Unit/Livewire/NotasPeriodoTest.php tests/Unit/Views/ProfesorModulo2PlanillasTest.php tests/Unit/CargasMasivasNotasBoletinTest.php tests/Unit/Services/ProfesorModulo1EstabilidadTest.php
```
- **Resultado (Implementador):** `Tests: 39 passed (486 assertions)` — `Duration: 6.17s`.

```powershell
php artisan test tests/Unit/Views/ProfesorModulo2PlanillasTest.php tests/Unit/Livewire/NotasPeriodoTest.php tests/Unit/Services/GuardarNotasBatchTest.php
```
- **Resultado (Revisor final):** `Tests: 30 passed (406 assertions)` — `Duration: 3.74s` *(complementado con suite completa `231 passed, 2361 assertions`, 0 fallos)*.

---

## 5. Dictamen del Agente Revisor
- **Primera auditoría:** `CAMBIOS REQUERIDOS` (detectó inicialización atrapada solo en `DOMContentLoaded` en `notas-periodo.blade.php` y bloqueo de guardado cuando existía una celda no modificada con observación preexistente no-`NA`).
- **Segunda auditoría (final):** **`VEREDICTO: APROBADO`** — Todos los defectos resueltos, verificación JS y PHP en verde, sin regresiones ni archivos fuera de alcance.
