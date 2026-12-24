# Flujo de trabajo: autor + revisor independiente (sgn2025)

Objetivo: implementar las mejoras del informe `escalabilidad-laravel.md` con cambios pequeños, cada uno revisado por un agente distinto al que lo escribió, sin agotar la cuota de Antigravity (Pro personal).

> [!CAUTION]
> El `.env` local apunta a una **copia de la base de datos real**. Nunca uses `RefreshDatabase`, `migrate:fresh` ni `db:wipe` contra esa conexión. Los tests deben usar una BD **separada** (ver Paso 0). Haz un `mysqldump` de la BD local antes de cualquier migración.

---

## 1. Reglas de ahorro de cuota

1. **Una tarea = una conversación nueva.** El contexto crece en cada turno; conversaciones cortas cuestan mucho menos.
2. **Una sesión por vez.** No lances varios agentes en paralelo ni workflows con fan-out (multiplican el consumo).
3. **Modelo ligero para lo mecánico** (quitar `dump`, mover rutas a POST): `flash`. **Modelo pro solo** para notas, scope global y revisiones de riesgo alto.
4. **Prompts acotados:** indica archivos exactos y qué NO tocar. No pidas "revisa todo el proyecto".
5. **El revisor recibe solo el diff** (`git diff main...rama`) y el objetivo, nunca el historial del autor.
6. Si llegas al límite, la tarea queda en su rama; retómala en la siguiente ventana. Por eso cada tarea debe ser autocontenida y con commit propio.
7. Usa `/compact` si una conversación se alarga; mejor aún, cierra y abre una nueva con el resumen de la tarea.

---

## 2. Ciclo de cada tarea

```
rama nueva → AUTOR implementa → tests/pint → commit
          → REVISOR (conversación nueva, solo diff) → informe
          → AUTOR corrige (máx. 2 rondas) → TÚ pruebas en local → merge
```

### Comandos base
```powershell
git switch main; git pull
git switch -c fase-a/<nombre-tarea>
# ... autor trabaja ...
php artisan test
vendor\bin\pint --test
git add -A; git commit -m "fase-a: <descripcion>"
git diff main...HEAD > docs\review\<nombre-tarea>.diff   # insumo del revisor
```

### Plantilla de prompt — AUTOR
```
Tarea: <descripcion exacta, 1-3 lineas>.
Alcance: SOLO estos archivos: <lista>. No modifiques nada más.
Criterio de terminado: <comportamiento esperado + tests que deben pasar>.
Restricciones: no cambies firmas públicas ni rutas existentes; no uses la BD local para tests destructivos.
Al terminar: lista los archivos tocados y cómo verificar manualmente.
```

### Plantilla de prompt — REVISOR (conversación nueva, solo lectura)
```
Eres revisor independiente. No implementes nada.
Objetivo del cambio: <1-2 lineas>.
Revisa únicamente el diff en docs/review/<tarea>.diff (puedes abrir los archivos citados para contexto).
Busca: regresiones funcionales, cambios de comportamiento no declarados, brechas de seguridad/autorización,
queries nuevas costosas, código fuera del alcance, tests ausentes.
Responde en formato: BLOQUEANTE / IMPORTANTE / MENOR, con archivo:línea y corrección sugerida.
Termina con veredicto: APROBADO o CAMBIOS REQUERIDOS.
```
Idealmente el revisor usa un modelo **distinto** al del autor.

---

## 3. Paso 0 — Preparación (una sola vez, ~2 sesiones cortas)

| # | Tarea | Modelo | Notas |
|---|-------|--------|-------|
| 0.1 | Crear BD `sgn_test` vacía y configurar `phpunit.xml` / `.env.testing` para usarla | flash | Verificar que `php artisan test` NO toca la BD real |
| 0.2 | `git status` limpio, rama base `main`, backup `mysqldump` local | manual | Tú |
| 0.3 | Tests de caracterización de `CalcularNotasService` y `NotaFinalService` (valores esperados tomados del comportamiento actual) | pro | Es la red de seguridad de la Fase B |
| 0.4 | Test básico de login (usuario con y sin rol) | flash | |

Haz 0.1 y 0.2 antes que nada. 0.3 puede dividirse en dos sesiones (una por servicio).

---

## 4. Fase A — Tareas pequeñas (una sesión de autor + una de revisor cada una)

