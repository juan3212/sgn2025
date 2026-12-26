# Colas, Almacenamiento y Configuración

---

## 1. Arquitectura de colas (`config/queue.php` y `app/Jobs/`)

Las operaciones pesadas están desacopladas del ciclo HTTP mediante **colas** (`ShouldQueue`). Existen dos conexiones diferenciadas para evitar que tareas largas excedan `retry_after`:

| Conexión | Driver | Cola por defecto | `retry_after` | Uso |
|---|---|---|---|---|
| `database` | `database` | `default` | `90 s` | Jobs ligeros por defecto. |
| `database_long` | `database` | `heavy` | `1900 s` | Importaciones Excel, exportaciones en cola y `CrearNuevoCicloJob`. |
| `redis` / `redis_long` | `redis` | `default` / `heavy` | `90 s` / `1900 s` | Preparadas para escala horizontal (Fase C). |

`SchoolDatabaseManager::resolveHeavyQueueTarget()` selecciona automáticamente `database_long` (o `redis_long`, o el valor de `HEAVY_QUEUE_CONNECTION`).

### Jobs implementados
| Job | Cola | `tries` | `timeout` | Middlewares | Comportamiento |
|---|---|---|---|---|---|
| [`ImportarArchivoJob`](../app/Jobs/ImportarArchivoJob.php) | `heavy` | `1` | `300 s` | `SetSchoolDatabaseConnection` | Ejecuta `UsersImport`, `UsersImportTeachers`, `ChangeGradeImport` o `ChangePasswordImport` desde `imports/queued/`. Actualiza estado de transferencia (`transfer_status:{id}` en caché, TTL 1h). Si falla, mueve el archivo a `imports/failed/`. |
| [`ExportarArchivoJob`](../app/Jobs/ExportarArchivoJob.php) | `heavy` | `1` | `300 s` | `SetSchoolDatabaseConnection` | Genera archivos XLSX/CSV en `exports/queued/` usando `ExportDataService` (`usuarios`, `facturacion`, `informe_materias`). |
| [`CrearNuevoCicloJob`](../app/Jobs/CrearNuevoCicloJob.php) | `heavy` | `1` | `1800 s` | `WithoutSchoolCycleOverlapping`, `SetSchoolDatabaseConnection` | Clona BD con `mysqldump` → `mysql` vía `Symfony Process` (`MYSQL_PWD`), trunca tablas transaccionales, promueve estudiantes y sanea credenciales ante fallos. |

### Servicio de transferencias — [`ImportExportQueueService`](../app/Services/ImportExportQueueService.php)
- Valida extensiones permitidas (`xlsx`, `csv`), prefijos seguros y sanitiza nombres contra *path traversal*.
- `obtenerEstadoTransferencia($transferId, $requestedBy)` expone el estado sin revelar rutas internas del disco.
- `limpiarArchivosExpirados()` elimina archivos temporales vencidos en `exports/queued/`, `imports/failed/` e `imports/queued/`.

