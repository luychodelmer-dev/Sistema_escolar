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
 * Asegura la columna telefono, campos de verificación y tabla verificacion_contacto.
 */
function asegurar_columna_telefono_usuario(PDO $pdo): void
{
    try {
        $pdo->exec(<<<'SQL'
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS telefono VARCHAR(20);
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS correo_verificado BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS correo_verificado_en TIMESTAMP;
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS telefono_verificado BOOLEAN NOT NULL DEFAULT FALSE;
ALTER TABLE usuario ADD COLUMN IF NOT EXISTS telefono_verificado_en TIMESTAMP;
CREATE UNIQUE INDEX IF NOT EXISTS usuario_telefono_unique
    ON usuario (telefono)
    WHERE telefono IS NOT NULL AND telefono <> '';
CREATE TABLE IF NOT EXISTS verificacion_contacto (
    id BIGSERIAL PRIMARY KEY,
    usuario_id BIGINT NOT NULL REFERENCES usuario(id) ON DELETE CASCADE,
    tipo VARCHAR(20) NOT NULL CHECK (tipo IN ('correo', 'telefono')),
    destino VARCHAR(150) NOT NULL,
    codigo VARCHAR(10) NOT NULL,
    token VARCHAR(64) NOT NULL UNIQUE,
    canal VARCHAR(30) NOT NULL DEFAULT 'correo',
    estado VARCHAR(20) NOT NULL DEFAULT 'pendiente' CHECK (estado IN ('pendiente', 'verificado', 'expirado', 'cancelado')),
    intentos_fallidos INT NOT NULL DEFAULT 0,
    creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_en TIMESTAMP NOT NULL,
    verificado_en TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_verificacion_contacto_usuario ON verificacion_contacto(usuario_id, tipo, estado);
CREATE INDEX IF NOT EXISTS idx_verificacion_contacto_token ON verificacion_contacto(token);
SQL);
    } catch (Throwable) {
        // Estructura ya actualizada
    }
}

/**
 * Indica si existe un proveedor de SMS o WhatsApp Cloud API configurado.
 */
function is_sms_service_configured(): bool
{
    $hasTwilio = get_mail_env('TWILIO_ACCOUNT_SID') !== ''
        && get_mail_env('TWILIO_AUTH_TOKEN') !== ''
        && get_mail_env('TWILIO_FROM_NUMBER') !== '';
    $hasWhatsApp = get_mail_env('WHATSAPP_ACCESS_TOKEN') !== ''
        && get_mail_env('WHATSAPP_PHONE_NUMBER_ID') !== '';
    return $hasTwilio || $hasWhatsApp;
}

/**
 * Formatea un teléfono nacional (9 dígitos) o internacional al formato E.164 (+51...).
 */
function format_phone_e164(string $phone): string
{
    $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
    if (strlen($digits) === 9 && str_starts_with($digits, '9')) {
        $prefix = get_mail_env('SMS_DEFAULT_COUNTRY_CODE', '+51');
        return rtrim($prefix, ' ') . $digits;
    }
    if ($digits === '') {
        return '';
    }
    return '+' . $digits;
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
        unset($ch);

        if ($response === false) {
            return ['ok' => false, 'status' => $status, 'error' => $curlErr ?: 'Error de red al enviar correo.'];
        }
        return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $response];
    }

    $streamRes = http_stream_request('POST', $url, $headers, $jsonBody, 10);
    if (!$streamRes['ok'] && $streamRes['error'] !== '') {
        return ['ok' => false, 'status' => $streamRes['status'], 'error' => 'No se pudo conectar con el proveedor de correo.'];
    }
    return ['ok' => $streamRes['ok'], 'status' => $streamRes['status'], 'body' => $streamRes['body']];
}

/**
 * Ejecuta una petición HTTP/HTTPS mediante streams PHP sin depender de $http_response_header.
 *
 * @param string[] $headers
 * @return array{ok: bool, status: int, body: string, error: string}
 */
function http_stream_request(string $method, string $url, array $headers = [], string $body = '', int $timeout = 10): array
{
    if (!in_array('https', stream_get_wrappers(), true)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'El entorno PHP no tiene habilitado cURL ni OpenSSL/HTTPS.'];
    }

    $httpOpts = [
        'method'        => strtoupper($method),
        'header'        => implode("\r\n", $headers) . ($headers ? "\r\n" : ''),
        'ignore_errors' => true,
        'timeout'       => $timeout,
    ];
    if ($body !== '') {
        $httpOpts['content'] = $body;
    }

    $ctx = stream_context_create(['http' => $httpOpts]);
    $stream = @fopen($url, 'rb', false, $ctx);
    if ($stream === false) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'No se pudo conectar con el servicio externo.'];
    }

    $meta = stream_get_meta_data($stream);
    $response = stream_get_contents($stream);
    fclose($stream);

    $status = 0;
    $wrapperData = $meta['wrapper_data'] ?? [];
    if (is_array($wrapperData)) {
        foreach (array_reverse($wrapperData) as $headerLine) {
            if (is_string($headerLine) && stripos($headerLine, 'HTTP/') === 0 && preg_match('/\s(\d{3})\b/', $headerLine, $m)) {
                $status = (int) $m[1];
                break;
            }
        }
    }

    if ($response === false) {
        return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'No se pudo leer la respuesta del servicio externo.'];
    }

    return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => (string) $response, 'error' => ''];
}

