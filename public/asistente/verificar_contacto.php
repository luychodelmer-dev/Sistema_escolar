<?php
require_once __DIR__ . '/../../app/bootstrap.php';
require_once __DIR__ . '/../../app/auth.php';
require_once __DIR__ . '/../../app/header.php';
require_once __DIR__ . '/../../app/services/verification_service.php';

require_auth(['asistente', 'director', 'hiperadmin', 'administrador']);

$usuarioId = (int) ($_SESSION['user_id'] ?? 0);
$csrfToken = $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
$mensaje = (string) ($_SESSION['flash_google_success'] ?? '');
$error = (string) ($_SESSION['flash_google_error'] ?? '');
unset($_SESSION['flash_google_success'], $_SESSION['flash_google_error']);
if ($mensaje !== '' || $error !== '') {
    save_stateless_session();
}

$usuario = obtener_estado_verificacion_usuario($pdo, $usuarioId);
if (!$usuario) {
    http_response_code(404);
    exit('Usuario no encontrado.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submitted = (string) ($_POST['csrf_token'] ?? '');
    $action = (string) ($_POST['action'] ?? '');

    if (!hash_equals($csrfToken, $submitted)) {
        $error = 'Sesión de formulario inválida o expirada. Recarga la página e inténtalo nuevamente.';
    } else {
        try {
            if ($action === 'actualizar_correo') {
                $nuevoCorreo = trim((string) ($_POST['correo'] ?? ''));
                if (!is_routable_email($nuevoCorreo)) {
                    throw new RuntimeException('Debes ingresar un correo electrónico institucional o personal real y activo.');
                }
                $dup = $pdo->prepare('SELECT 1 FROM usuario WHERE LOWER(TRIM(correo)) = LOWER(:correo) AND id <> :id');
                $dup->execute(['correo' => $nuevoCorreo, 'id' => $usuarioId]);
                if ($dup->fetchColumn()) {
                    throw new RuntimeException('Ese correo electrónico ya está registrado en otra cuenta.');
                }
                $cambio = strtolower(trim((string) $usuario['correo'])) !== strtolower($nuevoCorreo);
                if ($cambio) {
                    $pdo->prepare('UPDATE usuario SET correo = :correo, correo_verificado = FALSE, correo_verificado_en = NULL, google_sub = NULL, google_email = NULL, google_vinculado_en = NULL, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id')
                        ->execute(['correo' => $nuevoCorreo, 'id' => $usuarioId]);
                    $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE usuario_id = :id AND tipo = 'correo' AND estado = 'pendiente'")
                        ->execute(['id' => $usuarioId]);
                    registrar_auditoria('actualizar_correo_propio', "Actualizó su correo a {$nuevoCorreo} (pendiente de verificación).", $usuarioId);
                    $mensaje = 'Correo actualizado. Ahora solicita el código de verificación o vincula con Google para confirmarlo.';
                } else {
                    $mensaje = 'Tu correo se mantiene sin cambios.';
                }
            } elseif ($action === 'desvincular_google') {
                $pdo->prepare('UPDATE usuario SET google_sub = NULL, google_email = NULL, google_vinculado_en = NULL, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id')
                    ->execute(['id' => $usuarioId]);
                registrar_auditoria('desvincular_google', 'Desvinculó su cuenta Google del perfil.', $usuarioId);
                $mensaje = 'Cuenta de Google desvinculada correctamente.';
            } elseif ($action === 'actualizar_telefono') {
                $nuevoTel = normalize_phone_number((string) ($_POST['telefono'] ?? ''));
                if (!is_valid_phone_number($nuevoTel)) {
                    throw new RuntimeException('Ingresa un número de celular válido de 9 dígitos (ej. 987654321).');
                }
                $dup = $pdo->prepare('SELECT 1 FROM usuario WHERE telefono = :tel AND id <> :id');
                $dup->execute(['tel' => $nuevoTel, 'id' => $usuarioId]);
                if ($dup->fetchColumn()) {
                    throw new RuntimeException('Ese número de teléfono ya está vinculado a otra cuenta.');
                }
                $cambio = normalize_phone_number((string) ($usuario['telefono'] ?? '')) !== $nuevoTel;
                if ($cambio) {
                    $pdo->prepare('UPDATE usuario SET telefono = :tel, telefono_verificado = FALSE, telefono_verificado_en = NULL, actualizado_en = CURRENT_TIMESTAMP WHERE id = :id')
                        ->execute(['tel' => $nuevoTel, 'id' => $usuarioId]);
                    $pdo->prepare("UPDATE verificacion_contacto SET estado = 'cancelado' WHERE usuario_id = :id AND tipo = 'telefono' AND estado = 'pendiente'")
                        ->execute(['id' => $usuarioId]);
                    registrar_auditoria('actualizar_telefono_propio', "Actualizó su teléfono a {$nuevoTel} (pendiente de verificación).", $usuarioId);
                    $mensaje = 'Número de celular guardado. Ahora verifica el número con un código de 6 dígitos.';
                } else {
                    $mensaje = 'Tu número de celular se mantiene sin cambios.';
                }
            } elseif ($action === 'enviar_correo') {
                $res = solicitar_verificacion_contacto($pdo, $usuario, 'correo');
                if ($res['ok']) {
                    $mensaje = $res['mensaje'];
                } else {
                    $error = $res['error'];
                }
            } elseif ($action === 'enviar_telefono') {
                $res = solicitar_verificacion_contacto($pdo, $usuario, 'telefono');
                if ($res['ok']) {
                    $mensaje = $res['mensaje'];
                } else {
                    $error = $res['error'];
                }
            } elseif ($action === 'confirmar_correo') {
                $res = confirmar_verificacion_contacto($pdo, $usuarioId, 'correo', (string) ($_POST['codigo'] ?? ''));
                if ($res['ok']) {
                    $mensaje = $res['mensaje'];
                } else {
                    $error = $res['error'];
                }
            } elseif ($action === 'confirmar_telefono') {
                $res = confirmar_verificacion_contacto($pdo, $usuarioId, 'telefono', (string) ($_POST['codigo'] ?? ''));
                if ($res['ok']) {
                    $mensaje = $res['mensaje'];
                } else {
                    $error = $res['error'];
                }
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
    $usuario = obtener_estado_verificacion_usuario($pdo, $usuarioId) ?? $usuario;
}

$pendienteCorreo = $pdo->prepare("SELECT codigo, expira_en, canal FROM verificacion_contacto WHERE usuario_id = :uid AND tipo = 'correo' AND estado = 'pendiente' AND expira_en > CURRENT_TIMESTAMP ORDER BY id DESC LIMIT 1");
$pendienteCorreo->execute(['uid' => $usuarioId]);
$verifCorreoActiva = $pendienteCorreo->fetch();

$pendienteTel = $pdo->prepare("SELECT codigo, expira_en, canal FROM verificacion_contacto WHERE usuario_id = :uid AND tipo = 'telefono' AND estado = 'pendiente' AND expira_en > CURRENT_TIMESTAMP ORDER BY id DESC LIMIT 1");
$pendienteTel->execute(['uid' => $usuarioId]);
$verifTelActiva = $pendienteTel->fetch();

$emailReady = is_email_service_configured();
$smsReady = is_sms_service_configured();
$googleReady = is_google_oauth_configured();
$esDirectivo = in_array(strtolower((string) ($usuario['rol'] ?? '')), ['director', 'hiperadmin', 'administrador'], true);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Verificar Correo y Teléfono - Sistema Escolar</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="../assets/css/app.css">
    <link rel="stylesheet" href="../assets/css/verificar_contacto.css">
</head>
<body>
<?php render_app_header(panel_home_path(), 'logout.php', 'verificar_contacto'); ?>
<main class="container py-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb mb-1 small">
                    <li class="breadcrumb-item"><a href="<?= htmlspecialchars(panel_home_path()) ?>" class="text-decoration-none text-muted"><i class="bi bi-house-door"></i> Inicio</a></li>
                    <li class="breadcrumb-item active text-primary fw-semibold" aria-current="page">Verificar Contacto</li>
                </ol>
            </nav>
            <h1 class="h3 fw-bold mb-1 text-dark d-flex align-items-center gap-2">
                <i class="bi bi-shield-check text-primary"></i> Verificación de Correo y Teléfono
            </h1>
            <p class="text-muted mb-0 small">Confirma tu correo institucional real y tu número celular para habilitar la recuperación segura de tu cuenta.</p>
        </div>
        <a href="<?= htmlspecialchars(panel_home_path()) ?>" class="btn btn-outline-secondary d-inline-flex align-items-center gap-2 px-3 py-2" style="border-radius: 10px;">
            <i class="bi bi-arrow-left"></i> Volver al panel
        </a>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-success d-flex align-items-center gap-2 mb-3 shadow-sm border-0">
            <i class="bi bi-check-circle-fill fs-5"></i>
            <div><?= htmlspecialchars($mensaje) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger d-flex align-items-center gap-2 mb-3 shadow-sm border-0" role="alert">
            <i class="bi bi-exclamation-triangle-fill fs-5"></i>
            <div><?= htmlspecialchars($error) ?></div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Tarjeta Verificación de Correo -->
        <div class="col-lg-6">
            <section class="verify-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-3 pb-3 border-bottom">
                    <div class="d-flex align-items-center gap-2">
                        <span class="verify-icon bg-primary-subtle text-primary"><i class="bi bi-envelope-check-fill"></i></span>
                        <div>
                            <h2 class="h5 fw-bold mb-0 text-dark">Correo Electrónico Real</h2>
                            <small class="text-muted">Condición fija para cuentas del sistema</small>
                        </div>
                    </div>
                    <?php if ($usuario['correo_verificado']): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            <i class="bi bi-patch-check-fill me-1"></i> Verificado
                        </span>
                    <?php else: ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                            <i class="bi bi-hourglass-split me-1"></i> Pendiente
                        </span>
                    <?php endif; ?>
                </div>

                <form method="POST" class="row g-2 mb-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="actualizar_correo">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="correo_contacto">Correo asignado</label>
                        <div class="input-group">
                            <input type="email" class="form-control font-monospace" id="correo_contacto" name="correo" value="<?= htmlspecialchars($usuario['correo'] ?? '') ?>" required maxlength="150">
                            <button type="submit" class="btn btn-outline-secondary">Guardar cambio</button>
                        </div>
                    </div>
                </form>

                <?php if ($usuario['correo_verificado']): ?>
                    <div class="alert alert-success bg-success-subtle text-success border-0 small mb-0">
                        <i class="bi bi-check2-all me-1"></i>
                        Correo verificado<?= !empty($usuario['correo_verificado_en']) ? ' el ' . htmlspecialchars(date('d/m/Y H:i', strtotime($usuario['correo_verificado_en']))) : '' ?>.
                    </div>
                <?php else: ?>
                    <form method="POST" class="mb-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="enviar_correo">
                        <button type="submit" class="btn btn-primary w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-2" <?= $emailReady ? '' : 'disabled' ?>>
                            <i class="bi bi-send-fill"></i> Enviar código de verificación a mi correo
                        </button>
                        <?php if (!$emailReady): ?>
                            <div class="form-text text-danger small mt-1">
                                Falta configurar <code>RESEND_API_KEY</code> o <code>BREVO_API_KEY</code> en el servidor para enviar correos.
                            </div>
                        <?php endif; ?>
                    </form>

                    <?php if ($verifCorreoActiva): ?>
                        <form method="POST" class="p-3 bg-light rounded-3 border">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="confirmar_correo">
                            <label class="form-label small fw-bold text-dark" for="codigo_correo">Ingresa el código de 6 dígitos enviado a tu correo</label>
                            <div class="input-group">
                                <input type="text" class="form-control font-monospace text-center fw-bold" id="codigo_correo" name="codigo" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="000000" required>
                                <button type="submit" class="btn btn-success fw-semibold px-3">Confirmar</button>
                            </div>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="mt-3 pt-3 border-top">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                        <span class="small fw-bold text-dark"><i class="bi bi-google text-danger me-1"></i> Vinculación con API de Google</span>
                        <?php if (!empty($usuario['google_sub'])): ?>
                            <span class="badge bg-success-subtle text-success border border-success-subtle">
                                <i class="bi bi-check-circle-fill me-1"></i> Vinculado
                            </span>
                        <?php else: ?>
                            <span class="badge bg-light text-secondary border">No vinculado</span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($usuario['google_sub'])): ?>
                        <div class="p-2 px-3 bg-light rounded-3 border small d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <div class="fw-semibold text-dark font-monospace"><?= htmlspecialchars((string) ($usuario['google_email'] ?: $usuario['correo'])) ?></div>
                                <div class="text-muted" style="font-size: 0.75rem;">Permite recuperar tu contraseña verificando identidad con Google.</div>
                            </div>
                            <form method="POST" class="m-0" onsubmit="return confirm('¿Desvincular tu cuenta de Google?');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="desvincular_google">
                                <button type="submit" class="btn btn-sm btn-outline-danger">Desvincular</button>
                            </form>
                        </div>
                    <?php elseif ($googleReady): ?>
                        <div class="d-grid gap-2">
                            <a href="../google_oauth.php?modo=vincular" class="btn btn-outline-dark fw-semibold d-inline-flex align-items-center justify-content-center gap-2" style="border-radius: 9px;">
                                <i class="bi bi-google text-danger"></i> Vincular y Verificar con Google
                            </a>
                            <a href="../google_oauth.php?modo=vincular&amp;sync_email=1" class="btn btn-sm btn-light border text-secondary">
                                Usar otra cuenta Google y actualizar mi correo principal
                            </a>
                        </div>
                    <?php else: ?>
                        <div class="text-muted small">
                            Configura <code>GOOGLE_CLIENT_ID</code> y <code>GOOGLE_CLIENT_SECRET</code> en el servidor para habilitar la vinculación directa con Google.
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>

        <!-- Tarjeta Verificación de Teléfono -->
        <div class="col-lg-6">
            <section class="verify-card p-4 h-100">
                <div class="d-flex justify-content-between align-items-start gap-2 mb-3 pb-3 border-bottom">
                    <div class="d-flex align-items-center gap-2">
                        <span class="verify-icon bg-info-subtle text-info-emphasis"><i class="bi bi-phone-fill"></i></span>
                        <div>
                            <h2 class="h5 fw-bold mb-0 text-dark">Número de Celular Vinculado</h2>
                            <small class="text-muted">Permite encontrar y recuperar tu cuenta</small>
                        </div>
                    </div>
                    <?php if ($usuario['telefono_verificado']): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            <i class="bi bi-patch-check-fill me-1"></i> Verificado
                        </span>
                    <?php else: ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                            <i class="bi bi-hourglass-split me-1"></i> Pendiente
                        </span>
                    <?php endif; ?>
                </div>

                <form method="POST" class="row g-2 mb-3">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                    <input type="hidden" name="action" value="actualizar_telefono">
                    <div class="col-12">
                        <label class="form-label small fw-semibold" for="telefono_contacto">Celular vinculado (9 dígitos)</label>
                        <div class="input-group">
                            <input type="tel" class="form-control font-monospace" id="telefono_contacto" name="telefono" value="<?= htmlspecialchars($usuario['telefono'] ?? '') ?>" required maxlength="15" inputmode="numeric" placeholder="987654321">
                            <button type="submit" class="btn btn-outline-secondary">Guardar número</button>
                        </div>
                    </div>
                </form>

                <?php if ($usuario['telefono_verificado']): ?>
                    <div class="alert alert-success bg-success-subtle text-success border-0 small mb-0">
                        <i class="bi bi-check2-all me-1"></i>
                        Teléfono verificado<?= !empty($usuario['telefono_verificado_en']) ? ' el ' . htmlspecialchars(date('d/m/Y H:i', strtotime($usuario['telefono_verificado_en']))) : '' ?>.
                    </div>
                <?php elseif (empty($usuario['telefono'])): ?>
                    <div class="alert alert-light border small text-muted mb-0">
                        Primero guarda tu número de celular de 9 dígitos para poder verificarlo.
                    </div>
                <?php else: ?>
                    <form method="POST" class="mb-3">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="enviar_telefono">
                        <button type="submit" class="btn btn-primary w-100 fw-semibold d-inline-flex align-items-center justify-content-center gap-2">
                            <i class="bi bi-chat-dots-fill"></i>
                            <?= $smsReady ? 'Enviar código OTP por SMS / WhatsApp' : 'Generar código de verificación telefónica' ?>
                        </button>
                        <?php if (!$smsReady): ?>
                            <div class="form-text small mt-1">
                                <?= $esDirectivo
                                    ? 'Sin proveedor SMS configurado (Twilio/WhatsApp), puedes confirmar el código generado en el panel de Permisos o configurar Twilio/WhatsApp.'
                                    : 'Sin pasarela SMS automática, Dirección recibirá el código en Permisos para enviártelo por WhatsApp y confirmarlo aquí.' ?>
                            </div>
                        <?php endif; ?>
                    </form>

                    <?php if ($verifTelActiva): ?>
                        <form method="POST" class="p-3 bg-light rounded-3 border">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="confirmar_telefono">
                            <label class="form-label small fw-bold text-dark" for="codigo_telefono">Ingresa el código de 6 dígitos recibido</label>
                            <div class="input-group">
                                <input type="text" class="form-control font-monospace text-center fw-bold" id="codigo_telefono" name="codigo" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" placeholder="000000" required>
                                <button type="submit" class="btn btn-success fw-semibold px-3">Confirmar</button>
                            </div>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </div>
    </div>
</main>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
