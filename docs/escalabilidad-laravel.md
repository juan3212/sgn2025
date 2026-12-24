# Auditoría de Escalabilidad y Arquitectura — `sgn2025` (Laravel 11 / Livewire 3)

> **Alcance:** Auditoría estrictamente de solo lectura sobre el monolito Laravel (`app/`, `bootstrap/`, `config/`, `database/migrations/`, `routes/`). Se excluyeron `vendor/`, `node_modules/`, `public/build/`, `public/hot/`, `bootstrap/cache/`, `storage/framework/*`, `storage/logs/` y archivos `.sql`.

---

## 1. Resumen Ejecutivo y Madurez del Monolito

**Stack identificado:** PHP `^8.2` (plataforma `8.3.36`), Laravel `^11.31`, Livewire `^3.4` + Volt `^1.0`, `spatie/laravel-permission` `^6.15`, `maatwebsite/excel` `^3.1`, `yajra/laravel-datatables-*` `^11.x`, Tailwind CSS `^3.1` + Vite `^6.0`.

**Veredicto de madurez:** **Nivel 2 / 5 (Monolito funcional en crecimiento, con deuda arquitectónica y de rendimiento crítica antes de escalar).**

El sistema resuelve flujos reales de gestión escolar (notas por competencias/actividades, boletines, matrículas multi-sección, pagos, informes, facturación electrónica, rotación de ciclos anuales mediante base de datos por año `sgnYYYY`), y ya incorpora aciertos puntuales como índices `UNIQUE` compuestos en las tablas de notas (`database/migrations/2025_11_14_145427_add_unique_constraints_to_notas_tables.php`, `database/migrations/2025_11_20_140847_add_unique_constraints_to_notas_materias_table.php`), sanitización de path traversal y verificación de parentesco en `app/Http/Controllers/archivos/MostrarArchivosController.php`, e intentos de optimizar `informesController::generarInforme()` reduciéndolo a ~5 consultas con agrupamiento en memoria.

Sin embargo, existen **cuellos de botella estructurales** que degradan seriamente la concurrencia y bloquean la escala horizontal:

1. **Reconectar MySQL y consultar `INFORMATION_SCHEMA` en cada request web** (`app/Http/Middleware/SetDatabaseConnection.php`).
2. **Ausencia total de colas asíncronas (`app/Jobs` no existe, cero usos de `ShouldQueue`)** y **ausencia total de caché (`Cache::` = 0 usos en `app/`)**.
3. **Tormentas de consultas N+1 y recálculos fila a fila dentro de transacciones** en guardado de notas (`notasActividadesController.php`, `NotasController.php`, `NotaFinalService.php`) y en carga de boletines (`Livewire/Pages/Estudiantes/Boletin.php`).
4. **Uso síncrono de `mysqldump`, importaciones/exportaciones Excel pesadas y `Hash::make()` masivos** dentro del ciclo HTTP.
5. **Control de autorización inconsistente:** no existe `app/Policies/`, varias rutas de datos/acciones carecen de middleware de permisos (`routes/web.php`) y hay endpoints de prueba o mutación por `GET`.

---

## 2. Mapa de Módulos, Acoplamientos Críticos y Dependencias entre Capas

### 2.1 Dominios / Módulos detectados

