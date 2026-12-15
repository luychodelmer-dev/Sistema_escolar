-- ============================================================================
-- Migración: Campo sexo en personas, correo institucional en estudiante,
-- asignación de profesores a cursos y módulo de asistencias (MySQL / MariaDB)
-- ============================================================================

SET NAMES utf8mb4;

-- Nota: Si ejecutas manualmente en MySQL 8.0, omite columnas que ya existan.
ALTER TABLE usuario ADD COLUMN sexo VARCHAR(15) NULL AFTER nombres;
ALTER TABLE estudiante ADD COLUMN sexo VARCHAR(15) NULL AFTER apellido_materno;
ALTER TABLE estudiante ADD COLUMN correo VARCHAR(150) NULL AFTER sexo;
ALTER TABLE responsable ADD COLUMN sexo VARCHAR(15) NULL AFTER apellido_materno;

ALTER TABLE curso ADD COLUMN profesor_id BIGINT UNSIGNED NULL AFTER grado;
ALTER TABLE curso ADD KEY idx_curso_profesor (profesor_id);
ALTER TABLE curso ADD CONSTRAINT fk_curso_profesor FOREIGN KEY (profesor_id) REFERENCES usuario(id) ON DELETE SET NULL;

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

INSERT INTO permisos (codigo, nombre, descripcion, modulo, icono, orden, activo)
VALUES ('p_asistencias', 'Registrar asistencias', 'Registrar y consultar la asistencia diaria de los estudiantes por curso.', 'calificaciones', 'bi-calendar2-check', 7, 1)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    descripcion = VALUES(descripcion),
    modulo = VALUES(modulo),
    icono = VALUES(icono),
    activo = 1;
