# Runbook de Despliegue y Operación en Producción — `sgn2025`

Este documento consolida el procedimiento seguro de despliegue tras las **Fases A, B y el endurecimiento de seguridad post-revisión** (`fix/post-review-seguridad`), incluyendo operación de colas obligatorias, migración multi-BD (`sgnYYYY`) y endurecimiento del servidor web.

---

## 1. Requisitos previos y seguridad del servidor (incidente nov-2026)

1. **Verificar ausencia de puertas traseras en producción**
   Confirmar que no existan en el servidor ninguno de estos archivos ni en raíz, ni en `public/`, ni en `storage/`:
   - `lj.php`, `fx1337.php`, `bootstrap.cache.php`, `$C`
   - Revisar también `public/storage/` y `storage/app/public/` buscando cualquier archivo `.php`.

2. **Bloquear ejecución de PHP en `public/storage` y directorios internos**
   - **Apache:** asegurar `AllowOverride All` sobre `public/` y la raíz del proyecto para que apliquen `public/.htaccess`, `.htaccess` y `storage/app/public/.htaccess` (versionados en git).
   - **Nginx:** `.htaccess` **no** aplica; añadir explícitamente dentro del bloque `server`:
     ```nginx
     location ~* ^/storage/.*\.(php|phtml|phar|cgi|pl|sh)$ {
         deny all;
     }

     location ~ /\.(?!well-known).* {
         deny all;
     }
     ```

3. **Rotación de credenciales (recomendado si `lj.php` llegó a ser accesible en producción)**
   - Rotar contraseña de MySQL, credenciales SMTP/servicios externos y valorar rotación de `APP_KEY` (`php artisan key:generate` invalidará sesiones activas y cookies cifradas).

4. **Binarios requeridos para `CrearNuevoCicloJob`**
   - `mysqldump` y `mysql` deben estar accesibles en el `PATH` del usuario que ejecuta el worker de colas (en servidores Windows/WAMP añadir el directorio `bin` de MySQL, p. ej. `C:\wamp64\bin\mysql\mysql8.4.7\bin`, al `PATH` del servicio).

---

## 2. Variables de entorno (`.env` de producción)

Verificar antes del despliegue:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://tu-dominio-produccion.com

# Base de datos del ciclo escolar activo (patrón sgnYYYY)
DB_CONNECTION=mysql
DB_DATABASE=sgn2026

# Colas obligatorias (imports Excel, exports y creación de ciclo)
QUEUE_CONNECTION=database
# Opcional si se usa Redis (Fase C):
# SESSION_DRIVER=redis
# CACHE_STORE=redis
# QUEUE_CONNECTION=redis

# Almacenamiento de documentos (local privado por defecto; s3 para multi-nodo)
FILESYSTEM_DISK=local
DOCUMENTOS_DISK=documentos
```

> **Nota sobre `config:cache`:** ya no existen llamadas a `env()` fuera de `config/`, por lo que `php artisan optimize` es seguro en producción.

---

## 3. Procedimiento de despliegue paso a paso (ventana de mantenimiento)

### Paso 1 — Respaldo obligatorio de TODOS los esquemas `sgnYYYY`
Listar los esquemas existentes:
```sql
SHOW DATABASES LIKE 'sgn%';
```
Respaldar **cada** esquema antes de desplegar:
```bash
mysqldump -h 127.0.0.1 -P 3306 -u root -p --single-transaction --routines --triggers sgn2025 > /backups/sgn2025_pre_deploy.sql
mysqldump -h 127.0.0.1 -P 3306 -u root -p --single-transaction --routines --triggers sgn2026 > /backups/sgn2026_pre_deploy.sql
```

### Paso 2 — Activar mantenimiento, actualizar código y limpiar caché de configuración
```bash
php artisan down
git pull origin main
composer install --no-dev --optimize-autoloader
npm ci && npm run build
# Limpiar config cacheada ANTES del bucle multi-BD para que Laravel respete DB_DATABASE="$db"
php artisan optimize:clear
```

### Paso 3 — Aplicar migraciones en TODOS los esquemas `sgnYYYY` (activos e históricos)
Seguir el detalle completo de la migración B5 (`usuarios.retirado`) en [`docs/despliegue-b5-usuario-retirado.md`](./despliegue-b5-usuario-retirado.md):

```bash
# Linux/Bash (repetir por cada esquema sgnYYYY; requiere config:clear previo)
for db in sgn2025 sgn2026; do
  DB_DATABASE="$db" php artisan migrate --force
