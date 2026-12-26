# Catálogo de Rutas, Policies y Permisos

El sistema registra **80 rutas** en `routes/web.php` y `routes/auth.php`. Todas las rutas web pasan por el middleware global [`SetDatabaseConnection`](../app/Http/Middleware/SetDatabaseConnection.php).

---

## 1. Matriz real de roles y permisos

| Rol | Permisos asignados en `sgn2026` / `RolesSeeder` | Acceso principal |
|---|---|---|
| **`Super-Admin`** | Bypass global vía `Gate::before` (`AppServiceProvider`) | Acceso total; no puede auto-eliminarse ni borrar/editar el rol `Super-Admin`. Único rol para `POST /crear-ciclo`. |
| **`administrador`** | Bypass administrativo en Policies y controladores con `role_or_permission:administrador|...` | Informes, facturación, certificados, materias, actividades, competencias, usuarios y roles (no `Super-Admin`, no auto-eliminación). Rutas con solo `permission:` requieren asignación explícita. |
| **`finanzas`** | `administrar usuarios`, `administrar pagos`, `administrar facturacion`, `administracion general` | Dashboard admin, cambio de ciclo (`POST /change-year`), gestión de pagos, facturación electrónica, matrícula/contratos y CRUD de estudiantes/padres (bloqueado en informes académicos, certificados, profesores y roles privilegiados). |
| **`profesor`** | `administrar grados`, `administrar grupos`, `administrar actividades`, `administrar notas`, `administrar competencias`, `administrar materias` | Materias/actividades/competencias propias, planillas y guardado de notas, boletines, informes académicos y certificados (bloqueado en pagos, facturación, cambio de ciclo y usuarios). |
| **`estudiante`** | `ver materias`, `ver notas` | Dashboard estudiantil, su propia matrícula, su propio boletín y documentos de sí mismo / padres vinculados. |
| **`padre`** | `administrar estudiantes` | Dashboard estudiantil, matrícula y contratos/documentos de hijos vinculados en `usuario_has_child`. |

---

## 2. Policies (`app/Policies/`)

Registradas por auto-descubrimiento de Laravel:

| Policy | Modelo | Reglas clave |
|---|---|---|
| [`MateriaPolicy`](../app/Policies/MateriaPolicy.php) | `Materia` | Admin (`Super-Admin`/`administrador`) total; profesor gestiona solo materias donde `profesor_id == user->id`; estudiante consulta materias de su grado/grupo. |
| [`ActividadPolicy`](../app/Policies/ActividadPolicy.php) | `Actividad` | Valida titularidad sobre la `Materia` padre (`ownsMateria`) para crear/editar/eliminar; lectura para admin, dueño o estudiante del grupo. |
| [`CompetenciaPolicy`](../app/Policies/CompetenciaPolicy.php) | `Competencia` | Admin total; profesor gestiona competencias donde `profesor_id == user->id`; estudiante consulta las vinculadas a su grado/grupo. |
| [`UsuarioPolicy`](../app/Policies/UsuarioPolicy.php) | `Usuario` | Jerarquía estricta: nadie puede auto-eliminarse; `administrador` no toca `Super-Admin`; no-admin con `administrar usuarios` (ej. `finanzas`) gestiona/asigna solo permisos de `END_USER_PERMISSIONS` (`ver materias`, `ver notas`, `administrar estudiantes`), bloqueando `PRIVILEGED_PERMISSIONS` (`administracion general`, `administrar usuarios`, `administrar roles`, `administrar permisos`, `administrar pagos`, `administrar facturacion`). |
| [`RolePolicy`](../app/Policies/RolePolicy.php) | `Spatie\Permission\Models\Role` | Protege `Super-Admin` (inmutable/no eliminable) y restringe `administrador` a `Super-Admin`. Bloquea delegación de `NON_ADMIN_RESTRICTED_PERMISSIONS` (`administracion general`, `administrar pagos`, `administrar facturacion`, `administrar permisos`, `administrar roles`, `administrar usuarios`). |
| [`PermissionPolicy`](../app/Policies/PermissionPolicy.php) | `Spatie\Permission\Models\Permission` | Acceso a admin o usuarios con `administrar permisos` / `administrar roles`. |

---

## 3. Rutas web (`routes/web.php`)

