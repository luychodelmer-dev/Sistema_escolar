<?php
/**
 * Callback oficial de Google OAuth 2.0 (OpenID Connect).
 * Procesa la respuesta de Google para vinculación de correo o recuperación segura de contraseña.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/google_oauth_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';
asegurar_esquema_google_usuario($pdo);

$oauthSession = $_SESSION['google_oauth'] ?? null;
unset($_SESSION['google_oauth']);

$modo = is_array($oauthSession) ? (string) ($oauthSession['modo'] ?? 'vincular') : 'vincular';
$fallbackUrl = $modo === 'recuperar'
    ? "{$publicPath}recuperar_password.php"
    : "{$publicPath}asistente/verificar_contacto.php";

$failAndRedirect = static function (string $message) use ($fallbackUrl): void {
    $_SESSION['flash_google_error'] = $message;
    save_stateless_session();
    header("Location: {$fallbackUrl}");
    exit;
};

if (!empty($_GET['error'])) {
    $failAndRedirect('Autorización con Google cancelada o denegada.');
}

$state = (string) ($_GET['state'] ?? '');
$code = (string) ($_GET['code'] ?? '');

if (
    !is_array($oauthSession)
    || $state === ''
    || $code === ''
    || empty($oauthSession['state'])
    || !hash_equals((string) $oauthSession['state'], $state)
    || (int) ($oauthSession['expires'] ?? 0) < time()
) {
    $failAndRedirect('La sesión de verificación con Google expiró o no es válida. Inténtalo nuevamente.');
}

if (!is_google_oauth_configured()) {
    $failAndRedirect('Google OAuth 2.0 no está configurado en el servidor.');
}

$profile = google_oauth_exchange_code($code, (string) ($oauthSession['verifier'] ?? ''));
if (!$profile['ok']) {
    $failAndRedirect($profile['error']);
}

if (!$profile['email_verified']) {
    $failAndRedirect('Tu cuenta de Google no tiene el correo electrónico verificado.');
}

$googleSub = $profile['sub'];
$googleEmail = $profile['email'];

if (!is_routable_email($googleEmail)) {
    $failAndRedirect('El correo devuelto por Google no cumple la condición de correo real activo.');
}

try {
    if ($modo === 'vincular') {
        $sessionUid = (int) ($_SESSION['user_id'] ?? 0);
        $expectedUid = (int) ($oauthSession['uid'] ?? 0);
        if ($sessionUid <= 0 || $sessionUid !== $expectedUid) {
            $failAndRedirect('Tu sesión cambió durante la vinculación. Inicia sesión e inténtalo de nuevo.');
        }

        // Evitar que una misma cuenta de Google quede vinculada a dos usuarios distintos
        $dupSub = $pdo->prepare('SELECT id FROM usuario WHERE google_sub = :sub AND id <> :uid LIMIT 1');
        $dupSub->execute(['sub' => $googleSub, 'uid' => $sessionUid]);
        if ($dupSub->fetchColumn()) {
            $failAndRedirect('Esta cuenta de Google ya está vinculada a otro usuario del sistema.');
        }

        $usrStmt = $pdo->prepare('SELECT id, nombres, correo FROM usuario WHERE id = :id LIMIT 1');
        $usrStmt->execute(['id' => $sessionUid]);
        $usr = $usrStmt->fetch();
        if (!$usr) {
            $failAndRedirect('Usuario no encontrado.');
        }

        $mismoCorreo = strtolower(trim((string) $usr['correo'])) === strtolower($googleEmail);
        $syncEmail = !empty($oauthSession['sync_email']);

        if ($syncEmail && !$mismoCorreo) {
            $dupEmail = $pdo->prepare('SELECT id FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) AND id <> :uid LIMIT 1');
            $dupEmail->execute(['correo' => $googleEmail, 'uid' => $sessionUid]);
            if ($dupEmail->fetchColumn()) {
                $failAndRedirect('El correo de Google ya está registrado en otra cuenta del sistema.');
            }
        }

        $actualizarCorreoPrincipal = $mismoCorreo || $syncEmail;
        $upd = $pdo->prepare(
            'UPDATE usuario
             SET google_sub = :sub,
                 google_email = :gemail,
                 google_vinculado_en = CURRENT_TIMESTAMP,
                 correo = CASE WHEN :upd_mail THEN :gemail ELSE correo END,
                 correo_verificado = CASE WHEN :upd_mail THEN TRUE ELSE correo_verificado END,
                 correo_verificado_en = CASE WHEN :upd_mail THEN COALESCE(correo_verificado_en, CURRENT_TIMESTAMP) ELSE correo_verificado_en END,
                 actualizado_en = CURRENT_TIMESTAMP
             WHERE id = :uid'
        );
        $upd->bindValue(':sub', $googleSub);
        $upd->bindValue(':gemail', $googleEmail);
        $upd->bindValue(':upd_mail', $actualizarCorreoPrincipal, PDO::PARAM_BOOL);
        $upd->bindValue(':uid', $sessionUid, PDO::PARAM_INT);
        $upd->execute();

        registrar_auditoria(
            'vincular_google',
            "Vinculó cuenta Google ({$googleEmail}, sub: {$googleSub}) a su perfil.",
            $sessionUid
        );

        $_SESSION['flash_google_success'] = $actualizarCorreoPrincipal
            ? "Cuenta Google ({$googleEmail}) vinculada y correo principal verificado correctamente."
            : "Cuenta Google ({$googleEmail}) vinculada como respaldo seguro de recuperación.";
        save_stateless_session();
        header("Location: {$fallbackUrl}");
        exit;
    }

    // modo === 'recuperar'
    $targetUid = (int) ($oauthSession['uid'] ?? 0);
    if ($targetUid > 0) {
        $stmt = $pdo->prepare('SELECT id, nombres, correo, google_sub, google_email, estado FROM usuario WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $targetUid]);
        $usuario = $stmt->fetch();
    } else {
        $stmt = $pdo->prepare(
            'SELECT id, nombres, correo, google_sub, google_email, estado
             FROM usuario
             WHERE google_sub = :sub
                OR LOWER(TRIM(google_email)) = LOWER(:email)
                OR LOWER(TRIM(correo)) = LOWER(:email)
             ORDER BY (google_sub = :sub) DESC, id ASC
             LIMIT 1'
        );
        $stmt->execute(['sub' => $googleSub, 'email' => $googleEmail]);
        $usuario = $stmt->fetch();
    }

    $activo = $usuario && ($usuario['estado'] === true || $usuario['estado'] === 't' || $usuario['estado'] === 1 || $usuario['estado'] === '1');
    if (!$usuario || !$activo) {
        $failAndRedirect('No se encontró una cuenta activa en el sistema asociada a esa cuenta de Google.');
    }

    $subRegistrado = trim((string) ($usuario['google_sub'] ?? ''));
    $correoCoincide = strtolower(trim((string) $usuario['correo'])) === strtolower($googleEmail);
    $googleEmailCoincide = strtolower(trim((string) ($usuario['google_email'] ?? ''))) === strtolower($googleEmail);

    if ($subRegistrado !== '') {
        if (!hash_equals($subRegistrado, $googleSub)) {
            registrar_auditoria(
                'intento_reseteo_google_rechazado',
                "Intento de recuperación con cuenta Google no coincidente ({$googleEmail}) para {$usuario['correo']}.",
                (int) $usuario['id']
            );
            $failAndRedirect('La cuenta de Google seleccionada no coincide con la cuenta Google vinculada a este usuario.');
        }
    } elseif (!$correoCoincide && !$googleEmailCoincide) {
        registrar_auditoria(
            'intento_reseteo_google_rechazado',
            "Intento de recuperación con Google ({$googleEmail}) distinto al correo registrado ({$usuario['correo']}).",
            (int) $usuario['id']
        );
        $failAndRedirect('El correo de Google seleccionado no coincide con el correo registrado en esta cuenta.');
    }

    $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'")
        ->execute(['uid' => $usuario['id']]);

    $codigo = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
    $token = bin2hex(random_bytes(32));
    $rawIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $ip = trim(explode(',', $rawIp)[0]);
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        $ip = null;
    }

    $pdo->prepare(
        "INSERT INTO solicitud_reseteo_password (usuario_id, codigo, token, canal, intentos_fallidos, expira_en, ip_solicitud)
         VALUES (:uid, :codigo, :token, 'google', 0, CURRENT_TIMESTAMP + INTERVAL '15 minutes', :ip)"
    )->execute([
        'uid'    => $usuario['id'],
        'codigo' => $codigo,
        'token'  => $token,
        'ip'     => $ip,
    ]);

    // Registrar/afianzar vinculación Google al verificar exitosamente
    if ($subRegistrado === '') {
        $pdo->prepare(
            'UPDATE usuario
             SET google_sub = :sub,
                 google_email = :gemail,
                 google_vinculado_en = COALESCE(google_vinculado_en, CURRENT_TIMESTAMP),
                 correo_verificado = CASE WHEN LOWER(TRIM(correo)) = LOWER(:gemail) THEN TRUE ELSE correo_verificado END,
                 correo_verificado_en = CASE WHEN LOWER(TRIM(correo)) = LOWER(:gemail) THEN COALESCE(correo_verificado_en, CURRENT_TIMESTAMP) ELSE correo_verificado_en END
             WHERE id = :uid'
        )->execute([
            'sub'    => $googleSub,
            'gemail' => $googleEmail,
            'uid'    => $usuario['id'],
        ]);
    }

    unset($_SESSION['recovery_lookup']);
    save_stateless_session();
    registrar_auditoria('solicitud_reseteo_google', "Identidad verificada con Google OAuth ({$googleEmail}) para restablecer contraseña.", (int) $usuario['id']);

    header("Location: {$publicPath}recuperar_password.php?token={$token}");
    exit;
} catch (Throwable $e) {
    error_log('Error en google_callback.php: ' . $e->getMessage());
    $failAndRedirect('No se pudo completar la autenticación con Google. Inténtalo nuevamente.');
}
