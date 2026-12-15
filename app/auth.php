<?php
/**
 * Módulo de Autenticación, Control de Accesos, Permisos y Auditoría
 */

/**
 * Exige que el usuario haya iniciado sesión y pertenezca a uno de los roles permitidos.
 */
function require_auth(array $roles = []): void
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: /login.php');
        exit;
    }

    if (empty($_SESSION['csrf_token']) && function_exists('ensure_csrf_token')) {
        ensure_csrf_token();
    }

    if ($roles !== [] && !in_array($_SESSION['rol'] ?? '', $roles, true)) {
        http_response_code(403);
        exit('No tienes permisos para acceder a esta página.');
    }
}

/**
 * Comprueba si el usuario autenticado cuenta con un permiso específico o equivalente.
 */
function has_permission(string $permission): bool
{
    if (in_array(strtolower($_SESSION['rol'] ?? ''), ['hiperadmin', 'director', 'administrador'], true)) {
        return true;
    }

    global $pdo;
    if (!isset($pdo)) {
        return false;
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }

    // Mapeo de compatibilidad con permisos heredados
    $fallbackMap = [
        'p_estudiantes'      => ['p_estudiantes', 'p_matricular'],
        'p_padres'           => ['p_padres', 'p_editar'],
        'p_calificar'        => ['p_calificar', 'p_matricular'],
        'p_cursos_periodos'  => ['p_cursos_periodos', 'p_matricular'],
        'p_cierre_academico' => ['p_cierre_academico', 'p_matricular'],
        'p_reportes_caja'    => ['p_reportes_caja', 'p_cobrar'],
        'p_editar'           => ['p_editar', 'p_padres'],
    ];

    // Cachear en memoria todos los permisos activos del usuario por petición (1 sola consulta SQL)
    static $userPermissionsCache = [];
    if (!isset($userPermissionsCache[$userId])) {
        $stmt = $pdo->prepare(
            'SELECT permisos.codigo
             FROM usuario_permisos AS asignacion
             JOIN permisos ON permisos.id = asignacion.permiso_id
             WHERE asignacion.usuario_id = ?
               AND permisos.activo = TRUE'
        );
        $stmt->execute([$userId]);
        $userPermissionsCache[$userId] = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    $codigosAChequear = $fallbackMap[$permission] ?? [$permission];
    foreach ($codigosAChequear as $codigo) {
        if (isset($userPermissionsCache[$userId][$codigo])) {
            return true;
        }
    }

    return false;
}

/**
 * Comprueba si el usuario tiene al menos uno de los permisos indicados.
 */
function has_any_permission(array $permissions): bool
{
    if (in_array(strtolower($_SESSION['rol'] ?? ''), ['hiperadmin', 'director', 'administrador'], true)) {
        return true;
    }
    foreach ($permissions as $p) {
        if (has_permission($p)) {
            return true;
        }
    }
    return false;
}

/**
 * Exige que el usuario cuente con el permiso indicado; si no, responde con 403.
 */
function require_permission(string $permission): void
{
    if (in_array(strtolower($_SESSION['rol'] ?? ''), ['hiperadmin', 'director', 'administrador'], true)) {
        return;
    }

    if (!has_permission($permission)) {
        http_response_code(403);
        exit('No tienes permiso para realizar esta acción.');
    }
}

/**
 * Exige que el usuario cuente con al menos uno de los permisos indicados.
 */
function require_any_permission(array $permissions): void
{
    if (in_array(strtolower($_SESSION['rol'] ?? ''), ['hiperadmin', 'director', 'administrador'], true)) {
        return;
    }
    if (!has_any_permission($permissions)) {
        http_response_code(403);
        exit('No tienes permiso para realizar esta acción.');
    }
}

/**
 * Retorna true si el usuario actual tiene rol directivo / administrador.
 */
function is_director(): bool
{
    return in_array(strtolower($_SESSION['rol'] ?? ''), ['director', 'hiperadmin', 'administrador'], true);
}

/**
 * Exige acceso exclusivo de directores o administradores.
 */
function require_director(): void
{
    require_auth(['director', 'hiperadmin', 'administrador']);
}

/**
 * Registra una acción en la tabla de auditoría del sistema escolar.
 */
function registrar_auditoria(string $accion, string $detalles, ?int $usuarioId = null): void
{
    global $pdo;
    $targetId = $usuarioId ?? ($_SESSION['user_id'] ?? null);
    if (!isset($pdo) || $targetId === null) {
        return;
    }

    try {
        // Obtener IP real priorizando cabecera de Cloudflare y validando formato IP
        $cleanIp = function_exists('get_client_ip') ? get_client_ip() : null;
        if ($cleanIp === null) {
            $rawIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
            if (!empty($rawIp)) {
                $parts = explode(',', $rawIp);
                $firstIp = trim($parts[0]);
                if (filter_var($firstIp, FILTER_VALIDATE_IP)) {
                    $cleanIp = $firstIp;
                }
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO auditoria_movimiento (usuario_id, accion, detalles, ip_origen)
             VALUES (:usuario_id, :accion, :detalles, :ip_origen)'
        );
        $stmt->execute([
            'usuario_id' => $targetId,
            'accion'     => $accion,
            'detalles'   => $detalles,
            'ip_origen'  => $cleanIp,
        ]);
    } catch (\Throwable $e) {
        // La auditoría no debe bloquear el flujo principal de la aplicación
        error_log('Error al registrar auditoría: ' . $e->getMessage());
    }
}
