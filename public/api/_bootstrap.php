<?php
// Shared setup for every API endpoint. Requires PHP 8.2+.
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('DATA_DIR', APP_ROOT . '/data');
define('APP_TZ', 'Asia/Seoul');

date_default_timezone_set(APP_TZ);

require_once __DIR__ . '/lib/http.php';
require_once __DIR__ . '/lib/store.php';
require_once __DIR__ . '/lib/settings.php';
require_once __DIR__ . '/lib/openai.php';
require_once __DIR__ . '/lib/gemini.php';
require_once __DIR__ . '/lib/llm.php';

/** Server config: api/config.php (written by the deploy workflow, never committed). */
function app_config(): array
{
    static $config = null;
    if ($config === null) {
        $file = __DIR__ . '/config.php';
        $config = is_file($file) ? (array) require $file : [];
    }
    return $config;
}

function cfg(string $key, $default = null)
{
    $config = app_config();
    return (isset($config[$key]) && $config[$key] !== '') ? $config[$key] : $default;
}

function json_out($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fail(string $message, int $status = 400): void
{
    json_out(['error' => $message], $status);
}

function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        fail('Method not allowed', 405);
    }
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($data)) {
        fail('JSON body required');
    }
    return $data;
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function is_local_request(): bool
{
    $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

/**
 * HTTPS only (local test servers excepted): GET requests are redirected, anything else is
 * refused so passwords and tokens never travel over plain HTTP. HTTPS responses carry HSTS,
 * so browsers switch to https:// by themselves after the first visit.
 */
function enforce_https(): void
{
    if (PHP_SAPI === 'cli' || is_local_request()) {
        return;
    }
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
        return;
    }
    $host = (string) preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
    $target = 'https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        header('Location: ' . $target, true, 301);
        exit;
    }
    fail('HTTPS로 접속해 주세요: ' . $target, 403);
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $lifetime = 60 * 60 * 24 * 30;
    // Own session folder so the shared host's garbage collector doesn't log us out early.
    $dir = DATA_DIR . '/sessions';
    ensure_dir($dir);
    session_save_path($dir);
    ini_set('session.gc_maxlifetime', (string) $lifetime);
    session_name('myainews');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function initial_credentials(): array
{
    // The deployment password is only used until the owner sets a password.
    return ['hash'=>cfg('app_password_hash'), 'version'=>'initial'];
}

function login_credentials(): array
{
    if (!store_exists('login-password')) return initial_credentials();
    $stored = store_read('login-password');
    if (empty($stored['hash']) || empty($stored['version'])) {
        fail('로그인 설정을 읽지 못했습니다.', 503);
    }
    return $stored;
}

function is_logged_in(): bool
{
    start_session();
    return !empty($_SESSION['auth']) && ($_SESSION['version'] ?? 'initial') === login_credentials()['version'];
}

function require_login(): void
{
    if (!is_logged_in()) {
        fail('로그인이 필요합니다.', 401);
    }
    session_write_close(); // don't hold the session lock during slow calls (arXiv, OpenAI)
}

enforce_https();
