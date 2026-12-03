<?php
/**
 * Inicio de flujo OAuth 2.0 con Google para:
 * - modo=vincular  : Vincular y verificar el correo del usuario autenticado
 * - modo=recuperar : Verificar identidad real con Google al recuperar contraseña
 */
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/services/google_oauth_service.php';

$publicPath = defined('PUBLIC_PATH') ? PUBLIC_PATH : '';
$modo = (string) ($_GET['modo'] ?? 'vincular');
if (!in_array($modo, ['vincular', 'recuperar'], true)) {
    $modo = 'vincular';
}

$fallbackUrl = $modo === 'vincular'
    ? "{$publicPath}asistente/verificar_contacto.php"
    : "{$publicPath}recuperar_password.php";

if (!is_google_oauth_configured()) {
    $_SESSION['flash_google_error'] = 'La API de Google OAuth 2.0 aún no está configurada en el servidor (GOOGLE_CLIENT_ID y GOOGLE_CLIENT_SECRET).';
    save_stateless_session();
    header("Location: {$fallbackUrl}");
    exit;
}

$targetUid = 0;
$loginHint = '';

if ($modo === 'vincular') {
    if (empty($_SESSION['user_id'])) {
        header("Location: {$publicPath}login.php");
        exit;
    }
    $targetUid = (int) $_SESSION['user_id'];
    $st = $pdo->prepare('SELECT correo FROM usuario WHERE id = :id LIMIT 1');
    $st->execute(['id' => $targetUid]);
    $loginHint = (string) ($st->fetchColumn() ?: '');
} else {
    $lookup = $_SESSION['recovery_lookup'] ?? null;
    if (is_array($lookup) && (int) ($lookup['expires'] ?? 0) > time()) {
        $targetUid = (int) ($lookup['uid'] ?? 0);
        if ($targetUid > 0) {
            $st = $pdo->prepare('SELECT correo, google_email FROM usuario WHERE id = :id LIMIT 1');
            $st->execute(['id' => $targetUid]);
            $row = $st->fetch();
            if ($row) {
                $loginHint = (string) ($row['google_email'] ?: $row['correo'] ?: '');
            }
        }
    }
}

$state = bin2hex(random_bytes(24));
$pkce = google_oauth_generar_pkce();

$_SESSION['google_oauth'] = [
    'state'      => $state,
    'verifier'   => $pkce['verifier'],
    'modo'       => $modo,
    'uid'        => $targetUid,
    'sync_email' => !empty($_GET['sync_email']),
    'expires'    => time() + 600,
];
save_stateless_session();

$authUrl = google_oauth_build_auth_url($state, $pkce['challenge'], $loginHint);
header('Location: ' . $authUrl);
exit;
