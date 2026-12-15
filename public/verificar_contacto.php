<?php
/**
 * Punto de entrada público para confirmación de correo vía enlace (?token=...)
 * o redirección al módulo autenticado de verificación de contacto.
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/verification_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';
$rawToken = trim((string) ($_GET['token'] ?? ''));

if ($rawToken === '') {
    if (isset($_SESSION['user_id'])) {
        header("Location: {$publicPath}asistente/verificar_contacto.php");
        exit;
    }
    header("Location: {$publicPath}login.php");
    exit;
}

rls_enter_auth_flow($pdo);
$resultado = confirmar_verificacion_contacto($pdo, null, 'correo', '', $rawToken);
rls_leave_auth_flow($pdo);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Confirmación de Correo - Sistema Escolar</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= htmlspecialchars($publicPath) ?>assets/css/auth.css">
</head>
<body class="recovery-page d-flex align-items-center justify-content-center py-4">
    <main class="recovery-shell">
        <header class="institution-header">
            <img class="institution-logo" src="<?= htmlspecialchars($publicPath) ?>assets/images/logo-institucion.jpg.jpg" alt="Logo I.E. Divino Maestro">
            <h1 class="institution-name">Institución Educativa &quot;Divino Maestro&quot; de Mollepampa-Cajamarca</h1>
        </header>
        <div class="recovery-card text-center">
            <?php if ($resultado['ok']): ?>
                <div class="mb-3 text-success" style="font-size: 2.6rem;"><i class="bi bi-patch-check-fill"></i></div>
                <h2 class="h4 fw-bold text-dark mb-2">¡Correo Verificado!</h2>
                <p class="text-muted small mb-4"><?= htmlspecialchars($resultado['mensaje']) ?></p>
            <?php else: ?>
                <div class="mb-3 text-danger" style="font-size: 2.6rem;"><i class="bi bi-x-circle-fill"></i></div>
                <h2 class="h4 fw-bold text-dark mb-2">No se pudo verificar</h2>
                <p class="text-muted small mb-4"><?= htmlspecialchars($resultado['error']) ?></p>
            <?php endif; ?>
            <div class="d-grid gap-2">
                <?php if (isset($_SESSION['user_id'])): ?>
                    <a href="<?= htmlspecialchars($publicPath) ?>asistente/verificar_contacto.php" class="btn btn-primary fw-semibold">Ir a mi Verificación de Contacto</a>
                <?php else: ?>
                    <a href="<?= htmlspecialchars($publicPath) ?>login.php" class="btn btn-primary fw-semibold">Ir a Iniciar Sesión</a>
                <?php endif; ?>
            </div>
        </div>
    </main>
</body>
</html>
