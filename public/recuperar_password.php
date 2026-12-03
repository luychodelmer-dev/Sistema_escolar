<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/mail_service.php';
require_once __DIR__ . '/../app/services/google_oauth_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';

// Asegurar estructura de tabla de solicitudes, teléfono y vinculación Google
asegurar_esquema_google_usuario($pdo);
try {
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS solicitud_reseteo_password (
        id BIGSERIAL PRIMARY KEY,
        usuario_id BIGINT NOT NULL REFERENCES usuario(id) ON DELETE CASCADE,
        codigo VARCHAR(10) NOT NULL,
        token VARCHAR(64) NOT NULL UNIQUE,
        estado VARCHAR(20) NOT NULL DEFAULT 'pendiente' CHECK (estado IN ('pendiente', 'aprobada', 'completada', 'rechazada')),
        canal VARCHAR(20) NOT NULL DEFAULT 'direccion',
        intentos_fallidos INT NOT NULL DEFAULT 0,
        ip_solicitud VARCHAR(45),
        creado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        expira_en TIMESTAMP NOT NULL,
        completado_en TIMESTAMP
    );
    ALTER TABLE solicitud_reseteo_password ADD COLUMN IF NOT EXISTS canal VARCHAR(20) NOT NULL DEFAULT 'direccion';
    ALTER TABLE solicitud_reseteo_password ADD COLUMN IF NOT EXISTS intentos_fallidos INT NOT NULL DEFAULT 0;
    CREATE INDEX IF NOT EXISTS idx_solicitud_reseteo_codigo ON solicitud_reseteo_password(codigo);
    CREATE INDEX IF NOT EXISTS idx_solicitud_reseteo_token ON solicitud_reseteo_password(token);
SQL);
} catch (Throwable) {
    // Estructura ya actualizada
}

if (empty($_SESSION['csrf_reset_token'])) {
    $_SESSION['csrf_reset_token'] = bin2hex(random_bytes(32));
    save_stateless_session();
}
$csrfToken = $_SESSION['csrf_reset_token'];

$maxIntentosCodigo = 5;
$minutosExpiracion = 15;
$error = (string) ($_SESSION['flash_google_error'] ?? '');
unset($_SESSION['flash_google_error']);
if ($error !== '') {
    save_stateless_session();
}
$mensaje = '';
$step = 1;
$correoConfirm = '';
$tokenConfirm = '';
$canalConfirm = 'correo';
$usuarioEncontrado = null;
$busquedaPrevia = '';
$emailServiceReady = is_email_service_configured();
$smsServiceReady = is_sms_service_configured();
$googleServiceReady = is_google_oauth_configured();

