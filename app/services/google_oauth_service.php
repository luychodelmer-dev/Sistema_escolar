<?php
/**
 * Servicio de Autenticación y Vinculación con Google OAuth 2.0 (OpenID Connect)
 * Implementación en PHP nativo por HTTPS sin dependencias externas (compatible con Vercel).
 * /app/services/google_oauth_service.php
 */

require_once __DIR__ . '/mail_service.php';

/**
 * Asegura las columnas de vinculación Google en la tabla usuario.
 */
function asegurar_esquema_google_usuario(PDO $pdo): void
{
    asegurar_columna_telefono_usuario($pdo);
    try {
        $pdo->exec(<<<'SQL'
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS google_sub VARCHAR(64);
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS google_email VARCHAR(150);
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS google_vinculado_en TIMESTAMP;
CREATE UNIQUE INDEX IF NOT EXISTS usuario_google_sub_unique
    ON usuario (google_sub)
    WHERE google_sub IS NOT NULL AND google_sub <> '';
SQL);
    } catch (Throwable) {
        // Estructura ya actualizada
    }
}

/**
 * Indica si las credenciales de Google OAuth 2.0 están configuradas.
 */
function is_google_oauth_configured(): bool
{
    return get_mail_env('GOOGLE_CLIENT_ID') !== '' && get_mail_env('GOOGLE_CLIENT_SECRET') !== '';
}

/**
 * Obtiene la URL de callback configurada o la construye dinámicamente según el host actual.
 */
function google_oauth_redirect_uri(): string
{
    $configured = get_mail_env('GOOGLE_REDIRECT_URI');
    if ($configured !== '') {
        return $configured;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'vercel.app') !== false);
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    return "{$scheme}://{$host}/google_callback.php";
}

/**
 * Construye la URL de autorización OAuth 2.0 de Google con state CSRF y PKCE.
 */
function google_oauth_build_auth_url(string $state, string $codeChallenge, string $loginHint = ''): string
{
    $params = [
        'client_id'             => get_mail_env('GOOGLE_CLIENT_ID'),
        'redirect_uri'          => google_oauth_redirect_uri(),
        'response_type'         => 'code',
        'scope'                 => 'openid email profile',
        'state'                 => $state,
        'code_challenge'        => $codeChallenge,
        'code_challenge_method' => 'S256',
        'prompt'                => 'select_account',
        'access_type'           => 'online',
    ];
    if ($loginHint !== '') {
        $params['login_hint'] = $loginHint;
    }
    return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params);
}

/**
 * Genera par PKCE (verifier y challenge S256).
 *
 * @return array{verifier: string, challenge: string}
 */
function google_oauth_generar_pkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    return ['verifier' => $verifier, 'challenge' => $challenge];
}

/**
 * Ejecuta una petición HTTP POST form-urlencoded o GET JSON contra la API de Google.
 */
function google_http_request(string $url, string $method = 'GET', array $headers = [], string $body = ''): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
        ];
        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($response === false) {
            return ['ok' => false, 'status' => $status, 'error' => $err ?: 'Error de conexión con Google.', 'data' => null];
        }
        $decoded = json_decode((string) $response, true);
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => '', 'data' => is_array($decoded) ? $decoded : null];
    }

    if (!in_array('https', stream_get_wrappers(), true)) {
        return ['ok' => false, 'status' => 0, 'error' => 'El servidor PHP no tiene cURL ni OpenSSL/HTTPS habilitado.', 'data' => null];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => strtoupper($method),
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $body,
            'ignore_errors' => true,
            'timeout'       => 12,
        ],
    ]);
    $response = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    if ($response === false) {
        return ['ok' => false, 'status' => $status, 'error' => 'No se pudo conectar con Google.', 'data' => null];
    }
    $decoded = json_decode((string) $response, true);
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => '', 'data' => is_array($decoded) ? $decoded : null];
}

/**
 * Intercambia el authorization code de Google por tokens y obtiene el perfil verificado (sub, email, name).
 *
 * @return array{ok: bool, sub: string, email: string, email_verified: bool, name: string, error: string}
 */
function google_oauth_exchange_code(string $code, string $codeVerifier): array
{
    $clientId = get_mail_env('GOOGLE_CLIENT_ID');
    $clientSecret = get_mail_env('GOOGLE_CLIENT_SECRET');
    $redirectUri = google_oauth_redirect_uri();

    $tokenPayload = http_build_query([
        'code'          => $code,
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirectUri,
        'grant_type'    => 'authorization_code',
        'code_verifier' => $codeVerifier,
    ]);

    $tokenRes = google_http_request(
        'https://oauth2.googleapis.com/token',
        'POST',
        ['Content-Type: application/x-www-form-urlencoded'],
        $tokenPayload
    );

    if (!$tokenRes['ok'] || empty($tokenRes['data']['access_token'])) {
        $detail = (string) ($tokenRes['data']['error_description'] ?? $tokenRes['data']['error'] ?? $tokenRes['error'] ?? 'Token inválido.');
        return ['ok' => false, 'sub' => '', 'email' => '', 'email_verified' => false, 'name' => '', 'error' => 'No se pudo validar el código con Google: ' . $detail];
    }

    $accessToken = (string) $tokenRes['data']['access_token'];
    $idToken = (string) ($tokenRes['data']['id_token'] ?? '');

    // Validar audiencia del id_token si está presente
    if ($idToken !== '') {
        $infoRes = google_http_request('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken));
        if ($infoRes['ok'] && is_array($infoRes['data'])) {
            $aud = (string) ($infoRes['data']['aud'] ?? '');
            if ($aud !== '' && !hash_equals($clientId, $aud)) {
                return ['ok' => false, 'sub' => '', 'email' => '', 'email_verified' => false, 'name' => '', 'error' => 'El token de Google no corresponde a esta aplicación.'];
            }
        }
    }

    $userRes = google_http_request(
        'https://openidconnect.googleapis.com/v1/userinfo',
        'GET',
        ['Authorization: Bearer ' . $accessToken]
    );

    if (!$userRes['ok'] || empty($userRes['data']['sub']) || empty($userRes['data']['email'])) {
        return ['ok' => false, 'sub' => '', 'email' => '', 'email_verified' => false, 'name' => '', 'error' => 'No se pudieron obtener los datos de la cuenta de Google.'];
    }

    $u = $userRes['data'];
    $verified = ($u['email_verified'] ?? false) === true || ($u['email_verified'] ?? '') === 'true';

    return [
        'ok'             => true,
        'sub'            => (string) $u['sub'],
        'email'          => trim((string) $u['email']),
        'email_verified' => $verified,
        'name'           => trim((string) ($u['name'] ?? '')),
        'error'          => '',
    ];
}
