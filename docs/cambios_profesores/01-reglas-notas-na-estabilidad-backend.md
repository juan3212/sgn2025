# Módulo 1 — Reglas de Calificación (`0.1`–`10`, `NA`), Estabilidad Backend y Filtros de Actividades

## 1. Metadatos
- **Módulo:** Módulo 1 (Plan de Acción — Rol Profesor)
- **Rama Git:** `fix/profesor-m1-reglas-notas-na` (ramificada desde `main`)
- **Fecha:** 2026-12-31
- **Mensaje de commit:** `fix(profesor): aplicar reglas de rango 0.1-10, invariante NA y estabilidad backend (M1)`
- **Fallas cerradas:** `P-05`, `P-06`, `P-09` (backend), `P-13`, `P-17`, `P-18`

---

## 2. Decisiones y Reglas de Negocio Aplicadas
1. **Rango numérico oficial (`0.1` a `10`):** Las notas numéricas válidas se restringen a `0.1`–`10` en backend (`NotasController::save()` y `notasActividadesController::saveNotasActividades()`), rechazando `0`, valores negativos y valores mayores a `10` con HTTP `422`.
2. **Semántica de `NA`:** `NA` es visual y no cuenta como nota en el denominador del promedio (ej. notas `10`, `9`, `5` y `NA` resultan en promedio `8.0`). En BD se normaliza a `observacion = 'NA'` y valor técnico `0`.
3. **Invariante por competencia (`P-18`):** Ningún estudiante puede quedar con todas sus notas de una competencia en `NA` (sin ninguna nota numérica con `observacion IS NULL`). Si un guardado intenta dejar ese estado, se lanza `ValidationException` con el mensaje exacto **`"El estudiante debe tener al menos una nota"`**, provocando rollback atómico de la transacción y respuesta HTTP `422`.
4. **Protección de validación de payloads:** `notasActividadesController::saveNotasActividades()` exige `'notas' => 'required|array|list|max:...'` y valida cada ítem de forma aislada con `Validator::make(['nota' => $nota], ...)` para evitar cualquier bypass mediante claves asociativas con puntos.

---

## 3. Resumen de Cambios por Archivo

### Código de Producción
- **`app/Http/Controllers/NotasController.php`** (`P-09`, `P-18`):
  - Valida rango numérico `0.1`–`10` para notas normales y normaliza `observacion` equivalente a `'NA'` (case-insensitive y trimmed) a `observacion = 'NA'` y `valor = 0`.
  - Preserva `observacion` existente en BD cuando la clave se omite; normaliza y persiste mediante `NotaFinalService::normalizeNotasBatch()` y `NotaFinalService::persistNotasBatch()`.
  - Captura `ValidationException` devolviendo HTTP `422` con `success: false` y el mensaje exacto de la excepción.
- **`app/Http/Controllers/notasActividadesController.php`** (`P-09`, `P-17`, `P-18`):
  - En `saveNotasActividades()`: exige `notas` como lista (`array|list|max:...`), valida cada elemento aisladamente (`nullable|numeric` solo cuando es `NA`; `required|numeric|between:0.1,10` en cualquier otro caso), mantiene preservación de `observacion` cuando se omite la clave, y captura `ValidationException` retornando HTTP `422`.
  - En `getNotasEstudiantes()`: calcula el promedio exclusivamente sobre notas presentes con `observacion === null` (ej. `10, 9, 5, NA => 8.0`), devuelve `'—'` cuando no existen notas numéricas válidas y asigna `''` en `'valor'` para actividades sin nota registrada.
- **`app/Services/NotaFinalService.php`** (`P-18`):
  - Define `ERROR_MIN_UNA_NOTA = 'El estudiante debe tener al menos una nota'` y el método `validateCompetenciaNotasInvariant()`, invocado dentro de la transacción en `updateNotasFinalesBatch()`.
  - Verifica por cada `(estudiante_id, materia_id, competencia_id)` afectada que no exista ninguna combinación con al menos una nota `NA` y cero notas numéricas (`observacion IS NULL`), lanzando `ValidationException` y revertiendo la transacción si se viola la invariante.
- **`app/Services/CalcularNotasService.php`** (`P-18`):
  - Agrega `->where('materia_has_competencia.materia_id', $materia)` en `calcularNotasCompetencia()` y `->whereColumn('materia_has_competencia.materia_id', 'actividades.materia_id')` en `calcularNotasCompetenciasBatch()` para eliminar el producto cartesiano cuando una competencia aplica a varias materias y mantener paridad exacta entre el cálculo individual y en lote.
