-- =============================================================================
-- Row-Level Security (RLS) para PostgreSQL / Neon
-- Principio de mínimo privilegio: cada usuario solo ve y edita sus propios datos,
-- con aislamiento por rol (profesor, asistente, director/hiperadmin) y
-- contexto seguro para flujos previos al inicio de sesión (login/OAuth/reseteo).
-- =============================================================================

BEGIN;

-- -----------------------------------------------------------------------------
-- 1. Funciones auxiliares de contexto de sesión (inyectadas por app/security.php)
-- -----------------------------------------------------------------------------
CREATE OR REPLACE FUNCTION app_current_user_id()
RETURNS BIGINT
LANGUAGE sql
STABLE
AS $$
    SELECT NULLIF(current_setting('app.current_user_id', true), '')::BIGINT;
$$;

CREATE OR REPLACE FUNCTION app_current_user_role()
RETURNS TEXT
LANGUAGE sql
STABLE
AS $$
    SELECT LOWER(COALESCE(NULLIF(current_setting('app.current_user_role', true), ''), ''));
$$;

CREATE OR REPLACE FUNCTION app_is_admin()
RETURNS BOOLEAN
LANGUAGE sql
STABLE
AS $$
    SELECT app_current_user_role() IN ('director', 'hiperadmin', 'administrador');
$$;

CREATE OR REPLACE FUNCTION app_is_staff()
RETURNS BOOLEAN
LANGUAGE sql
STABLE
AS $$
    SELECT app_current_user_role() IN ('asistente', 'director', 'hiperadmin', 'administrador');
$$;

CREATE OR REPLACE FUNCTION app_is_auth_flow()
RETURNS BOOLEAN
LANGUAGE sql
STABLE
AS $$
    SELECT COALESCE(current_setting('app.auth_flow', true), '0') = '1';
$$;

-- -----------------------------------------------------------------------------
-- 2. Tabla usuario: cada usuario solo consulta y edita su propio perfil
--    (Dirección/Hiperadmin administra cuentas; auth_flow permite login/reseteo)
-- -----------------------------------------------------------------------------
ALTER TABLE usuario ENABLE ROW LEVEL SECURITY;
ALTER TABLE usuario FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS usuario_select_policy ON usuario;
CREATE POLICY usuario_select_policy ON usuario
    FOR SELECT
    USING (
        id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    );

DROP POLICY IF EXISTS usuario_update_own_policy ON usuario;
CREATE POLICY usuario_update_own_policy ON usuario
    FOR UPDATE
    USING (
        id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    )
    WITH CHECK (
        -- Un usuario no administrador no puede escalar su propio rol ni activar/desactivar cuentas
        app_is_admin()
        OR app_is_auth_flow()
        OR (
            id = app_current_user_id()
            AND LOWER(rol) = app_current_user_role()
        )
    );

DROP POLICY IF EXISTS usuario_insert_admin_policy ON usuario;
CREATE POLICY usuario_insert_admin_policy ON usuario
    FOR INSERT
    WITH CHECK (app_is_admin());

DROP POLICY IF EXISTS usuario_delete_admin_policy ON usuario;
CREATE POLICY usuario_delete_admin_policy ON usuario
    FOR DELETE
    USING (app_is_admin());

-- -----------------------------------------------------------------------------
-- 3. Tabla verificacion_contacto: solo registros propios del usuario
-- -----------------------------------------------------------------------------
ALTER TABLE verificacion_contacto ENABLE ROW LEVEL SECURITY;
ALTER TABLE verificacion_contacto FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS verificacion_contacto_all_policy ON verificacion_contacto;
CREATE POLICY verificacion_contacto_all_policy ON verificacion_contacto
    FOR ALL
    USING (
        usuario_id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    )
    WITH CHECK (
        usuario_id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    );

-- -----------------------------------------------------------------------------
-- 4. Tabla solicitud_reseteo_password: solo usuario dueño, admin o auth_flow
-- -----------------------------------------------------------------------------
ALTER TABLE solicitud_reseteo_password ENABLE ROW LEVEL SECURITY;
ALTER TABLE solicitud_reseteo_password FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS solicitud_reseteo_all_policy ON solicitud_reseteo_password;
CREATE POLICY solicitud_reseteo_all_policy ON solicitud_reseteo_password
    FOR ALL
    USING (
        usuario_id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    )
    WITH CHECK (
        usuario_id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    );

