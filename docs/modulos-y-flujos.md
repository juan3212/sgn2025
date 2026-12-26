# Módulos y Flujos de Negocio

Este documento detalla la estructura funcional y los flujos principales de cada módulo de `sgn2025`, con referencias directas a controladores, componentes Livewire, servicios y modelos.

---

## 1. Módulo Académico y Calificaciones

### Componentes principales
- **Controladores:** `MateriasController`, `MateriasCompetenciasController`, `CompetenciasController`, `CompetenciasServiceController`, `ActividadesController`, `PeriodosController`, `NotasController`, `notasActividadesController`, `Notas\ComentariosController`, `profesores\NotasEstudiantes`.
- **Livewire:** `Pages\Profesores\{Notas,NotasPeriodo,Competencias,MateriasCompetencias,BuscarBoletin}`, `Pages\Edit\Competencias`, `Components\GraficoNotas`, `Forms\{Actividades,Competencias,Materias,Periodos}Form`.
- **Servicios:** `CalcularNotasService`, `NotaFinalService`, `MostrarNotasService`, `CambiarCompetenciaPorcentajeService`, `CheckIsEvaluationService`, `getPeriodoService`, `CambiarGradoUsuarioService`.
- **Exportación:** `App\Exports\PlanillaNotasPeriodoExport`.

### Flujo de guardado y recálculo de notas en lote (B1)
Tanto `POST /notas/save` (`NotasController::save`) como `POST /notas/saveNotasActividades` (`notasActividadesController::saveNotasActividades`) utilizan el pipeline por lotes de [`app/Services/NotaFinalService.php`](../app/Services/NotaFinalService.php) y [`app/Services/CalcularNotasService.php`](../app/Services/CalcularNotasService.php):

1. **Validación:** notas entre `0` y `10`, `estudiante_id` y `actividad_id` enteros (`observacion` opcional).
2. **Normalización (`normalizeNotasBatch()`):** deduplica por `(estudiante_id, actividad_id)` (prevalece el último valor), preserva observaciones existentes si la clave `observacion` se omite, y ordena de forma determinista para minimizar *deadlocks*.
3. **Autorización (`authorizeNotasPayload()`):** valida existencia de actividades (404 si faltan), titularidad de cada materia (`materias.profesor_id == user->id`) y pertenencia de cada estudiante al grado/grupo correspondiente (403 si no), con bypass para `Super-Admin` y `administrador`.
4. **Persistencia transaccional (`persistNotasBatch()`):** ejecuta `upsert()` en chunks de `500` sobre `notas` y dispara `updateNotasFinalesBatch()`:
   - Calcula promedios en lote por `(estudiante, materia, competencia)` con `calcularNotasCompetenciasBatch()` (solo notas con `observacion IS NULL` y enlace en `materia_has_competencia`).
   - Ejecuta `upsert()` sobre `notas_finales_competencias`.
   - Relee `notas_finales_competencias` con `calcularNotasMateriasPeriodoBatch()` para propagar con paridad exacta el redondeo `DECIMAL(8,2)` hacia `notas_finales_materias`.

> **Verificación en datos reales (`sgn2026`):** en 500 tuplas de competencias y 176 de materias/periodo sobre 429,128 notas reales, la comparación solo lectura entre el cálculo legacy y el batch dio **0 diferencias**.

### Lectura masiva y cambio de grado
- `notasActividadesController::getNotasEstudiantes()` carga todas las notas del grupo en una sola consulta con `whereIn()` en lugar de N+1.
- `NotasPeriodo` usa un flag `$dataLoaded` para evitar doble `getData()` entre `mount()` y `render()`.
- `CambiarGradoUsuarioService` migra notas de actividades, competencias, finales y recuperaciones en lote dentro de una transacción cuando un estudiante cambia de grado/grupo.
- **Null-safety:** `NotasEstudiantes`, `notasActividadesController` y `NotasController` manejan materias/actividades inexistentes sin provocar errores 500.

---

## 2. Boletines y Certificados

- **Boletines:** [`app/Http/Controllers/estudiantes/boletinesController.php`](../app/Http/Controllers/estudiantes/boletinesController.php) + [`app/Livewire/Pages/Estudiantes/Boletin.php`](../app/Livewire/Pages/Estudiantes/Boletin.php).
  - Un estudiante solo puede ver su propio boletín; `administrador`, `profesor` y `Super-Admin` pueden consultar cualquiera.
  - `Boletin::setNotas()` realiza 3 consultas masivas fijas (notas de materia, recuperaciones y competencias) en vez de iterar por asignatura.
  - `boletinesController::getComments()` consulta `ComentarioEstudiantePeriodo` directamente y solo devuelve `null` si la tabla no existe (`42S02` / `42P01` / SQLite `no such table`), eliminando el chequeo previo a `information_schema.tables`.
