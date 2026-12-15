-- Migración PostgreSQL para sexo en personas, correo institucional en estudiante,
-- asignación de profesores a cursos, permiso p_asistencias y control de asistencias.

BEGIN;

ALTER TABLE usuario ADD COLUMN IF NOT EXISTS sexo VARCHAR(20);
ALTER TABLE usuario DROP CONSTRAINT IF EXISTS usuario_rol_check;
ALTER TABLE usuario
    ADD CONSTRAINT usuario_rol_check
    CHECK (rol IN ('director', 'asistente', 'profesor', 'hiperadmin'));

ALTER TABLE solicitud_reseteo_password ADD COLUMN IF NOT EXISTS canal VARCHAR(30) DEFAULT 'direccion';
ALTER TABLE solicitud_reseteo_password ADD COLUMN IF NOT EXISTS intentos_fallidos INT NOT NULL DEFAULT 0;

ALTER TABLE estudiante ADD COLUMN IF NOT EXISTS sexo VARCHAR(20);
ALTER TABLE estudiante ADD COLUMN IF NOT EXISTS correo VARCHAR(150);
ALTER TABLE responsable ADD COLUMN IF NOT EXISTS sexo VARCHAR(20);

ALTER TABLE curso ADD COLUMN IF NOT EXISTS profesor_id BIGINT REFERENCES usuario(id) ON DELETE SET NULL;
CREATE INDEX IF NOT EXISTS idx_curso_profesor ON curso (profesor_id);

CREATE TABLE IF NOT EXISTS asistencia (
    id BIGSERIAL PRIMARY KEY,
    matricula_id BIGINT NOT NULL REFERENCES matricula(id) ON DELETE CASCADE,
    curso_id BIGINT NOT NULL REFERENCES curso(id) ON DELETE CASCADE,
    fecha DATE NOT NULL,
    estado VARCHAR(20) NOT NULL DEFAULT 'Presente',
    observacion VARCHAR(250),
    registrado_por BIGINT REFERENCES usuario(id) ON DELETE SET NULL,
    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (matricula_id, curso_id, fecha)
);
CREATE INDEX IF NOT EXISTS idx_asistencia_fecha ON asistencia (fecha);
CREATE INDEX IF NOT EXISTS idx_asistencia_curso_fecha ON asistencia (curso_id, fecha);

INSERT INTO permisos (codigo, nombre, descripcion, modulo, icono, orden, activo)
VALUES ('p_asistencias', 'Registrar asistencias', 'Registrar y consultar la asistencia diaria de los estudiantes por curso.', 'calificaciones', 'bi-calendar2-check', 7, TRUE)
ON CONFLICT (codigo) DO UPDATE
SET nombre = EXCLUDED.nombre,
    descripcion = EXCLUDED.descripcion,
    modulo = EXCLUDED.modulo,
    icono = EXCLUDED.icono,
    activo = TRUE;

COMMIT;