| Módulo | Controladores / Comandos | Livewire / Forms | Servicios / Imports / Exports | Modelos principales |
| :--- | :--- | :--- | :--- | :--- |
| **Académico y Notas** | `NotasController`, `notasActividadesController`, `ActividadesController`, `CompetenciasController`, `CompetenciasServiceController`, `MateriasController`, `MateriasCompetenciasController`, `PeriodosController`, `Notas/ComentariosController`, `profesores/NotasEstudiantes` | `Pages/Profesores/{Notas,NotasPeriodo,Competencias,MateriasCompetencias,BuscarBoletin}`, `Pages/Edit/Competencias`, `Components/GraficoNotas`, `Forms/{Actividades,Competencias,Materias,Periodos}Form` | `CalcularNotasService`, `NotaFinalService`, `MostrarNotasService`, `CambiarCompetenciaPorcentajeService`, `CheckIsEvaluationService`, `getPeriodoService`, `PlanillaNotasPeriodoExport` | `Materia`, `BaseMateria`, `Grado`, `Grupo`, `Periodo`, `Competencia`, `MateriaHasCompetencia`, `Actividad`, `Nota`, `NotaFinalCompetencia`, `NotaFinalMateria`, `NotaRecuperacion`, `TipoNota`, `ComentarioEstudiantePeriodo` |
| **Boletines y Certificados** | `estudiantes/boletinesController`, `administrador/certificadosController` | `Pages/Estudiantes/Boletin`, `Pages/Administrador/Certificados` | `getUserDataService`, `MostrarNotasService` | `NotaFinalMateria`, `NotaFinalCompetencia`, `NotaRecuperacion`, `ComentarioEstudiantePeriodo` |
| **Matrículas y Contratos** | `Matriculas/MostrarContratosController`, `archivos/MostrarArchivosController` | `Matriculas/{FormularioMatricula,FormularioEstudiante,FormularioAcudiente}`, `Matriculas/Components/{InfoBasicaUsuario,InfoContacto,InfoMedica,ListaServicios,Ubicacion,UploadDocument}`, `Forms/AcudienteForm` | `MatriculaValidationService` | `MatriculaCompletadaInfo`, `UsuarioFacturacion`, `UsuarioHasChild`, `UsuarioArchivo`, `UsuarioInformacion`, `UsuarioContacto`, `UsuarioInfoMedica`, `UsuarioEstadoLaboral`, `UsuarioInfoDocumento`, `ServicioAdicional`, `UsuarioHasServicio`, `UsuarioValorMatriculaPension` |
| **Usuarios, Roles y Acceso** | `UsuariosController`, `administrador/RolesyPermisosController`, `Auth/VerifyEmailController`, `DeleteController` | `Forms/{LoginForm,UsuarioForm}`, `Forms/Administrador/{RolesForm,PermisosForm}`, `Components/SelectUsers`, `Actions/Logout` | `RolesyPermisosService`, `CheckRoleRestrictionService`, `CambiarGradoUsuarioService`, `UsersImport`, `UsersImportTeachers`, `ChangeGradeImport`, `ChangePasswordImport`, `UsersExport` | `Usuario`, `User` (residuo Breeze), `Rol`, `Role`, `UsuarioRol`, `UsuarioGrado`, `UsuarioBLoqueado`, `UsuarioRetirado`, `UsuarioPromovido`, `RestriccionAccesoRol` |
| **Pagos y Facturación** | `administrador/GestionPagosController`, `administrador/informesController` | `Pages/Administrador/InformeMaterias` | `PaymentService`, `FacturacionExport`, `InformeMateriasReprobadasExport` | `UsuarioEstadoPago`, `PagoMatricula`, `UsuarioFacturacion` |
| **Multi-ciclo / Sistema** | `administrador/SistemaController`, `Console/Commands/CrearNuevoCiclo` | — | — | Multi-BD dinámica `sgnYYYY` |

### 2.2 Acoplamientos críticos y violaciones de capas

```mermaid
flowchart LR
    Routes["routes/web.php"] --> MW["SetDatabaseConnection (Global Web)"]
    MW --> Ctrl["Controllers"]
    MW --> LW["Livewire Components"]
    LW -->|"Instancia directa"| Ctrl2["informesController"]
    Svc["CambiarGradoUsuarioService"] -->|"Instancia directa + Request falso"| Ctrl3["notasActividadesController"]
    Ctrl -->|"new NotaFinalService()"| Svc2["NotaFinalService"]
    Svc2 -->|"new CalcularNotasService()"| Svc3["CalcularNotasService"]
    Ctrl --> DB["DB::table() / Eloquent"]
    LW --> DB
    Del["DeleteController"] -->|"Resolución dinámica string"| Ctrl
```