- **Certificados:** [`app/Http/Controllers/administrador/certificadosController.php`](../app/Http/Controllers/administrador/certificadosController.php) + vista [`resources/views/pages/administrador/certificados.blade.php`](../resources/views/pages/administrador/certificados.blade.php).
  - Requiere rol `administrador`/`Super-Admin` o permiso `administrar materias` (tanto en ruta como defensivamente en `render()`).
  - Valida que el estudiante exista y tenga grado y grupo asignados (retorna `404`, nunca `500`).
  - Agrupa materias en áreas oficiales (`subjectGroups` / `subjectsTree`), calcula promedio general y concepto de promoción/graduación.
  - `getDesempeno()` en Blade está protegido con `if (! function_exists('getDesempeno'))` para evitar fallos de redeclaración.
  - `app/Services/getUserDataService.php` resuelve usuarios directamente desde `Usuario::find()` con operadores null-safe (`?->`).

---

## 3. Matrículas, Contratos y Documentos

### Componentes principales
- **Controladores:** `Matriculas\MostrarContratosController`, `archivos\MostrarArchivosController`.
- **Livewire:** `Matriculas\FormularioMatricula`, `FormularioEstudiante`, `FormularioAcudiente`, y subcomponentes `Components\{InfoBasicaUsuario,InfoContacto,InfoMedica,ListaServicios,Ubicacion,UploadDocument}`.
- **Servicios:**
  - [`app/Services/MatriculaAuthorizationService.php`](../app/Services/MatriculaAuthorizationService.php) — Fuente única de verdad para autorización de matrícula y contratos.
  - [`app/Services/MatriculaValidationService.php`](../app/Services/MatriculaValidationService.php) — Valida completitud de estudiante, acudientes (padre/madre o cabeza de familia según estado laboral) y documentos antes de avanzar de paso o finalizar.
  - [`app/Services/DocumentoStorageService.php`](../app/Services/DocumentoStorageService.php) — Almacenamiento y entrega segura sobre discos configurables (`documentos` / `documentos_s3`).

### Modelo de autorización de Matrícula y Contratos
- **Personal autorizado (`isPrivileged()`):** `Super-Admin`, `administrador`, `profesor`, o usuarios con `administrar usuarios`, `administrar pagos` o `administrar facturacion` (cubre el rol real `finanzas`).
- **Estudiante:** siempre es acotado a su propio `id` en `/matricula/{estudianteId?}` y solo puede leer/editar su expediente y ver contratos propios.
- **Padre / acudiente:**
  - Entrar a `/matricula` o `/matricula/{padreId}` (como enlaza `dashboard-estudiantes.blade.php`) resuelve automáticamente al primer hijo vinculado en `usuario_has_child` (`orderBy('child_id')`).
  - Intentar acceder a un `estudianteId` ajeno devuelve `403` en `/matricula/{id}` y `404` en `/documentos/ver/{tipo}/{id}`.
- **Defensa contra manipulación Livewire (`#[Locked]` + autorización):**
  - Las propiedades `$estudianteId`, `$usuarioId`, `$contactoId`, `$infoMedicaId` y `$tipoUsuario` están marcadas con `#[Locked]` en los 7 componentes de Matrícula.
  - Cada `mount()` y acción mutadora valida con `MatriculaAuthorizationService::authorizeEstudiante()`.
  - `InfoContacto::getContacto()` es `protected` (no invocable desde el cliente) y `deleteContacto()` filtra por `where('usuario_id', $this->usuarioId)`.
- **Contratos legales (`/documentos/ver/{tipo}/{estudianteId}`):**
  - Tipos permitidos (lista blanca): `contrato`, `carta`, `pagare`, `autorizacion`.
  - Null-safe ante ausencia de padre/madre, valores de matrícula/pensión o acudiente de facturación.

### Documentos adjuntos (`/documento/{path}/{ver}`)
- Sanitiza traversal, caracteres de control, esquemas URI y rutas absolutas.
- Permite acceso a `administrador`, `profesor`, `Super-Admin`, al dueño del NUIP y a padres/hijos vinculados en `usuario_has_child`.
- `DocumentoStorageService::response()` envía `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store, max-age=0`, `Content-Security-Policy` restrictivo y fuerza `attachment` para MIME types fuera de `SAFE_INLINE_MIME_TYPES` (`application/pdf`, `image/jpeg`, `image/png`, `image/webp`).

---

## 4. Usuarios, Roles y Permisos

- **Controladores:** `UsuariosController`, `administrador\RolesyPermisosController`, `DeleteController` (compatibilidad heredada).
- **Livewire Forms:** `Forms\UsuarioForm`, `Forms\Administrador\{RolesForm,PermisosForm}`.
- **Servicios:** `RolesyPermisosService`, `CheckRoleRestrictionService`.
- **Policies:** `UsuarioPolicy`, `RolePolicy`, `PermissionPolicy`, `MateriaPolicy`, `ActividadPolicy`, `CompetenciaPolicy`.