### Públicas / Autenticación (`routes/auth.php`)
| Método | URI | Middleware | Destino / Notas |
|---|---|---|---|
| `GET` | `landing`, `fotos` | `web` | Vistas públicas. |
| `GET` | `login`, `register`, `forgot-password`, `reset-password/{token}` | `guest` | Componentes Livewire Volt (`pages.auth.*`). |
| `GET` | `verify-email`, `confirm-password` | `auth` | Livewire Volt. |
| `GET` | `verify-email/{id}/{hash}` | `auth`, `signed`, `throttle:6,1` | `VerifyEmailController`. |

### Inicio, Dashboard y Sistema
| Método | URI | Nombre | Middleware / Autorización |
|---|---|---|---|
| `GET` | `/` | `home` | `auth`, `paymentStatus` |
| `GET` | `dashboard` | `dashboard` | `auth`, `paymentStatus` |
| `GET` | `profile` | `profile` | `auth` |
| `GET` | `dashboard-administrador` | `dashboard-administrador` | `auth`, `permission:administracion general` |
| `GET` | `dashboard-estudiantes/{estudianteId?}` | `dashboard-estudiantes` | `auth` |
| `POST` | `crear-ciclo` | `crear.ciclo` | `auth`, `verified`, `role:Super-Admin` |
| `POST` | `change-year/{year}` | `change-year` | `auth`, `verified`, `permission:administracion general` (`\d{4}`, CSRF, valida `schemaExists()`) |

### Usuarios e Importaciones
| Método | URI | Nombre | Middleware / Autorización |
|---|---|---|---|
| `GET` | `usuarios` | `usuarios` | `auth`, `can:viewAny,Usuario` |
| `GET` | `usuarios/data` | `user.data` | `auth` (+ `Gate::authorize` en `UsuariosController`) |
| `GET` | `create-user` | `create-user` | `auth`, `can:create,Usuario` |
| `GET` | `edit-user/{userId?}` | — | `auth` (+ `Gate::authorize` en `UsuariosController::edit`) |
| `DELETE` | `usuarios/{usuario}` | `usuarios.destroy` | `auth` (+ `UsuarioPolicy::delete`) |
| `POST` | `usuarios/bulk-delete` | `usuarios.bulk-destroy` | `auth` (+ `UsuarioPolicy::deleteAny` + atómico) |
| `GET` | `usuarios/import` | `users.import.form` | `auth`, `can:create,Usuario` |
| `POST` | `usuarios/import`, `import-teachers`, `import-grades`, `import-change-password` | `users.import*` | `auth`, `can:create,Usuario` (encola en `heavy`) |
| `GET` | `users/template` | `users.template` | `auth`, `can:create,Usuario` |

### Roles y Permisos
| Método | URI | Nombre | Middleware / Autorización |
|---|---|---|---|
| `GET` | `gestion-roles` | `gestion-roles` | `auth`, `can:viewAny,Role` |
| `GET` | `gestion-roles/data` | `gestion-roles.data` | `auth` (+ `RolePolicy::viewAny`) |
| `GET` | `create-role/{role?}` | `create-role` | `auth` (+ `RolePolicy::create/update`) |
| `DELETE` | `gestion-roles/{role}` | `gestion-roles.destroy` | `auth` (+ `RolePolicy::delete`) |
| `GET` | `gestion-permisos` | `gestion-permisos` | `auth`, `can:viewAny,Permission` |
| `GET` | `gestion-permisos/data` | `gestion-permisos.data` | `auth` (+ `PermissionPolicy::viewAny`) |
| `DELETE` | `gestion-permisos/{permission}` | `gestion-permisos.destroy` | `auth` (+ `PermissionPolicy::delete`) |

