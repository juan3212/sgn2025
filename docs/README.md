# Documentación Técnica — `sgn2025`

**`sgn2025`** es un Sistema de Gestión de Notas y Matrículas escolares construido sobre **Laravel 11**, **Livewire 3** (+ Volt), **MySQL** multi-ciclo (`sgnYYYY`), **Spatie Laravel Permission**, **Maatwebsite Excel** y **Yajra DataTables**.

---

## Mapa de documentación

### Arquitectura y diseño
1. [Arquitectura General y Multi-BD (`docs/arquitectura.md`)](./arquitectura.md) — Stack tecnológico, capas del sistema, ciclo de vida de una petición, arquitectura multi-ciclo escolar (`SchoolDatabaseManager` y `SetDatabaseConnection`), diagramas de componentes.
2. [Módulos y Flujos de Negocio (`docs/modulos-y-flujos.md`)](./modulos-y-flujos.md) — Académico y cálculo de notas en lote (B1), Boletines y Certificados, Matrículas y Contratos (B6 + `MatriculaAuthorizationService`), Usuarios/Roles/Permisos, Pagos y Facturación Electrónica, Informes y Transición anual de ciclos.
3. [Base de Datos y Migraciones (`docs/base-de-datos.md`)](./base-de-datos.md) — Diagrama ER, catálogo completo de tablas y migraciones, índices `UNIQUE`, global scope `usuarioRetirado` (B5), seeders y consideraciones multi-BD / motor InnoDB vs. MyISAM.
4. [Catálogo de Rutas, Policies y Permisos (`docs/rutas-y-permisos.md`)](./rutas-y-permisos.md) — Inventario de rutas (`routes/web.php` y `routes/auth.php`), las 6 Policies, middlewares y matriz real de roles (`Super-Admin`, `administrador`, `finanzas`, `profesor`, `estudiante`, `padre`).
5. [Colas, Almacenamiento y Configuración (`docs/colas-almacenamiento-y-config.md`)](./colas-almacenamiento-y-config.md) — Jobs en segundo plano, middlewares de cola, `DocumentoStorageService`, discos `documentos` / `documentos_s3`, comandos Artisan y variables de entorno.
6. [Guía de Desarrollo y Pruebas (`docs/pruebas-y-desarrollo.md`)](./pruebas-y-desarrollo.md) — Instalación local, convenciones de código, suite de pruebas aislada (217 tests), uso de Pint y notas de seguridad del repositorio.

### Runbooks operativos existentes
- [Despliegue y operación en producción (`docs/despliegue-produccion.md`)](./despliegue-produccion.md) — Checklist completo, endurecimiento Apache/Nginx, workers Supervisor/NSSM, smoke tests y evolución hacia Redis/S3.
- [Despliegue de B5 — columna `usuarios.retirado` (`docs/despliegue-b5-usuario-retirado.md`)](./despliegue-b5-usuario-retirado.md) — Procedimiento de migración y rollback multi-BD `sgnYYYY`.
- [Aislamiento de BD para pruebas (`docs/pruebas-aislamiento-bd.md`)](./pruebas-aislamiento-bd.md) — Configuración de `sgn_test`, guarda `tests/bootstrap.php` y comandos de ejecución.

---

## Inicio rápido (entorno local)

```powershell
# 1. Instalar dependencias
composer install
npm install

# 2. Configurar entorno
Copy-Item .env.example .env
php artisan key:generate

# 3. Compilar assets frontend
npm run build   # o: npm run dev

# 4. Levantar servidor, worker de colas y Vite (composer.json)
composer dev
```

> [!IMPORTANT]
> Para ejecutar los tests **nunca** apuntes a una base de datos real (`sgnYYYY`). Usa siempre la base aislada `sgn_test` descrita en [pruebas-aislamiento-bd.md](./pruebas-aislamiento-bd.md).

---

## Resumen del stack

| Capa | Tecnología | Versión (`composer.json` / `package.json`) |
|---|---|---|
| Lenguaje | PHP | `^8.2` (plataforma bloqueada en `8.3.36`; local `8.4.15`) |
| Framework | Laravel | `^11.31` |
| Interfaz reactiva | Livewire + Volt | `^3.4` / `^1.0` |
| Autenticación / Starter | Laravel Breeze (adaptado a `Usuario` + `nuip`) | `^2.3` |
| Autorización (RBAC) | `spatie/laravel-permission` | `^6.15` |
| Tablas server-side | `yajra/laravel-datatables-*` | `^11.x` |
| Excel / CSV | `maatwebsite/excel` | `^3.1` |
| Frontend / Build | Tailwind CSS + Vite + jQuery + Axios | `^3.1` / `^6.0.11` / `^3.7` / `^1.7.4` |
| Testing | Pest + `pest-plugin-laravel` | `^3.7` / `^3.1` |
| Estilo de código | Laravel Pint | `^1.13` |
| Base de datos | MySQL / MariaDB (una BD por año escolar: `sgnYYYY`) | MySQL 8.4 en WAMP local |
