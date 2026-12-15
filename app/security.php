<?php
/**
 * Módulo Central de Seguridad Web, Cloudflare, Cabeceras HTTP y RLS
 * /app/security.php
 */

/**
 * Determina si la petición actual se ejecuta en localhost / entorno de desarrollo local.
 */
function is_local_dev_host(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    $hostOnly = explode(':', $host)[0];
    return in_array($hostOnly, ['localhost', '127.0.0.1', '::1'], true);
}

/**
 * Determina si la petición llegó mediante HTTPS (directo, Vercel Proxy o Cloudflare CF-Visitor).
 */
function is_https_request(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }
    if (!empty($_SERVER['HTTP_CF_VISITOR'])) {
        $cfVisitor = json_decode((string) $_SERVER['HTTP_CF_VISITOR'], true);
        if (is_array($cfVisitor) && strtolower((string) ($cfVisitor['scheme'] ?? '')) === 'https') {
            return true;
        }
    }
    if (isset($_SERVER['HTTP_HOST']) && stripos((string) $_SERVER['HTTP_HOST'], '.vercel.app') !== false) {
        return true;
    }
    return false;
}

/**
 * Obtiene la IP real del cliente validando cabeceras de Cloudflare y proxies de confianza.
 */
function get_client_ip(): ?string
{
    // Priorizar CF-Connecting-IP solo cuando la petición proviene del proxy de Cloudflare
    $cfIp = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP)) {
        return $cfIp;
    }

    // En Vercel u otro proxy inverso confiable, tomar la primera IP válida de X-Forwarded-For
    $xff = trim((string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
    if ($xff !== '') {
        $parts = explode(',', $xff);
        $candidate = trim((string) ($parts[0] ?? ''));
        if ($candidate !== '' && filter_var($candidate, FILTER_VALIDATE_IP)) {
            return $candidate;
        }
    }

    $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        return $remote;
    }

    return null;
}

/**
 * Redirige HTTP plano hacia HTTPS en producción (compatible con Cloudflare "Always Use HTTPS").
 */
function enforce_https_redirect(): void
{
    if (PHP_SAPI === 'cli' || headers_sent() || is_local_dev_host() || is_https_request()) {
        return;
    }

    $forceFlag = $_ENV['CLOUDFLARE_FORCE_HTTPS'] ?? $_SERVER['CLOUDFLARE_FORCE_HTTPS'] ?? getenv('CLOUDFLARE_FORCE_HTTPS');
    $isVercel = !empty($_ENV['VERCEL']) || !empty($_SERVER['VERCEL']) || getenv('VERCEL') !== false;
    if (!$isVercel && $forceFlag !== '1') {
        return;
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        return;
    }

    $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return;
    }

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
    if ($uri === '' || $uri[0] !== '/') {
        $uri = '/' . ltrim($uri, '/');
    }

    header('Location: https://' . $host . $uri, true, 301);
    exit;
}

/**
 * Emite cabeceras de seguridad HTTP (HSTS, CSP, anti-clickjacking, aislamiento y anti-bots).
 */
function emit_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    $isHttps = is_https_request();
    if ($isHttps && !is_local_dev_host()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
    }

    $cspDirectives = [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self' https://accounts.google.com",
        "script-src 'self' https://cdn.jsdelivr.net https://challenges.cloudflare.com",
        "script-src-attr 'unsafe-inline'",
        "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com",
        "font-src 'self' data: https://cdn.jsdelivr.net https://fonts.gstatic.com",
        "img-src 'self' data: blob:",
        "connect-src 'self' https://cdn.jsdelivr.net https://challenges.cloudflare.com",
        "frame-src 'self' https://challenges.cloudflare.com",
    ];
    if ($isHttps && !is_local_dev_host()) {
        $cspDirectives[] = 'upgrade-insecure-requests';
    }

    header('Content-Security-Policy: ' . implode('; ', $cspDirectives));
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin-allow-popups');
    header('X-Permitted-Cross-Domain-Policies: none');

    $scriptPath = (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? '');
    if (preg_match('#/(director|asistente)/#', $scriptPath)) {
        header('X-Robots-Tag: noindex, nofollow, noarchive');
    }
}

/**
 * Sincroniza el contexto de identidad del usuario actual en PostgreSQL para Row-Level Security (RLS).
 */
