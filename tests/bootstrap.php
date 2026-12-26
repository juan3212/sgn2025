<?php

/*
|--------------------------------------------------------------------------
| Guarda de aislamiento de base de datos para tests
|--------------------------------------------------------------------------
|
| El .env local apunta a una copia de la base de datos REAL (sgnYYYY).
| Varios tests usan RefreshDatabase (migrate:fresh) o escriben datos de
| prueba, por lo que ejecutarlos contra esa conexion destruiria o ensuciaria
| los datos.
|
| phpunit.xml fuerza DB_CONNECTION/DB_DATABASE hacia una base exclusiva de
| pruebas (`sgn_test`). Si por cualquier motivo el entorno de pruebas apunta a
| otra cosa (variable de entorno del sistema, phpunit.xml editado, otro archivo
| de configuracion), abortamos ANTES de cargar la aplicacion.
|
| Preparar la base de pruebas (una sola vez):
|   CREATE DATABASE sgn_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
|   DB_DATABASE=sgn_test DB_ENGINE=InnoDB php artisan migrate --force
|
*/

require __DIR__.'/../vendor/autoload.php';

$read = static function (string $key): ?string {
    $value = getenv($key);

    if ($value === false || $value === '') {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    }

    return is_string($value) && $value !== '' ? $value : null;
};

$connection = $read('DB_CONNECTION');
$database = $read('DB_DATABASE');
$dbUrl = $read('DB_URL');

$isSqliteMemory = $connection === 'sqlite' && $database === ':memory:';
$isTestMysql = in_array($connection, ['mysql', 'mariadb'], true)
    && is_string($database)
    && preg_match('/^sgn_test[A-Za-z0-9_]*$/', $database) === 1;

$hasUnsafeDbUrl = false;
if ($dbUrl !== null) {
    $urlPath = ltrim((string) parse_url($dbUrl, PHP_URL_PATH), '/');
    $hasUnsafeDbUrl = preg_match('/^sgn_test[A-Za-z0-9_]*$/', $urlPath) !== 1;
}

if ((! $isSqliteMemory && ! $isTestMysql) || $hasUnsafeDbUrl) {
    fwrite(STDERR, PHP_EOL.'[ABORTADO] Los tests solo pueden ejecutarse contra una base de datos aislada.'.PHP_EOL
        .'DB_CONNECTION='.var_export($connection, true).' DB_DATABASE='.var_export($database, true).' DB_URL='.var_export($dbUrl, true).PHP_EOL
        .'Esperado: DB_CONNECTION=mysql con DB_DATABASE=sgn_test (o sqlite :memory:) y sin DB_URL a una BD real. Ver phpunit.xml.'.PHP_EOL
        .'Esta proteccion evita que los tests modifiquen o borren la copia de la base de datos real.'.PHP_EOL.PHP_EOL);
    exit(1);
}
