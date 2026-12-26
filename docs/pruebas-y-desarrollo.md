# Guía de Desarrollo y Pruebas

---

## 1. Requisitos del entorno local

- **PHP:** `>= 8.2` (plataforma Composer fijada en `8.3.36`; WAMP local verificado con PHP `8.4.15`).
- **Composer:** `2.x`.
- **Node.js & npm:** para Vite `6.x` y Tailwind CSS `3.x`.
- **MySQL / MariaDB:** con acceso a `sgn_test` para pruebas (y `mysqldump`/`mysql` en `PATH` si se ejecuta `app:crear-nuevo-ciclo`).

---

## 2. Suite de pruebas (Pest / PHPUnit)

El proyecto cuenta con **217 pruebas** (`2,150 aserciones`) distribuidas en:

| Área | Archivos principales | Estrategia de BD |
|---|---|---|
| Seguridad y rutas | `tests/Feature/RutasProtegidasTest.php`, `tests/Feature/GestionPagosChangeStateTest.php` | `RefreshDatabase` sobre `sgn_test` / SQLite `:memory:`. |
| Validación de Matrícula | `tests/Feature/Livewire/Matriculas/MatriculaValidationTest.php` | `RefreshDatabase` sobre `sgn_test`. |
| Autenticación | `tests/Unit/Auth/LoginTest.php` | `DatabaseTransactions` sobre `sgn_test`. |
| Notas y Boletines (B1/A8–A10) | `GuardarNotasBatchTest`, `CalcularNotasServiceTest`, `NotaFinalServiceTest`, `CargasMasivasNotasBoletinTest`, `BoletinTest`, `NotasPeriodoTest`, `BoletinesControllerCommentsTest` | `DatabaseTransactions` sobre `sgn_test`. |
| Informes y cambio de grado (B3) | `InformeNotasServiceTest`, `CambiarGradoUsuarioServiceTest` | `DatabaseTransactions` sobre `sgn_test`. |
| Colas, ciclo y multi-BD (A5/B2) | `ImportExportQueueTest`, `CrearNuevoCicloTest`, `SetDatabaseConnectionTest` | SQLite `:memory:` + fakes de `Queue`/`Storage`/`Excel`/`Process`. |
| Policies (B4) | `ActividadPolicyTest`, `CompetenciaPolicyTest`, `MateriaPolicyTest`, `RolePermissionPolicyTest`, `UsuarioPolicyTest` | SQLite `:memory:`. |
| Storage y Global Scope (B5/B6) | `DocumentoStorageTest`, `UsuarioRetiradoScopeTest` | SQLite `:memory:` / `Storage::fake`. |

### Protección de datos reales (obligatorio)
[`tests/bootstrap.php`](../tests/bootstrap.php) y [`phpunit.xml`](../phpunit.xml) garantizan que **ningún test** se ejecute contra `sgn2025`/`sgn2026`:
- `phpunit.xml` fuerza `DB_CONNECTION=mysql`, `DB_DATABASE=sgn_test`, `DB_ENGINE=InnoDB` y `DB_URL=""`.
- `tests/bootstrap.php` aborta antes de arrancar Laravel si `DB_DATABASE` no coincide con `sgn_test*` (o `sqlite :memory:`) o si `DB_URL` apunta a otro esquema.
- `SchoolDatabaseManager::usesSchoolCycles()` desactiva el cambio de ciclo cuando la BD base no sigue `sgnYYYY`.

Consulta la preparación inicial paso a paso en [pruebas-aislamiento-bd.md](./pruebas-aislamiento-bd.md).

### Comandos habituales
```powershell
# Ejecutar toda la suite
php artisan test

# Ejecutar un archivo específico
php artisan test tests/Feature/RutasProtegidasTest.php

# Verificar estilo de código (Laravel Pint)
.\vendor\bin\pint --test

# Formatear archivos modificados
.\vendor\bin\pint ruta/al/archivo.php
```

---

## 3. Convenciones de código y seguridad

1. **Sin `env()` fuera de `config/`:** leer siempre mediante `config('...')`.
2. **Autorización en doble capa:** proteger rutas con middleware (`auth`, `permission:`, `role_or_permission:`, `can:`) **y** validar defensivamente dentro de controladores/componentes Livewire (`Gate::authorize`, Policies o `MatriculaAuthorizationService`).
3. **Livewire 3:** marcar siempre como `#[Locked]` cualquier ID, clave o rol (`$estudianteId`, `$usuarioId`, `$tipoUsuario`, `$role`, etc.) y mantener helpers internos como `protected` o `private`.
4. **Notas y operaciones masivas:** usar los métodos batch de `NotaFinalService` y `CalcularNotasService` (`upsert()` en chunks de `500`) en lugar de `updateOrInsert` en bucles.
5. **Mutaciones con `POST`/`DELETE` y CSRF:** nunca exponer cambios de estado por `GET`.
6. **Archivos y almacenamiento:** pasar siempre por `DocumentoStorageService` (nunca `response()->file()` ni rutas directas concatenadas).
7. **Pruebas:** al añadir tests en `tests/Feature`, asumir `RefreshDatabase` sobre `sgn_test`; en `tests/Unit/Services`, preferir `DatabaseTransactions` o SQLite `:memory:`. En tests de rutas protegidas, verificar `assertOk()` (`200`) con fixtures reales para no enmascarar errores `500`.
8. **Git e higiene:** mantener fuera del control de versiones scripts `.php` sueltos en raíz, `public/` o `storage/` (protegido por `.gitignore`). No commitear archivos `.env` ni volcados `.sql`.

---

## 4. Referencia cruzada de documentos

| Necesidad | Documento |
|---|---|
| Entender capas y multi-BD | [arquitectura.md](./arquitectura.md) |
| Seguir un flujo funcional o servicio | [modulos-y-flujos.md](./modulos-y-flujos.md) |
| Revisar tablas, índices y migraciones | [base-de-datos.md](./base-de-datos.md) |
| Consultar rutas, roles y Policies | [rutas-y-permisos.md](./rutas-y-permisos.md) |
| Configurar colas, discos y `.env` | [colas-almacenamiento-y-config.md](./colas-almacenamiento-y-config.md) |
| Preparar la BD `sgn_test` | [pruebas-aislamiento-bd.md](./pruebas-aislamiento-bd.md) |
| Desplegar migración B5 en `sgnYYYY` | [despliegue-b5-usuario-retirado.md](./despliegue-b5-usuario-retirado.md) |
| Desplegar y operar en producción | [despliegue-produccion.md](./despliegue-produccion.md) |
