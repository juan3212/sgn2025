# Módulo 3 — Autorización de Planillas, Exclusión de Retirados y Comentarios Configurables

## 1. Metadatos
- **Módulo:** Módulo 3 (Plan de Acción — Rol Profesor)
- **Rama Git:** `fix/profesor-m3-autorizacion-retirados` (basada en `main` `a26725a`)
- **Fecha:** 2026-12-31
- **Mensaje de commit:** `fix(profesor): reforzar autorizacion, excluir retirados y desacoplar comentarios (M3)`
- **Fallas cerradas:** `P-14`, `P-15`, `P-37`

---

## 2. Decisiones y Reglas de Seguridad / Negocio Aplicadas
1. **Autorización de titularidad en lecturas, planillas y exportaciones (`P-14`):** Todos los endpoints de lectura y calificación docente (`NotasController::render/table`, `notasActividadesController::render`, `NotasPeriodo` / `/calificaciones`, `NotasEstudiantes::dataOfEstudiante` y `ComentariosController::saveComentarios`) validan que el usuario autenticado sea administrador (`MateriaPolicy::isAdminUser`) o titular de la materia correspondiente (`profesor_id`), respondiendo `403` ante intentos ajenos y `404`/`422` ante recursos o parámetros inválidos.
2. **Exclusión de estudiantes retirados y no-estudiantes (`P-15`):** Tanto `NotasEstudiantes::getEstudiantes()` como `ComentariosController::saveComentarios()` parten de `Usuario::query()` (aplicando el global scope `usuarioRetirado`) y filtran explícitamente el rol `estudiante`, evitando fugas de retirados o de docentes/admins con fila en `usuario_grado`.
3. **Desacoplamiento de `'SCHOOL BEHAVIOR'` (`P-37`):** Se centraliza la lista de nombres de materias de comportamiento/comentarios en `config/academic.php` (`ACADEMIC_BEHAVIOR_SUBJECTS`, por defecto `'SCHOOL BEHAVIOR'`), reutilizada de forma uniforme y case-insensitive (`mb_strtoupper`) en `NotasPeriodo`, `notas-periodo.blade.php`, `PlanillaNotasPeriodoExport` y `ComentariosController`.
4. **Limpieza de comentarios y protección contra HTTP `500`:** `ComentariosController::saveComentarios()` devuelve HTTP `422` en errores de validación o `periodo_id`/`estudiante_id` inexistentes, permite eliminar un comentario enviándolo vacío (`""` o `null`), y ejecuta las escrituras dentro de `DB::transaction()`.
5. **Endurecimiento Livewire:** `$periodo_id` y `$materia_id` en `NotasPeriodo` quedan marcados con `#[Locked]` y los métodos internos (`getData`, `getCompetencias`, `getEstudiantes`, `getActividades`) pasan a `protected`.

---

## 3. Resumen de Cambios por Archivo

### Archivos Creados
- **`config/academic.php`** (`P-37`): define `behavior_subject_names` configurable vía `ACADEMIC_BEHAVIOR_SUBJECTS` (por defecto `['SCHOOL BEHAVIOR']`).
- **`tests/Feature/ProfesorModulo3AutorizacionTest.php`**: suite Feature/Unit completa cubriendo `P-14`, `P-15` y `P-37` (autorización `200`/`403`/`404`/`422`, exclusión de retirados y no-estudiantes, comentarios atómicos, limpieza de comentarios, `periodo_id`/`estudiante_id` inexistentes sin `500`, y cambio dinámico de `config('academic.behavior_subject_names')`).

### Archivos Modificados
- **`app/Http/Controllers/NotasController.php`** (`P-14`):
  - Añade `authorizeActividadAccess(int $actividadId)` (verifica autenticación `401`, existencia `404` y admin o titularidad del profesor `403`), aplicada en `render()` y `table()` sin duplicar consultas.
- **`app/Http/Controllers/notasActividadesController.php`** (`P-14`):
  - Autoriza titularidad o rol admin en `render()` (`401`/`403`/`404`) y agrega guarda temprana en `getNotasEstudiantes()` cuando no hay actividades o curso resuelto.
- **`app/Livewire/Pages/Profesores/NotasPeriodo.php`** (`P-14`, `P-37`):
  - Incluye `materias.profesor_id` en `getMateriaInfo()` y autoriza titularidad/admin sin agregar consultas extra (`base_materia` y `notas_finales_materias` permanecen en 1 query).
  - Reemplaza `role_id = 2` por `where('name', 'estudiante')` en `getEstudiantes()`.
  - Agrega `#[Locked]` a `$periodo_id` y `$materia_id`, cambia helpers internos a `protected`, e incorpora `esMateriaComentarios()`, `behaviorSubjectNamesNormalized()` y `esNombreMateriaComentarios()`.
