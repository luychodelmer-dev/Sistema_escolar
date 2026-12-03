<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/mail_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';

// Asegurar estructura de tabla y columnas de seguridad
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
} catch (Throwable $e) {
    // Si ya existe continúa normalmente
}

if (empty($_SESSION['csrf_reset_token'])) {
    $_SESSION['csrf_reset_token'] = bin2hex(random_bytes(32));
    save_stateless_session();
}
$csrfToken = $_SESSION['csrf_reset_token'];

$maxIntentosCodigo = 5;
$minutosExpiracion = 15;
$error = '';
$mensaje = '';
$step = 1;
$correoConfirm = trim($_GET['correo'] ?? '');
$tokenConfirm = '';
$canalConfirm = 'direccion';

// Soporte para enlace seguro enviado por correo (?token=...)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['token'])) {
    $rawToken = trim((string) $_GET['token']);
    if (preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
        $tokenStmt = $pdo->prepare(
            "SELECT s.id, s.intentos_fallidos, u.correo, u.estado
             FROM solicitud_reseteo_password s
             JOIN usuario u ON u.id = s.usuario_id
             WHERE s.token = :token
               AND COALESCE(s.canal, 'direccion') = 'correo'
               AND s.estado = 'pendiente'
               AND s.expira_en > CURRENT_TIMESTAMP
             LIMIT 1"
        );
        $tokenStmt->execute(['token' => $rawToken]);
        $tokenRow = $tokenStmt->fetch();

        if ($tokenRow && !empty($tokenRow['estado']) && (int) $tokenRow['intentos_fallidos'] < $maxIntentosCodigo) {
            $step = 2;
            $tokenConfirm = $rawToken;
            $correoConfirm = $tokenRow['correo'];
            $canalConfirm = 'correo';
        } else {
            $error = 'El enlace de recuperación es inválido o ha expirado. Solicita uno nuevo.';
        }
    } else {
        $error = 'El enlace de recuperación no es válido.';
    }
} elseif ($correoConfirm !== '') {
    $step = 2;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!hash_equals($csrfToken, $postedCsrf)) {
        $error = 'Sesión de formulario inválida o expirada. Recarga la página e inténtalo de nuevo.';
    } elseif ($action === 'solicitar') {
        $correo = trim((string) ($_POST['correo'] ?? ''));
        if ($correo === '' || !filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            $error = 'Por favor ingresa un correo electrónico válido.';
        } else {
            $stmt = $pdo->prepare('SELECT id, nombres, correo, rol, estado FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) LIMIT 1');
            $stmt->execute(['correo' => $correo]);
            $usuario = $stmt->fetch();

            $estadoActivo = $usuario && (
                $usuario['estado'] === true
                || $usuario['estado'] === 't'
                || $usuario['estado'] === 1
                || $usuario['estado'] === '1'
            );

            if (!$usuario || !$estadoActivo) {
                $error = 'No se encontró ninguna cuenta activa con ese correo electrónico.';
            } else {
                // Evitar spam de solicitudes repetidas en menos de 60 segundos
                $recentStmt = $pdo->prepare(
                    "SELECT id FROM solicitud_reseteo_password
                     WHERE usuario_id = :uid
                       AND estado = 'pendiente'
                       AND creado_en > CURRENT_TIMESTAMP - INTERVAL '60 seconds'
                     LIMIT 1"
                );
                $recentStmt->execute(['uid' => $usuario['id']]);
                if ($recentStmt->fetchColumn()) {
                    $error = 'Ya existe una solicitud reciente para esta cuenta. Espera 1 minuto antes de generar otra.';
                } else {
                    $rolUsuario = strtolower((string) ($usuario['rol'] ?? 'asistente'));
                    $esDirectivo = in_array($rolUsuario, ['director', 'hiperadmin', 'administrador'], true);
                    $rawIp = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
                    $ip = trim(explode(',', $rawIp)[0]);
                    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                        $ip = null;
                    }

                    if ($esDirectivo) {
                        // Dirección / Hiperadmin: solo vía correo real verificado (nunca en pantalla ni en panel de permisos)
                        if (!is_routable_email($usuario['correo']) || !is_email_service_configured()) {
                            registrar_auditoria(
                                'solicitud_reseteo_bloqueada',
                                "Intento de recuperación para cuenta directiva {$usuario['correo']} bloqueado por falta de correo enrutable o proveedor de envío.",
                                (int) $usuario['id']
                            );
                            $error = 'Por seguridad, las cuentas de Dirección solo se recuperan mediante correo electrónico real y proveedor de envío configurado (RESEND_API_KEY o BREVO_API_KEY).';
                        } else {
                            $cancelOld = $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'");
                            $cancelOld->execute(['uid' => $usuario['id']]);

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
                                registrar_auditoria('solicitud_reseteo_correo', "Envió código de recuperación al correo {$usuario['correo']}.", (int) $usuario['id']);
                                $step = 2;
                                $correoConfirm = $usuario['correo'];
                                $canalConfirm = 'correo';
                                $mensaje = "Se envió un código de autorización y enlace seguro a tu correo electrónico. Expira en {$minutosExpiracion} minutos.";
                            }
                        }
                    } else {
                        // Asistente: autorización exclusiva desde el panel de Dirección (nunca visible en esta pantalla)
                        $cancelOld = $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'rechazada' WHERE usuario_id = :uid AND estado = 'pendiente'");
                        $cancelOld->execute(['uid' => $usuario['id']]);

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

                        registrar_auditoria('solicitud_reseteo', "Generó solicitud de reseteo para {$usuario['correo']} (autorización en Dirección).", (int) $usuario['id']);

                        $step = 2;
                        $correoConfirm = $usuario['correo'];
                        $canalConfirm = 'direccion';
                        $mensaje = "Solicitud registrada. Por seguridad, pide a la Dirección el código de autorización de 6 dígitos desde su panel de Permisos (válido por {$minutosExpiracion} minutos).";
                    }
                }
            }
        }
    } elseif ($action === 'cambiar') {
        $correo = trim((string) ($_POST['correo'] ?? ''));
        $codigo = trim((string) ($_POST['codigo'] ?? ''));
        $token = trim((string) ($_POST['token'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $passwordConfirm = (string) ($_POST['password_confirm'] ?? '');

        $step = 2;
        $correoConfirm = $correo;
        $tokenConfirm = $token;
        $esModoToken = $token !== '' && preg_match('/^[a-f0-9]{64}$/', $token);
        $canalConfirm = $esModoToken ? 'correo' : 'direccion';

        if ($correo === '' || (!$esModoToken && $codigo === '') || $password === '') {
            $error = 'Por favor completa todos los campos requeridos.';
        } elseif (!$esModoToken && (strlen($codigo) !== 6 || !ctype_digit($codigo))) {
            $error = 'El código de autorización debe ser de 6 números.';
        } elseif (strlen($password) < 8 || trim($password) === '') {
            $error = 'La nueva contraseña debe tener al menos 8 caracteres válidos.';
        } elseif ($password !== $passwordConfirm) {
            $error = 'Las contraseñas ingresadas no coinciden.';
        } else {
            $stmt = $pdo->prepare('SELECT id, nombres, correo, estado FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) LIMIT 1');
            $stmt->execute(['correo' => $correo]);
            $usuario = $stmt->fetch();

            $estadoActivo = $usuario && (
                $usuario['estado'] === true
                || $usuario['estado'] === 't'
                || $usuario['estado'] === 1
                || $usuario['estado'] === '1'
            );

            if (!$usuario || !$estadoActivo) {
                $error = 'La cuenta no es válida o está desactivada.';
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
                        ? (($solicitud['canal'] ?? '') === 'correo' && hash_equals((string) $solicitud['token'], $token))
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
                            $error = "El código de autorización es incorrecto. Te quedan {$restantes} intento(s).";
                        }
                    } else {
                        $pdo->beginTransaction();
                        try {
                            $hash = password_hash($password, PASSWORD_DEFAULT);
                            $pdo->prepare('UPDATE usuario SET password_hash = :hash, actualizado_en = CURRENT_TIMESTAMP WHERE id = :uid')
                                ->execute([
                                    'hash' => $hash,
                                    'uid'  => $usuario['id'],
                                ]);

                            $pdo->prepare("UPDATE solicitud_reseteo_password SET estado = 'completada', completado_en = CURRENT_TIMESTAMP WHERE id = :id")
                                ->execute(['id' => $solicitud['id']]);

                            $pdo->commit();
                        } catch (Throwable $txErr) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            throw $txErr;
                        }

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
    <link rel="stylesheet" href="<?= htmlspecialchars($publicPath) ?>assets/css/recuperar_password.css?v=2">
</head>
<body class="recovery-page d-flex align-items-center justify-content-center">
    <main class="recovery-shell">
        <!-- Encabezado Institucional -->
        <header class="institution-header">
            <img class="institution-logo" src="<?= htmlspecialchars($publicPath) ?>assets/images/logo-institucion.jpg.jpg" alt="Logo I.E. Divino Maestro">
            <h1 class="institution-name">Institución Educativa &quot;Divino Maestro&quot; de Mollepampa-Cajamarca</h1>
        </header>

        <!-- Tarjeta Principal -->
        <div class="recovery-card">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <span class="badge-intranet">
                    <i class="bi bi-shield-lock-fill"></i> Recuperación Verificada
                </span>
                <span class="text-muted small">Paso <?= $step ?> de 2</span>
            </div>

            <h2 class="h4 fw-bold text-dark mb-1">Recuperar Contraseña</h2>
            <p class="text-muted small mb-3">Restablecimiento autorizado por Dirección (Asistentes) o vía correo verificado (Dirección).</p>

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
                <!-- PASO 1: Solicitar verificación -->
                <form method="POST" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="solicitar">
                    <div class="mb-3">
                        <label for="correo" class="form-label">Correo electrónico registrado</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0 text-muted"><i class="bi bi-envelope"></i></span>
                            <input type="email" class="form-control border-start-0" id="correo" name="correo" value="<?= htmlspecialchars($_POST['correo'] ?? '') ?>" placeholder="ejemplo@colegio.com" required autocomplete="email">
                        </div>
                        <div class="form-text small mt-1">
                            El código de autorización no se muestra en pantalla: los asistentes lo reciben de la Dirección y Dirección lo recibe en su correo.
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary btn-submit w-100">
                        Solicitar Código de Verificación &rarr;
                    </button>

                    <div class="text-center mt-3">
                        <a href="<?= htmlspecialchars($publicPath) ?>login.php" class="back-link">
                            <i class="bi bi-arrow-left"></i> Volver a Iniciar Sesión
                        </a>
                    </div>
                </form>

            <?php else: ?>
                <!-- PASO 2: Confirmar código/token y definir nueva contraseña -->
                <div class="alert alert-light border py-2 px-3 small mb-3 text-muted">
                    <i class="bi bi-info-circle-fill text-primary me-1"></i>
                    Cuenta: <strong><?= htmlspecialchars($correoConfirm) ?></strong>.
                    <?php if ($tokenConfirm !== ''): ?>
                        Enlace de correo verificado. Define tu nueva contraseña.
                    <?php elseif ($canalConfirm === 'correo'): ?>
                        Ingresa el código de 6 dígitos enviado a tu correo electrónico.
                    <?php else: ?>
                        Solicita a la <strong>Dirección</strong> el código de 6 dígitos generado en su panel de Permisos.
                    <?php endif; ?>
                </div>

                <form method="POST" class="mt-2">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="cambiar">
                    <input type="hidden" name="correo" value="<?= htmlspecialchars($correoConfirm) ?>">
                    <?php if ($tokenConfirm !== ''): ?>
                        <input type="hidden" name="token" value="<?= htmlspecialchars($tokenConfirm) ?>">
                    <?php else: ?>
                        <div class="mb-3">
                            <label for="codigo" class="form-label">Código de Autorización (6 dígitos)</label>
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
                        <a href="<?= htmlspecialchars($publicPath) ?>recuperar_password.php" class="back-link">
                            <i class="bi bi-arrow-repeat"></i> Solicitar otro código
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
