# Arquitectura General y Multi-BD

`sgn2025` es un monolito modular en **Laravel 11** con **Livewire 3** y **arquitectura multi-esquema por año escolar** (`sgn2025`, `sgn2026`, `sgn2027`, ...). Cada ciclo lectivo reside en su propia base de datos MySQL; el cambio entre ciclos se gestiona dinámicamente en sesión para peticiones HTTP y mediante metadatos explícitos para jobs en cola.

---

## 1. Diagrama de capas y flujo de petición

```mermaid
flowchart TD
    Client["Navegador (Blade / Livewire 3 / DataTables / Fetch)"] --> WebMW["Grupo web + SetDatabaseConnection"]
    WebMW --> AuthMW["auth / paymentStatus / role / permission / can"]
    AuthMW --> Entry["Controllers (HTTP/JSON) & Livewire Components"]
    Entry --> Policy["Policies (app/Policies/*) & Servicios de Auth"]
    Entry --> Services["Servicios de Dominio (app/Services/*)"]
    Services --> Models["Modelos Eloquent (app/Models/*) + Query Builder"]
    Services --> Queue["Jobs en cola (app/Jobs/*) -> database_long / heavy"]
    Services --> Storage["DocumentoStorageService (documentos / documentos_s3)"]
    Queue --> JobMW["WithoutSchoolCycleOverlapping + SetSchoolDatabaseConnection"]
    JobMW --> Services
    Models --> MySQL["MySQL multi-BD (sgn2025, sgn2026, ...)"]
```

### Organización de directorios (`app/`)

| Directorio | Responsabilidad |
|---|---|
| `app/Console/Commands/` | Comandos Artisan (`CrearNuevoCiclo`, `MakeServiceCommand`). |
| `app/Exports/` | Definiciones de exportación Excel/CSV (`UsersExport`, `FacturacionExport`, `InformeMateriasReprobadasExport`, `PlanillaNotasPeriodoExport`). |
| `app/Http/Controllers/` | Controladores HTTP por dominio (`administrador/`, `archivos/`, `Auth/`, `estudiantes/`, `Matriculas/`, `Notas/`, `profesores/` y raíz). |
| `app/Http/Middleware/` | `SetDatabaseConnection` (cambio de ciclo escolar) y `PaymentStatus` (control de acceso por paz y salvo / pago de matrícula). |
| `app/Imports/` | Clases de importación Excel/CSV (`UsersImport`, `UsersImportTeachers`, `ChangeGradeImport`, `ChangePasswordImport`). |
| `app/Jobs/` | Trabajos asíncronos (`ImportarArchivoJob`, `ExportarArchivoJob`, `CrearNuevoCicloJob`) y sus middlewares en `app/Jobs/Middleware/`. |
| `app/Livewire/` | Componentes de página, subcomponentes de Matrícula (`Matriculas/`), `Forms/` y `Actions/Logout.php`. |
| `app/Models/` | Modelos Eloquent sobre las tablas del dominio escolar. |
| `app/Policies/` | 6 políticas registradas por descubrimiento automático (`Actividad`, `Competencia`, `Materia`, `Permission`, `Role`, `Usuario`). |
| `app/Providers/` | `AppServiceProvider` (`Gate::before` para `Super-Admin`) y `VoltServiceProvider`. |
| `app/Services/` | Lógica de negocio, cálculo de notas en lote, almacenamiento, colas, informes, validación y autorización de matrículas, y gestión multi-BD. |
| `app/View/Components/` | Componentes Blade (`AppLayout`, `GuestLayout`, `BotonesHeader`, `progressBar`). |

---

## 2. Arquitectura Multi-Ciclo Escolar (`sgnYYYY`)

La conmutación entre años escolares está centralizada en [`app/Services/SchoolDatabaseManager.php`](../app/Services/SchoolDatabaseManager.php) y se aplica en dos contextos:

### 2.1 Contexto HTTP — [`app/Http/Middleware/SetDatabaseConnection.php`](../app/Http/Middleware/SetDatabaseConnection.php)
Registrado en el grupo `web` desde [`bootstrap/app.php`](../bootstrap/app.php).