done
```

### Paso 4 — Verificar roles y permisos críticos en cada `sgnYYYY`
Confirmar que existen en `permissions` y `roles` los permisos exigidos por las rutas endurecidas:
- Permisos clave: `administrar facturacion`, `administrar pagos`, `administracion general`, `administrar materias`, `administrar notas`, `administrar usuarios`, `ver usuarios`.
- Roles clave: `Super-Admin`, `finanzas`, `profesor`, `estudiante`, `padre` (y `administrador` si aplica).

```sql
SELECT r.name AS rol, p.name AS permiso
FROM roles r
LEFT JOIN role_has_permissions rp ON rp.role_id = r.id
LEFT JOIN permissions p ON p.id = rp.permission_id
ORDER BY r.id, p.id;
```

Si falta algún permiso/rol en un esquema nuevo, revisar [`database/seeders/RolesSeeder.php`](../database/seeders/RolesSeeder.php) antes de sembrarlo.

### Paso 5 — Optimizar cachés, reiniciar workers y levantar servicio
```bash
php artisan optimize:clear
php artisan optimize
php artisan permission:cache-reset
php artisan queue:restart
php artisan up
```

---

## 4. Configuración de workers de colas (obligatorio)

Las importaciones de usuarios (`ImportarArchivoJob`), exportaciones en cola (`ExportarArchivoJob`) y la transición anual (`CrearNuevoCicloJob`) se despachan a la conexión **`database_long`** (cola `heavy`, `retry_after = 1900`), mientras que otros jobs usan `default`.

Deben mantenerse activos **dos procesos worker** (o al menos uno dedicado a `heavy` y otro a `default`) siempre apuntando a la **BD escolar base** (`DB_DATABASE` del `.env`), ya que `SchoolDatabaseManager::dispatchOnQueueDatabase()` encola ahí los jobs incluso si el usuario cambió de ciclo en sesión.

### Linux — Supervisor (`/etc/supervisor/conf.d/sgn-workers.conf`)
```ini
[program:sgn-worker-default]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/sgn2025/artisan queue:work database --queue=default --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/sgn2025/storage/logs/worker-default.log
stopwaitsecs=120

[program:sgn-worker-heavy]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/sgn2025/artisan queue:work database_long --queue=heavy --sleep=3 --tries=1 --timeout=1800 --max-time=3600
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=1
redirect_stderr=true
stdout_logfile=/var/www/sgn2025/storage/logs/worker-heavy.log
stopwaitsecs=1900
```

Aplicar cambios en Supervisor:
```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

### Windows (entorno local / servidor Windows)
Usar **NSSM** (Non-Sucking Service Manager) o el Programador de Tareas al arranque ejecutando:
```powershell
php C:\wamp64\www\sgn2025\artisan queue:work database_long --queue=heavy --sleep=3 --tries=1 --timeout=1800
php C:\wamp64\www\sgn2025\artisan queue:work database --queue=default --sleep=3 --tries=3
```

> **Importante tras cada deploy:** ejecutar siempre `php artisan queue:restart` para que los workers carguen el código nuevo sin abortar jobs en curso.

---

## 5. Smoke test post-despliegue

Verificar manualmente con usuarios reales (o de prueba) inmediatamente tras `php artisan up`:

1. **Seguridad:**
   - `GET /lj.php`, `GET /public/lj.php` y `GET /storage/test.php` devuelven 404/403.
   - Invitado en `/informes`, `/certificados/1`, `/documentos/ver/contrato/1` redirige a `/login`.
   - Estudiante en `/informes`, `/informes/facturacion-electronica/data`, `/gestion-pagos/data` recibe 403.
2. **Flujos críticos:**
   - Login + cambio de año escolar (`POST /change-year/{year}` con CSRF) y regreso al ciclo actual.
   - `finanzas`: accede a Dashboard Administrador, Gestión de Pagos (cambio de estado por `POST`), Facturación Electrónica (tabla + Excel), listado/edición de estudiantes y contratos de matrícula.
   - `profesor`: guarda una nota (verifica recálculo batch B1 y boletín) y consulta Informes / Certificados.
   - `padre`: accede desde `/dashboard-estudiantes` a Matrícula y visualiza contratos de su hijo vinculado.
   - Importación de prueba con worker `heavy` activo (confirmar banner de confirmación con `transfer_id` y procesamiento en `jobs`/`failed_jobs`).

---

## 6. Evolución recomendada (Fase C — Escala horizontal)

Cuando el tráfico crezca o se requieran múltiples nodos web:
1. Migrar `SESSION_DRIVER`, `CACHE_STORE` y `QUEUE_CONNECTION` a **Redis** (incluyendo `HEAVY_QUEUE_CONNECTION=redis_long`).
2. Configurar `DOCUMENTOS_DISK=documentos_s3` y `livewire.temporary_file_upload.disk='s3'` en `config/livewire.php`.
3. Mantener copias de respaldo automatizadas de cada esquema `sgnYYYY` y monitorear `failed_jobs` y el estado de Supervisor.