### Académico, Actividades, Competencias, Periodos y Notas
| Método | URI | Nombre | Middleware / Autorización |
|---|---|---|---|
| `GET` | `materias/data`, `create-materia`, `edit/materias/{materia}` | `materias.*` | `auth` (+ `MateriaPolicy`) |
| `DELETE` | `materias/{materia}` | `materias.destroy` | `auth` (+ `MateriaPolicy::delete`) |
| `POST` | `materias/bulk-delete` | `materias.bulk-destroy` | `auth` (+ `MateriaPolicy`) |
| `GET` | `materia/{materia}` | `materia` | `auth` (+ `MateriaPolicy::view`) |
| `GET` | `competencias`, `competencias/data`, `create-competencia`, `edit/competencias/{competencia}`, `tablaCompetenciasEdit/{id}`, `competenciasMateria` | `competencias.*` | `auth` (+ `CompetenciaPolicy`) |
| `DELETE` | `competencias/{competencia}` | `competencias.destroy` | `auth` (+ `CompetenciaPolicy::delete`) |
| `POST` | `competencias/bulk-delete` | `competencias.bulk-destroy` | `auth` (+ `CompetenciaPolicy`) |
| `DELETE` | `competencias/{competencia}/materias/{materia}` | `competencias.materias.detach` | `auth` (+ `CompetenciaPolicy::update`) |
| `POST` | `competencias/{competencia}/materias/bulk-detach` | `competencias.materias.bulk-detach` | `auth` (+ `CompetenciaPolicy::update`) |
| `GET` | `actividades/{materia}/{periodo}/{competencia}`, `actividades/data`, `tabla-prueba/{materia}/{periodo}/{competencia}`, `create-actividad/...`, `edit/actividades/{actividad}` | `actividades.*` | `auth` (+ `ActividadPolicy`) |
| `DELETE` / `POST` | `actividades/{actividad}` / `actividades/bulk-delete` | `actividades.destroy` / `bulk-destroy` | `auth` (+ `ActividadPolicy`) |
| `GET` | `periodos`, `create-periodo/{id}` | `periodos`, `create-periodo` | `auth`, `permission:administrar periodos` |
| `GET` | `periodos/data` | `periodos.data` | `auth`, `permission:administrar usuarios` |
| `GET` | `notas-estudiantes`, `calificaciones/{materia_id}/{periodo_id}`, `notas/{actividad_id}`, `notas-actividades/{materia_id}/{competencia_id}`, `tabla-notas` | `notas*`, `calificaciones`, `tabla-notas` | `auth`, `role_or_permission:administrador|administrar notas` |
| `POST` | `notas/save`, `notas/saveNotasActividades`, `notas/saveComentarios` | — | `auth`, `permission:administrar notas` (+ `NotaFinalService::authorizeNotasPayload`) |
| `POST` | `generic-delete`, `bulk-delete` | `generic-delete`, `bulk-delete` | `auth` (compatibilidad heredada con listas blancas y Policies en `DeleteController`) |

### Boletines, Certificados, Informes, Pagos, Facturación y Matrícula
| Método | URI | Nombre | Middleware / Autorización |
|---|---|---|---|
| `GET` | `boletin/{estudianteID?}` | `boletin` | `auth`, `paymentStatus` (+ validación propietario/rol en controlador) |
| `GET` | `buscar-boletin` | `buscar-boletin` | `auth`, `permission:administrar materias` |
| `GET` | `certificados/{usuarioId}` | `certificados` | `auth`, `role_or_permission:administrador|administrar materias` (+ defensivo, 404 si falta grado/grupo) |
| `GET` | `informes`, `informes/generarInforme/{grado?}/{grupo?}/{materia?}/{periodoId?}/{tipoInforme?}`, `informes/exportar/{grado?}/{grupo?}/{materia?}/{periodo?}` | `informes*` | `auth`, `role_or_permission:administrador|administrar materias` (+ defensivo) |
| `GET` | `informes/facturacion-electronica`, `/data`, `/export` | `informes.facturacion-electronica*` | `auth`, `role_or_permission:administrador|administrar facturacion` (+ defensivo) |
| `GET` | `gestion-pagos`, `gestion-pagos/data` | `gestion-pagos`, `gestion-pagos.data` | `auth`, `permission:administrar pagos` (+ defensivo) |
| `POST` | `gestion-pagos/change-state/{id}/{tipo}` | `gestion-pagos.change-state` | `auth`, `permission:administrar pagos` (`whereNumber('id')`, CSRF, `$tipo ∈ ['pension','matricula']`) |
| `GET` | `matricula/{estudianteId?}` | `matricula` | `auth`, `paymentStatus` (+ `MatriculaAuthorizationService::resolveRouteEstudianteId`) |
| `GET` | `documento/{path}/{ver}` | `documentos.show` | `auth` (+ validación de rol/NUIP/parentesco en `MostrarArchivosController`) |
| `GET` | `documentos/ver/{tipo}/{estudianteId}` | `documentos.ver` | `auth` (+ `MatriculaAuthorizationService::canAccessEstudiante` y whitelist `$tipo`) |