### Jerarquía de gestión de usuarios (`UsuarioPolicy`)
- `Super-Admin` gestiona a todos, salvo auto-eliminación.
- `administrador` gestiona usuarios y roles operativos, pero **no** puede modificar/eliminar/asignar `Super-Admin` ni auto-eliminarse.
- **Gestores no-admin (ej. rol real `finanzas` con `administrar usuarios`):**
  - Pueden crear, editar, eliminar y asignar roles cuyos permisos estén dentro de `END_USER_PERMISSIONS` (`ver materias`, `ver notas`, `administrar estudiantes`) — es decir, **estudiantes y padres**.
  - **No** pueden asignar ni gestionar usuarios/roles con permisos de `PRIVILEGED_PERMISSIONS` (`administracion general`, `administrar usuarios`, `administrar roles`, `administrar permisos`, `administrar pagos`, `administrar facturacion`), ni profesores, ni otros `finanzas`, ni `administrador`, ni `Super-Admin`.
- **Borrado seguro:** tanto `usuarios.destroy` / `usuarios.bulk-destroy` (RESTful) como `generic-delete` / `bulk-delete` (heredado) validan Policies de forma atómica antes de eliminar.
- **Importaciones en cola:** `POST /usuarios/import`, `/import-teachers`, `/import-grades` y `/import-change-password` validan `UsuarioPolicy::create` y delegan en `ImportExportQueueService::encolarImportacion()` sobre la cola `heavy`, mostrando mensaje flash con `transfer_id` en `usuarios.blade.php`.

---

## 5. Pagos, Facturación Electrónica e Informes

- **Gestión de pagos (`GestionPagosController`):**
  - `GET /gestion-pagos` y `GET /gestion-pagos/data` exigen `permission:administrar pagos`.
  - `POST /gestion-pagos/change-state/{id}/{tipo}` exige `POST` + CSRF + `permission:administrar pagos` + autorización defensiva interna; valida `$tipo ∈ ['pension', 'matricula']` (`422`), existencia del registro (`404`) y oculta detalles de excepciones registrándolos en `Log::error`.
- **Facturación electrónica (`informesController` + `ExportDataService`):**
  - `informes/facturacion-electronica`, `/data` y `/export` exigen `role_or_permission:administrador|administrar facturacion` y autorización defensiva en controlador.
  - La consulta compartida `ExportDataService::buildFacturacionQuery()` alimenta tanto DataTables como `FacturacionExport`.
- **Informes académicos (`InformeNotasService` + `informesController` + Livewire `InformeMaterias`):**
  - Exigen `role_or_permission:administrador|administrar materias` y autorización defensiva en controlador y en `InformeMaterias`.
  - `InformeNotasService::generarInforme()` calcula materias perdidas (< `6.0`) tomando el máximo entre `nota_final` y `notas_recuperaciones` en ~5 consultas agrupadas en memoria.
  - Modos: `'reprobados'` (`≥ 3` materias perdidas) o `'materia'` (`≥ 1` materia perdida). Soporta filtro `incluirPeriodoActual`.

---

## 6. Transición Anual de Ciclos Escolares

- **Disparo:** `POST /crear-ciclo` (`SistemaController::crearNuevoCiclo`, solo `Super-Admin`) o comando Artisan `php artisan app:crear-nuevo-ciclo {year} [--sync] [--requested-by=]`.
- **Ejecución:** `CrearNuevoCicloService` + `CrearNuevoCicloJob` (cola `heavy`, `timeout = 1800`, `tries = 1`, lock anti-solapamiento `WithoutSchoolCycleOverlapping`).
- **Pasos:**
  1. Valida formato de año (`YYYY`) y que el esquema `sgn{year}` no exista.
  2. Crea el esquema `sgn{year}` (`utf8mb4_unicode_ci`).
  3. Clona estructura y datos mediante `Symfony\Component\Process\Process` (`mysqldump --routines --result-file=...` → `mysql`) pasando credenciales por variable de entorno `MYSQL_PWD` (nunca en línea de comandos ni shell string) y compartiendo presupuesto total de timeout.
  4. Conmuta al esquema destino y trunca tablas transaccionales (`notas`, `notas_finales_*`, `notas_recuperaciones`, `actividades`, `competencias`, `materias`, `pago_matricula`, `usuario_estado_pago`, `usuario_bloqueado`, `matricula_completada_info`, `comentarios_estudiante_periodo`, `usuario_facturacion`, etc.).
  5. Promueve estudiantes aplicando excepciones de `usuarios_promovidos`, avance regular `grado_id + 1` y egreso/eliminación en `usuario_grado` para grado máximo.
  6. En caso de fallo o timeout, borra la BD parcial, elimina el archivo temporal, restaura la conexión origen y sanea contraseñas en logs.
  7. Invalida la caché de existencia de esquema (`forgetSchemaCache()`) únicamente al finalizar con éxito.
- **Cambio de ciclo activo:** `POST /change-year/{year}` exige `verified`, `permission:administracion general`, CSRF, 4 dígitos y verifica `schemaExists()` antes de actualizar `school_year` en sesión (con formularios `@csrf` en `navigation.blade.php`).