-- -----------------------------------------------------------------------------
-- 5. Tablas de permisos: lectura propia; administración exclusiva de Dirección
-- -----------------------------------------------------------------------------
ALTER TABLE usuario_permisos ENABLE ROW LEVEL SECURITY;
ALTER TABLE usuario_permisos FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS usuario_permisos_select_policy ON usuario_permisos;
CREATE POLICY usuario_permisos_select_policy ON usuario_permisos
    FOR SELECT
    USING (usuario_id = app_current_user_id() OR app_is_admin());

DROP POLICY IF EXISTS usuario_permisos_write_policy ON usuario_permisos;
CREATE POLICY usuario_permisos_write_policy ON usuario_permisos
    FOR ALL
    USING (app_is_admin())
    WITH CHECK (app_is_admin());

ALTER TABLE permiso_usuario ENABLE ROW LEVEL SECURITY;
ALTER TABLE permiso_usuario FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS permiso_usuario_select_policy ON permiso_usuario;
CREATE POLICY permiso_usuario_select_policy ON permiso_usuario
    FOR SELECT
    USING (usuario_id = app_current_user_id() OR app_is_admin());

DROP POLICY IF EXISTS permiso_usuario_write_policy ON permiso_usuario;
CREATE POLICY permiso_usuario_write_policy ON permiso_usuario
    FOR ALL
    USING (app_is_admin())
    WITH CHECK (app_is_admin());

-- -----------------------------------------------------------------------------
-- 6. Tabla auditoria_movimiento: cada usuario solo inserta/consulta lo suyo;
--    Dirección consulta toda la bitácora
-- -----------------------------------------------------------------------------
ALTER TABLE auditoria_movimiento ENABLE ROW LEVEL SECURITY;
ALTER TABLE auditoria_movimiento FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS auditoria_select_policy ON auditoria_movimiento;
CREATE POLICY auditoria_select_policy ON auditoria_movimiento
    FOR SELECT
    USING (usuario_id = app_current_user_id() OR app_is_admin());

DROP POLICY IF EXISTS auditoria_insert_policy ON auditoria_movimiento;
CREATE POLICY auditoria_insert_policy ON auditoria_movimiento
    FOR INSERT
    WITH CHECK (
        usuario_id = app_current_user_id()
        OR app_is_admin()
        OR app_is_auth_flow()
    );

DROP POLICY IF EXISTS auditoria_delete_policy ON auditoria_movimiento;
CREATE POLICY auditoria_delete_policy ON auditoria_movimiento
    FOR DELETE
    USING (app_is_admin());

-- -----------------------------------------------------------------------------
-- 7. Tablas académicas con aislamiento por docente asignado (profesor)
-- -----------------------------------------------------------------------------
ALTER TABLE curso ENABLE ROW LEVEL SECURITY;
ALTER TABLE curso FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS curso_select_policy ON curso;
CREATE POLICY curso_select_policy ON curso
    FOR SELECT
    USING (
        app_is_staff()
        OR (app_current_user_role() = 'profesor' AND profesor_id = app_current_user_id())
    );

DROP POLICY IF EXISTS curso_write_policy ON curso;
CREATE POLICY curso_write_policy ON curso
    FOR ALL
    USING (app_is_staff())
    WITH CHECK (app_is_staff());

ALTER TABLE calificacion ENABLE ROW LEVEL SECURITY;
ALTER TABLE calificacion FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS calificacion_all_policy ON calificacion;
CREATE POLICY calificacion_all_policy ON calificacion
    FOR ALL
    USING (
        app_is_staff()
        OR (
            app_current_user_role() = 'profesor'
            AND EXISTS (
                SELECT 1 FROM curso c
                WHERE c.id = calificacion.curso_id
                  AND c.profesor_id = app_current_user_id()
            )
        )
    )
    WITH CHECK (
        app_is_staff()
        OR (
            app_current_user_role() = 'profesor'
            AND EXISTS (
                SELECT 1 FROM curso c
                WHERE c.id = calificacion.curso_id
                  AND c.profesor_id = app_current_user_id()
            )
        )
    );

ALTER TABLE asistencia ENABLE ROW LEVEL SECURITY;
ALTER TABLE asistencia FORCE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS asistencia_all_policy ON asistencia;
CREATE POLICY asistencia_all_policy ON asistencia
    FOR ALL
    USING (
        app_is_staff()
        OR (
            app_current_user_role() = 'profesor'
            AND EXISTS (
                SELECT 1 FROM curso c
                WHERE c.id = asistencia.curso_id
                  AND c.profesor_id = app_current_user_id()
            )
        )
    )
    WITH CHECK (
        app_is_staff()
        OR (
            app_current_user_role() = 'profesor'
            AND EXISTS (
                SELECT 1 FROM curso c
                WHERE c.id = asistencia.curso_id
                  AND c.profesor_id = app_current_user_id()
            )
        )
    );

