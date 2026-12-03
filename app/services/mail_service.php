<?php
/**
 * Servicio de Envío de Correos Transaccionales (API HTTP: Resend / Brevo)
 * Compatible con entornos Serverless (Vercel) sin dependencias externas.
 * /app/services/mail_service.php
 */

/**
 * Obtiene una variable de entorno desde $_ENV, $_SERVER o getenv().
 */
function get_mail_env(string $key, string $default = ''): string
{
    $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
    if ($val === false || $val === null) {
        return $default;
    }
    $trimmed = trim((string) $val);
    return $trimmed !== '' ? $trimmed : $default;
}

/**
 * Indica si existe un proveedor de correo configurado (RESEND_API_KEY o BREVO_API_KEY).
 */
function is_email_service_configured(): bool
{
    return get_mail_env('RESEND_API_KEY') !== '' || get_mail_env('BREVO_API_KEY') !== '';
}

/**
 * Verifica si el correo tiene un dominio enrutable por internet (descarta .local, .localhost, etc.).
 */
function is_routable_email(string $email): bool
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    if ($domain === '' || strpos($domain, '.') === false) {
        return false;
    }
    foreach (['.local', '.localhost', '.invalid', '.test', '.example'] as $blockedSuffix) {
        if (str_ends_with($domain, $blockedSuffix)) {
            return false;
        }
    }
    return true;
}

/**
 * Ejecuta una petición POST JSON por HTTPS usando cURL o stream wrapper nativo.
 */
function mail_http_post_json(string $url, array $headers, array $payload): array
{
    $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE);
    if ($jsonBody === false) {
        return ['ok' => false, 'status' => 0, 'error' => 'No se pudo serializar el correo.'];
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => $jsonBody,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            return ['ok' => false, 'status' => $status, 'error' => $curlErr ?: 'Error de red al enviar correo.'];
        }
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $response];
    }

    if (!in_array('https', stream_get_wrappers(), true)) {
        return ['ok' => false, 'status' => 0, 'error' => 'El entorno PHP no tiene habilitado cURL ni OpenSSL/HTTPS.'];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => implode("\r\n", $headers) . "\r\n",
            'content'       => $jsonBody,
            'ignore_errors' => true,
            'timeout'       => 10,
        ],
    ]);
    $response = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }

    if ($response === false) {
        return ['ok' => false, 'status' => $status, 'error' => 'No se pudo conectar con el proveedor de correo.'];
    }
    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $response];
}

/**
 * Envía el código de verificación y enlace seguro de recuperación de contraseña.
 */
function send_recovery_email(string $toEmail, string $toName, string $code, string $resetUrl, int $expiresMinutes = 15): array
{
    $resendKey = get_mail_env('RESEND_API_KEY');
    $brevoKey  = get_mail_env('BREVO_API_KEY');
    $fromName  = get_mail_env('MAIL_FROM_NAME', 'I.E. Divino Maestro');
    $safeName  = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeCode  = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $safeUrl   = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

    $subject = 'Código de recuperación de contraseña - I.E. Divino Maestro';
    $html = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; padding: 24px; border: 1px solid #e2e8f0; border-radius: 10px; color: #1e293b;">
    <h2 style="margin-top: 0; color: #1261a0;">Recuperación de Contraseña</h2>
    <p>Hola <strong>{$safeName}</strong>,</p>
    <p>Recibimos una solicitud para restablecer tu contraseña en el Sistema Escolar. Utiliza el siguiente código de autorización (válido por <strong>{$expiresMinutes} minutos</strong>):</p>
    <div style="margin: 20px 0; padding: 14px; background: #f1f5f9; border-radius: 8px; text-align: center; font-size: 26px; font-weight: bold; letter-spacing: 6px; font-family: monospace; color: #0f172a;">
        {$safeCode}
    </div>
    <p>También puedes continuar directamente desde este enlace seguro:</p>
    <p style="text-align: center; margin: 20px 0;">
        <a href="{$safeUrl}" style="display: inline-block; padding: 10px 20px; background: #1264f5; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: bold;">Restablecer Contraseña</a>
    </p>
    <p style="font-size: 12px; color: #64748b;">Si tú no solicitaste este cambio, puedes ignorar este mensaje. Tu contraseña actual seguirá intacta.</p>
</div>
HTML;

    if ($resendKey !== '') {
        $fromEmail = get_mail_env('MAIL_FROM', 'onboarding@resend.dev');
        $res = mail_http_post_json(
            'https://api.resend.com/emails',
            [
                'Authorization: Bearer ' . $resendKey,
                'Content-Type: application/json',
            ],
            [
                'from'    => "{$fromName} <{$fromEmail}>",
                'to'      => [$toEmail],
                'subject' => $subject,
                'html'    => $html,
            ]
        );
        return $res['ok']
            ? ['ok' => true, 'error' => '']
            : ['ok' => false, 'error' => $res['error'] ?? ('Resend HTTP ' . ($res['status'] ?? 0))];
    }

    if ($brevoKey !== '') {
        $fromEmail = get_mail_env('MAIL_FROM');
        if ($fromEmail === '') {
            return ['ok' => false, 'error' => 'Falta configurar MAIL_FROM para Brevo.'];
        }
        $res = mail_http_post_json(
            'https://api.brevo.com/v3/smtp/email',
            [
                'api-key: ' . $brevoKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            [
                'sender'      => ['name' => $fromName, 'email' => $fromEmail],
                'to'          => [['email' => $toEmail, 'name' => $toName]],
                'subject'     => $subject,
                'htmlContent' => $html,
            ]
        );
        return $res['ok']
            ? ['ok' => true, 'error' => '']
            : ['ok' => false, 'error' => $res['error'] ?? ('Brevo HTTP ' . ($res['status'] ?? 0))];
    }

    return ['ok' => false, 'error' => 'No hay proveedor de correo configurado.'];
}
