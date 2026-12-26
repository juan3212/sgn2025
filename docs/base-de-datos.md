# Base de Datos y Migraciones

El sistema utiliza una **base de datos MySQL por año escolar** (`sgn2025`, `sgn2026`, ...). Todas las instancias comparten el mismo esquema gestionado por las migraciones de `database/migrations/`.

---

## 1. Diagrama Entidad-Relación (núcleo académico, usuarios y matrículas)

```mermaid
erDiagram
    usuarios ||--o{ usuario_grado : "asignado"
    grados ||--o{ usuario_grado : "tiene"
    grupos ||--o{ usuario_grado : "tiene"
    usuarios ||--o{ usuario_has_child : "parent_id"
    usuarios ||--o{ usuario_has_child : "child_id"
    usuarios ||--o| usuario_retirado : "motivo"
    usuarios ||--o| usuario_bloqueado : "bloqueo"
    usuarios ||--o| usuario_estado_pago : "pension"
    usuarios ||--o| pago_matricula : "matricula"

    base_materia ||--o{ materias : "instancia"
    grados ||--o{ materias : "pertenece"
    grupos ||--o{ materias : "pertenece"
    usuarios ||--o{ materias : "profesor_id"

    materias ||--o{ materia_has_competencia : "asocia"
    competencias ||--o{ materia_has_competencia : "asocia"
    periodos ||--o{ competencias : "periodo"
    periodos ||--o{ actividades : "periodo"
    materias ||--o{ actividades : "tiene"
    competencias ||--o{ actividades : "agrupa"
    tipos_notas ||--o{ actividades : "tipo_nota"

    actividades ||--o{ notas : "califica"
    usuarios ||--o{ notas : "estudiante_id"
    materias ||--o{ notas_finales_competencias : "resume"
    competencias ||--o{ notas_finales_competencias : "resume"
    materias ||--o{ notas_finales_materias : "consolida"
    periodos ||--o{ notas_finales_materias : "consolida"
    materias ||--o{ notas_recuperaciones : "recupera"
```

---

## 2. Catálogo de tablas por dominio

### Infraestructura Laravel y RBAC
| Tabla | Propósito | Migración |
|---|---|---|
| `users`, `password_reset_tokens`, `sessions` | Tablas estándar Breeze/Laravel (`users` no es el modelo activo; auth usa `usuarios`). | `0001_01_01_000000` |
| `cache`, `cache_locks` | Caché y locks en BD (cuando `CACHE_STORE=database`). | `0001_01_01_000001` |
| `jobs`, `job_batches`, `failed_jobs` | Colas en BD (`database` y `database_long`/`heavy`). | `0001_01_01_000002` |
| `roles`, `permissions`, `model_has_roles`, `model_has_permissions`, `role_has_permissions` | RBAC con Spatie Permission (`model_type = App\Models\Usuario`). | `2025_02_19_132105` |
| `restriccion_acceso_roles` | Bloqueo temporal de login por rol (ej. cierre de periodo). | `2026_09_07_202912` |

### Usuarios y estado de acceso
| Tabla | Propósito / Notas | Migración |
|---|---|---|
| `usuarios` | Entidad de autenticación (`nombre`, `apellido`, `nuip` UNIQUE, `correo`, `password_hash`, `retirado` indexado). | `2025_02_05_214939`, `2026_12_26_053407` |
| `roles` (legado) / `usuario_rol` | Tablas heredadas previas a Spatie Permission. | `2025_02_05_214952`, `2025_02_05_215010` |
| `usuario_grado` | Relación usuario ↔ grado ↔ grupo. | `2025_02_05_215303` |
| `usuario_has_child` | Pivote acudiente/padre ↔ estudiante (`parent_id`, `child_id`, `parentesco`). **No tiene columna `id`.** | `2025_05_02_145020`, `2025_11_06_142736` |
| `usuario_bloqueado` | Usuarios con inicio de sesión bloqueado administrativamente. | `2025_12_10_153800` |
| `usuario_retirado` | Motivo de retiro del usuario (sincronizado con `usuarios.retirado`). | `2026_02_27_185117` |
| `usuarios_promovidos` | Excepciones de promoción anual (`usuario_id`, `grado_destino`). | `2025_12_02_161633` |