1. **Modo multi-ciclo (`usesSchoolCycles()`):** comprueba si `config('database.default_school_database')` cumple el patrón `/^sgn\d{4}$/`. Si la BD configurada es fija (por ejemplo `sgn_test` durante pruebas automáticas), el middleware no intenta conmutar de esquema.
2. **Resolución inmutable del año base:** lee `database.default_school_database` o `database.default_school_url` (compatible con `php artisan config:cache`, CLI y workers). Nunca usa `env()` fuera de `config/`.
3. **Validación de `school_year`:** exige 4 dígitos (`/^\d{4}$/`); en caso contrario responde `400 Año escolar inválido`.
4. **Caché de existencia de esquema (`schemaExists()`):** consulta `INFORMATION_SCHEMA.SCHEMATA` solo en *cache miss*, almacena únicamente resultados **positivos** con TTL (`database.schema_cache_ttl`, por defecto `300 s`) y usa un *cache store* desacoplado de la conexión MySQL conmutable (`database.schema_cache_store` o `file` si el store por defecto es `database` sobre la misma conexión).
5. **Reconexión perezosa (`switchDatabase()`):** solo ejecuta `DB::purge()` + `DB::reconnect()` si la conexión ya estaba activa **y** la BD destino difiere de la configurada/activa. Además purga stores de caché de tipo `database` ligados a esa conexión para evitar referencias a un PDO obsoleto.
6. **Fallback para ciclos inexistentes:** si el usuario solicita un año cuyo esquema aún no existe, restablece `school_year` al año por defecto y redirige con mensaje de error.

### 2.2 Contexto de colas — `dispatchOnQueueDatabase()` y `SetSchoolDatabaseConnection`
Cuando la cola utiliza el driver `database` sobre la misma conexión conmutable de la escuela:
- **`SchoolDatabaseManager::dispatchOnQueueDatabase()`** asegura que cualquier job despachado mientras el usuario consulta un ciclo histórico (ej. `2025`) se inserte en la tabla `jobs` de la **BD escolar base** (`default_school_database`), que es donde escuchan los workers.
- **`App\Jobs\Middleware\SetSchoolDatabaseConnection`** envuelve la ejecución del job con `runOnDatabase()`, cambiando temporalmente a la BD origen capturada al encolar, aislando la clave de caché de Spatie Permission (`spatie.permission.cache:{db}`) y restaurando siempre la BD previa en un bloque `finally`.
- **`App\Jobs\Middleware\WithoutSchoolCycleOverlapping`** usa un lock sobre el store de caché desacoplado para impedir ejecuciones concurrentes de `CrearNuevoCicloJob` para el mismo año.

---

## 3. Autenticación, Sesiones y Gate Global

- **Proveedor de usuarios:** [`config/auth.php`](../config/auth.php) apunta al modelo [`App\Models\Usuario`](../app/Models/Usuario.php) (tabla `usuarios`), autenticando por **`nuip`** y columna **`password_hash`** (no `email`/`password`).
- **Flujo de login:** [`app/Livewire/Forms/LoginForm.php`](../app/Livewire/Forms/LoginForm.php) aplica *rate limiting* por `nuip|ip` (5 intentos), valida credenciales, verifica bloqueo individual (`usuario_bloqueado`), restricción temporal por rol (`restriccion_acceso_roles` vía `CheckRoleRestrictionService`), estado de pago (`PaymentService::canAccess()`), e inicializa `school_year` en sesión.
- **Control de acceso por pagos:** [`app/Http/Middleware/PaymentStatus.php`](../app/Http/Middleware/PaymentStatus.php) aplica exclusivamente a estudiantes (no afecta `profesor`, `administrador`, `Super-Admin`, `docente`). Expulsa si `estado_pago == 'no'`, bloquea `matricula` si no ha pagado matrícula y redirige a `dashboard-estudiantes` si ya pagó y visita rutas no permitidas.
- **`Gate::before`:** [`app/Providers/AppServiceProvider.php`](../app/Providers/AppServiceProvider.php) otorga bypass global a `Super-Admin`, salvo cuando una Policy de sistema (como `RolePolicy` para editar/eliminar el propio rol `Super-Admin` o `UsuarioPolicy` para auto-eliminación) aplica restricciones explícitas sobre rutas directas; revisa cada Policy en [rutas-y-permisos.md](./rutas-y-permisos.md).

---

## 4. Seguridad del repositorio y servidor web

- **Eliminación de scripts ajenos:** las puertas traseras del incidente de nov-2026 fueron eliminadas del repositorio en el commit `81c8430` y bloqueadas en [`.gitignore`](../.gitignore) (`/public/**/*.php`, `!/public/index.php`, `/storage/*.php`, `/storage/app/**/*.php`).
- **Protección en Apache:**
  - `.htaccess` raíz bloquea acceso a `.env`, `composer.*`, `package*.json`, `phpunit.xml` y directorios internos (`app|bootstrap|config|database|resources|routes|storage|tests|vendor|.git`).
  - `storage/app/public/.htaccess` (expuesto vía junction `public/storage`) deshabilita listado de índices, CGI y ejecución de PHP (`Require all denied` + `php_flag engine off`).
- **En Nginx:** replicar estas restricciones en la configuración del `server` (ver [despliegue-produccion.md](./despliegue-produccion.md)).
