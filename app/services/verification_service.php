<?php
/**
 * Servicio de Verificación Activa de Correo Electrónico y Teléfono Celular.
 * /app/services/verification_service.php
 */

require_once __DIR__ . '/mail_service.php';
require_once __DIR__ . '/google_oauth_service.php';

/**
 * Construye la URL base del sitio actual (local o Vercel).
 */
function verification_base_url(): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'vercel.app') !== false);
    $scheme = $isHttps ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    return "{$scheme}://{$host}";
}

/**
 * Obtiene el estado de verificación del correo y teléfono de un usuario.
 */
function obtener_estado_verificacion_usuario(PDO $pdo, int $usuarioId): ?array
{
    asegurar_esquema_google_usuario($pdo);
    $stmt = $pdo->prepare(
        'SELECT id, nombres, correo, telefono, rol,
                COALESCE(correo_verificado, FALSE) AS correo_verificado, correo_verificado_en,
                COALESCE(telefono_verificado, FALSE) AS telefono_verificado, telefono_verificado_en,
                google_sub, google_email, google_vinculado_en
         FROM usuario
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $usuarioId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $row['correo_verificado'] = ($row['correo_verificado'] === true || $row['correo_verificado'] === 't' || $row['correo_verificado'] === 1 || $row['correo_verificado'] === '1');
    $row['telefono_verificado'] = ($row['telefono_verificado'] === true || $row['telefono_verificado'] === 't' || $row['telefono_verificado'] === 1 || $row['telefono_verificado'] === '1');
    return $row;
}

/**
 * Solicita un código/enlace de verificación para correo o teléfono del usuario.
 *
 * @return array{ok: bool, canal: string, mensaje: string, error: string}
 */
function solicitar_verificacion_contacto(PDO $pdo, array $usuario, string $tipo): array
{
    asegurar_columna_telefono_usuario($pdo);
    if (!in_array($tipo, ['correo', 'telefono'], true)) {
        return ['ok' => false, 'canal' => '', 'mensaje' => '', 'error' => 'Tipo de verificación inválido.'];
    }

    $uid = (int) $usuario['id'];
    $destino = $tipo === 'correo'
        ? trim((string) ($usuario['correo'] ?? ''))
        : normalize_phone_number((string) ($usuario['telefono'] ?? ''));

    if ($tipo === 'correo' && !is_routable_email($destino)) {
        return ['ok' => false, 'canal' => '', 'mensaje' => '', 'error' => 'Tu cuenta debe tener un correo electrónico con formato válido.'];
    }
    if ($tipo === 'telefono' && !is_valid_phone_number($destino)) {
        return ['ok' => false, 'canal' => '', 'mensaje' => '', 'error' => 'Vincula primero un número de celular válido de 9 dígitos.'];
    }

    // Anti-spam: 60 segundos entre solicitudes del mismo tipo
    $hace60s = date('Y-m-d H:i:s', time() - 60);
    $recent = $pdo->prepare(
        "SELECT id FROM verificacion_contacto
         WHERE usuario_id = :uid AND tipo = :tipo AND estado = 'pendiente'
           AND creado_en > :hace_60s
         LIMIT 1"
    );
    $recent->execute(['uid' => $uid, 'tipo' => $tipo, 'hace_60s' => $hace60s]);
    if ($recent->fetchColumn()) {
        return ['ok' => false, 'canal' => '', 'mensaje' => '', 'error' => 'Ya generamos un código hace menos de 1 minuto. Revisa o espera un momento antes de pedir otro.'];
    }

    $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE usuario_id = :uid AND tipo = :tipo AND estado = 'pendiente'")
        ->execute(['uid' => $uid, 'tipo' => $tipo]);

    $codigo = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $token = bin2hex(random_bytes(32));

    $canal = 'direccion';
    if ($tipo === 'correo') {
        $canal = is_email_service_configured() ? 'correo' : 'direccion';
    } elseif ($tipo === 'telefono') {
        $canal = is_sms_service_configured() ? 'sms' : 'direccion';
    }

    $expiraEn = date('Y-m-d H:i:s', time() + 15 * 60);
    $ins = $pdo->prepare(
        "INSERT INTO verificacion_contacto (usuario_id, tipo, destino, codigo, token, canal, estado, expira_en)
         VALUES (:uid, :tipo, :destino, :codigo, :token, :canal, 'pendiente', :expira_en)"
    );
    $ins->execute([
        'uid'       => $uid,
        'tipo'      => $tipo,
        'destino'   => $destino,
        'codigo'    => $codigo,
        'token'     => $token,
        'canal'     => $canal,
        'expira_en' => $expiraEn,
    ]);
    $verifId = (int) $pdo->lastInsertId();

    if ($tipo === 'correo') {
        if (!is_email_service_configured()) {
            $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE id = :id")->execute(['id' => $verifId]);
            return [
                'ok' => false,
                'canal' => 'none',
                'mensaje' => '',
                'error' => 'No hay proveedor de correo configurado en el servidor (RESEND_API_KEY o BREVO_API_KEY) para enviar el enlace de confirmación.',
            ];
        }
        $verifyUrl = verification_base_url() . '/verificar_contacto.php?token=' . $token;
        $send = send_contact_verification_email($destino, (string) $usuario['nombres'], $codigo, $verifyUrl, 15);
        if (!$send['ok']) {
            $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE id = :id")->execute(['id' => $verifId]);
            return ['ok' => false, 'canal' => 'correo', 'mensaje' => '', 'error' => 'No se pudo enviar el correo de verificación: ' . ($send['error'] ?: 'error desconocido')];
        }
        registrar_auditoria('solicitud_verificacion_correo', "Envió código de verificación al correo {$destino}.", $uid);
        return [
            'ok' => true,
            'canal' => 'correo',
            'mensaje' => 'Te enviamos un código de 6 dígitos y un enlace de confirmación a ' . mask_email_address($destino) . '.',
            'error' => '',
        ];
    }

    // Teléfono
    if (is_sms_service_configured()) {
        $send = send_phone_verification_code($destino, (string) $usuario['nombres'], $codigo, 'verificación de teléfono');
        if ($send['ok']) {
            $realCanal = $send['canal'] ?? 'sms';
            $pdo->prepare('UPDATE verificacion_contacto SET canal = :canal WHERE id = :id')->execute(['canal' => $realCanal, 'id' => $verifId]);
            registrar_auditoria('solicitud_verificacion_telefono', "Envió código OTP por {$realCanal} al teléfono {$destino}.", $uid);
            return [
                'ok' => true,
                'canal' => $realCanal,
                'mensaje' => 'Te enviamos un código OTP de 6 dígitos a tu celular ' . mask_phone_number($destino) . '.',
                'error' => '',
            ];
        }
        $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE id = :id")->execute(['id' => $verifId]);
        return ['ok' => false, 'canal' => 'sms', 'mensaje' => '', 'error' => 'No se pudo enviar el código al celular: ' . ($send['error'] ?: 'error del proveedor')];
    }

    // Sin pasarela SMS paga: Dirección puede ver el código en Permisos y enviarlo por WhatsApp/llamada
    registrar_auditoria('solicitud_verificacion_telefono_intranet', "Generó código de verificación telefónica para {$destino} (pendiente vía Dirección/WhatsApp).", $uid);
    return [
        'ok' => true,
        'canal' => 'direccion',
        'mensaje' => 'Código generado para tu celular ' . mask_phone_number($destino) . '. Pide a Dirección que te envíe el código de 6 dígitos por WhatsApp o desde Permisos.',
        'error' => '',
    ];
}

/**
 * Confirma un código de 6 dígitos o token de verificación de contacto.
 *
 * @return array{ok: bool, tipo: string, mensaje: string, error: string}
 */
function confirmar_verificacion_contacto(PDO $pdo, ?int $usuarioId, string $tipo, string $codigo = '', string $token = ''): array
{
    asegurar_columna_telefono_usuario($pdo);
    $esToken = $token !== '' && preg_match('/^[a-f0-9]{64}$/', $token);

    if ($esToken) {
        $stmt = $pdo->prepare(
            "SELECT v.*, u.correo, u.telefono
             FROM verificacion_contacto v
             JOIN usuario u ON u.id = v.usuario_id
             WHERE v.token = :token AND v.estado = 'pendiente' AND v.expira_en > CURRENT_TIMESTAMP
             LIMIT 1"
        );
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch();
    } else {
        if (!$usuarioId || !in_array($tipo, ['correo', 'telefono'], true)) {
            return ['ok' => false, 'tipo' => $tipo, 'mensaje' => '', 'error' => 'Solicitud de verificación inválida.'];
        }
        if (!preg_match('/^\d{6}$/', trim($codigo))) {
            return ['ok' => false, 'tipo' => $tipo, 'mensaje' => '', 'error' => 'El código de verificación debe tener 6 dígitos numéricos.'];
        }
        $stmt = $pdo->prepare(
            "SELECT v.*, u.correo, u.telefono
             FROM verificacion_contacto v
             JOIN usuario u ON u.id = v.usuario_id
             WHERE v.usuario_id = :uid AND v.tipo = :tipo AND v.estado = 'pendiente' AND v.expira_en > CURRENT_TIMESTAMP
             ORDER BY v.id DESC
             LIMIT 1"
        );
        $stmt->execute(['uid' => $usuarioId, 'tipo' => $tipo]);
        $row = $stmt->fetch();
    }

    if (!$row) {
        return ['ok' => false, 'tipo' => $tipo, 'mensaje' => '', 'error' => 'No hay una verificación vigente o el código ya expiró. Solicita uno nuevo.'];
    }

    $maxIntentos = 5;
    $uid = (int) $row['usuario_id'];
    $tipoReal = (string) $row['tipo'];

    if ((int) $row['intentos_fallidos'] >= $maxIntentos) {
        $pdo->prepare("UPDATE verificacion_contacto SET estado = 'expirado' WHERE id = :id")->execute(['id' => $row['id']]);
        return ['ok' => false, 'tipo' => $tipoReal, 'mensaje' => '', 'error' => 'Se superó el límite de intentos permitidos. Solicita un nuevo código.'];
    }

    if (!$esToken && !hash_equals((string) $row['codigo'], trim($codigo))) {
        $intentos = (int) $row['intentos_fallidos'] + 1;
        $estado = $intentos >= $maxIntentos ? 'expirado' : 'pendiente';
        $pdo->prepare('UPDATE verificacion_contacto SET intentos_fallidos = :i, estado = :e WHERE id = :id')
            ->execute(['i' => $intentos, 'e' => $estado, 'id' => $row['id']]);
        $rest = $maxIntentos - $intentos;
        $errMsg = $estado === 'expirado'
            ? 'Código incorrecto. Se agotaron los intentos permitidos.'
            : "Código incorrecto. Te quedan {$rest} intento(s).";
        return ['ok' => false, 'tipo' => $tipoReal, 'mensaje' => '', 'error' => $errMsg];
    }

    $destinoActual = $tipoReal === 'correo'
        ? strtolower(trim((string) ($row['correo'] ?? '')))
        : normalize_phone_number((string) ($row['telefono'] ?? ''));
    $destinoSolicitado = $tipoReal === 'correo'
        ? strtolower(trim((string) $row['destino']))
        : normalize_phone_number((string) $row['destino']);

    if ($destinoActual !== $destinoSolicitado) {
        $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE id = :id")->execute(['id' => $row['id']]);
        return ['ok' => false, 'tipo' => $tipoReal, 'mensaje' => '', 'error' => 'El dato de contacto fue modificado después de solicitar el código. Solicita una nueva verificación.'];
    }

    $pdo->beginTransaction();
    try {
        if ($tipoReal === 'correo') {
            $pdo->prepare('UPDATE usuario SET correo_verificado = TRUE, correo_verificado_en = CURRENT_TIMESTAMP, actualizado_en = CURRENT_TIMESTAMP WHERE id = :uid')
                ->execute(['uid' => $uid]);
        } else {
            $pdo->prepare('UPDATE usuario SET telefono_verificado = TRUE, telefono_verificado_en = CURRENT_TIMESTAMP, actualizado_en = CURRENT_TIMESTAMP WHERE id = :uid')
                ->execute(['uid' => $uid]);
        }
        $pdo->prepare("UPDATE verificacion_contacto SET estado = 'verificado', verificado_en = CURRENT_TIMESTAMP WHERE id = :id")
            ->execute(['id' => $row['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    registrar_auditoria('verificacion_' . $tipoReal . '_completada', "Verificó {$tipoReal}: {$row['destino']}.", $uid);
    return [
        'ok' => true,
        'tipo' => $tipoReal,
        'mensaje' => $tipoReal === 'correo'
            ? '¡Correo electrónico verificado correctamente!'
            : '¡Número de teléfono verificado correctamente!',
        'error' => '',
    ];
}