function rls_sync_db_context(?PDO $pdo, bool $authFlow = false): void
{
    if (!$pdo instanceof PDO || !function_exists('db_is_pgsql') || !db_is_pgsql($pdo)) {
        return;
    }

    $uid = isset($_SESSION['user_id']) && is_numeric($_SESSION['user_id']) && (int) $_SESSION['user_id'] > 0
        ? (string) (int) $_SESSION['user_id']
        : '';
    $rol = strtolower(trim((string) ($_SESSION['rol'] ?? '')));
    $flowFlag = $authFlow ? '1' : '0';

    try {
        $stmt = $pdo->prepare(
            "SELECT set_config('app.current_user_id', :uid, false),
                    set_config('app.current_user_role', :rol, false),
                    set_config('app.auth_flow', :flow, false)"
        );
        $stmt->execute([
            'uid'  => $uid,
            'rol'  => $rol,
            'flow' => $flowFlag,
        ]);
    } catch (Throwable $e) {
        error_log('No se pudo establecer contexto RLS en PostgreSQL: ' . $e->getMessage());
    }
}

/**
 * Habilita temporalmente el contexto de flujo pre-autenticación (login, OAuth, recuperación) para RLS.
 */
function rls_enter_auth_flow(?PDO $pdo): void
{
    rls_sync_db_context($pdo, true);
}

/**
 * Desactiva el contexto de flujo pre-autenticación y reafirma la identidad actual en RLS.
 */
function rls_leave_auth_flow(?PDO $pdo): void
{
    rls_sync_db_context($pdo, false);
}

/**
 * Garantiza y persiste un token CSRF en la sesión stateless.
 */
function ensure_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        if (function_exists('save_stateless_session')) {
            save_stateless_session();
        }
    }
    return $_SESSION['csrf_token'];
}

/**
 * Valida un token CSRF enviado por POST mediante comparación en tiempo constante.
 */
function verify_csrf_token(?string $submittedToken): bool
{
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    return is_string($sessionToken)
        && $sessionToken !== ''
        && is_string($submittedToken)
        && hash_equals($sessionToken, $submittedToken);
}

/**
 * Asegura la tabla de control de tasa (rate limiting) para mitigación de fuerza bruta y bots.
 */
function ensure_rate_limit_table(PDO $pdo): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $ready = true;
    try {
        if (function_exists('db_is_pgsql') && db_is_pgsql($pdo)) {
            $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS seguridad_rate_limit (
    clave VARCHAR(128) NOT NULL PRIMARY KEY,
    intentos INT NOT NULL DEFAULT 0,
    ventana_inicio TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    bloqueado_hasta TIMESTAMP NULL
)
SQL);
        } else {
            $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS seguridad_rate_limit (
    clave VARCHAR(128) NOT NULL PRIMARY KEY,
    intentos INT NOT NULL DEFAULT 0,
    ventana_inicio DATETIME NOT NULL,
    bloqueado_hasta DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
SQL);
        }
    } catch (Throwable) {
        // Si el rol no tiene permiso DDL, se usará respaldo en sesión
    }
}

/**
 * Verifica si una clave (scope + IP/identificador) está temporalmente bloqueada por exceso de intentos.
 *
 * @return array{blocked: bool, retry_after: int}
 */
function check_rate_limit(PDO $pdo, string $scope, string $identifier, int $maxAttempts = 5, int $windowSeconds = 900): array
{
    $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    $now = time();

    try {
        ensure_rate_limit_table($pdo);
        $stmt = $pdo->prepare('SELECT intentos, ventana_inicio, bloqueado_hasta FROM seguridad_rate_limit WHERE clave = :clave LIMIT 1');
        $stmt->execute(['clave' => $key]);
        $row = $stmt->fetch();
        if ($row && !empty($row['bloqueado_hasta'])) {
            $blockedUntil = strtotime((string) $row['bloqueado_hasta']);
            if ($blockedUntil !== false && $blockedUntil > $now) {
                return ['blocked' => true, 'retry_after' => $blockedUntil - $now];
            }
        }
    } catch (Throwable) {
        $sess = $_SESSION['rate_limit'][$key] ?? null;
        if (is_array($sess) && (int) ($sess['blocked_until'] ?? 0) > $now) {
            return ['blocked' => true, 'retry_after' => (int) $sess['blocked_until'] - $now];
        }
    }

    return ['blocked' => false, 'retry_after' => 0];
}

/**
 * Registra un intento fallido y bloquea al superar el umbral.
 */