1. **Servicio acoplado a Controlador:** `app/Services/CambiarGradoUsuarioService.php` instancia directamente `new notasActividadesController()` y construye `new \Illuminate\Http\Request(...)` para guardar notas. Rompe la dirección de dependencias (Dominio -> HTTP).
2. **Livewire acoplado a Controlador:** `app/Livewire/Pages/Administrador/InformeMaterias.php` hace `new informesController()` dentro de `getInforme()` y `exportar()` en lugar de consumir un servicio o clase de consulta.
3. **Instanciación manual en lugar de DI / Container:** Servicios como `NotaFinalService`, `CalcularNotasService`, `MostrarNotasService` y `getUserDataService` se crean con `new` y reciben estado mutable por constructor, dificultando mocks, tests unitarios y reutilización en workers/jobs.
4. **Controlador genérico de borrado por strings:** `app/Http/Controllers/DeleteController.php` resuelve dinámicamente clases (`App\Http\Controllers\*`, `App\Services\*`, `App\Models\*`) a partir de parámetros del request. Aunque tiene listas blancas, centraliza múltiples dominios tras un único permiso (`permission:administrar materias`), impidiendo autorización granular por recurso.
5. **Dependencia del modelo `Usuario` a un global scope implícito:** `app/Models/Usuario.php` define el scope global `usuarioRetirado` (`whereDoesntHave('retirados')`), acoplando todas las consultas Eloquent a la tabla `usuario_retirado` e inyectando una subconsulta correlacionada en cada SELECT (incluso al resolver `Auth::user()`).
6. **Inconsistencia en modelo de relaciones:** `Usuario::childs()` declara `hasMany(Usuario::class, 'parent_id')`, pero la base de datos y los flujos de matrícula/archivos usan la tabla pivote `usuario_has_child`.
7. **Lógica de dominio y consultas SQL en `routes/web.php`:** Existen cierres con lógica operativa como `pruebaServicio` (mutando al usuario `953` vía `GET`) y `change-year/{year}`.
8. **Residuos de depuración en producción:** Múltiples `dump()` y `dd()` activos en `app/Services/CambiarGradoUsuarioService.php`, `app/Livewire/Pages/Administrador/Certificados.php`, `app/Livewire/Forms/CompetenciasForm.php`, `app/Imports/UsersImportTeachers.php`, `app/Services/RolesyPermisosService.php` y `echo $this->getStudents();` en `app/Livewire/Pages/Profesores/Notas.php`.

---

## 3. Cuellos de Botella Identificados

### 3.1 Eloquent / MySQL