/**
 * Envía un correo HTML mediante Resend o Brevo (API HTTP sin dependencias externas).
 */
function send_email_message(string $toEmail, string $toName, string $subject, string $html): array
{
    $resendKey = get_mail_env('RESEND_API_KEY');
    $brevoKey  = get_mail_env('BREVO_API_KEY');
    $fromName  = get_mail_env('MAIL_FROM_NAME', 'I.E. Divino Maestro');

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

/**
 * Envía el código de verificación y enlace seguro de recuperación de contraseña.
 */
function send_recovery_email(string $toEmail, string $toName, string $code, string $resetUrl, int $expiresMinutes = 15): array
{
    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $safeUrl  = htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8');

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

    return send_email_message($toEmail, $toName, $subject, $html);
}

/**
 * Envía el código de verificación de propiedad del correo electrónico del usuario.
 */
function send_contact_verification_email(string $toEmail, string $toName, string $code, string $verifyUrl, int $expiresMinutes = 15): array
{
    $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $safeUrl  = htmlspecialchars($verifyUrl, ENT_QUOTES, 'UTF-8');

    $subject = 'Verifica tu correo electrónico - I.E. Divino Maestro';
    $html = <<<HTML
<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; padding: 24px; border: 1px solid #e2e8f0; border-radius: 10px; color: #1e293b;">
    <h2 style="margin-top: 0; color: #0f766e;">Verificación de Correo Electrónico</h2>
    <p>Hola <strong>{$safeName}</strong>,</p>
    <p>Para confirmar que este correo institucional/real te pertenece, ingresa el siguiente código de verificación (válido por <strong>{$expiresMinutes} minutos</strong>):</p>
    <div style="margin: 20px 0; padding: 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; text-align: center; font-size: 26px; font-weight: bold; letter-spacing: 6px; font-family: monospace; color: #166534;">
        {$safeCode}
    </div>
    <p>O haz clic directamente en el siguiente botón para verificarlo en un paso:</p>
    <p style="text-align: center; margin: 20px 0;">
        <a href="{$safeUrl}" style="display: inline-block; padding: 10px 20px; background: #059669; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: bold;">Confirmar mi Correo</a>
    </p>
    <p style="font-size: 12px; color: #64748b;">I.E. Divino Maestro · Seguridad de Cuentas Escolares.</p>
</div>
HTML;

    return send_email_message($toEmail, $toName, $subject, $html);
}

/**
 * Envía un código OTP por SMS (Twilio) o WhatsApp Cloud API si el proveedor está configurado.
 */
function send_phone_verification_code(string $phone, string $toName, string $code, string $proposito = 'verificación'): array
{
    $e164 = format_phone_e164($phone);
    if ($e164 === '') {
        return ['ok' => false, 'error' => 'Número de teléfono inválido.'];
    }

    $message = "I.E. Divino Maestro: Tu código de {$proposito} para {$toName} es {$code}. Válido por 15 minutos.";

    $waToken = get_mail_env('WHATSAPP_ACCESS_TOKEN');
    $waPhoneId = get_mail_env('WHATSAPP_PHONE_NUMBER_ID');
    if ($waToken !== '' && $waPhoneId !== '') {
        $res = mail_http_post_json(
            "https://graph.facebook.com/v19.0/{$waPhoneId}/messages",
            [
                'Authorization: Bearer ' . $waToken,
                'Content-Type: application/json',
            ],
            [
                'messaging_product' => 'whatsapp',
                'to' => ltrim($e164, '+'),
                'type' => 'text',
                'text' => ['body' => $message],
            ]
        );
        return $res['ok']
            ? ['ok' => true, 'canal' => 'whatsapp', 'error' => '']
            : ['ok' => false, 'canal' => 'whatsapp', 'error' => $res['error'] ?? ('WhatsApp HTTP ' . ($res['status'] ?? 0))];
    }

    $sid = get_mail_env('TWILIO_ACCOUNT_SID');
    $token = get_mail_env('TWILIO_AUTH_TOKEN');
    $from = get_mail_env('TWILIO_FROM_NUMBER');
    if ($sid !== '' && $token !== '' && $from !== '') {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'canal' => 'sms', 'error' => 'Se requiere cURL para enviar SMS con Twilio.'];
        }
        $ch = curl_init("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json");
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => "{$sid}:{$token}",
            CURLOPT_POSTFIELDS     => http_build_query([
                'From' => $from,
                'To'   => $e164,
                'Body' => $message,
            ]),
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $response = curl_exec($ch);
        $status   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        unset($ch);

        if ($response === false) {
            return ['ok' => false, 'canal' => 'sms', 'error' => $curlErr ?: 'Error de red al enviar SMS.'];
        }
        return ($status >= 200 && $status < 300)
            ? ['ok' => true, 'canal' => 'sms', 'error' => '']
            : ['ok' => false, 'canal' => 'sms', 'error' => 'Twilio HTTP ' . $status];
    }

    return ['ok' => false, 'canal' => 'none', 'error' => 'No hay proveedor de SMS o WhatsApp configurado.'];
}