### Ejecución de workers
Ver configuración completa de **Supervisor (Linux)** y **NSSM (Windows)** en [despliegue-produccion.md](./despliegue-produccion.md#4-configuración-de-workers-de-colas-obligatorio).

```powershell
# Local / Windows
php artisan queue:work database_long --queue=heavy --sleep=3 --tries=1 --timeout=1800
php artisan queue:work database --queue=default --sleep=3 --tries=3
```

---

## 2. Almacenamiento de documentos (`config/filesystems.php`)

Abstraído mediante [`app/Services/DocumentoStorageService.php`](../app/Services/DocumentoStorageService.php) y consumido por `MostrarArchivosController` y `UploadDocument`:

| Disco | Driver | Raíz / Origen | Visibilidad | Uso |
|---|---|---|---|---|
| `documentos` (default) | `local` | `DOCUMENTOS_ROOT` o `storage/app/private` | `private` (`serve => false`) | Documentos privados de estudiantes/acudientes en servidor único. |
| `documentos_s3` | `s3` | `DOCUMENTOS_AWS_*` (fallback a `AWS_*`) | `private` | Almacenamiento de objetos S3/R2/MinIO para múltiples nodos. |
| `local` | `local` | `storage/app/private` | privada | Archivos temporales de Livewire y cola de imports/exports. |
| `public` | `local` | `storage/app/public` (junction `public/storage`) | `public` | Videos instructivos y plantillas públicas (con `.htaccess` bloqueando PHP). |

### Garantías de seguridad en `DocumentoStorageService`
- `normalizePath()` y `normalizeDirectory()` rechazan traversal (`..`), caracteres de control, esquemas URI (`://`), barras vacías y prefijos absolutos.
- En discos locales retorna `BinaryFileResponse` verificando `realpath()` dentro del root del disco y `Cache-Control: private, no-store, max-age=0`.
- En discos remotos retorna `StreamedResponse` con `probeRemoteFile()` para minimizar llamadas `HeadObject`.
- Añade `X-Content-Type-Options: nosniff`, `Content-Security-Policy` restrictivo y degrada `inline` → `attachment` para MIME types fuera de `SAFE_INLINE_MIME_TYPES` (`application/pdf`, `image/jpeg`, `image/png`, `image/webp`).

---

## 3. Comandos Artisan propios (`app/Console/Commands/`)

| Comando | Firma | Descripción |
|---|---|---|
| `CrearNuevoCiclo` | `app:crear-nuevo-ciclo {year} {--sync} {--requested-by=}` | Encola (o ejecuta en modo `--sync`) la creación y promoción del nuevo ciclo `sgn{year}`. |
| `MakeServiceCommand` | `make:service {name}` | Genera una clase de servicio vacía en `app/Services/{name}.php`. |

---

## 4. Variables de entorno relevantes

| Variable | Por defecto | Descripción |
|---|---|---|
| `APP_ENV` / `APP_DEBUG` | `local` / `true` | En producción usar `production` y `false`. |
| `DB_CONNECTION` / `DB_DATABASE` | `mysql` / `sgn2025` | BD escolar base (inmutable en `database.default_school_database`). |
| `DB_ENGINE` | `null` | Motor de tablas para migraciones (en tests se fuerza `InnoDB`). |
| `DB_SCHEMA_CACHE_STORE` | `null` (fallback `file`) | Store de caché desacoplado de MySQL para existencia de esquemas y locks. |
| `DB_SCHEMA_CACHE_TTL` | `300` | TTL en segundos para caché positiva de `INFORMATION_SCHEMA.SCHEMATA`. |
| `QUEUE_CONNECTION` | `database` | Conexión de cola estándar (`database`, `redis`, `sync`). |
| `HEAVY_QUEUE_CONNECTION` | `null` (auto `database_long`/`redis_long`) | Conexión para jobs largos (`retry_after = 1900`). |
| `DB_LONG_QUEUE` / `DB_LONG_QUEUE_RETRY_AFTER` | `heavy` / `1900` | Nombre y `retry_after` de la cola pesada en BD. |
| `CACHE_STORE` / `SESSION_DRIVER` | `database` / `database` | Recomendado migrar a `redis` en Fase C. |
| `DOCUMENTOS_DISK` | `documentos` | Disco activo para `DocumentoStorageService` (`documentos` o `documentos_s3`). |
| `DOCUMENTOS_ROOT` | `storage/app/private` | Ruta raíz para el disco local privado de documentos. |
| `DOCUMENTOS_AWS_*` | fallback a `AWS_*` | Credenciales/bucket/endpoint para `documentos_s3`. |

> **Compatibilidad con `config:cache`:** todas las llamadas a `env()` están restringidas a `config/*.php`. Ejecutar `php artisan optimize` en producción es seguro (recuerda ejecutar `php artisan optimize:clear` antes de correr migraciones en un bucle `DB_DATABASE="$db"`).