| Severidad | Hallazgo | Ubicación | Impacto |
| :---: | :--- | :--- | :--- |
| **Crítica** | `SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA` + `DB::purge('mysql')` + `DB::reconnect('mysql')` en **cada** petición HTTP del grupo `web` (incluyendo AJAX de Livewire y DataTables). | `app/Http/Middleware/SetDatabaseConnection.php` | Destruye y recrea la conexión PDO en cada request incluso cuando la BD ya es la activa; dispara latencia y `max_connections` bajo concurrencia. Además usa `env('DB_DATABASE')`, lo cual falla si se activa `php artisan config:cache`. |
| **Crítica** | Tormenta de consultas en guardado de notas: por cada celda `$nota`, ejecuta `updateOrInsert` en `notas`, luego `new NotaFinalService()` consulta `actividades JOIN competencias`, `calcularNotasCompetencia()` (3 JOINs), `updateOrInsert` en `notas_finales_competencias`, `calcularNotasMateriaPeriodo()` (JOIN) y `updateOrInsert` en `notas_finales_materias`. | `app/Http/Controllers/notasActividadesController.php`, `app/Http/Controllers/NotasController.php`, `app/Services/NotaFinalService.php`, `app/Services/CalcularNotasService.php` | ~6 queries por celda dentro de una misma transacción. Guardar un grupo de 40 estudiantes × 5 actividades (200 celdas) produce ~1.200 consultas y locks prolongados. |
| **Alta** | N+1 anidado en lectura de matriz de notas (`foreach $estudiantes` -> `foreach $actividades` -> `Nota::where(...)->first()`). | `app/Http/Controllers/notasActividadesController.php` (`getNotasEstudiantes`) | 40 estudiantes × 10 actividades = 400+ consultas por vista. |
| **Alta** | N+1 en generación de boletín: `foreach $materias` ejecuta 3 consultas por materia (`NotasMateria`, `NotasRecuperacion`, `NotasCompetencias`). | `app/Livewire/Pages/Estudiantes/Boletin.php` | ~35–45 consultas por boletín, repetidas en picos de entrega de notas. |
| **Alta** | Scope global `whereDoesntHave('retirados')` sobre `Usuario`. | `app/Models/Usuario.php` | Subconsulta `NOT EXISTS` añadida a prácticamente toda consulta que toque `usuarios` (auth, DataTables, relaciones, informes). |
| **Media** | Consulta a `information_schema.tables` en cada renderizado de boletín para verificar si existe `comentarios_estudiante_periodo`. | `app/Http/Controllers/estudiantes/boletinesController.php` (`getComments`) | Overhead innecesario de metadatos MySQL en ruta caliente. |
| **Media** | Subconsulta correlacionada en `LEFT JOIN` para traer el primer contacto de facturación (`SELECT id FROM usuario_contacto WHERE usuario_id = usuarios.id ORDER BY id ASC LIMIT 1`). | `app/Http/Controllers/administrador/informesController.php` (`getFacturacionQuery`) | Degradación en exportaciones e informes de facturación al crecer el padrón de acudientes. |
| **Media** | Sin índices/constraints revisados en consultas de `usuario_grado`, `usuario_has_child`, `usuario_contacto` y sin capa de caché para catálogos casi estáticos (`Grado`, `Grupo`, `Periodo`, `Role`). | `app/Http/Controllers/UsuariosController.php`, `app/Services/getPeriodoService.php`, `app/Livewire/Pages/Administrador/InformeMaterias.php` | Lecturas repetidas innecesarias contra MySQL en cada navegación. |
| **Positivo** | Índices `UNIQUE` compuestos en `notas`, `notas_finales_competencias` y `notas_finales_materias`. | `database/migrations/2025_11_14_...` y `2025_11_20_...` | Permiten migrar de `updateOrInsert` fila a fila a `upsert()` masivo sin riesgo de duplicados. |

### 3.2 Livewire 3

| Severidad | Hallazgo | Ubicación | Impacto |
| :---: | :--- | :--- | :--- |
| **Crítica** | `boot()` ejecuta `getStudentData()`, `Periodos()` y `setNotas()` en **cada** request del ciclo de vida Livewire (mount y actualizaciones posteriores). | `app/Livewire/Pages/Estudiantes/Boletin.php` | Re-consulta toda la sábana de notas del estudiante ante cualquier interacción o evento. |
| **Alta** | Doble ejecución de `getData()` en carga inicial (`mount()` llama a `getData()` y `render()` vuelve a llamar a `getData()`). | `app/Livewire/Pages/Profesores/NotasPeriodo.php` | Duplica todas las consultas pesadas al abrir la planilla del docente. |
| **Alta** | Colecciones Eloquent completas con relaciones anidadas en propiedades públicas (`$competencias`, `$estudiantes`, `$actividades` en `NotasPeriodo`; `$materiasNotas` en `Boletin`). | `app/Livewire/Pages/Profesores/NotasPeriodo.php`, `app/Livewire/Pages/Estudiantes/Boletin.php` | Infla el JSON snapshot enviado/recibido por el cliente y consume CPU en serialización/deserialización PHP en cada round-trip. |
| **Media** | Orquestación de validación distribuida entre 4 subcomponentes vía eventos de navegador (`saveData` -> 4 × `estudiante-paso-validado`). | `app/Livewire/Matriculas/FormularioMatricula.php`, `app/Livewire/Matriculas/Components/UploadDocument.php` | Múltiples peticiones HTTP coordinadas por el cliente; riesgo de condiciones de carrera y latencia percibida en red móvil. |
| **Media** | `Notas::render()` hace `echo $this->getStudents();` antes de retornar la vista. | `app/Livewire/Pages/Profesores/Notas.php` | Corrompe la respuesta JSON/HTML de Livewire y expone datos crudos. |
| **Media** | `UploadDocument` usa `WithFileUploads` con `temporary_file_upload.disk = null` (usa el disco por defecto `local`) y `middleware = null` (sin throttle específico). | `config/livewire.php` | Sin límite de tasa ni almacenamiento compartido para subidas temporales en múltiples nodos. |