function record_rate_limit_hit(PDO $pdo, string $scope, string $identifier, int $maxAttempts = 5, int $windowSeconds = 900): void
{
    $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    $now = time();
    $nowSql = date('Y-m-d H:i:s', $now);

    try {
        ensure_rate_limit_table($pdo);
        $stmt = $pdo->prepare('SELECT intentos, ventana_inicio FROM seguridad_rate_limit WHERE clave = :clave LIMIT 1');
        $stmt->execute(['clave' => $key]);
        $row = $stmt->fetch();

        $intentos = 1;
        $ventanaTs = $now;
        if ($row) {
            $prevTs = strtotime((string) $row['ventana_inicio']) ?: 0;
            if (($now - $prevTs) <= $windowSeconds) {
                $intentos = (int) $row['intentos'] + 1;
                $ventanaTs = $prevTs;
            }
        }

        $blockedUntil = $intentos >= $maxAttempts ? date('Y-m-d H:i:s', $now + $windowSeconds) : null;
        $ventanaSql = date('Y-m-d H:i:s', $ventanaTs);

        if ($row) {
            $upd = $pdo->prepare('UPDATE seguridad_rate_limit SET intentos = :i, ventana_inicio = :v, bloqueado_hasta = :b WHERE clave = :k');
            $upd->execute(['i' => $intentos, 'v' => $ventanaSql, 'b' => $blockedUntil, 'k' => $key]);
        } else {
            $ins = $pdo->prepare('INSERT INTO seguridad_rate_limit (clave, intentos, ventana_inicio, bloqueado_hasta) VALUES (:k, :i, :v, :b)');
            $ins->execute(['k' => $key, 'i' => $intentos, 'v' => $ventanaSql, 'b' => $blockedUntil]);
        }
    } catch (Throwable) {
        $prev = $_SESSION['rate_limit'][$key] ?? ['count' => 0, 'start' => $now, 'blocked_until' => 0];
        if (($now - (int) $prev['start']) > $windowSeconds) {
            $prev = ['count' => 0, 'start' => $now, 'blocked_until' => 0];
        }
        $prev['count'] = (int) $prev['count'] + 1;
        if ($prev['count'] >= $maxAttempts) {
            $prev['blocked_until'] = $now + $windowSeconds;
        }
        $_SESSION['rate_limit'][$key] = $prev;
        if (function_exists('save_stateless_session')) {
            save_stateless_session();
        }
    }
}

/**
 * Limpia el contador de rate limit tras un acceso exitoso.
 */
function clear_rate_limit(PDO $pdo, string $scope, string $identifier): void
{
    $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    try {
        $pdo->prepare('DELETE FROM seguridad_rate_limit WHERE clave = :k')->execute(['k' => $key]);
    } catch (Throwable) {
        // Ignorar si la tabla aún no existe
    }
    if (isset($_SESSION['rate_limit'][$key])) {
        unset($_SESSION['rate_limit'][$key]);
    }
}

/**
 * Consume un cupo atómico de tasa (Rate Limiting) en BD o archivo temporal si no hay BD.
 *
 * @return array{allowed: bool, limit: int, remaining: int, reset: int, retry_after: int}
 */
