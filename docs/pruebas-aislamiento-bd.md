# Pruebas automáticas — aislamiento de base de datos

> [!CAUTION]
> El `.env` local apunta a una **copia de la base real** (`sgn2026`). Los tests **nunca** deben usarla.

## Cómo está aislado
- `phpunit.xml` fuerza (`force="true"`) `DB_CONNECTION=mysql`, `DB_DATABASE=sgn_test` y `DB_ENGINE=InnoDB`.
- `tests/bootstrap.php` **aborta** la ejecución si la base no es `sgn_test*` (o SQLite en memoria). Cualquier `sgnYYYY` queda rechazada antes de cargar Laravel.
- `SchoolDatabaseManager::usesSchoolCycles()` desactiva el cambio de ciclo `sgnYYYY` del middleware `SetDatabaseConnection` cuando la base configurada no sigue ese patrón (p. ej. `sgn_test`), por lo que ninguna petición HTTP de un test puede saltar a una base real.
- `config/database.php` lee `DB_ENGINE` (por defecto `null`: sin cambios en producción). Se necesita InnoDB porque el MySQL local usa MyISAM por defecto y los tests usan transacciones.

## Preparar la base de pruebas (una sola vez)
```powershell
# 1) Crear la base vacía
mysql -u root -p -e "CREATE DATABASE sgn_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
# 2) Construir el esquema con las migraciones
$env:DB_DATABASE='sgn_test'; $env:DB_ENGINE='InnoDB'; php artisan migrate --force
```
Para reconstruirla: `DROP DATABASE sgn_test;` y repetir los pasos anteriores.

## Ejecutar
```powershell
php artisan test            # o: vendor\bin\pest
vendor\bin\pint --test
```

## Notas
- Los roles/permisos **no** están sembrados en `sgn_test`; cada test crea los que necesita.
- Los tests de `tests/Feature` usan `RefreshDatabase` (solo sobre `sgn_test`); los de `tests/Unit/Services` usan `DatabaseTransactions`.
- Se eliminaron los tests de plantilla Breeze (`Auth/*`, `ProfileTest`, `ExampleTest`): probaban un modelo `User` con `email` que esta app no usa. El login real se cubre en `tests/Unit/Auth/LoginTest.php`.
- `tests/Feature/RutasProtegidasTest.php` verifica que informes, facturación, certificados, pagos y planillas de notas rechacen a invitados, estudiantes y padres.