### 3.3 Autenticación, Sesiones y Autorización

- **Driver de sesiones y caché:** Ambos usan `database` por defecto (`config/session.php`, `config/cache.php`). En picos de tráfico (entrega de boletines o cierre de periodo), cada request compite por escritura/lectura en MySQL contra la misma instancia donde se calculan las notas (`sessions` + `cache` + `jobs`).
- **Doble autenticación y fallo potencial de rol nulo en login:** `app/Livewire/Forms/LoginForm.php` llama `Auth::attempt(...)` y al final vuelve a llamar `Auth::login($usuario, $this->remember)`. Además consulta `$usuario->roles()->first()->id` (ignora el eager load `with('roles')` y lanza error si el usuario carece de rol) y realiza 3 consultas extra (`bloqueos()->exists()`, `isRoleBlocked()`, `canAccess()`).
- **Ausencia de `app/Policies/` y brechas en `routes/web.php`:**
  - Rutas sin middleware `auth`: `edit-user/{userId?}`, `/documentos/ver/{tipo}/{estudianteId}` (lanza 500 si `Auth::user()` es `null` en `MostrarContratosController::validatePermission()`), `prueba`.
  - Endpoints de datos/exportación con solo `auth` y sin `permission:`/`role:`: `usuarios/data`, `materias/data`, `competencias/data`, `notas-estudiantes`, `gestion-pagos/data`, `informes/*`, `certificados/{usuarioId}`.
  - Mutaciones vía `GET`: `pruebaServicio` (modifica grado del usuario `953`) y `gestion-pagos/change-state/{id}/{tipo}`.
- **Configuración de Spatie Permission:** Se recomienda revisar el cacheo de permisos; aunque Spatie cachea por defecto, al usar `CACHE_STORE=database` y cambiar de BD `sgnYYYY` dinámicamente, existe riesgo de **contaminación cruzada de caché** si `CACHE_PREFIX` no incluye el año escolar.

### 3.4 Colas y Procesos Síncronos Pesados

- **Estado actual:** `config/queue.php` define `QUEUE_CONNECTION=database` por defecto, pero **no existe `app/Jobs/` ni ninguna clase `ShouldQueue`**. Todo se ejecuta de forma síncrona en el request web:
  - **Importaciones Excel** (`app/Http/Controllers/UsuariosController.php`): usan `set_time_limit(300)` y `ini_set("memory_limit", "512M")`. `app/Imports/UsersImport.php` ejecuta `Hash::make()` para estudiante, padre y madre dentro de `DB::transaction()` por fila (hasta ~1.500 hashes bcrypt por archivo de 500 filas), saturando CPU y workers PHP-FPM.
  - **Exportaciones Excel** (`UsuariosController::exportUsers`, `informesController::exportarFacturacion`, `informesController::exportarInforme`, `NotasPeriodo::exportarPlanilla`, `InformeMaterias::exportar`): generación síncrona en memoria.
  - **Clonación de base de datos / nuevo ciclo** (`app/Http/Controllers/administrador/SistemaController.php` -> `Artisan::call('app:crear-nuevo-ciclo')`): ejecuta `mysqldump | mysql` vía `exec()` en PHP usando credenciales de `env()` sin `escapeshellarg()`, bloqueando el request HTTP y con riesgo de inyección de comandos/timeout.