function consume_rate_limit_slot(?PDO $pdo, string $scope, string $identifier, int $maxRequests, int $windowSeconds): array
{
    $key = hash('sha256', $scope . '|' . strtolower(trim($identifier)));
    $now = time();
    $maxRequests = max(1, $maxRequests);
    $windowSeconds = max(1, $windowSeconds);
    $nowSql = date('Y-m-d H:i:s', $now);
    $windowCutoffSql = date('Y-m-d H:i:s', $now - $windowSeconds);
    $blockUntilSql = date('Y-m-d H:i:s', $now + $windowSeconds);

    if ($pdo instanceof PDO) {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if (function_exists('db_is_pgsql') && db_is_pgsql($pdo)) {
                    $stmt = $pdo->prepare(
                        'INSERT INTO seguridad_rate_limit (clave, intentos, ventana_inicio, bloqueado_hasta)
                         VALUES (:k, 1, :ahora, NULL)
                         ON CONFLICT (clave) DO UPDATE
                         SET intentos = CASE
                                 WHEN seguridad_rate_limit.bloqueado_hasta IS NOT NULL
                                  AND seguridad_rate_limit.bloqueado_hasta > :ahora
                                     THEN :max_plus_one
                                 WHEN seguridad_rate_limit.ventana_inicio <= :cutoff
                                     THEN 1
                                 ELSE seguridad_rate_limit.intentos + 1
                             END,
                             ventana_inicio = CASE
                                 WHEN seguridad_rate_limit.bloqueado_hasta IS NOT NULL
                                  AND seguridad_rate_limit.bloqueado_hasta > :ahora
                                     THEN seguridad_rate_limit.ventana_inicio
                                 WHEN seguridad_rate_limit.ventana_inicio <= :cutoff
                                     THEN :ahora
                                 ELSE seguridad_rate_limit.ventana_inicio
                             END,
                             bloqueado_hasta = CASE
                                 WHEN seguridad_rate_limit.bloqueado_hasta IS NOT NULL
                                  AND seguridad_rate_limit.bloqueado_hasta > :ahora
                                     THEN seguridad_rate_limit.bloqueado_hasta
                                 WHEN seguridad_rate_limit.ventana_inicio > :cutoff
                                  AND (seguridad_rate_limit.intentos + 1) > :max_req
                                     THEN :bloqueo
                                 ELSE NULL
                             END
                         RETURNING intentos, ventana_inicio, bloqueado_hasta'
                    );
                    $stmt->execute([
                        'k'            => $key,
                        'ahora'        => $nowSql,
                        'cutoff'       => $windowCutoffSql,
                        'max_req'      => $maxRequests,
                        'max_plus_one' => $maxRequests + 1,
                        'bloqueo'      => $blockUntilSql,
                    ]);
                    $row = $stmt->fetch();
                } else {
                    $upd = $pdo->prepare(
                        'INSERT INTO seguridad_rate_limit (clave, intentos, ventana_inicio, bloqueado_hasta)
                         VALUES (:k, 1, :ahora, NULL)
                         ON DUPLICATE KEY UPDATE
                             bloqueado_hasta = IF(
                                 bloqueado_hasta IS NOT NULL AND bloqueado_hasta > :ahora,
                                 bloqueado_hasta,
                                 IF(ventana_inicio > :cutoff AND (intentos + 1) > :max_req, :bloqueo, NULL)
                             ),
                             intentos = IF(
                                 bloqueado_hasta IS NOT NULL AND bloqueado_hasta > :ahora,
                                 :max_plus_one,
                                 IF(ventana_inicio <= :cutoff, 1, intentos + 1)
                             ),
                             ventana_inicio = IF(
                                 bloqueado_hasta IS NOT NULL AND bloqueado_hasta > :ahora,
                                 ventana_inicio,
                                 IF(ventana_inicio <= :cutoff, :ahora, ventana_inicio)
                             )'
                    );
                    $upd->execute([
                        'k'            => $key,
                        'ahora'        => $nowSql,
                        'cutoff'       => $windowCutoffSql,
                        'max_req'      => $maxRequests,
                        'max_plus_one' => $maxRequests + 1,
                        'bloqueo'      => $blockUntilSql,
                    ]);
                    $sel = $pdo->prepare('SELECT intentos, ventana_inicio, bloqueado_hasta FROM seguridad_rate_limit WHERE clave = :k LIMIT 1');
                    $sel->execute(['k' => $key]);
                    $row = $sel->fetch();
                }

                if (is_array($row)) {
                    // Limpieza probabilística de registros antiguos (2% de las peticiones)
                    if (mt_rand(1, 50) === 1) {
                        $oldCutoff = date('Y-m-d H:i:s', $now - 86400);
                        $pdo->prepare('DELETE FROM seguridad_rate_limit WHERE ventana_inicio < :old AND (bloqueado_hasta IS NULL OR bloqueado_hasta < :ahora)')
                            ->execute(['old' => $oldCutoff, 'ahora' => $nowSql]);
                    }

                    $intentos = (int) ($row['intentos'] ?? 1);
                    $ventanaTs = strtotime((string) ($row['ventana_inicio'] ?? $nowSql)) ?: $now;
                    $resetTs = $ventanaTs + $windowSeconds;
                    $blockedUntilTs = !empty($row['bloqueado_hasta']) ? (strtotime((string) $row['bloqueado_hasta']) ?: 0) : 0;

                    if ($blockedUntilTs > $now || $intentos > $maxRequests) {
                        $retryAfter = max(1, ($blockedUntilTs > $now ? $blockedUntilTs : $resetTs) - $now);
                        return [
                            'allowed'     => false,
                            'limit'       => $maxRequests,
                            'remaining'   => 0,
                            'reset'       => $now + $retryAfter,
                            'retry_after' => $retryAfter,
                        ];
                    }

                    return [
                        'allowed'     => true,
                        'limit'       => $maxRequests,
                        'remaining'   => max(0, $maxRequests - $intentos),
                        'reset'       => max($now + 1, $resetTs),
                        'retry_after' => 0,
                    ];
                }
                break;
            } catch (Throwable) {
                if ($attempt === 0) {
                    ensure_rate_limit_table($pdo);
                    continue;
                }
            }
        }
    }

    // Respaldo por archivo temporal con bloqueo exclusivo (cuando no hay BD)
    $filePath = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'se_rl_' . $key . '.json';
    $fh = @fopen($filePath, 'c+');
    if ($fh) {
        if (@flock($fh, LOCK_EX)) {
            $raw = stream_get_contents($fh);
            $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($state) || (($now - (int) ($state['start'] ?? 0)) >= $windowSeconds && (int) ($state['blocked_until'] ?? 0) <= $now)) {
                $state = ['count' => 0, 'start' => $now, 'blocked_until' => 0];
            }

            if ((int) ($state['blocked_until'] ?? 0) > $now) {
                $retryAfter = max(1, (int) $state['blocked_until'] - $now);
                @flock($fh, LOCK_UN);
                @fclose($fh);
                return ['allowed' => false, 'limit' => $maxRequests, 'remaining' => 0, 'reset' => $now + $retryAfter, 'retry_after' => $retryAfter];
            }

            $state['count'] = (int) ($state['count'] ?? 0) + 1;
            if ($state['count'] > $maxRequests) {
                $state['blocked_until'] = $now + $windowSeconds;
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($state));
            fflush($fh);
            @flock($fh, LOCK_UN);
            @fclose($fh);

            if ((int) $state['count'] > $maxRequests) {
                return ['allowed' => false, 'limit' => $maxRequests, 'remaining' => 0, 'reset' => $now + $windowSeconds, 'retry_after' => $windowSeconds];
            }
            return [
                'allowed'     => true,
                'limit'       => $maxRequests,
                'remaining'   => max(0, $maxRequests - (int) $state['count']),
                'reset'       => (int) $state['start'] + $windowSeconds,
                'retry_after' => 0,
            ];
        }
        @fclose($fh);
    }

    return ['allowed' => true, 'limit' => $maxRequests, 'remaining' => $maxRequests, 'reset' => $now + $windowSeconds, 'retry_after' => 0];
}

