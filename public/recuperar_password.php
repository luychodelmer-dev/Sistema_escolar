<?php
/**
 * Módulo de recuperación automática de contraseña deshabilitado por seguridad.
 * El restablecimiento de contraseñas debe realizarse exclusivamente por la Dirección
 * desde el panel autenticado de Permisos y Usuarios.
 */
require_once __DIR__ . '/../app/security.php';
require_once __DIR__ . '/../app/session.php';

enforce_https_redirect();
emit_security_headers();
init_app_session();

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';

if (!empty($_SESSION['recovery_lookup']) || !empty($_SESSION['recovery_phone_attempts'])) {
    unset($_SESSION['recovery_lookup'], $_SESSION['recovery_phone_attempts']);
    if (function_exists('save_stateless_session')) {
        save_stateless_session();
    }
}

http_response_code(410);
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Robots-Tag: noindex, nofollow, noarchive');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recuperación Deshabilitada - Sistema Escolar</title>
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

        <div class="recovery-card text-center">
            <div class="mb-3 text-warning" style="font-size: 2.5rem;">
                <i class="bi bi-shield-lock-fill"></i>
            </div>
            <h2 class="h4 fw-bold text-dark mb-2">Recuperación automática deshabilitada</h2>
            <p class="text-muted small mb-4">
                Por políticas de seguridad del sistema, el restablecimiento automático de contraseña no se encuentra habilitado.
                Comunícate directamente con la <strong>Dirección / Administración</strong> para solicitar el cambio de tu clave de acceso.
            </p>
            <a href="<?= htmlspecialchars($publicPath) ?>login.php" class="btn btn-primary btn-submit w-100">
                <i class="bi bi-arrow-left me-1"></i> Volver a Iniciar Sesión
            </a>
        </div>
    </main>
</body>
</html>