### 3.5 Almacenamiento

- **Disco local privado:** `config/filesystems.php` usa `default = 'local'` (`storage/app/private`). Los archivos de matrículas se suben allí (`UploadDocument.php`) y se sirven pasando el flujo binario por PHP con `response()->file($realTargetPath)` (`MostrarArchivosController.php`).
- **Implicaciones de escalabilidad:**
  - Cada descarga retiene un worker PHP-FPM hasta completar el envío.
  - Impide desplegar múltiples réplicas de la aplicación sin un volumen compartido (NFS/EFS) o almacenamiento de objetos (S3/R2/MinIO).
  - La plantilla `UsuariosController::template()` referencia una ruta fija con `storage_path('app/public/templates/...')` en lugar de `Storage::disk('public')`.

---

## 4. Propuestas Priorizadas con Trade-offs

### Fase A — Ganancias rápidas (sin refactor mayor, 1–2 semanas)

| Acción | Archivos objetivo | Trade-off |
| :--- | :--- | :--- |
| **1. Optimizar `SetDatabaseConnection` y eliminar `env()` fuera de `config/`** | `app/Http/Middleware/SetDatabaseConnection.php`, `app/Console/Commands/CrearNuevoCiclo.php` | Cachear la lista de esquemas `sgnYYYY` válidos (TTL 1h) y solo hacer `DB::purge()`/`reconnect()` si `$nombreBaseDatos` difiere de la conexión activa. Sustituir `env()` por `config('database.connections.mysql.*')`. Permite activar `config:cache`, `route:cache` y `view:cache`. *Trade-off:* un ciclo recién creado requiere invalidar esa caché. |
| **2. Eliminar `dump()`, `dd()`, `echo` y ruta `pruebaServicio`** | `CambiarGradoUsuarioService.php`, `Certificados.php`, `CompetenciasForm.php`, `UsersImportTeachers.php`, `RolesyPermisosService.php`, `Notas.php`, `routes/web.php` | Cero riesgo; elimina corrupción de respuestas Livewire y fuga de trazas internas. |
| **3. Cerrar brechas de rutas y cambiar mutaciones a `POST`** | `routes/web.php`, `MostrarContratosController.php` | Añadir `auth` + `permission:`/`role:` faltantes y mover `gestion-pagos/change-state` a `POST`/`PATCH`. *Trade-off:* actualizar las llamadas AJAX en las vistas correspondientes. |
| **4. Quitar doble `getData()` y `boot()` pesado en Livewire** | `NotasPeriodo.php`, `Boletin.php` | Usar `#[Computed]` o cargar datos solo en `mount()` y al escuchar eventos concretos. Reduce ~50% de queries y el tamaño de snapshot. *Trade-off:* requiere cuidado con invalidación explícita cuando cambian filtros. |
| **5. Corregir `LoginForm` y `boletinesController::getComments()`** | `LoginForm.php`, `boletinesController.php` | Usar `$usuario->roles->first()?->id`, evitar doble `Auth::login()` y quitar el query a `information_schema.tables` (asumir la tabla migrada). |
| **6. Reescribir `getNotasEstudiantes()` y `Boletin::setNotas()` con carga masiva** | `notasActividadesController.php`, `Boletin.php` | Pre-cargar `Nota`, `NotaFinalMateria`, `NotaFinalCompetencia` y `NotaRecuperacion` con `whereIn()` y `keyBy()` (de 40–400 queries a 3–5 queries). |

