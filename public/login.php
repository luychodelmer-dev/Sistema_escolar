<?php
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/mail_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';
$csrfToken = ensure_csrf_token();
$turnstileEnabled = is_turnstile_configured();
$turnstileSiteKey = $turnstileEnabled ? get_turnstile_site_key() : '';

$error = '';
$errorField = '';
$correo = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $correo = trim($_POST['correo'] ?? '');
    $password = $_POST['password'] ?? '';
    $submittedCsrf = $_POST['csrf_token'] ?? '';
    $clientIp = get_client_ip() ?? 'unknown';
    $rateKey = $clientIp . '|' . strtolower($correo);

    if (!verify_csrf_token(is_string($submittedCsrf) ? $submittedCsrf : null)) {
        $error = 'Sesión de formulario expirada o inválida. Recarga la página e inténtalo nuevamente.';
        $errorField = 'both';
    } elseif ($turnstileEnabled && !verify_turnstile_token((string) ($_POST['cf-turnstile-response'] ?? ''))) {
        $error = 'Verificación anti-bots fallida. Completa el control de seguridad e inténtalo de nuevo.';
        $errorField = 'both';
    } elseif (($rlIp = check_rate_limit($pdo, 'login_ip', $clientIp, 15, 900))['blocked']
        || ($correo !== '' && ($rlUser = check_rate_limit($pdo, 'login_user', $rateKey, 5, 900))['blocked'])) {
        $mins = max(1, (int) ceil(($rlUser['retry_after'] ?? $rlIp['retry_after'] ?? 60) / 60));
        $error = "Demasiados intentos fallidos. Por seguridad, espera {$mins} minuto(s) antes de volver a intentar.";
        $errorField = 'both';
    } elseif ($correo === '' || $password === '') {
        $error = 'Por favor completa tu correo o número de celular y contraseña.';
        if ($correo === '' && $password !== '') {
            $errorField = 'correo';
        } elseif ($correo !== '' && $password === '') {
            $errorField = 'password';
        } else {
            $errorField = 'both';
        }
    } else {
        rls_enter_auth_flow($pdo);
        $esCorreo = strpos($correo, '@') !== false;
        $usuario = null;

        if ($esCorreo) {
            if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
                $error = 'El formato del correo electrónico no es válido.';
                $errorField = 'correo';
            } else {
                // Buscamos al usuario por su correo insensible a mayúsculas
                $stmt = $pdo->prepare("SELECT * FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) LIMIT 1");
                $stmt->execute(['correo' => $correo]);
                $usuario = $stmt->fetch();
            }
        } else {
            $telNorm = normalize_phone_number($correo);
            if (!is_valid_phone_number($telNorm)) {
                $error = 'Ingresa un correo electrónico válido o un número de celular de 9 dígitos.';
                $errorField = 'correo';
            } else {
                $sqlTel = db_is_pgsql($pdo)
                    ? "SELECT * FROM usuario
                       WHERE telefono = :tel
                          OR REGEXP_REPLACE(COALESCE(telefono, ''), '[^0-9]', '', 'g') = :tel
                          OR RIGHT(REGEXP_REPLACE(COALESCE(telefono, ''), '[^0-9]', '', 'g'), 9) = :tel
                       LIMIT 1"
                    : "SELECT * FROM usuario
                       WHERE telefono = :tel
                          OR REGEXP_REPLACE(COALESCE(telefono, ''), '[^0-9]', '') = :tel
                          OR RIGHT(REGEXP_REPLACE(COALESCE(telefono, ''), '[^0-9]', ''), 9) = :tel
                       LIMIT 1";
                $stmt = $pdo->prepare($sqlTel);
                $stmt->execute(['tel' => $telNorm]);
                $usuario = $stmt->fetch();
            }
        }

        if ($error === '') {
            if (!$usuario) {
                record_rate_limit_hit($pdo, 'login_ip', $clientIp, 15, 900);
                record_rate_limit_hit($pdo, 'login_user', $rateKey, 5, 900);
                $error = 'La cuenta ingresada no existe o no está asociada al sistema.';
                $errorField = 'correo';
            } else {
                $estadoActivo = $usuario['estado'] === true
                    || $usuario['estado'] === 't'
                    || $usuario['estado'] === 1
                    || $usuario['estado'] === '1';

                if (!$estadoActivo) {
                    record_rate_limit_hit($pdo, 'login_ip', $clientIp, 15, 900);
                    record_rate_limit_hit($pdo, 'login_user', $rateKey, 5, 900);
                    $error = 'Esta cuenta se encuentra desactivada o revocada. Comunícate con la Dirección.';
                    $errorField = 'correo';
                } elseif (!password_verify($password, $usuario['password_hash'])) {
                    record_rate_limit_hit($pdo, 'login_ip', $clientIp, 15, 900);
                    record_rate_limit_hit($pdo, 'login_user', $rateKey, 5, 900);
                    $error = 'La contraseña ingresada es incorrecta. Verifica e inténtalo nuevamente.';
                    $errorField = 'password';
                } else {
                    clear_rate_limit($pdo, 'login_user', $rateKey);
                    clear_rate_limit($pdo, 'login_ip', $clientIp);

                    // Prevenir fijación de sesión y limpiar estado temporal previo
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_regenerate_id(true);
                    }
                    unset($_SESSION['recovery_lookup'], $_SESSION['recovery_phone_attempts'], $_SESSION['flash_google_error'], $_SESSION['flash_google_success']);

                    // Guardamos los datos clave en la sesión del navegador
                    $_SESSION['user_id'] = $usuario['id'];
                    $_SESSION['nombres'] = $usuario['nombres'];
                    $_SESSION['rol'] = $usuario['rol'];
                    $_SESSION['p_matricular'] = !empty($usuario['permiso_matricular'] ?? false);
                    $_SESSION['p_cobrar'] = !empty($usuario['permiso_cobrar'] ?? false);
                    $_SESSION['p_editar'] = !empty($usuario['permiso_editar'] ?? false);
                    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

                    // Reafirmar identidad real en PostgreSQL RLS antes de auditar y redirigir
                    rls_leave_auth_flow($pdo);
                    registrar_auditoria('inicio_sesion', 'Inicio de sesión correcto (' . ($esCorreo ? 'correo' : 'celular') . ').');

                    // Persistir inmediatamente la sesión en la cookie firmada (Serverless)
                    save_stateless_session();

                    // Redirigimos según el rol (Director o Asistente)
                    if (in_array($usuario['rol'], ['director', 'hiperadmin'], true)) {
                        header("Location: /director/panel.php");
                    } else {
                        header("Location: /asistente/panel.php");
                    }
                    exit;
                }
            }
        }
        rls_leave_auth_flow($pdo);
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Iniciar Sesión - Sistema Escolar</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($publicPath) ?>assets/css/login.css?v=2">
</head>
<body class="login-page d-flex align-items-center justify-content-center py-4">
    <main class="login-shell">
        <header class="institution-header">
            <img class="institution-logo" src="<?= htmlspecialchars($publicPath) ?>assets/images/logo-institucion.jpg.jpg" alt="Logo de la Institución Educativa Divino Maestro">
            <h1 class="institution-name">Institución Educativa &quot;Divino Maestro&quot; de Mollepampa-Cajamarca</h1>
        </header>
        <div class="login-card p-3 p-sm-4">
            <div class="text-center mb-4">
                <span class="brand-mark mb-3">DM</span>
                <h1 class="login-title h3 fw-bold mb-2">Divino Maestro</h1>
                <p class="login-subtitle mb-0">Ingresa para continuar con tu jornada</p>
            </div>

            <?php if (empty($error) && isset($_GET['recuperado'])): ?>
                <div class="alert alert-success login-alert py-2 px-3 small mt-2 mb-3 border-0 shadow-sm" role="alert">
                    ¡Contraseña restablecida exitosamente! Ya puedes ingresar con tu nueva contraseña.
                </div>
            <?php endif; ?>

            <?php if (!empty($error)): ?>
                <div class="alert alert-danger login-alert py-2 px-3 small mt-2 mb-3 border-0 shadow-sm" role="alert">
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>
        
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="mb-1">
                    <label for="correo" class="visually-hidden">Correo electrónico o número de celular</label>
                    <input type="text" class="form-control<?= in_array($errorField, ['correo', 'both'], true) ? ' is-invalid' : '' ?>" id="correo" name="correo" value="<?= htmlspecialchars($correo ?? '') ?>" placeholder="Correo electrónico o celular" autocomplete="username"<?= in_array($errorField, ['correo', 'both'], true) ? ' autofocus' : '' ?> required>
                </div>
                <div class="mb-2">
                    <label for="password" class="visually-hidden">Contraseña</label>
                    <div class="password-wrap">
                        <input type="password" class="form-control<?= in_array($errorField, ['password', 'both'], true) ? ' is-invalid' : '' ?>" id="password" name="password" placeholder="Contraseña" autocomplete="current-password"<?= $errorField === 'password' ? ' autofocus' : '' ?> required>
                        <button type="button" class="password-toggle" id="togglePassword">Mostrar</button>
                    </div>
                </div>
                <?php if ($turnstileEnabled): ?>
                    <div class="cf-turnstile mb-2" data-sitekey="<?= htmlspecialchars($turnstileSiteKey, ENT_QUOTES, 'UTF-8') ?>" data-theme="light"></div>
                <?php endif; ?>
                <button type="submit" class="login-button btn btn-primary w-100 fw-semibold">Ingresar</button>
                <p class="forgot-link text-muted mb-0" style="text-decoration: none; cursor: default;">
                    ¿Olvidaste tu contraseña? Solicita el cambio a la <strong>Dirección</strong>.
                </p>
            </form>
        </div>
    </main>

    <?php if ($turnstileEnabled): ?>
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    <?php endif; ?>
    <script src="<?= htmlspecialchars($publicPath) ?>assets/js/login.js" defer></script>
</body>
</html>