$cargarUsuarioActivoPorId = static function (PDO $pdo, int $uid): ?array {
    $stmt = $pdo->prepare('SELECT id, nombres, correo, telefono, rol, estado, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $uid]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $activo = $row['estado'] === true || $row['estado'] === 't' || $row['estado'] === 1 || $row['estado'] === '1';
    return $activo ? $row : null;
};

if (isset($_GET['reiniciar'])) {
    unset($_SESSION['recovery_lookup']);
    save_stateless_session();
}

// Soporte para enlace seguro enviado por correo o verificado con Google (?token=...)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['token'])) {
    $rawToken = trim((string) $_GET['token']);
    if (preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        $tokenStmt = $pdo->prepare(
            "SELECT s.id, s.canal, s.intentos_fallidos, u.correo, u.estado
             FROM solicitud_reseteo_password s
             JOIN usuario u ON u.id = s.usuario_id
             WHERE s.token = :token
               AND COALESCE(s.canal, 'direccion') IN ('correo', 'google')
               AND s.estado = 'pendiente'
               AND s.expira_en > CURRENT_TIMESTAMP
             LIMIT 1"
        );
        $tokenStmt->execute(['token' => $rawToken]);
        $tokenRow = $tokenStmt->fetch();

        if ($tokenRow && !empty($tokenRow['estado']) && (int) $tokenRow['intentos_fallidos'] < $maxIntentosCodigo) {
            $step = 3;
            $tokenConfirm = $rawToken;
            $correoConfirm = $tokenRow['correo'];
            $canalConfirm = (string) ($tokenRow['canal'] ?: 'correo');
        } else {
            $error = 'El enlace de recuperación es inválido o ha expirado. Busca tu cuenta nuevamente.';
        }
    } else {
        $error = 'El enlace de recuperación no es válido.';
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_SESSION['recovery_lookup'])) {
    $lookup = $_SESSION['recovery_lookup'];
    if (is_array($lookup) && (int) ($lookup['expires'] ?? 0) > time()) {
        $found = $cargarUsuarioActivoPorId($pdo, (int) ($lookup['uid'] ?? 0));
        if ($found && is_routable_email((string) $found['correo'])) {
            $usuarioEncontrado = $found;
            $step = 2;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!hash_equals($csrfToken, $postedCsrf)) {
        $error = 'Sesión de formulario inválida o expirada. Recarga la página e inténtalo de nuevo.';
    } elseif ($action === 'buscar_cuenta') {
        $identificador = trim((string) ($_POST['identificador'] ?? ''));
        $busquedaPrevia = $identificador;

        if ($identificador === '') {
            $error = 'Ingresa tu correo electrónico institucional o tu número de celular vinculado.';
        } else {
            $esCorreo = strpos($identificador, '@') !== false;
            $usuario = null;

            if ($esCorreo) {
                if (!filter_var($identificador, FILTER_VALIDATE_EMAIL)) {
                    $error = 'El formato del correo electrónico no es válido.';
                } else {
                    $stmt = $pdo->prepare('SELECT id, nombres, correo, telefono, rol, estado, COALESCE(correo_verificado, FALSE) AS correo_verificado, COALESCE(telefono_verificado, FALSE) AS telefono_verificado, google_sub, google_email FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) LIMIT 1');
                    $stmt->execute(['correo' => $identificador]);
                    $usuario = $stmt->fetch() ?: null;
                }
            } else {
                $telNorm = normalize_phone_number($identificador);
                if (!is_valid_phone_number($telNorm)) {
                    $error = 'Ingresa un correo electrónico válido o un número de celular de 9 dígitos.';
                } else {
                    $stmt = $pdo->prepare(
                        "SELECT id, nombres, correo, telefono, rol, estado,
                                COALESCE(correo_verificado, FALSE) AS correo_verificado,
                                COALESCE(telefono_verificado, FALSE) AS telefono_verificado,
                                google_sub, google_email
                         FROM usuario
                         WHERE telefono = :tel
                            OR REGEXP_REPLACE(COALESCE(telefono, ''), '[^0-9]', '', 'g') = :tel
                         LIMIT 1"
                    );
                    $stmt->execute(['tel' => $telNorm]);
                    $usuario = $stmt->fetch() ?: null;
                }
            }

            if ($error === '') {
                $estadoActivo = $usuario && (
                    $usuario['estado'] === true
                    || $usuario['estado'] === 't'
                    || $usuario['estado'] === 1
                    || $usuario['estado'] === '1'
                );

                if (!$usuario || !$estadoActivo) {
                    $error = 'No encontramos una cuenta activa con ese correo o número de teléfono.';
                } elseif (!is_routable_email((string) $usuario['correo'])) {
                    registrar_auditoria(
                        'solicitud_reseteo_bloqueada',
                        "Recuperación bloqueada para {$usuario['correo']} por no contar con un correo electrónico real y activo.",
                        (int) $usuario['id']
                    );
                    $error = 'Esta cuenta no tiene un correo institucional real válido vinculado. Solicita a Dirección que actualice tu correo real en el módulo de Permisos.';
                } else {
                    $_SESSION['recovery_lookup'] = [
                        'uid' => (int) $usuario['id'],
                        'via' => $esCorreo ? 'correo' : 'telefono',
                        'expires' => time() + 600,
                    ];
                    save_stateless_session();
                    $usuarioEncontrado = $usuario;
                    $step = 2;
                }
            }
        }
    } elseif ($action === 'enviar_codigo') {
        $lookup = $_SESSION['recovery_lookup'] ?? null;
        $uid = is_array($lookup) && (int) ($lookup['expires'] ?? 0) > time() ? (int) ($lookup['uid'] ?? 0) : 0;
        $usuario = $uid > 0 ? $cargarUsuarioActivoPorId($pdo, $uid) : null;
        $metodo = (string) ($_POST['metodo'] ?? 'correo');

        if (!$usuario || !is_routable_email((string) $usuario['correo'])) {
            unset($_SESSION['recovery_lookup']);
            save_stateless_session();
            $step = 1;
            $error = 'La búsqueda de cuenta expiró o el correo no es válido. Vuelve a buscar tu cuenta.';
        } else {
            $usuarioEncontrado = $usuario;
            $step = 2;
            $rolUsuario = strtolower((string) ($usuario['rol'] ?? 'asistente'));
            $esDirectivo = in_array($rolUsuario, ['director', 'hiperadmin', 'administrador'], true);

            if (!in_array($metodo, ['correo', 'telefono', 'direccion', 'google'], true)) {
                $metodo = 'correo';
            }
            if ($metodo === 'google') {
                header("Location: {$publicPath}google_oauth.php?modo=recuperar");
                exit;
            }
            if ($esDirectivo && $metodo === 'direccion') {
                $metodo = 'correo';
            }

            // Si eligió autorización de Dirección y buscó por correo teniendo teléfono, verificar últimos 3 dígitos para mayor seguridad
            $via = (string) ($lookup['via'] ?? 'correo');
            $telRegistrado = normalize_phone_number((string) ($usuario['telefono'] ?? ''));
            if ($metodo === 'direccion' && $via === 'correo' && $telRegistrado !== '') {
                $ultimos3 = trim((string) ($_POST['ultimos_digitos'] ?? ''));
                if ($ultimos3 !== substr($telRegistrado, -3)) {
                    $error = 'Los últimos 3 dígitos del número de teléfono vinculado no coinciden.';
                }
            }

            if ($error === '') {
                $recentStmt = $pdo->prepare(
                    "SELECT id FROM solicitud_reseteo_password
                     WHERE usuario_id = :uid
                       AND estado = 'pendiente'
                       AND creado_en > CURRENT_TIMESTAMP - INTERVAL '60 seconds'
                     LIMIT 1"
                );
                $recentStmt->execute(['uid' => $usuario['id']]);
                if ($recentStmt->fetchColumn()) {
                    $error = 'Ya existe una solicitud reciente para esta cuenta. Espera 1 minuto antes de volver a intentarlo.';
                } else {
                    $rawIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
                    $ip = trim(explode(',', $rawIp)[0]);
                    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ip = null;
                    }

                    if ($metodo === 'correo') {
                        if (!$emailServiceReady) {
                            $error = 'El envío automático por correo aún no está configurado en el servidor (RESEND_API_KEY o BREVO_API_KEY).' . ($esDirectivo ? '' : ' Puedes usar la verificación con Dirección.');
                        } else {
                            $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'")
                                ->execute(['uid' => $usuario['id']]);

                            $codigo = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
                            $token = bin2hex(random_bytes(32));

                            $insertStmt = $pdo->prepare(
                                "INSERT INTO solicitud_reseteo_password (usuario_id, codigo, token, canal, intentos_fallidos, expira_en, ip_solicitud)
                                 VALUES (:usuario_id, :codigo, :token, 'correo', 0, CURRENT_TIMESTAMP + INTERVAL '{$minutosExpiracion} minutes', :ip_solicitud)
                                 RETURNING id"
                            );
                            $insertStmt->execute([
                                'usuario_id'   => $usuario['id'],
                                'codigo'       => $codigo,
                                'token'        => $token,
                                'ip_solicitud' => $ip,
                            ]);
                            $reqId = (int) $insertStmt->fetchColumn();

                            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
                                || (isset($_SERVER['HTTP_HOST']) && strpos($_SERVER['HTTP_HOST'], 'vercel.app') !== false);
                            $scheme = $isHttps ? 'https' : 'http';
                            $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
                            $resetUrl = "{$scheme}://{$host}/recuperar_password.php?token={$token}";

                            $sendResult = send_recovery_email($usuario['correo'], $usuario['nombres'], $codigo, $resetUrl, $minutosExpiracion);
                            if (!$sendResult['ok']) {
                                $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE id = :id")->execute(['id' => $reqId]);
                                error_log('Error al enviar correo de recuperación: ' . ($sendResult['error'] ?? 'desconocido'));
                                $error = 'No se pudo enviar el correo de verificación en este momento. Inténtalo nuevamente más tarde.';
                            } else {
                                registrar_auditoria('solicitud_reseteo_correo', "Envió código de recuperación al correo {$usuario['correo']} (vía búsqueda: {$via}).", (int) $usuario['id']);
                                $step = 3;
                                $correoConfirm = $usuario['correo'];
                                $canalConfirm = 'correo';
                                $mensaje = 'Enviamos un código de 6 dígitos y un enlace directo a ' . mask_email_address($usuario['correo']) . ". Expira en {$minutosExpiracion} minutos.";
                            }
                        }
                    } elseif ($metodo === 'telefono') {
                        if (!$smsServiceReady || $telRegistrado === '') {
                            $error = 'El envío automático por SMS/WhatsApp no está disponible o no tienes un teléfono vinculado.';
                        } else {
                            $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'")
                                ->execute(['uid' => $usuario['id']]);

                            $codigo = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
                            $token = bin2hex(random_bytes(32));

                            $insertStmt = $pdo->prepare(
                                "INSERT INTO solicitud_reseteo_password (usuario_id, codigo, token, canal, intentos_fallidos, expira_en, ip_solicitud)
                                 VALUES (:usuario_id, :codigo, :token, 'telefono', 0, CURRENT_TIMESTAMP + INTERVAL '{$minutosExpiracion} minutes', :ip_solicitud)
                                 RETURNING id"
                            );
                            $insertStmt->execute([
                                'usuario_id'   => $usuario['id'],
                                'codigo'       => $codigo,
                                'token'        => $token,
                                'ip_solicitud' => $ip,
                            ]);
                            $reqId = (int) $insertStmt->fetchColumn();

                            $sendResult = send_phone_verification_code($telRegistrado, (string) $usuario['nombres'], $codigo, 'recuperación de contraseña');
                            if (!$sendResult['ok']) {
                                $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE id = :id")->execute(['id' => $reqId]);
                                error_log('Error al enviar SMS/WhatsApp de recuperación: ' . ($sendResult['error'] ?? 'desconocido'));
                                $error = 'No se pudo enviar el código al teléfono en este momento.';
                            } else {
                                registrar_auditoria('solicitud_reseteo_telefono', "Envió código de recuperación al celular {$telRegistrado} (vía búsqueda: {$via}).", (int) $usuario['id']);
                                $step = 3;
                                $correoConfirm = $usuario['correo'];
                                $canalConfirm = 'telefono';
                                $mensaje = 'Enviamos un código de 6 dígitos a tu celular ' . mask_phone_number($telRegistrado) . ". Expira en {$minutosExpiracion} minutos.";
                            }
                        }
                    } else {
                        $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'")
                            ->execute(['uid' => $usuario['id']]);

                        $codigo = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
                        $token = bin2hex(random_bytes(32));

                        $insertStmt = $pdo->prepare(
                            "INSERT INTO solicitud_reseteo_password (usuario_id, codigo, token, canal, intentos_fallidos, expira_en, ip_solicitud)
                             VALUES (:usuario_id, :codigo, :token, 'direccion', 0, CURRENT_TIMESTAMP + INTERVAL '{$minutosExpiracion} minutes', :ip_solicitud)"
                        );
                        $insertStmt->execute([
                            'usuario_id'   => $usuario['id'],
                            'codigo'       => $codigo,
                            'token'        => $token,
                            'ip_solicitud' => $ip,
                        ]);

                        registrar_auditoria('solicitud_reseteo', "Generó solicitud de reseteo para {$usuario['correo']} (autorización en Dirección, vía búsqueda: {$via}).", (int) $usuario['id']);

                        $step = 3;
                        $correoConfirm = $usuario['correo'];
                        $canalConfirm = 'direccion';
                        $mensaje = "Solicitud registrada. Pide a la Dirección el código de autorización de 6 dígitos desde su panel de Permisos (válido por {$minutosExpiracion} minutos).";
                    }
                }
            }
        }
    } elseif ($action === 'cambiar') {
        $correo = trim((string) ($_POST['correo'] ?? ''));
        $codigo = trim((string) ($_POST['codigo'] ?? ''));
        $token = trim((string) ($_POST['token'] ?? ''));
        $canal = trim((string) ($_POST['canal'] ?? 'correo'));
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

        $step = 3;
        $correoConfirm = $correo;
        $tokenConfirm = $token;
        $esModoToken = $token !== '' && preg_match('/^[a-f0-9]{64}$/', $token);
        $canalConfirm = $esModoToken ? ($canal === 'google' ? 'google' : 'correo') : (in_array($canal, ['direccion', 'telefono'], true) ? $canal : 'correo');

        if ($correo === '' || (!$esModoToken && $codigo === '') || $password === '') {
            $error = 'Por favor completa todos los campos requeridos.';
        } elseif (!$esModoToken && (strlen($codigo) !== 6 || !ctype_digit($codigo))) {
            $error = 'El código de verificación debe ser de 6 dígitos numéricos.';
        } elseif (strlen($password) < 8 || trim($password) === '' || !preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            $error = 'La nueva contraseña debe tener al menos 8 caracteres e incluir letras y números.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'Las contraseñas ingresadas no coinciden.';
        } else {
            $stmt = $pdo->prepare('SELECT id, nombres, correo, password_hash, estado FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) LIMIT 1');
            $stmt->execute(['correo' => $correo]);
            $usuario = $stmt->fetch();

            $estadoActivo = $usuario && (
                $usuario['estado'] === true
                || $usuario['estado'] === 't'
                || $usuario['estado'] === 1
                || $usuario['estado'] === '1'
            );

            if (!$usuario || !$estadoActivo || !is_routable_email((string) $usuario['correo'])) {
                $error = 'La cuenta no es válida, está desactivada o no tiene un correo real verificado.';
            } elseif (!empty($usuario['password_hash']) && password_verify($password, (string) $usuario['password_hash'])) {
                $error = 'Por seguridad, la nueva contraseña debe ser diferente a tu contraseña actual.';
            } else {
                $checkStmt = $pdo->prepare(
                    "SELECT id, codigo, token, canal, intentos_fallidos
                     FROM solicitud_reseteo_password
                     WHERE usuario_id = :uid AND estado = 'pendiente' AND expira_en > CURRENT_TIMESTAMP
                     ORDER BY id DESC LIMIT 1"
                );
                $checkStmt->execute(['uid' => $usuario['id']]);
                $solicitud = $checkStmt->fetch();

                if (!$solicitud) {
                    $error = 'No existe una solicitud vigente o ha expirado. Solicita un nuevo código.';
                } elseif ((int) $solicitud['intentos_fallidos'] >= $maxIntentosCodigo) {
                    $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE id = :id")
                        ->execute(['id' => $solicitud['id']]);
                    $error = 'Se superó el límite de intentos permitidos. Solicita un nuevo código.';
                } else {
                    $verificacionValida = $esModoToken
                        ? (in_array($solicitud['canal'] ?? '', ['correo', 'google'], true) && hash_equals((string) $solicitud['token'], $token))
                        : hash_equals((string) $solicitud['codigo'], $codigo);

                    if (!$verificacionValida) {
                        $nuevosIntentos = (int) $solicitud['intentos_fallidos'] + 1;
                        $nuevoEstado = $nuevosIntentos >= $maxIntentosCodigo ? 'rechazada' : 'pendiente';
                        $pdo->prepare(
                            'UPDATE solicitud_reseteo_password
                             SET intentos_fallidos = :intentos, estado = :estado
                             WHERE id = :id'
                        )->execute([
                            'intentos' => $nuevosIntentos,
                            'estado'   => $nuevoEstado,
                            'id'       => $solicitud['id'],
                        ]);

                        registrar_auditoria(
                            'intento_reseteo_invalido',
                            "Código o token de reseteo inválido para {$usuario['correo']} (intento {$nuevosIntentos}/{$maxIntentosCodigo}).",
                            (int) $usuario['id']
                        );

                        if ($nuevoEstado === 'rechazada') {
                            $error = 'Código incorrecto. Se agotaron los intentos permitidos y la solicitud fue cancelada.';
                        } else {
                            $restantes = $maxIntentosCodigo - $nuevosIntentos;
                            $error = "El código de verificación es incorrecto. Te quedan {$restantes} intento(s).";
                        }
                    } else {
                        $pdo->beginTransaction();
                        try {
                            $hash = password_hash($password, PASSWORD_DEFAULT);
                            $canalResuelto = (string) ($solicitud['canal'] ?? 'direccion');
                            $marcarCorreo = ($canalResuelto === 'correo');
                            $marcarTel = ($canalResuelto === 'telefono');
                            $updUsr = $pdo->prepare(
                                'UPDATE usuario
                                 SET password_hash = :hash,
                                     correo_verificado = CASE WHEN :mc THEN TRUE ELSE correo_verificado END,
                                     correo_verificado_en = CASE WHEN :mc THEN COALESCE(correo_verificado_en, CURRENT_TIMESTAMP) ELSE correo_verificado_en END,
                                     telefono_verificado = CASE WHEN :mt THEN TRUE ELSE telefono_verificado END,
                                     telefono_verificado_en = CASE WHEN :mt THEN COALESCE(telefono_verificado_en, CURRENT_TIMESTAMP) ELSE telefono_verificado_en END,
                                     actualizado_en = CURRENT_TIMESTAMP
                                 WHERE id = :uid'
                            );
                            $updUsr->bindValue(':hash', $hash);
                            $updUsr->bindValue(':mc', $marcarCorreo, PDO::PARAM_BOOL);
                            $updUsr->bindValue(':mt', $marcarTel, PDO::PARAM_BOOL);
                            $updUsr->bindValue(':uid', $usuario['id'], PDO::PARAM_INT);
                            $updUsr->execute();

                            $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'completada', completado_en = CURRENT_TIMESTAMP WHERE id = :id")
                                ->execute(['id' => $solicitud['id']]);

                            $pdo->commit();
                        } catch (Throwable $txErr) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            throw $txErr;
                        }

                        unset($_SESSION['recovery_lookup']);
                        save_stateless_session();
                        registrar_auditoria('password_restablecida', "Contraseña restablecida exitosamente para {$usuario['correo']}.", (int) $usuario['id']);

                        header("Location: {$publicPath}login.php?recuperado=1");
                        exit;
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperar Contraseña - Sistema Escolar</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= htmlspecialchars($publicPath) ?>assets/css/recuperar_password.css?v=3">
</head>
<body class="recovery-page d-flex align-items-center justify-content-center py-4">
    <main class="recovery-shell">
        <header class="institution-header">
            <img class="institution-logo" src="<?= htmlspecialchars($publicPath) ?>assets/images/logo-institucion.jpg.jpg" alt="Logo I.E. Divino Maestro">
            <h1 class="institution-name">Institución Educativa &quot;Divino Maestro&quot; de Mollepampa-Cajamarca</h1>
        </header>

        <div class="recovery-card">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <span class="badge-intranet">
                    <i class="bi bi-shield-lock-fill"></i> Recuperación Segura
                </span>
                <span class="text-muted small">Paso <?= $step ?> de 3</span>
            </div>

            <?php if ($step === 1): ?>
                <h2 class="h4 fw-bold text-dark mb-1">Encuentra tu cuenta</h2>
                <p class="text-muted small mb-3">Ingresa tu correo electrónico institucional real o tu número de celular vinculado para buscar tu cuenta.</p>
            <?php elseif ($step === 2): ?>
                <h2 class="h4 fw-bold text-dark mb-1">Restablece tu contraseña</h2>
                <p class="text-muted small mb-3">¿Cómo quieres recibir el código para restablecer tu contraseña?</p>
            <?php else: ?>
                <h2 class="h4 fw-bold text-dark mb-1">Código de seguridad y nueva clave</h2>
                <p class="text-muted small mb-3">Verifica tu identidad y define una contraseña nueva y segura.</p>
            <?php endif; ?>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger py-2 px-3 small mb-3 border-0 shadow-sm" role="alert">
                    <i class="bi bi-exclamation-circle-fill me-1"></i> <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($mensaje)): ?>
                <div class="alert alert-success py-2 px-3 small mb-3 border-0 shadow-sm" role="alert">
                    <i class="bi bi-check-circle-fill me-1"></i> <?= htmlspecialchars($mensaje) ?>
                </div>
            <?php endif; ?>

            <?php if ($step === 1): ?>
                <!-- PASO 1: Buscar cuenta por correo real o teléfono vinculado -->
                <form method="POST" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="buscar_cuenta">
                    <div class="mb-3">
                        <label for="identificador" class="form-label">Correo electrónico o número de celular</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-search"></i></span>
                            <input type="text" class="form-control border-start-0" id="identificador" name="identificador" value="<?= htmlspecialchars($busquedaPrevia) ?>" placeholder="usuario@colegio.edu.pe o 987654321" required autofocus autocomplete="username">
                        </div>
                        <div class="form-text small mt-1">
                            Solo cuentas con correo real activo pueden recuperar su acceso.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-submit w-100">
                        Buscar Cuenta <i class="bi bi-arrow-right ms-1"></i>
                    </button>

                    <?php if ($googleServiceReady): ?>
                        <div class="d-flex align-items-center my-3 text-muted small">
                            <hr class="flex-grow-1 m-0">
                            <span class="px-2">o verifica directamente</span>
                            <hr class="flex-grow-1 m-0">
                        </div>
                        <a href="<?= htmlspecialchars($publicPath) ?>google_oauth.php?modo=recuperar" class="btn btn-outline-dark w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-2" style="border-radius: 10px; padding: 0.65rem 1rem;">
                            <i class="bi bi-google text-danger"></i> Verificar con mi cuenta de Google
                        </a>
                    <?php endif; ?>

                    <div class="text-center mt-3">
                        <a href="<?= htmlspecialchars($publicPath) ?>login.php" class="back-link">
                            <i class="bi bi-arrow-left"></i> Volver a Iniciar Sesión
                        </a>
                    </div>
                </form>

            <?php elseif ($step === 2 && $usuarioEncontrado): ?>
                <!-- PASO 2: Tarjeta de cuenta encontrada + selección de método (estilo Facebook) -->
                <?php
                $rolUsr = strtolower((string) ($usuarioEncontrado['rol'] ?? 'asistente'));
                $esDirectivo = in_array($rolUsr, ['director', 'hiperadmin', 'administrador'], true);
                $rolEtiqueta = $rolUsr === 'hiperadmin' ? 'Hiperadministrador' : ($esDirectivo ? 'Dirección' : 'Asistente');
                $maskedEmail = mask_email_address((string) $usuarioEncontrado['correo']);
                $telVinculado = normalize_phone_number((string) ($usuarioEncontrado['telefono'] ?? ''));
                $maskedPhone = $telVinculado !== '' ? mask_phone_number($telVinculado) : '';
                $correoVerif = ($usuarioEncontrado['correo_verificado'] === true || $usuarioEncontrado['correo_verificado'] === 't' || $usuarioEncontrado['correo_verificado'] === 1 || $usuarioEncontrado['correo_verificado'] === '1');
                $telVerif = ($usuarioEncontrado['telefono_verificado'] === true || $usuarioEncontrado['telefono_verificado'] === 't' || $usuarioEncontrado['telefono_verificado'] === 1 || $usuarioEncontrado['telefono_verificado'] === '1');
                $viaBusqueda = (string) ($_SESSION['recovery_lookup']['via'] ?? 'correo');
                $iniciales = '';
                foreach (array_slice(preg_split('/\s+/', trim((string) $usuarioEncontrado['nombres'])) ?: [], 0, 2) as $part) {
                    $iniciales .= mb_strtoupper(mb_substr($part, 0, 1, 'UTF-8'), 'UTF-8');
                }
                if ($iniciales === '') {
                    $iniciales = 'US';
                }
                ?>
                <div class="account-preview-card mb-3">
                    <div class="account-avatar"><?= htmlspecialchars($iniciales) ?></div>
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-bold text-dark text-truncate"><?= htmlspecialchars(mask_person_name((string) $usuarioEncontrado['nombres'])) ?></div>
                        <div class="small text-muted">
                            <?= htmlspecialchars($rolEtiqueta) ?> · <?= htmlspecialchars($maskedEmail) ?>
                            <span class="badge <?= $correoVerif ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning-emphasis' ?> ms-1" style="font-size: 0.68rem;">
                                <?= $correoVerif ? 'Verificado' : 'Sin verificar' ?>
                            </span>
                        </div>
                        <?php if ($maskedPhone !== ''): ?>
                            <div class="small text-primary font-monospace">
                                <i class="bi bi-phone me-1"></i><?= htmlspecialchars($maskedPhone) ?>
                                <span class="badge <?= $telVerif ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning-emphasis' ?> ms-1" style="font-size: 0.68rem;">
                                    <?= $telVerif ? 'Verificado' : 'Sin verificar' ?>
                                </span>
                            </div>
                        <?php endif; ?>
                    </div>
                    <a href="<?= htmlspecialchars($publicPath) ?>recuperar_password.php?reiniciar=1" class="btn btn-sm btn-outline-secondary" style="border-radius: 8px; white-space: nowrap;">
                        ¿No eres tú?
                    </a>
                </div>

                <form method="POST" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="enviar_codigo">

                    <div class="d-flex flex-column gap-2 mb-3">
                        <label class="method-option <?= $googleServiceReady ? '' : 'disabled' ?>">
                            <input class="form-check-input mt-1" type="radio" name="metodo" value="google" <?= $googleServiceReady ? 'checked' : 'disabled' ?>>
                            <div>
                                <div class="fw-semibold text-dark small">
                                    <i class="bi bi-google text-danger me-1"></i> Verificar identidad con Google (Alta seguridad)
                                </div>
                                <div class="text-muted" style="font-size: 0.78rem;">
                                    Confirma tu identidad iniciando sesión en Google con <?= !empty($usuarioEncontrado['google_email']) ? htmlspecialchars(mask_email_address((string) $usuarioEncontrado['google_email'])) : htmlspecialchars($maskedEmail) ?>.
                                </div>
                                <?php if (!$googleServiceReady): ?>
                                    <div class="text-muted mt-1" style="font-size: 0.75rem;">Disponible al configurar <code>GOOGLE_CLIENT_ID</code> y <code>GOOGLE_CLIENT_SECRET</code>.</div>
                                <?php endif; ?>
                            </div>
                        </label>

                        <label class="method-option <?= $emailServiceReady ? '' : 'disabled' ?>">
                            <input class="form-check-input mt-1" type="radio" name="metodo" value="correo" <?= (!$googleServiceReady && $emailServiceReady) ? 'checked' : ($emailServiceReady ? '' : 'disabled') ?>>
                            <div>
                                <div class="fw-semibold text-dark small">
                                    <i class="bi bi-envelope-check-fill text-primary me-1"></i> Enviar código por correo electrónico
                                </div>
                                <div class="text-muted font-monospace" style="font-size: 0.8rem;"><?= htmlspecialchars($maskedEmail) ?></div>
                                <?php if (!$emailServiceReady): ?>
                                    <div class="text-danger mt-1" style="font-size: 0.75rem;">Proveedor de correo no configurado en este servidor (RESEND_API_KEY / BREVO_API_KEY).</div>
                                <?php endif; ?>
                            </div>
                        </label>

                        <?php if ($telVinculado !== ''): ?>
                            <label class="method-option <?= $smsServiceReady ? '' : 'disabled' ?>">
                                <input class="form-check-input mt-1" type="radio" name="metodo" value="telefono" <?= (!$googleServiceReady && !$emailServiceReady && $smsServiceReady) ? 'checked' : ($smsServiceReady ? '' : 'disabled') ?>>
                                <div>
                                    <div class="fw-semibold text-dark small">
                                        <i class="bi bi-chat-dots-fill text-success me-1"></i> Enviar código por SMS / WhatsApp al celular
                                    </div>
                                    <div class="text-muted font-monospace" style="font-size: 0.8rem;"><?= htmlspecialchars($maskedPhone) ?></div>
                                    <?php if (!$smsServiceReady): ?>
                                        <div class="text-muted mt-1" style="font-size: 0.75rem;">Envío automático SMS/WhatsApp disponible al configurar Twilio o WhatsApp Cloud API.</div>
                                    <?php endif; ?>
                                </div>
                            </label>
                        <?php endif; ?>

                        <?php if (!$esDirectivo): ?>
                            <label class="method-option">
                                <input class="form-check-input mt-1" type="radio" name="metodo" value="direccion" <?= (!$googleServiceReady && !$emailServiceReady && !$smsServiceReady) ? 'checked' : '' ?>>
                                <div class="w-100">
                                    <div class="fw-semibold text-dark small">
                                        <i class="bi bi-shield-check text-warning me-1"></i> Solicitar código de autorización a Dirección
                                    </div>
                                    <div class="text-muted" style="font-size: 0.78rem;">
                                        Dirección verá la solicitud en Permisos junto con tu teléfono<?= $maskedPhone !== '' ? ' (' . htmlspecialchars($maskedPhone) . ')' : '' ?>.
                                    </div>
                                    <?php if ($viaBusqueda === 'correo' && $telVinculado !== ''): ?>
                                        <div class="mt-2">
                                            <label class="form-label small mb-1 text-dark" for="ultimos_digitos">Confirma los últimos 3 dígitos de tu celular (<?= htmlspecialchars($maskedPhone) ?>):</label>
                                            <input type="text" class="form-control form-control-sm font-monospace" id="ultimos_digitos" name="ultimos_digitos" maxlength="3" pattern="[0-9]{3}" inputmode="numeric" placeholder="Ej: 321">
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </label>
                        <?php endif; ?>
                    </div>

                    <button type="submit" class="btn btn-primary btn-submit w-100">
                        Continuar <i class="bi bi-arrow-right ms-1"></i>
                    </button>
                </form>

            <?php else: ?>
                <!-- PASO 3: Confirmar código/token y definir nueva contraseña -->
                <div class="alert alert-light border py-2 px-3 small mb-3 text-muted">
                    <i class="bi bi-info-circle-fill text-primary me-1"></i>
                    Cuenta: <strong><?= htmlspecialchars(mask_email_address($correoConfirm)) ?></strong>.
                    <?php if ($tokenConfirm !== ''): ?>
                        <?= $canalConfirm === 'google' ? 'Identidad verificada con Google. Define tu nueva contraseña segura.' : 'Enlace de correo verificado. Define tu nueva contraseña.' ?>
                    <?php elseif ($canalConfirm === 'correo'): ?>
                        Ingresa el código de 6 dígitos enviado a tu correo electrónico real.
                    <?php elseif ($canalConfirm === 'telefono'): ?>
                        Ingresa el código de 6 dígitos enviado a tu número de celular vinculado.
                    <?php else: ?>
                        Solicita a la <strong>Dirección</strong> el código de 6 dígitos generado en su panel de Permisos.
                    <?php endif; ?>
                </div>

                <form method="POST" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="cambiar">
                    <input type="hidden" name="correo" value="<?= htmlspecialchars($correoConfirm) ?>">
                    <input type="hidden" name="canal" value="<?= htmlspecialchars($canalConfirm) ?>">
                    <?php if ($tokenConfirm !== ''): ?>
                        <input type="hidden" name="token" value="<?= htmlspecialchars($tokenConfirm) ?>">
                    <?php else: ?>
                        <div class="mb-3">
                            <label for="codigo" class="form-label">Código de Seguridad (6 dígitos)</label>
                            <input type="text" class="form-control code-input font-monospace" id="codigo" name="codigo" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="------" required autofocus autocomplete="one-time-code">
                            <div class="form-text small text-center mt-1">Máximo <?= $maxIntentosCodigo ?> intentos. Válido por <?= $minutosExpiracion ?> minutos.</div>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="password" class="form-label">Nueva Contraseña</label>
                        <div class="password-wrap">
                            <input type="password" class="form-control" id="password" name="password" minlength="8" required placeholder="Mínimo 8 caracteres" autocomplete="new-password">
                            <button type="button" class="password-toggle" id="togglePassword">Mostrar</button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="password_confirm" class="form-label">Confirmar Nueva Contraseña</label>
                        <div class="password-wrap">
                            <input type="password" class="form-control" id="password_confirm" name="password_confirm" minlength="8" required placeholder="Repite la contraseña" autocomplete="new-password">
                            <button type="button" class="password-toggle" id="togglePasswordConfirm">Mostrar</button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-submit w-100">
                        <i class="bi bi-check-lg me-1"></i> Guardar Nueva Contraseña
                    </button>

                    <div class="d-flex justify-content-between align-items-center mt-3">
                        <a href="<?= htmlspecialchars($publicPath) ?>recuperar_password.php?reiniciar=1" class="back-link">
                            <i class="bi bi-arrow-repeat"></i> Buscar otra cuenta
                        </a>
                        <a href="<?= htmlspecialchars($publicPath) ?>login.php" class="back-link">
                            Volver al Login &rarr;
                        </a>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </main>

    <script src="<?= htmlspecialchars($publicPath) ?>assets/js/recuperar_password.js" defer></script>
</body>
</html>