### Fase B — Refactor modular de mediano plazo (3–8 semanas)

| Acción | Alcance | Trade-off |
| :--- | :--- | :--- |
| **1. Batching y `upsert()` en guardado de notas** | `notasActividadesController.php`, `NotasController.php`, `NotaFinalService.php` | Hacer un único `DB::table('notas')->upsert(...)` y recalcular cada `(estudiante_id, materia_id, competencia_id)` y `(estudiante_id, materia_id, periodo_id)` **una sola vez por batch** (en lugar de 1 vez por celda). Reduce ~1.200 queries a ~10–15. *Trade-off:* mayor cuidado con pruebas de regresión de promedios y redondeos. |
| **2. Introducir colas (`app/Jobs/`) para imports, exports y `CrearNuevoCiclo`** | `UsuariosController.php`, `informesController.php`, `SistemaController.php`, `UsersImport*.php` | Mover `UsersImport`, generación de reportes Excel y clonación de BD a Jobs con `ShouldQueue` + notificación de estado en UI. Evita timeouts HTTP y picos de memoria en PHP-FPM. *Trade-off:* requiere supervisord/worker activo y UX asíncrona (barra/estado de descarga). |
| **3. Desacoplar capas y crear `app/Policies/`** | `CambiarGradoUsuarioService.php`, `InformeMaterias.php`, `DeleteController.php` | Extraer `InformeNotasService`, eliminar llamadas de Servicios/Livewire a Controladores y reemplazar el despacho genérico de `DeleteController` por endpoints REST/Livewire protegidos con Policies. *Trade-off:* refactor moderado con impacto en pruebas manuales. |
| **4. Reemplazar global scope `usuarioRetirado` por columna indexada o scope local** | `app/Models/Usuario.php` + migración | Evitar `whereDoesntHave('retirados')` en cada query añadiendo un `boolean`/`timestamp` (`retirado_at`) indexado en `usuarios` o usando scopes explícitos. *Trade-off:* requiere migración de datos y auditar consultas que usan `withoutGlobalScope('usuarioRetirado')`. |
| **5. Migrar almacenamiento de archivos y temp uploads a disco abstraído** | `UploadDocument.php`, `MostrarArchivosController.php`, `config/filesystems.php`, `config/livewire.php` | Usar `Storage::disk(...)` y preparar URLs firmadas (`temporaryUrl`) o `X-Accel-Redirect` (Nginx) para no retener workers PHP sirviendo PDFs/imágenes. |
| **6. Seguridad en `CrearNuevoCiclo`** | `app/Console/Commands/CrearNuevoCiclo.php` | Usar `Symfony\Component\Process\Process` con array de argumentos (sin shell string) y credenciales vía `MYSQL_PWD` o archivo temporal de opciones. |

### Fase C — Escala horizontal y multi-año robusto (2–4 meses)