### Académico y calificaciones
| Tabla | Propósito / Índices clave | Migración |
|---|---|---|
| `grados`, `grupos`, `periodos`, `tipos_notas`, `base_materia` | Catálogos académicos base. | `2025_02_05_*` |
| `materias` | Instancia de `base_materia` para un `(grado_id, grupo_id)` con `profesor_id` e `intensidad_horaria`. | `2025_02_05_215317` |
| `competencias` | Competencias por `profesor_id` y `periodo_id` con `porcentaje`. | `2025_02_05_215440` |
| `materia_has_competencia` | Pivote `materia_id` ↔ `competencia_id`. | `2025_03_04_123916` |
| `actividades` | Evaluaciones/actividades (`tipo_nota`, `materia_id`, `competencia_id`, `periodo_id`, `porcentaje`). | `2025_02_05_215441` |
| `notas` | Nota individual + `observacion`. **`UNIQUE (estudiante_id, actividad_id)`** (`notas_estudiante_actividad_unique`). | `2025_02_05_215456`, `2025_11_14_145427`, `2026_06_03_211615` |
| `notas_finales_competencias` | Nota ponderada por competencia. **`UNIQUE (estudiante_id, materia_id, competencia_id)`**. | `2025_06_09_202814`, `2025_11_14_145427` |
| `notas_finales_materias` | Nota consolidada por periodo. **`UNIQUE (estudiante_id, materia_id, periodo_id)`**. | `2025_06_09_202804`, `2025_11_20_140847` |
| `notas_recuperaciones` | Notas de recuperación por `(estudiante_id, materia_id, periodo_id)`. | `2025_07_17_193021` |
| `comentarios_estudiante_periodo` | Observaciones/comentarios del boletín por periodo. | `2026_02_16_152227` |

### Matrículas, documentos, pagos y facturación
| Tabla | Propósito | Migración |
|---|---|---|
| `usuario_informacion` | Fecha/lugar de nacimiento y sexo. | `2025_08_27_143355` |
| `usuario_contacto` | Teléfono, email y dirección. | `2025_08_27_153153` |
| `usuario_info_medica` | RH, EPS, enfermedades, alergias, medicamentos. | `2025_08_27_153342` |
| `usuario_estado_laboral` | Estado laboral y empresa del acudiente. | `2025_08_27_153536` |
| `usuario_info_documento` | Tipo/número y lugar de expedición del documento. | `2025_08_27_153810` |
| `usuario_archivos` | Metadata y ruta relativa de documentos privados (`ruta_archivo`, `tipo_archivo`). | `2025_09_01_194305` |
| `servicios_adicionales`, `usuario_has_servicio` | Servicios complementarios de matrícula (transporte, restaurante, etc.). | `2025_11_25_*` |
| `usuario_facturacion` | Acudiente responsable de facturación electrónica por estudiante. | `2025_11_27_150556` |
| `matricula_completada_info` | Registro de aceptación final de contratos (`estudiante_id`, `ip`, timestamps). | `2025_11_27_154932` |
| `pago_matricula` | Estado de pago de matrícula (`user_id`, `estado_pago`: `'si'` / `'no'`). | `2025_11_30_235721` |
| `usuario_estado_pago` | Estado de paz y salvo de pensión (`usuario_id`, `estado_pago`: `'si'` / `'no'`). | `2026_09_25_205754` |
| `usuario_valores_matricula_pension` | Valores personalizados de matrícula y pensión por estudiante. | `2025_12_01_201746` |

---

## 3. Global scope `usuarioRetirado` (B5)

En [`app/Models/Usuario.php`](../app/Models/Usuario.php), el filtro global pasó de una subconsulta correlacionada `whereDoesntHave('retirados')` a una columna booleana indexada:

```php
static::addGlobalScope('usuarioRetirado', function (Builder $builder) {
    $builder->where($builder->qualifyColumn('retirado'), false);
});
```

- **Helpers transaccionales:** `$usuario->marcarComoRetirado(?string $motivo)` y `$usuario->reactivar()` mantienen sincronizadas `usuarios.retirado` y `usuario_retirado`.
- **Migración:** `2026_12_26_053407_add_retirado_column_to_usuarios_table.php` realiza backfill automático y es idempotente/reversible. Debe ejecutarse en **todos** los esquemas `sgnYYYY` (ver [despliegue-b5-usuario-retirado.md](./despliegue-b5-usuario-retirado.md)).

---

## 4. Seeders (`database/seeders/`)

| Seeder | Función |
|---|---|
| `DatabaseSeeder` | Orquesta los seeders base. |
| `BaseMateriaSeeder`, `GradosSeeder`, `GruposSeeder`, `PeriodoSeeder`, `TipoNotasSeeder` | Catálogos académicos iniciales. |
| `RolesSeeder` | Idempotente (`firstOrCreate` + `syncPermissions`), limpia caché de Spatie y crea los 17 permisos y 6 roles (`profesor`, `estudiante`, `padre`, `finanzas`, `administrador`, `Super-Admin`). |
| `UsuarioSeeder` | Usuarios semilla iniciales. |

---

## 5. Notas operativas (multi-BD y motor MySQL)

1. **Volumen de referencia en `sgn2026`:** ~429,128 filas en `notas`, ~175,520 en `notas_finales_competencias` y ~66,027 en `notas_finales_materias`.
2. **Motor de almacenamiento:** en el entorno local WAMP, MySQL puede usar **MyISAM** por defecto; por eso en pruebas (`phpunit.xml`) se fuerza `DB_ENGINE=InnoDB` (leído en `config/database.php`) para soportar transacciones (`DatabaseTransactions`). En producción se recomienda verificar que las tablas críticas operen sobre InnoDB.
3. **Migraciones multi-esquema:** cada nueva migración debe ejecutarse en **todos** los esquemas `sgnYYYY` activos e históricos, ejecutando `php artisan optimize:clear` previamente si `config:cache` estaba activo.