- **`app/Services/MostrarNotasService.php`** (`P-05`, `P-06`):
  - `calcularPeriodo()` es ahora null-safe con fallback al último período ordenado por `fecha_fin DESC` (retornando `null` si no existen períodos).
  - `mostrarNotasMateria()` y `getEvaluationCompetencia()` retornan `0` si el período resuelto es `null`.
  - `mostrarNotasCompetencia()` valida `(float) $nota->porcentaje > 0` antes de dividir, previniendo `DivisionByZeroError`.
- **`app/Livewire/Pages/Profesores/MateriasCompetencias.php`** (`P-05`):
  - En `getData()`, evita error 500 cuando `currentPeriod()` retorna `null` usando `$periodoSelected?->id ?? $periodos->last()?->id`.
- **`app/Livewire/Pages/Profesores/NotasPeriodo.php`** (`P-06`):
  - En `getMateriaInfo()`, responde con `abort(404, 'Materia no encontrada')` cuando la materia no existe.
- **`app/Http/Controllers/ActividadesController.php`** (`P-13`):
  - En `data()`, agrega `->where('periodo_id', $periodo)` para evitar mezclar actividades de distintos períodos.

### Pruebas Automatizadas (Creadas y Actualizadas)
- **`tests/Unit/Services/ProfesorModulo1EstabilidadTest.php`** *(nuevo)*:
  - Verifica que `MostrarNotasService` no lance error 500 con `porcentaje = 0` ni sin período activo (`P-05`, `P-06`).
  - Verifica que `MateriasCompetencias` use fallback sin error 500 cuando no hay período activo (`P-05`).
  - Verifica que `ActividadesController::data()` filtre estrictamente por `periodo_id` (`P-13`).
- **`tests/Unit/Services/GuardarNotasBatchTest.php`** *(actualizado)*:
  - Cobertura de rango numérico `0.1`–`10` (rechaza `0`, `-1`, `10.1`; acepta `0.1`, `10` y `NA` con `valor: 0`, `''` o `null`) en ambos controladores (`P-09`).
  - Cobertura de invariante `P-18`: lote nuevo 100% `NA`, actualización de última nota numérica a `NA`, combinación `Excusa` + `NA` sin notas numéricas -> HTTP `422` con mensaje `"El estudiante debe tener al menos una nota"` y rollback completo.
  - Test de regresión de seguridad contra bypass de validación usando claves asociativas con puntos (`'a.b'`).
  - Verificación de promedio visual `[10, 9, 5, NA] => 8.0` y vacías en `notasActividadesController::getNotasEstudiantes()` (`P-17`).
- **`tests/Unit/Services/CalcularNotasServiceTest.php`** *(actualizado)*:
  - Test explícito de promedio `[10, 9, 5, NA] => 8.0` ignorando `NA` en el denominador y verificación actualizada del filtro por `materia_id` en el pivote `materia_has_competencia`.
- **`tests/Unit/Livewire/NotasPeriodoTest.php`** *(actualizado)*:
  - Test de respuesta `404` cuando la materia no existe (`P-06`).
- **`tests/Unit/CargasMasivasNotasBoletinTest.php`** *(actualizado)*:
  - Aserciones de `getNotasEstudiantes()` alineadas al contrato `P-17` (exclusión de observaciones y vacías del promedio, `'—'` sin notas numéricas válidas y `''` para actividades sin nota).

---

## 4. Pruebas Ejecutadas y Resultados

### Suite completa del proyecto (Implementador)
```powershell
php artisan test
```
- **Resultado:** `Tests: 226 passed (2230 assertions)` — `Duration: 78.42s` (0 fallos).

### Verificación final del Agente Revisor
```powershell
php artisan test tests/Unit/CargasMasivasNotasBoletinTest.php tests/Unit/Services/GuardarNotasBatchTest.php tests/Unit/Services/CalcularNotasServiceTest.php tests/Unit/Services/ProfesorModulo1EstabilidadTest.php tests/Unit/Livewire/NotasPeriodoTest.php tests/Unit/Services/NotaFinalServiceTest.php tests/Unit/Services/CambiarGradoUsuarioServiceTest.php
```
- **Resultado:** `Tests: 59 passed (438 assertions)` — `Duration: 7.62s` (0 fallos).

---

## 5. Dictamen del Agente Revisor
- **Primera auditoría:** `CAMBIOS REQUERIDOS` (detectó posible bypass con claves asociativas con puntos en `saveNotasActividades()` y 2 aserciones desactualizadas en `CargasMasivasNotasBoletinTest.php`).
- **Segunda auditoría (final):** **`VEREDICTO: APROBADO`** — Todos los hallazgos corregidos, pruebas en verde y cero cambios fuera del alcance del Módulo 1.