| Acción | Descripción | Trade-off |
| :--- | :--- | :--- |
| **1. Externalizar sesiones, caché, colas y rate limiting a Redis** | Configurar `SESSION_DRIVER=redis`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis` e incluir `school_year` en claves de caché de dominio/permisos. | Elimina contención sobre MySQL y habilita múltiples nodos web *stateless*. *Trade-off:* añade un servicio gestionado (Redis) a operar y monitorear. |
| **2. Almacenamiento de objetos S3-compatible para documentos y temporales** | Configurar `FILESYSTEM_DISK=s3` y `livewire.temporary_file_upload.disk='s3'`. | Permite autoscaling de contenedores/nodos sin NFS compartido y reduce carga de red en PHP. *Trade-off:* costo de almacenamiento/egress y ajustes de CORS. |
| **3. Evaluar consolidación multi-BD `sgnYYYY` vs. esquema unificado por `ciclo_id`** | Actualmente cada año es una BD completa clonada. Evaluar mantener conexiones explícitas por año (solo lectura para históricos) o migrar gradualmente a particionado lógico por `school_year_id`. | *Trade-off:* BD por año aísla datos históricos fácilmente, pero complica migraciones de esquema (hay que ejecutarlas en N BDs), pools de conexiones y reportes interanuales. |
| **4. Réplica de lectura MySQL para informes y boletines** | Configurar `read`/`write` en `config/database.php` para desviar `Boletin`, `informesController` y `UsersExport`. | Protege la escritura de notas y matrículas durante picos masivos de consulta de boletines. *Trade-off:* posible *replication lag* de milisegundos tras guardar notas. |
| **5. Laravel Octane / OPcache + JIT y CDN** | Una vez eliminado el estado estático/global de `SetDatabaseConnection` y `env()`, evaluar Octane (Swoole/FrankenPHP) y cacheo de assets estáticos. | Multiplicador de throughput por nodo. *Trade-off:* exige disciplina estricta de cero fugas de estado entre requests. |

---

## 5. Plan de Migración Incremental (Compatibilidad Hacia Atrás)

El objetivo es ejecutar mejoras sin detener la operación del colegio ni romper URLs o contratos existentes:

1. **Semana 1 — Base de seguridad y observabilidad (sin cambios de esquema):**
   - Corregir `SetDatabaseConnection` (caché de esquemas + `config()`), eliminar `dump()`/`dd()`/`echo` y retirar ruta `pruebaServicio`.
   - Proteger rutas expuestas en `routes/web.php` y validar `Auth::user()` en `MostrarContratosController`.
   - Añadir logging de queries lentas (`DB::whenQueryingForLongerThan(...)` en `AppServiceProvider`) y tests Pest sobre cálculo de notas y login para contar con red de seguridad.
2. **Semanas 2–3 — Optimización de consultas críticas (contratos API/Blade intactos):**
   - Eliminar doble `getData()` en `NotasPeriodo` y mover lógica pesada fuera de `Boletin::boot()`.
   - Optimizar `getNotasEstudiantes()` y `Boletin::setNotas()` con `whereIn()` + `keyBy()`.
   - Reescribir `saveNotasActividades()` y `NotasController::save()` con `upsert()` y recálculo único por `(estudiante, materia, competencia/periodo)`, verificando paridad exacta con el algoritmo actual mediante tests.
3. **Semanas 4–6 — Infraestructura desacoplada (compatibilidad total de UI):**
   - Habilitar Redis (o worker sobre `database` como paso intermedio) para colas.
   - Migrar `UsersImport*`, exportaciones Excel y `CrearNuevoCiclo` a `ShouldQueue` manteniendo las rutas actuales (que pasan a encolar y devolver estado/descarga).
   - Extraer `InformeNotasService` y empezar a reemplazar `DeleteController` módulo por módulo sin eliminar la ruta antigua hasta que ninguna vista la consuma.
4. **Semanas 7–10 — Preparación multi-nodo y gobierno de datos:**
   - Cambiar sesiones y caché a Redis; asegurar prefijos de caché por `school_year`.
   - Introducir `app/Policies/` gradualmente por módulo (Notas -> Matrículas -> Pagos -> Usuarios).
   - Migrar subida y lectura de documentos a `Storage` con soporte S3-compatible y URLs firmadas (manteniendo la ruta `/documento/{path}/{ver}` como proxy de compatibilidad temporal que redirige o hace streaming).
5. **Mes 3+ — Escala horizontal:**
   - Desplegar ≥2 instancias *stateless* detrás de balanceador (Nginx/ALB) con Redis y S3.
   - Añadir réplica de lectura MySQL para picos de entrega de boletines e informes.
   - Evaluar consolidación de migraciones entre ciclos `sgnYYYY` (comando automatizado multi-BD) o transición progresiva a `school_year_id`.

---

*Generado en modo de solo lectura. No se modificó ningún archivo del repositorio fuera de este informe.*