- **`app/Exports/PlanillaNotasPeriodoExport.php`** (`P-37`):
  - Reemplaza el literal `'SCHOOL BEHAVIOR'` por `NotasPeriodo::esNombreMateriaComentarios($this->nombre_materia)`.
- **`app/Http/Controllers/profesores/NotasEstudiantes.php`** (`P-14`, `P-15`):
  - Valida parámetros (`422`), existencia de materia (`404`) y titularidad/admin (`403`) en `dataOfEstudiante()`.
  - Reescribe `getEstudiantes()` partiendo de `Usuario::query()` (global scope `usuarioRetirado`), filtrando rol `estudiante`, con `distinct()` y orden por `apellido, nombre`.
- **`app/Http/Controllers/Notas/ComentariosController.php`** (`P-14`, `P-15`, `P-37`):
  - Valida `comentarios` como `required|array|list|max:200` con `comentario` `nullable|string|max:500` devolviendo HTTP `422`.
  - Valida en lote (`whereIn`) existencia de `periodo_id` (`422`) y `estudiante_id` (admin `422`, profesor `403`), evitando HTTP `500` por FK.
  - Para profesores no-admin verifica atómicamente titularidad de materia configurada en `behavior_subject_names` sobre el curso de cada estudiante activo con rol `estudiante` (`403` si falla alguno).
  - Permite limpiar/eliminar comentarios vacíos dentro de `DB::transaction()`.
- **`resources/views/livewire/pages/profesores/notas-periodo.blade.php`** (`P-14`, `P-37`):
  - Reemplaza ambas comparaciones literales `'SCHOOL BEHAVIOR'` por `@if($this->esMateriaComentarios())`.
  - Permite enviar comentarios vaciados en `collectComentarios()` cuando existía un comentario previo (`initialComment !== ''`).
- **`routes/web.php`** (`P-14`):
  - Agrega `->whereNumber(...)` a `calificaciones`, `notas.data` y `notas-actividades`, y alinea el middleware de `POST notas/saveComentarios` a `role_or_permission:administrador|administrar notas`.
- **`tests/Unit/Livewire/NotasPeriodoTest.php`**:
  - Añade cobertura para autorización `403` de otro profesor, cambio dinámico de `config('academic.behavior_subject_names')` en vista y `exportarPlanilla()` (`Excel::fake()`), y bloqueo de `#[Locked]` / métodos `protected`.

---

## 4. Pruebas Ejecutadas y Resultados

### Validación sintáctica JS (`notas-periodo.blade.php`)
- `node --input-type=module --check` -> **EXIT=0**.

### Suite específica del Módulo 3 y regresiones relacionadas (Revisor final)
```powershell
php artisan test tests/Feature/ProfesorModulo3AutorizacionTest.php tests/Unit/Livewire/NotasPeriodoTest.php tests/Feature/RutasProtegidasTest.php tests/Unit/Models/UsuarioRetiradoScopeTest.php tests/Unit/Services/GuardarNotasBatchTest.php tests/Unit/Views/ProfesorModulo2PlanillasTest.php tests/Unit/Policies/MateriaPolicyTest.php
```
- **Resultado:** `Tests: 102 passed (915 assertions)` — `Duration: 34.15s` (0 fallos).
- *(Complementado con la ejecución previa de la suite completa `php artisan test`: `242 passed (2524 assertions)` en `82.53s`, 0 fallos).*

---

## 5. Dictamen del Agente Revisor
- **Primera auditoría:** `CAMBIOS REQUERIDOS` (detectó `'SCHOOL BEHAVIOR'` pendiente en `PlanillaNotasPeriodoExport.php`, rol `estudiante` y validación en lote de existencia de `periodo_id`/`estudiante_id` en `ComentariosController.php`, endurecimiento `#[Locked]` en `NotasPeriodo.php` y reposicionamiento de rama sobre `main` actualizado).
- **Segunda auditoría (final):** **`VEREDICTO: APROBADO`** — Todos los hallazgos resueltos, rama `fix/profesor-m3-autorizacion-retirados` verificada sobre `main` (`a26725a`), 102/102 pruebas en verde y cero regresiones.