/**
 * Emite respuesta HTTP 429 (Too Many Requests) en formato JSON o HTML según el cliente.
 */
function render_rate_limit_429(array $rateResult): void
{
    $retryAfter = max(1, (int) ($rateResult['retry_after'] ?? 60));
    if (!headers_sent()) {
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-RateLimit-Limit: ' . (int) ($rateResult['limit'] ?? 0));
        header('X-RateLimit-Remaining: 0');
        header('X-RateLimit-Reset: ' . (int) ($rateResult['reset'] ?? (time() + $retryAfter)));
    }

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $isAjax = isset($_GET['ajax'])
        || str_contains($accept, 'application/json')
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';

    if ($isAjax) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'error'       => "Has realizado demasiadas peticiones. Espera {$retryAfter} segundo(s) antes de volver a intentar.",
            'retry_after' => $retryAfter,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (!headers_sent()) {
        header('Content-Type: text/html; charset=utf-8');
    }
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>429 - Límite de Peticiones</title>'
        . '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet"></head>'
        . '<body class="bg-light d-flex align-items-center justify-content-center vh-100">'
        . '<div class="text-center p-4 bg-white rounded-4 shadow-sm border" style="max-width: 480px;">'
        . '<h1 class="display-5 fw-bold text-danger mb-2">429</h1>'
        . '<h2 class="h5 fw-bold text-dark mb-2">Demasiadas peticiones</h2>'
        . '<p class="text-muted small mb-3">Por protección del sistema contra abuso y bots, tu acceso fue limitado temporalmente. '
        . 'Inténtalo nuevamente en <strong>' . $retryAfter . ' segundo(s)</strong>.</p>'
        . '<a href="/" class="btn btn-primary btn-sm px-4 fw-semibold">Ir al inicio</a>'
        . '</div></body></html>';
    exit;
}