-- -----------------------------------------------------------------------------
-- 8. Tablas operativas escolares (accesibles solo con sesión autenticada válida)
-- -----------------------------------------------------------------------------
ALTER TABLE estudiante ENABLE ROW LEVEL SECURITY;
ALTER TABLE estudiante FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS estudiante_auth_policy ON estudiante;
CREATE POLICY estudiante_auth_policy ON estudiante
    FOR ALL
    USING (app_current_user_id() IS NOT NULL)
    WITH CHECK (app_is_staff());

ALTER TABLE responsable ENABLE ROW LEVEL SECURITY;
ALTER TABLE responsable FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS responsable_auth_policy ON responsable;
CREATE POLICY responsable_auth_policy ON responsable
    FOR ALL
    USING (app_current_user_id() IS NOT NULL)
    WITH CHECK (app_is_staff());

ALTER TABLE estudiante_responsable ENABLE ROW LEVEL SECURITY;
ALTER TABLE estudiante_responsable FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS estudiante_responsable_auth_policy ON estudiante_responsable;
CREATE POLICY estudiante_responsable_auth_policy ON estudiante_responsable
    FOR ALL
    USING (app_current_user_id() IS NOT NULL)
    WITH CHECK (app_is_staff());

ALTER TABLE matricula ENABLE ROW LEVEL SECURITY;
ALTER TABLE matricula FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS matricula_auth_policy ON matricula;
CREATE POLICY matricula_auth_policy ON matricula
    FOR ALL
    USING (app_current_user_id() IS NOT NULL)
    WITH CHECK (app_is_staff());

ALTER TABLE pago ENABLE ROW LEVEL SECURITY;
ALTER TABLE pago FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS pago_staff_policy ON pago;
CREATE POLICY pago_staff_policy ON pago
    FOR ALL
    USING (app_is_staff())
    WITH CHECK (app_is_staff());

ALTER TABLE cuenta_pago ENABLE ROW LEVEL SECURITY;
ALTER TABLE cuenta_pago FORCE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS cuenta_pago_staff_policy ON cuenta_pago;
CREATE POLICY cuenta_pago_staff_policy ON cuenta_pago
    FOR ALL
    USING (app_is_staff())
    WITH CHECK (app_is_staff());

-- Tabla temporal de importación Excel (si ya existe, aislar por usuario_id)
DO $$
BEGIN
    IF to_regclass('public.excel_import_tmp') IS NOT NULL THEN
        EXECUTE 'ALTER TABLE excel_import_tmp ENABLE ROW LEVEL SECURITY';
        EXECUTE 'ALTER TABLE excel_import_tmp FORCE ROW LEVEL SECURITY';
        EXECUTE 'DROP POLICY IF EXISTS excel_import_tmp_own_policy ON excel_import_tmp';
        EXECUTE 'CREATE POLICY excel_import_tmp_own_policy ON excel_import_tmp FOR ALL USING (usuario_id = app_current_user_id() OR app_is_admin()) WITH CHECK (usuario_id = app_current_user_id() OR app_is_admin())';
    END IF;
END $$;

-- -----------------------------------------------------------------------------
-- 9. Tabla global de control de tasa (Rate Limiting / HTTP 429) sin RLS por usuario
-- -----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS seguridad_rate_limit (
    clave VARCHAR(128) NOT NULL PRIMARY KEY,
    intentos INT NOT NULL DEFAULT 0,
    ventana_inicio TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bloqueado_hasta TIMESTAMP NULL
);
CREATE INDEX IF NOT EXISTS idx_seguridad_rate_limit_ventana ON seguridad_rate_limit (ventana_inicio);

-- -----------------------------------------------------------------------------
-- 10. Nota operativa para entornos locales con superusuario 'postgres':
--    En PostgreSQL los roles SUPERUSER o BYPASSRLS omiten RLS. En Neon el rol
--    de aplicación (neondb_owner) no es superusuario y respeta FORCE RLS.
--    Para pruebas locales estrictas, ejecute con un rol sin BYPASSRLS:
--      CREATE ROLE app_runtime LOGIN PASSWORD 'clave_segura' NOSUPERUSER NOBYPASSRLS;
--      GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO app_runtime;
--      GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO app_runtime;
-- -----------------------------------------------------------------------------

COMMIT;
