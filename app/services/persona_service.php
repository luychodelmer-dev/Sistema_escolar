<?php
/**
 * Utilidades de normalización de identidad (sexo, correo) y migración segura de esquema
 * para personas, profesores asignados a cursos y control de asistencias.
 * /app/services/persona_service.php
 */

/**
 * Normaliza el campo sexo a 'Masculino', 'Femenino' o null si viene vacío.
 */
function normalizar_sexo(?string $raw): ?string
{
    $val = mb_strtolower(trim((string) ($raw ?? '')), 'UTF-8');
    if ($val === '') {
        return null;
    }

    if (in_array($val, ['m', 'masc', 'masculino', 'hombre', 'varon', 'varón'], true)) {
        return 'Masculino';
    }
    if (in_array($val, ['f', 'fem', 'femenino', 'mujer', 'dama'], true)) {
        return 'Femenino';
    }

    return null;
}

/**
 * Valida que el valor de sexo sea vacío o uno de los permitidos.
 */
function es_sexo_valido_o_vacio(?string $raw): bool
{
    $trim = trim((string) ($raw ?? ''));
    return $trim === '' || normalizar_sexo($trim) !== null;
}

/**
 * Aplica de forma idempotente (una sola vez por sesión) las columnas y tablas
 * necesarias para sexo, correo de estudiantes, profesores en cursos y asistencias.
 */
function asegurar_esquema_personas_y_docentes(PDO $pdo): void
{
    static $checkedInRequest = false;
    if ($checkedInRequest || !empty($_SESSION['_esquema_personas_docentes_v1'])) {
        return;
    }
    $checkedInRequest = true;

    try {
        $esPg = function_exists('db_is_pgsql')
            ? db_is_pgsql($pdo)
            : (strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'pgsql');

        if ($esPg) {
            $pdo->exec(<<<'SQL'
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
SQL);
        } else {
            $colExists = static function (string $table, string $column) use ($pdo): bool {
                $st = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.columns
                     WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
                );
                $st->execute(['t' => $table, 'c' => $column]);
                return (int) $st->fetchColumn() > 0;
            };

            if (!$colExists('usuario', 'sexo')) {
                $pdo->exec('ALTER TABLE usuario ADD COLUMN sexo VARCHAR(15) NULL AFTER nombres');
            }
            if (!$colExists('estudiante', 'sexo')) {
                $pdo->exec('ALTER TABLE estudiante ADD COLUMN sexo VARCHAR(15) NULL AFTER apellido_materno');
            }
            if (!$colExists('estudiante', 'correo')) {
                $pdo->exec('ALTER TABLE estudiante ADD COLUMN correo VARCHAR(150) NULL AFTER sexo');
            }
            if (!$colExists('responsable', 'sexo')) {
                $pdo->exec('ALTER TABLE responsable ADD COLUMN sexo VARCHAR(15) NULL AFTER apellido_materno');
            }
            if (!$colExists('curso', 'profesor_id')) {
                $pdo->exec('ALTER TABLE curso ADD COLUMN profesor_id BIGINT UNSIGNED NULL AFTER grado');
                $pdo->exec('ALTER TABLE curso ADD KEY idx_curso_profesor (profesor_id)');
                $pdo->exec('ALTER TABLE curso ADD CONSTRAINT fk_curso_profesor FOREIGN KEY (profesor_id) REFERENCES usuario(id) ON DELETE SET NULL');
            }

            $pdo->exec(<<<'SQL'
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

            $pdo->exec(<<<'SQL'
INSERT INTO permisos (codigo, nombre, descripcion, modulo, icono, orden, activo)
VALUES ('p_asistencias', 'Registrar asistencias', 'Registrar y consultar la asistencia diaria de los estudiantes por curso.', 'calificaciones', 'bi-calendar2-check', 7, 1)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    descripcion = VALUES(descripcion),
    modulo = VALUES(modulo),
    icono = VALUES(icono),
    activo = 1
SQL);
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_esquema_personas_docentes_v1'] = true;
        }
    } catch (Throwable $e) {
        error_log('Error al asegurar esquema de personas/docentes: ' . $e->getMessage());
    }
}
