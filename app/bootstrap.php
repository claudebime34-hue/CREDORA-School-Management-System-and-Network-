<?php
/**
 * CREDORA bootstrap — loads configuration, session, database and core services.
 */
declare(strict_types=1);

define('EDV_ROOT', dirname(__DIR__));
define('EDV_VERSION', '2.8.0');

$cfgFile = EDV_ROOT . '/config/config.php';
if (!is_file($cfgFile)) {
    if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_NAME'] ?? '') !== 'install.php') {
        header('Location: install.php');
        exit;
    }
    $cfgFile = EDV_ROOT . '/config/config.sample.php';
}
$GLOBALS['EDV_CONFIG'] = require $cfgFile;

function config(string $key, $default = null)
{
    $val = $GLOBALS['EDV_CONFIG'];
    foreach (explode('.', $key) as $k) {
        if (!is_array($val) || !array_key_exists($k, $val)) return $default;
        $val = $val[$k];
    }
    return $val;
}

date_default_timezone_set(config('timezone', 'Africa/Douala'));

if (PHP_SAPI !== 'cli') {
    // Behind a reverse proxy / Cloudflare the HTTPS flag arrives as a header; trust it only when configured
    if (config('trust_proxy') && strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') $_SERVER['HTTPS'] = 'on';
    if (config('security_https')) {
        if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
            header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
            exit;
        }
        header('Strict-Transport-Security: max-age=31536000');
    }
}

if (config('env') === 'production') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
    ini_set('error_log', EDV_ROOT . '/storage/logs/php-error.log');
    // Any uncaught error: record it for the team, show the visitor a calm page instead of a blank one
    set_exception_handler(function (Throwable $e) {
        $ref = strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
        @file_put_contents(EDV_ROOT . '/storage/logs/error.log', '[' . date('Y-m-d H:i:s') . "] #$ref " . ($_SERVER['REQUEST_URI'] ?? 'cli') . ' ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND | LOCK_EX);
        if (PHP_SAPI === 'cli') { fwrite(STDERR, "Error #$ref: " . $e->getMessage() . "\n"); exit(1); }
        if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>CREDORA</title><div style="font-family:system-ui,sans-serif;max-width:480px;margin:15vh auto;padding:24px;text-align:center"><h1 style="font-size:22px">Something went wrong · Une erreur est survenue</h1><p style="color:#555">Please try again in a moment. If it keeps happening, tell the school administration and quote this reference: <b>' . $ref . '</b></p><p><a href="./index.php">Home · Accueil</a></p></div>';
    });
} else {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
}

foreach (['db', 'helpers', 'i18n', 'audit', 'auth', 'rbac', 'notify', 'view', 'crud', 'upload', 'jwt', 'ai', 'payments', 'solver', 'plans', 'docs', 'demo', 'setup', 'theme', 'mobile', 'connect_ui', 'cv_render', 'alerts', 'totp', 'jobs', 'schoollife', 'feeplans', 'xlsx', 'ttimport'] as $f) {
    require_once EDV_ROOT . '/app/core/' . $f . '.php';
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_name('EDVSESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    // Idle timeout
    $idle = (int) config('security.session_idle_minutes', 120) * 60;
    if (isset($_SESSION['_last']) && time() - $_SESSION['_last'] > $idle) {
        session_unset();
        session_regenerate_id(true);
    }
    $_SESSION['_last'] = time();
    // Security headers
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
    header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
}

i18n_boot();
if (PHP_SAPI !== 'cli') demo_boot();
if (PHP_SAPI !== 'cli' && (!empty($_COOKIE['EDVREM_C']) || !empty($_COOKIE['EDVREM_S']))) remember_boot();
if (PHP_SAPI !== 'cli') {
    push_link_device();                                // Android apps: link this phone's push token to the signed-in user
    register_shutdown_function('alerts_dispatch_async'); // deliver queued SMS/WhatsApp/push in the background
}
