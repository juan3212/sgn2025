# Procedimiento de despliegue: B5 (`usuarios.retirado`)

## Contexto operativo (multi-BD `sgn{YYYY}` y colas)

El middleware `SetDatabaseConnection` cambia dinámicamente el esquema MySQL a `sgn{YYYY}` según el ciclo escolar (`school_year`), y el global scope `usuarioRetirado` de `App\Models\Usuario` filtra ahora por `usuarios.retirado = 0` en todas las consultas sobre `Usuario` (incluyendo resolución de sesión autenticada y jobs en cola).

Por ello, la migración `2026_12_26_053407_add_retirado_column_to_usuarios_table.php` **debe aplicarse en todos los esquemas `sgn{YYYY}` activos e históricos**, y los workers de cola deben reiniciarse para evitar que código previo escriba únicamente en `usuario_retirado` dejando desfasada la columna `usuarios.retirado`.

## Checklist de despliegue (ventana de mantenimiento)

1. **Activar modo mantenimiento**
   ```bash
   php artisan down
   ```

2. **Listar todos los esquemas `sgn{YYYY}` existentes**
   ```sql
   SHOW DATABASES LIKE 'sgn%';
   ```

3. **Respaldar cada esquema `sgn{YYYY}` antes de migrar**
   ```bash
   mysqldump -h 127.0.0.1 -P 3306 -u root --single-transaction --routines --triggers sgn2025 > sgn2025_pre_b5.sql
   mysqldump -h 127.0.0.1 -P 3306 -u root --single-transaction --routines --triggers sgn2026 > sgn2026_pre_b5.sql
   ```
   *(Repetir para cada esquema `sgn{YYYY}` existente).*

4. **Aplicar la migración en todos los esquemas `sgn{YYYY}` (activos e históricos)**
   - En Linux/Bash:
     ```bash
     for db in sgn2025 sgn2026; do
       DB_DATABASE="$db" php artisan migrate \
         --path=database/migrations/2026_12_26_053407_add_retirado_column_to_usuarios_table.php \
         --force
     done
     ```
   - En Windows PowerShell:
     ```powershell
     foreach ($db in @('sgn2025', 'sgn2026')) {
       $env:DB_DATABASE = $db
       php artisan migrate --path=database/migrations/2026_12_26_053407_add_retirado_column_to_usuarios_table.php --force
     }
     Remove-Item Env:\DB_DATABASE
     ```

5. **Desplegar el código nuevo y refrescar cachés**
   ```bash
   php artisan optimize:clear
   php artisan optimize
   ```

6. **Reiniciar workers de cola**
   ```bash
   php artisan queue:restart
   ```
   Confirmar que el supervisor / gestor de procesos levante workers nuevos con el código desplegado.

7. **Re-ejecución idempotente del backfill (solo si se migró sin ventana de mantenimiento)**
   Si por necesidad operativa la migración se aplicó antes del despliegue del código o del `queue:restart`, cerrar la ventana de desincronización re-sincronizando `usuarios.retirado` contra `usuario_retirado` en cada esquema `sgn{YYYY}`:
   ```sql
   UPDATE usuarios u
   INNER JOIN usuario_retirado ur ON ur.usuario_id = u.id
   SET u.retirado = 1
   WHERE u.retirado = 0;

   UPDATE usuarios u
   LEFT JOIN usuario_retirado ur ON ur.usuario_id = u.id
   SET u.retirado = 0
   WHERE u.retirado = 1 AND ur.usuario_id IS NULL;
   ```

8. **Verificación post-despliegue en cada esquema `sgn{YYYY}`**
   ```sql
   SHOW COLUMNS FROM usuarios LIKE 'retirado';
   SHOW INDEX FROM usuarios WHERE Key_name = 'usuarios_retirado_index';
   EXPLAIN SELECT * FROM usuarios WHERE retirado = 1;
   ```

9. **Desactivar modo mantenimiento**
   ```bash
   php artisan up
   ```

## Rollback

En caso de revertir el despliegue:

1. `php artisan down`
2. Revertir el código al release anterior y ejecutar `php artisan optimize:clear && php artisan optimize`.
3. Ejecutar `migrate:rollback` de la migración en **todos** los esquemas `sgn{YYYY}` (`down()` respalda en `usuario_retirado` con `insertOrIgnore` cualquier usuario con `retirado = 1` antes de eliminar el índice y la columna):
   ```bash
   DB_DATABASE="$db" php artisan migrate:rollback \
     --path=database/migrations/2026_12_26_053407_add_retirado_column_to_usuarios_table.php \
     --step=1 \
     --force
   ```
4. `php artisan queue:restart`
5. `php artisan up`