/**
 * Aplica control global de tasa (Limit Request) por IP y tipo de ruta en toda la aplicación.
 */
function enforce_global_rate_limit(?PDO $pdo): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }

    $enabled = $_ENV['RATE_LIMIT_ENABLED'] ?? $_SERVER['RATE_LIMIT_ENABLED'] ?? getenv('RATE_LIMIT_ENABLED');
    if ($enabled === '0') {
        return;
    }

    $ip = get_client_ip() ?? 'unknown';
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $script = strtolower(basename((string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? 'index.php')));

    $windowSec = max(10, (int) ($_ENV['RATE_LIMIT_WINDOW_SEC'] ?? $_SERVER['RATE_LIMIT_WINDOW_SEC'] ?? getenv('RATE_LIMIT_WINDOW_SEC') ?: 60));
    $getMax    = max(10, (int) ($_ENV['RATE_LIMIT_GET_MAX'] ?? $_SERVER['RATE_LIMIT_GET_MAX'] ?? getenv('RATE_LIMIT_GET_MAX') ?: 120));
    $postMax   = max(5, (int) ($_ENV['RATE_LIMIT_POST_MAX'] ?? $_SERVER['RATE_LIMIT_POST_MAX'] ?? getenv('RATE_LIMIT_POST_MAX') ?: 30));

    if (in_array($script, ['google_oauth.php', 'google_callback.php'], true)) {
        $scope = 'req_oauth';
        $maxReq = 20;
        $win = 300;
    } elseif ($script === 'importar_excel.php' && $method === 'POST') {
        $scope = 'req_import';
        $maxReq = 10;
        $win = 300;
    } elseif (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        $scope = 'req_post';
        $maxReq = $postMax;
        $win = $windowSec;
    } else {
        $scope = 'req_get';
        $maxReq = $getMax;
        $win = $windowSec;
    }

    $res = consume_rate_limit_slot($pdo, $scope, $ip, $maxReq, $win);
    if (!headers_sent()) {
        header('X-RateLimit-Limit: ' . $res['limit']);
        header('X-RateLimit-Remaining: ' . $res['remaining']);
        header('X-RateLimit-Reset: ' . $res['reset']);
    }

    if (!$res['allowed']) {
        if ($pdo instanceof PDO && function_exists('registrar_auditoria')) {
            registrar_auditoria('rate_limit_excedido', "Límite de peticiones excedido ({$scope}, IP: {$ip}, script: {$script}).");
        }
        render_rate_limit_429($res);
    }
}

/**
 * Verifica el token anti-bot de Cloudflare Turnstile cuando las variables de entorno están configuradas.
 */
function is_turnstile_configured(): bool
{
    $siteKey = trim((string) ($_ENV['TURNSTILE_SITE_KEY'] ?? $_SERVER['TURNSTILE_SITE_KEY'] ?? getenv('TURNSTILE_SITE_KEY') ?: ''));
    $secretKey = trim((string) ($_ENV['TURNSTILE_SECRET_KEY'] ?? $_SERVER['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));
    return $siteKey !== '' && $secretKey !== '';
}

function get_turnstile_site_key(): string
{
    return trim((string) ($_ENV['TURNSTILE_SITE_KEY'] ?? $_SERVER['TURNSTILE_SITE_KEY'] ?? getenv('TURNSTILE_SITE_KEY') ?: ''));
}

function verify_turnstile_token(string $token): bool
{
    if (!is_turnstile_configured()) {
        return true;
    }
    $secretKey = trim((string) ($_ENV['TURNSTILE_SECRET_KEY'] ?? $_SERVER['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));
    $token = trim($token);
    if ($token === '') {
        return false;
    }

    $payload = http_build_query([
        'secret'   => $secretKey,
        'response' => $token,
        'remoteip' => get_client_ip() ?? '',
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init('https://challenges.cloudflare.com/turnstile/v0/siteverify');
        $opts = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (defined('CURLPROTO_HTTPS')) {
            $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        unset($ch);
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) && !empty($decoded['success']);
    }

    $ctx = stream_context_create([
        'http' => [
            'method'          => 'POST',
            'header'          => "Content-Type: application/x-www-form-urlencoded\r\n",
            'content'         => $payload,
            'timeout'         => 8,
            'follow_location' => 0,
        ],
    ]);
    $raw = @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx);
    if (!is_string($raw) || $raw === '') {
        return false;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) && !empty($decoded['success']);
}