| ID | Tarea | Archivos | Autor | Revisor | Riesgo |
|----|-------|----------|-------|---------|--------|
| A1 | Eliminar `dump()`/`dd()`/`echo` (reemplazar `dd($e)` por `report($e)`/manejo de error) | `CambiarGradoUsuarioService`, `Certificados`, `CompetenciasForm`, `UsersImportTeachers`, `RolesyPermisosService`, `Profesores/Notas` | flash | flash | Bajo |
| A2 | Retirar ruta `pruebaServicio` y la vista/ruta `prueba` si no se usan | `routes/web.php` | flash | flash | Bajo |
| A3 | `gestion-pagos/change-state` GET → POST (+ actualizar la vista que la llama) | `routes/web.php`, vista/JS asociado | flash | pro | Medio |
| A4 | Revisar middleware `auth` y `permission:` en rutas listadas (`edit-user`, `documentos/ver`, `usuarios/data`, `materias/data`, `competencias/data`, `informes/*`, `certificados/*`); validar `Auth::user()` null | `routes/web.php`, `MostrarContratosController` | pro | pro | Medio |
| A5 | `SetDatabaseConnection`: cachear existencia de esquema (TTL), reconectar solo si cambia la BD, sustituir `env()` por `config()` | `SetDatabaseConnection.php`, `CrearNuevoCiclo.php` | pro | pro | **Alto** |
| A6 | `LoginForm`: `roles->first()?->id`, quitar doble `Auth::login` | `LoginForm.php` | flash | pro | Medio |
| A7 | Quitar consulta a `information_schema.tables` en `getComments` | `boletinesController.php` | flash | flash | Bajo |
| A8 | `NotasPeriodo`: quitar doble `getData()` | `NotasPeriodo.php` | pro | pro | Medio |
| A9 | `Boletin`: sacar lógica pesada de `boot()` | `Boletin.php` | pro | pro | Medio |
| A10 | Cargas masivas (`whereIn` + `keyBy`) en `getNotasEstudiantes` y `Boletin::setNotas` | `notasActividadesController.php`, `Boletin.php` | pro | pro | Medio-Alto |

**Orden sugerido:** A1 → A2 → A7 → A6 → A3 → A4 → A5 → A8 → A9 → A10.
Máximo **2–3 tareas por día** para repartir la cuota. Las "Bajo" (A1, A2, A7) pueden hacerse juntas en un mismo día porque usan flash.

Tras A1–A7: **configuración de producción (manual, sin agente):** `APP_DEBUG=false`, `APP_ENV=production`, y recién entonces probar `config:cache` / `route:cache`.

---

## 5. Fase B — Una tarea por ventana de cuota (cada una con tests previos)

| ID | Tarea | Prerrequisito | Verificación específica |
|----|-------|---------------|-------------------------|
| B1 | `upsert()` + recálculo único por lote en guardado de notas | Tests 0.3 verdes | **Comparación viejo vs nuevo**: script que calcula notas con ambos caminos sobre la copia de datos y exige igualdad exacta (incluye redondeos) |
| B2 | Colas para imports/exports y `CrearNuevoCiclo` (`Process` con array de args, `MYSQL_PWD`) | A5 | Probar con `queue:work` local |
| B3 | Extraer `InformeNotasService`; quitar `new Controller()` en servicios/Livewire | A1 | Comparar salida de informes antes/después |
| B4 | Policies por módulo y reemplazo gradual de `DeleteController` | A4 | Un módulo por sesión |
| B5 | Scope `usuarioRetirado` → columna indexada | B1 | **Requiere migración: backup obligatorio**; auditar `withoutGlobalScope` |
| B6 | Storage abstraído para documentos | — | Mantener ruta `/documento/...` |

Cada tarea de B se divide en dos sesiones: (1) diseño + implementación, (2) revisión + correcciones.

> Fase C (Redis, S3, réplicas, Octane) queda **fuera de alcance** por ahora.

---

## 6. Registro de progreso

Copia esta tabla al final de cada jornada.

| Tarea | Rama | Autor/modelo | Revisor/modelo | Rondas | Veredicto | Mergeado |
|-------|------|--------------|----------------|--------|-----------|----------|
| 0.1   |      |              |                |        |           | ☐ |
| A1    |      |              |                |        |           | ☐ |

---

## 7. Criterios de "listo para merge"
- [ ] `php artisan test` verde (BD de pruebas, no la real).
- [ ] `pint --test` sin errores.
- [ ] Revisor emitió **APROBADO** (sin bloqueantes abiertos).
- [ ] Probado a mano en local el flujo afectado (login, guardar notas, boletín, etc.).
- [ ] Para cambios con migración: backup hecho y plan de reversión escrito.
- [ ] Antes del despliegue a producción: backup de BD de producción y despliegue fuera de horas de entrega de notas.
