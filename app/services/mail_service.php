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
 * Verifica si el entorno actual tiene resolución DNS activa.
 */
function mail_dns_available(): bool
{
    static $dnsOk = null;
    if ($dnsOk === null) {
        $dnsOk = function_exists('checkdnsrr') && @checkdnsrr('gmail.com', 'MX');
    }
    return $dnsOk;
}

/**
 * Verifica si el correo es real y enrutable (descarta dominios locales, ficticios, temporales y sin MX/A).
 */
function is_routable_email(string $email): bool
{
    $email = trim($email);
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $domain = strtolower((string) substr(strrchr($email, '@') ?: '', 1));
    if ($domain === '' || strpos($domain, '.') === false) {
        return false;
    }

    foreach (['.local', '.localhost', '.invalid', '.test', '.example', '.lan', '.home'] as $blockedSuffix) {
        if (str_ends_with($domain, $blockedSuffix)) {
            return false;
        }
    }

    $blockedDomains = [
        'example.com', 'example.org', 'example.net',
        'test.com', 'prueba.com', 'correo.com', 'falso.com', 'colegio.com',
        'mailinator.com', 'yopmail.com', 'tempmail.com', '10minutemail.com',
        'guerrillamail.com', 'trashmail.com', 'dispostable.com',
    ];
    if (in_array($domain, $blockedDomains, true)) {
        return false;
    }

    if (mail_dns_available()) {
        return @checkdnsrr($domain, 'MX') || @checkdnsrr($domain, 'A');
    }

    return true;
}

/**
 * Normaliza un número de teléfono celular (elimina espacios/guiones y prefijo +51/51 para celulares peruanos).
 */
function normalize_phone_number(string $raw): string
{
    $digits = preg_replace('/\D+/', '', trim($raw)) ?? '';
    if (strlen($digits) === 11 && str_starts_with($digits, '51')) {
        $digits = substr($digits, 2);
    }
    return $digits;
}

/**
 * Valida que el número de teléfono sea un celular válido (9 dígitos iniciando en 9, o 9-15 dígitos).
 */
function is_valid_phone_number(string $raw): bool
{
    $norm = normalize_phone_number($raw);
    return (bool) preg_match('/^9\d{8}$/', $norm) || (bool) preg_match('/^\d{9,15}$/', $norm);
}

/**
 * Enmascara un correo electrónico manteniendo las iniciales visibles (estilo Facebook).
 */
function mask_email_address(string $email): string
{
    $parts = explode('@', trim($email), 2);
    if (count($parts) !== 2) {
        return '***';
    }
    [$local, $domain] = $parts;
    $len = mb_strlen($local, 'UTF-8');
    if ($len <= 2) {
        $maskedLocal = mb_substr($local, 0, 1, 'UTF-8') . str_repeat('*', max(1, $len - 1));
    } else {
        $maskedLocal = mb_substr($local, 0, 1, 'UTF-8')
            . str_repeat('*', min(6, $len - 2))
            . mb_substr($local, -1, 1, 'UTF-8');
    }
    return $maskedLocal . '@' . $domain;
}

/**
 * Enmascara un número de teléfono dejando visibles solo los últimos 3 dígitos.
 */
function mask_phone_number(string $phone): string
{
    $norm = normalize_phone_number($phone);
    $len = strlen($norm);
    if ($len <= 3) {
        return str_repeat('•', max(3, $len));
    }
    return str_repeat('•', $len - 3) . substr($norm, -3);
}

/**
 * Enmascara parcialmente un nombre completo para mostrar la tarjeta de cuenta encontrada sin exponer todo.
 */
function mask_person_name(string $fullName): string
{
    $words = preg_split('/\s+/', trim($fullName)) ?: [];
    $masked = [];
    foreach ($words as $idx => $word) {
        $len = mb_strlen($word, 'UTF-8');
        if ($idx === 0 || $len <= 2) {
            $masked[] = $word;
        } else {
            $masked[] = mb_substr($word, 0, 1, 'UTF-8') . str_repeat('*', min(4, $len - 1));
        }
    }
    return implode(' ', $masked);
}

/**
 * Asegura la columna telefono y su índice único parcial en la tabla usuario.
 */
function asegurar_columna_telefono_usuario(PDO $pdo): void
{
    try {
        $pdo->exec('ALTER TABLE usuario ADD COLUMN IF NOT EXISTS telefono VARCHAR(20)');
        $pdo->exec(
            "CREATE UNIQUE INDEX IF NOT EXISTS usuario_telefono_unique
             ON usuario (telefono)
             WHERE telefono IS NOT NULL AND telefono <> ''"
        );
    } catch (Throwable) {
        // Ya creada o índice preexistente
    }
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
