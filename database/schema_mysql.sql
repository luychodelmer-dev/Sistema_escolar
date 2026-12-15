-- ============================================================================
-- Sistema Escolar - I.E. Divino Maestro
-- Esquema completo para MySQL 8.0+ / MariaDB 10.3+ (InnoDB, UTF8MB4)
-- Importable directamente desde phpMyAdmin en cPanel (Yachay u otro hosting)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '-05:00';
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS usuario (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombres VARCHAR(150) NOT NULL,
    sexo VARCHAR(15) NULL,
    correo VARCHAR(150) NOT NULL,
    telefono VARCHAR(20) NULL,
    correo_verificado TINYINT(1) NOT NULL DEFAULT 0,
    correo_verificado_en DATETIME NULL,
    telefono_verificado TINYINT(1) NOT NULL DEFAULT 0,
    telefono_verificado_en DATETIME NULL,
    google_sub VARCHAR(64) NULL,
    google_email VARCHAR(150) NULL,
    google_vinculado_en DATETIME NULL,
    password_hash VARCHAR(255) NOT NULL,
    rol VARCHAR(20) NOT NULL DEFAULT 'asistente',
    estado TINYINT(1) NOT NULL DEFAULT 1,
    permiso_matricular TINYINT(1) NOT NULL DEFAULT 0,
    permiso_cobrar TINYINT(1) NOT NULL DEFAULT 0,
    permiso_editar TINYINT(1) NOT NULL DEFAULT 0,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_usuario_correo (correo),
    UNIQUE KEY uk_usuario_telefono (telefono),
    UNIQUE KEY uk_usuario_google_sub (google_sub)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS verificacion_contacto (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    destino VARCHAR(150) NOT NULL,
    codigo VARCHAR(10) NOT NULL,
    token VARCHAR(64) NOT NULL,
    canal VARCHAR(30) NOT NULL DEFAULT 'correo',
    estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',
    intentos_fallidos INT NOT NULL DEFAULT 0,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_en DATETIME NOT NULL,
    verificado_en DATETIME NULL,
    UNIQUE KEY uk_verificacion_token (token),
    KEY idx_verificacion_contacto_usuario (usuario_id, tipo, estado),
    CONSTRAINT fk_verificacion_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS solicitud_reseteo_password (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    codigo VARCHAR(10) NOT NULL,
    token VARCHAR(64) NOT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'pendiente',
    canal VARCHAR(20) NOT NULL DEFAULT 'direccion',
    intentos_fallidos INT NOT NULL DEFAULT 0,
    ip_solicitud VARCHAR(45) NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_en DATETIME NOT NULL,
    completado_en DATETIME NULL,
    UNIQUE KEY uk_solicitud_reseteo_token (token),
    KEY idx_solicitud_reseteo_codigo (codigo),
    KEY idx_solicitud_reseteo_usuario (usuario_id, estado),
    CONSTRAINT fk_solicitud_reseteo_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS estudiante (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    dni VARCHAR(8) NOT NULL,
    nombres VARCHAR(100) NOT NULL,
    apellido_paterno VARCHAR(100) NOT NULL,
    apellido_materno VARCHAR(100) NOT NULL,
    sexo VARCHAR(15) NULL,
    correo VARCHAR(150) NULL,
    fecha_nacimiento DATE NULL,
    estado_academico VARCHAR(20) NOT NULL DEFAULT 'Activo',
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_estudiante_dni (dni),
    KEY idx_estudiante_estado (estado_academico),
    KEY idx_estudiante_apellidos (apellido_paterno, apellido_materno, nombres)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS nivel (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(30) NOT NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_nivel_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS anio (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    anio SMALLINT NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_anio_valor (anio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grado (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nivel_id BIGINT UNSIGNED NOT NULL,
    numero SMALLINT NOT NULL,
    nombre VARCHAR(30) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_grado_nivel_numero (nivel_id, numero),
    CONSTRAINT fk_grado_nivel FOREIGN KEY (nivel_id) REFERENCES nivel(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS seccion (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(10) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_seccion_nombre (nombre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS grado_seccion (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    grado_id BIGINT UNSIGNED NOT NULL,
    seccion_id BIGINT UNSIGNED NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_grado_seccion (grado_id, seccion_id),
    CONSTRAINT fk_gs_grado FOREIGN KEY (grado_id) REFERENCES grado(id) ON DELETE CASCADE,
    CONSTRAINT fk_gs_seccion FOREIGN KEY (seccion_id) REFERENCES seccion(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS responsable (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    dni VARCHAR(8) NOT NULL,
    nombres VARCHAR(100) NOT NULL,
    apellido_paterno VARCHAR(100) NOT NULL,
    apellido_materno VARCHAR(100) NULL,
    sexo VARCHAR(15) NULL,
    direccion TEXT NULL,
    celular VARCHAR(20) NULL,
    correo VARCHAR(150) NULL,
    vinculo VARCHAR(60) NULL,
    celular_actual VARCHAR(20) NULL,
    celular_padre VARCHAR(20) NULL,
    celular_madre VARCHAR(20) NULL,
    numero_tarjeta VARCHAR(30) NULL,
    nro_tarjeta_apafa VARCHAR(30) NULL,
    cuota_apafa DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    nombre_padre_adicional VARCHAR(150) NULL,
    creado_en DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_responsable_dni (dni),
    UNIQUE KEY uk_responsable_numero_tarjeta (numero_tarjeta),
    UNIQUE KEY uk_responsable_nro_tarjeta_apafa (nro_tarjeta_apafa),
    KEY idx_responsable_apellidos (apellido_paterno, apellido_materno, nombres)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS estudiante_responsable (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    estudiante_id BIGINT UNSIGNED NOT NULL,
    responsable_id BIGINT UNSIGNED NOT NULL,
    parentesco VARCHAR(60) NOT NULL,
    tipo VARCHAR(20) NOT NULL,
    es_apoderado TINYINT(1) NOT NULL DEFAULT 0,
    creado_en DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_est_resp (estudiante_id, responsable_id),
    KEY idx_est_resp_est_tipo (estudiante_id, tipo),
    KEY idx_est_resp_resp (responsable_id),
    CONSTRAINT fk_er_estudiante FOREIGN KEY (estudiante_id) REFERENCES estudiante(id) ON DELETE CASCADE,
    CONSTRAINT fk_er_responsable FOREIGN KEY (responsable_id) REFERENCES responsable(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS matricula (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    estudiante_id BIGINT UNSIGNED NULL,
    anio_id BIGINT UNSIGNED NULL,
    nivel_id BIGINT UNSIGNED NULL,
    grado_seccion_id BIGINT UNSIGNED NULL,
    apoderado_principal_id BIGINT UNSIGNED NULL,
    es_estudiante_nuevo TINYINT(1) NOT NULL DEFAULT 1,
    registrado_por BIGINT UNSIGNED NULL,
    nombres VARCHAR(100) NULL,
    apellido_paterno VARCHAR(100) NULL,
    apellido_materno VARCHAR(100) NULL,
    dni VARCHAR(8) NULL,
    nivel VARCHAR(30) NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'Activa',
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_matricula_est_anio (estudiante_id, anio_id),
    KEY idx_matricula_anio_nivel (anio_id, nivel_id),
    KEY idx_matricula_gs (grado_seccion_id),
    CONSTRAINT fk_mat_estudiante FOREIGN KEY (estudiante_id) REFERENCES estudiante(id) ON DELETE CASCADE,
    CONSTRAINT fk_mat_anio FOREIGN KEY (anio_id) REFERENCES anio(id) ON DELETE RESTRICT,
    CONSTRAINT fk_mat_nivel FOREIGN KEY (nivel_id) REFERENCES nivel(id) ON DELETE RESTRICT,
    CONSTRAINT fk_mat_gs FOREIGN KEY (grado_seccion_id) REFERENCES grado_seccion(id) ON DELETE RESTRICT,
    CONSTRAINT fk_mat_apoderado FOREIGN KEY (apoderado_principal_id) REFERENCES responsable(id) ON DELETE SET NULL,
    CONSTRAINT fk_mat_usuario FOREIGN KEY (registrado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS concepto_pago (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    descripcion VARCHAR(80) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    monto_default DECIMAL(10, 2) NULL,
    monto_total DECIMAL(10, 2) NULL,
    tipo_cobro VARCHAR(20) NOT NULL DEFAULT 'estudiante',
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_concepto_descripcion (descripcion)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cuenta_pago (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    matricula_id BIGINT UNSIGNED NOT NULL,
    responsable_id BIGINT UNSIGNED NULL,
    concepto_id BIGINT UNSIGNED NOT NULL,
    monto_total DECIMAL(10, 2) NOT NULL,
    monto_pagado DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    saldo_restante DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_cuenta_matricula_concepto (matricula_id, concepto_id),
    KEY idx_cuenta_saldo (saldo_restante),
    CONSTRAINT fk_cp_matricula FOREIGN KEY (matricula_id) REFERENCES matricula(id) ON DELETE CASCADE,
    CONSTRAINT fk_cp_responsable FOREIGN KEY (responsable_id) REFERENCES responsable(id) ON DELETE SET NULL,
    CONSTRAINT fk_cp_concepto FOREIGN KEY (concepto_id) REFERENCES concepto_pago(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pago (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    matricula_id BIGINT UNSIGNED NULL,
    responsable_id BIGINT UNSIGNED NULL,
    concepto_id BIGINT UNSIGNED NULL,
    cuenta_pago_id BIGINT UNSIGNED NULL,
    monto DECIMAL(10, 2) NOT NULL,
    abono_hoy DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    entregado_por VARCHAR(150) NULL,
    monto_total DECIMAL(10, 2) NULL,
    monto_pagado DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    saldo_restante DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    nro_recibo VARCHAR(30) NULL,
    talonario VARCHAR(30) NULL,
    estado_pago VARCHAR(20) NOT NULL DEFAULT 'pagado',
    fecha_pago DATE NOT NULL,
    registrado_por BIGINT UNSIGNED NULL,
    responsable VARCHAR(150) NULL,
    concepto VARCHAR(80) NULL,
    estado VARCHAR(20) NULL DEFAULT 'Pagado',
    observacion VARCHAR(250) NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_pago_fecha (fecha_pago),
    KEY idx_pago_matricula (matricula_id),
    KEY idx_pago_responsable (responsable_id),
    CONSTRAINT fk_pago_matricula FOREIGN KEY (matricula_id) REFERENCES matricula(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pago_responsable FOREIGN KEY (responsable_id) REFERENCES responsable(id) ON DELETE SET NULL,
    CONSTRAINT fk_pago_concepto FOREIGN KEY (concepto_id) REFERENCES concepto_pago(id) ON DELETE RESTRICT,
    CONSTRAINT fk_pago_cuenta FOREIGN KEY (cuenta_pago_id) REFERENCES cuenta_pago(id) ON DELETE SET NULL,
    CONSTRAINT fk_pago_usuario FOREIGN KEY (registrado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auditoria_movimiento (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NULL,
    accion VARCHAR(100) NOT NULL,
    detalles TEXT NULL,
    ip_origen VARCHAR(45) NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_auditoria_fecha (creado_en),
    KEY idx_auditoria_usuario (usuario_id),
    CONSTRAINT fk_auditoria_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permiso_usuario (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    permiso VARCHAR(50) NOT NULL,
    otorgado TINYINT(1) NOT NULL DEFAULT 0,
    otorgado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_permiso_usuario (usuario_id, permiso),
    CONSTRAINT fk_pu_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE CASCADE,
    CONSTRAINT fk_pu_otorgado FOREIGN KEY (otorgado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permisos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(50) NOT NULL,
    nombre VARCHAR(100) NOT NULL,
    descripcion VARCHAR(255) NULL,
    modulo VARCHAR(50) DEFAULT 'general',
    icono VARCHAR(50) DEFAULT 'bi-shield-check',
    orden INT DEFAULT 10,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_permisos_codigo (codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS usuario_permisos (
    usuario_id BIGINT UNSIGNED NOT NULL,
    permiso_id BIGINT UNSIGNED NOT NULL,
    otorgado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (usuario_id, permiso_id),
    CONSTRAINT fk_up_usuario FOREIGN KEY (usuario_id) REFERENCES usuario(id) ON DELETE CASCADE,
    CONSTRAINT fk_up_permiso FOREIGN KEY (permiso_id) REFERENCES permisos(id) ON DELETE CASCADE,
    CONSTRAINT fk_up_otorgado FOREIGN KEY (otorgado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS curso (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    grado VARCHAR(50) NOT NULL,
    profesor_id BIGINT UNSIGNED NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_curso_profesor (profesor_id),
    CONSTRAINT fk_curso_profesor FOREIGN KEY (profesor_id) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS periodo_academico (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(50) NOT NULL,
    fecha_inicio DATE NOT NULL,
    fecha_fin DATE NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS calificacion (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    matricula_id BIGINT UNSIGNED NOT NULL,
    curso_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    nota VARCHAR(10) NOT NULL,
    observacion VARCHAR(250) NULL,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_calificacion (matricula_id, curso_id, periodo_id),
    CONSTRAINT fk_cal_matricula FOREIGN KEY (matricula_id) REFERENCES matricula(id) ON DELETE CASCADE,
    CONSTRAINT fk_cal_curso FOREIGN KEY (curso_id) REFERENCES curso(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cal_periodo FOREIGN KEY (periodo_id) REFERENCES periodo_academico(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS asistencia (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    matricula_id BIGINT UNSIGNED NOT NULL,
    curso_id BIGINT UNSIGNED NOT NULL,
    fecha DATE NOT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'Presente',
    observacion VARCHAR(250) NULL,
    registrado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_asistencia_mat_curso_fecha (matricula_id, curso_id, fecha),
    KEY idx_asistencia_fecha (fecha),
    KEY idx_asistencia_curso_fecha (curso_id, fecha),
    CONSTRAINT fk_asist_matricula FOREIGN KEY (matricula_id) REFERENCES matricula(id) ON DELETE CASCADE,
    CONSTRAINT fk_asist_curso FOREIGN KEY (curso_id) REFERENCES curso(id) ON DELETE CASCADE,
    CONSTRAINT fk_asist_usuario FOREIGN KEY (registrado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS recuperacion_academica (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    matricula_id BIGINT UNSIGNED NOT NULL,
    curso_id BIGINT UNSIGNED NOT NULL,
    nota_final_regular VARCHAR(10) NOT NULL,
    nota_recuperacion VARCHAR(10) NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'Pendiente',
    observacion VARCHAR(250) NULL,
    evaluado_por BIGINT UNSIGNED NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_recuperacion (matricula_id, curso_id),
    KEY idx_recuperacion_matricula (matricula_id),
    KEY idx_recuperacion_estado (estado),
    CONSTRAINT fk_rec_matricula FOREIGN KEY (matricula_id) REFERENCES matricula(id) ON DELETE CASCADE,
    CONSTRAINT fk_rec_curso FOREIGN KEY (curso_id) REFERENCES curso(id) ON DELETE RESTRICT,
    CONSTRAINT fk_rec_usuario FOREIGN KEY (evaluado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cierre_anual (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    anio_id BIGINT UNSIGNED NOT NULL,
    grado_seccion_id BIGINT UNSIGNED NOT NULL,
    fecha_cierre DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cerrado_por BIGINT UNSIGNED NULL,
    total_evaluados INT NOT NULL DEFAULT 0,
    total_promovidos INT NOT NULL DEFAULT 0,
    total_recuperacion INT NOT NULL DEFAULT 0,
    total_repitentes INT NOT NULL DEFAULT 0,
    total_promocion INT NOT NULL DEFAULT 0,
    observaciones TEXT NULL,
    UNIQUE KEY uk_cierre_anio_gs (anio_id, grado_seccion_id),
    CONSTRAINT fk_cierre_anio FOREIGN KEY (anio_id) REFERENCES anio(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cierre_gs FOREIGN KEY (grado_seccion_id) REFERENCES grado_seccion(id) ON DELETE RESTRICT,
    CONSTRAINT fk_cierre_usuario FOREIGN KEY (cerrado_por) REFERENCES usuario(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS excel_import_tmp (
    token VARCHAR(64) NOT NULL PRIMARY KEY,
    usuario_id BIGINT UNSIGNED NOT NULL,
    criterio VARCHAR(40) NOT NULL,
    archivo VARCHAR(255) NOT NULL,
    payload LONGTEXT NOT NULL,
    expira_en DATETIME NOT NULL,
    KEY idx_excel_tmp_expira (expira_en)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================================
-- Catálogos iniciales (idempotentes)
-- ============================================================================

INSERT INTO permisos (codigo, nombre, descripcion, modulo, icono, orden, activo) VALUES
    ('p_estudiantes', 'Gestionar estudiantes', 'Registrar alumnos, modificar datos personales y consultar expedientes 360°.', 'estudiantes', 'bi-person-badge', 1, 1),
    ('p_padres', 'Familias y apoderados', 'Registrar padres/tutores, designar apoderado único y controlar tarjeta APAFA.', 'estudiantes', 'bi-people', 2, 1),
    ('p_editar', 'Editar responsables (Compatibilidad)', 'Permiso heredado para crear y editar datos de padres y apoderados.', 'estudiantes', 'bi-person-gear', 3, 1),
    ('p_matricular', 'Gestionar matrículas', 'Formalizar matrícula escolar por año lectivo, asignar aula y emitir FUM/Nóminas.', 'matriculas', 'bi-journal-check', 4, 1),
    ('p_cursos_periodos', 'Cursos, periodos y aulas', 'Configurar asignaturas escolares, periodos académicos y secciones.', 'matriculas', 'bi-calendar3-range', 5, 1),
    ('p_calificar', 'Registrar calificaciones', 'Ingresar y actualizar notas literales oficiales (AD, A, B, C) por periodo lectivo.', 'calificaciones', 'bi-card-checklist', 6, 1),
    ('p_asistencias', 'Registrar asistencias', 'Registrar y consultar la asistencia diaria de los estudiantes por curso.', 'calificaciones', 'bi-calendar2-check', 7, 1),
    ('p_cierre_academico', 'Cierre académico anual', 'Gestionar promociones de grado, repitencias y clausura del año escolar.', 'calificaciones', 'bi-award', 8, 1),
    ('p_cobrar', 'Caja y cobranzas', 'Registrar pagos, cuotas de APAFA, calcular saldos y emitir recibos oficiales.', 'pagos', 'bi-cash-coin', 9, 1),
    ('p_reportes_caja', 'Reportes y arqueo de caja', 'Consultar balance consolidado de caja, liquidación diaria y reporte de deudas.', 'pagos', 'bi-file-earmark-spreadsheet', 10, 1),
    ('p_auditoria', 'Consultar auditoría', 'Monitorear la bitácora de movimientos históricos y trazabilidad de seguridad.', 'auditoria', 'bi-shield-shaded', 11, 1)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    descripcion = VALUES(descripcion),
    modulo = VALUES(modulo),
    icono = VALUES(icono),
    orden = VALUES(orden),
    activo = 1;

INSERT IGNORE INTO nivel (nombre) VALUES ('Inicial'), ('Primaria'), ('Secundaria');

INSERT INTO grado (nivel_id, numero, nombre, activo)
SELECT n.id, g.numero, g.nombre, 1
FROM nivel n
JOIN (
    SELECT 'Inicial' AS nivel, 3 AS numero, '3 años' AS nombre UNION ALL
    SELECT 'Inicial', 4, '4 años' UNION ALL
    SELECT 'Inicial', 5, '5 años' UNION ALL
    SELECT 'Primaria', 1, '1ro' UNION ALL
    SELECT 'Primaria', 2, '2do' UNION ALL
    SELECT 'Primaria', 3, '3ro' UNION ALL
    SELECT 'Primaria', 4, '4to' UNION ALL
    SELECT 'Primaria', 5, '5to' UNION ALL
    SELECT 'Primaria', 6, '6to' UNION ALL
    SELECT 'Secundaria', 1, '1ro' UNION ALL
    SELECT 'Secundaria', 2, '2do' UNION ALL
    SELECT 'Secundaria', 3, '3ro' UNION ALL
    SELECT 'Secundaria', 4, '4to' UNION ALL
    SELECT 'Secundaria', 5, '5to'
) AS g ON g.nivel = n.nombre
ON DUPLICATE KEY UPDATE nombre = VALUES(nombre);

INSERT IGNORE INTO seccion (nombre, activo) VALUES ('A', 1), ('B', 1), ('C', 1);

INSERT IGNORE INTO grado_seccion (grado_id, seccion_id, activo)
SELECT g.id, s.id, 1 FROM grado g CROSS JOIN seccion s;

INSERT IGNORE INTO anio (anio, activo) VALUES
    (2020, 1), (2021, 1), (2022, 1), (2023, 1),
    (2024, 1), (2025, 1), (2026, 1), (2027, 1);

INSERT INTO concepto_pago (descripcion, monto_total, monto_default, activo) VALUES
    ('Cuota APAFA', NULL, NULL, 1),
    ('Internet', 5.00, 5.00, 1),
    ('Multa', NULL, NULL, 1),
    ('Apoyo a la gestión', 30.00, 30.00, 1),
    ('Otro', NULL, NULL, 1),
    ('Nuevo Estudiante', 150.00, 150.00, 1),
    ('Extraordinaria', 50.00, 50.00, 1)
ON DUPLICATE KEY UPDATE
    monto_total = VALUES(monto_total),
    monto_default = VALUES(monto_default),
    activo = 1;
