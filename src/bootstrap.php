<?php
/**
 * Shared bootstrap: config, session, autoload, small helpers.
 * Every entry point (index.php, api/*.php, pages/*.php) includes this file.
 */
declare(strict_types=1);

mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Almaty');

$configFile = dirname(__DIR__) . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('config.php is missing. Copy config.example.php to config.php and fill it in.');
}
$GLOBALS['APP_CONFIG'] = require $configFile;

$DEBUG = (bool)($GLOBALS['APP_CONFIG']['debug'] ?? false);

// The hosting disables file_get_contents(). Provide a safe local replacement:
// JSON rule files are read via include + output buffering, and the raw request
// body via the php://input stream. Everything else returns false.
if (!function_exists('file_get_contents')) {
    function file_get_contents($filename, $use_include_path = false, $context = null, $offset = 0, $length = null)
    {
        $filename = (string)$filename;
        if ($filename === 'php://input') {
            if (!function_exists('fopen') || !function_exists('stream_get_contents')) {
                return false;
            }
            $handle = @fopen('php://input', 'rb');
            if ($handle === false) {
                return false;
            }
            $data = stream_get_contents($handle);
            fclose($handle);
            return $data === false ? false : $data;
        }
        if (!preg_match('/\.json$/i', $filename) || !is_file($filename)) {
            return false;
        }
        ob_start();
        include $filename;
        $data = (string)ob_get_clean();
        if ($offset > 0) {
            $data = substr($data, $offset);
        }
        if ($length !== null) {
            $data = substr($data, 0, $length);
        }
        return $data;
    }
}

// The hosting disables ini_set(), so display_errors cannot be changed at runtime.
// Outside debug mode report nothing, so the server never prints errors (paths,
// stack traces) to the browser.
error_reporting($DEBUG ? E_ALL : 0);
if (function_exists('ini_set')) {
    ini_set('display_errors', $DEBUG ? '1' : '0');
    ini_set('log_errors', '1');
}
if (!$DEBUG) {
    // Uncaught exceptions: generic message for the user, details only in the server log.
    set_exception_handler(static function (Throwable $e): void {
        if (function_exists('error_log')) {
            error_log('Uncaught ' . get_class($e) . ': ' . $e->getMessage()
                . ' in ' . $e->getFile() . ':' . $e->getLine());
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
        }
        echo 'Внутренняя ошибка сервера. Проверьте настройки или журнал ошибок хостинга.';
    });
}
ob_start(); // keeps PHP warnings from corrupting JSON responses

/**
 * Read a config value with dot notation: cfg('db.host').
 */
function cfg(string $key, $default = null)
{
    $value = $GLOBALS['APP_CONFIG'];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

/** Escape for HTML output. */
function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build a URL relative to the app root, so the app works in a subfolder (/bovi/).
 * Works from any depth because it compares the current script folder with the app root.
 */
function url(string $path = ''): string
{
    static $prefix = null;
    if ($prefix === null) {
        $root = str_replace('\\', '/', (string)realpath(dirname(__DIR__)));
        $scriptDir = str_replace('\\', '/', (string)realpath(dirname($_SERVER['SCRIPT_FILENAME'] ?? '')));
        $rel = trim(substr($scriptDir, strlen($root)), '/');
        $prefix = $rel === '' ? '' : str_repeat('../', count(explode('/', $rel)));
    }
    return $prefix . ltrim($path, '/');
}

function redirect(string $path): void
{
    header('Location: ' . url($path));
    exit;
}

/** Path of the app root on the web server, for example "/bovi". */
function app_base_path(): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
    $dir = rtrim(dirname($script), '/');
    // pages/ and api/ live one level below the app root.
    if (preg_match('#/(pages|api)$#', $dir)) {
        $dir = rtrim(dirname($dir), '/');
    }
    return $dir === '' ? '' : $dir;
}

/** Absolute URL (needed for QR codes that are scanned from a phone). */
function absolute_url(string $path = ''): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    return $scheme . '://' . $host . app_base_path() . '/' . ltrim($path, '/');
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Send a JSON response and stop. */
function json_out(array $payload, int $code = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_ok($data = null): void
{
    json_out(['ok' => true, 'data' => $data]);
}

function json_err(string $message, int $code = 400, array $extra = []): void
{
    json_out(['ok' => false, 'error' => $message] + $extra, $code);
}

/** Read a JSON request body. */
function json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_verify(?string $token): bool
{
    return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

/** Verify CSRF for a state-changing JSON request (header or body field). */
function csrf_guard(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf'] ?? null);
    if (!csrf_verify($token)) {
        json_err('CSRF token is invalid. Reload the page.', 419);
    }
}

function role_label(?string $role): string
{
    $map = [
        'admin' => 'Администратор',
        'zootech' => 'Зоотехник',
        'vet' => 'Ветврач',
        'operator' => 'Оператор',
        'manager' => 'Руководитель',
    ];
    return $map[$role ?? ''] ?? (string)$role;
}

/**
 * Display name of a role code: the roles table first (covers custom roles
 * created in pages/roles.php), then the built-in labels above. The name list
 * is loaded once per farm per request.
 */
function role_display(?string $code, ?int $farmId = null): string
{
    static $names = [];
    if ($code === null || $code === '') {
        return '';
    }
    $farmId = $farmId ?? (int)cfg('farm_id', 1);
    if (!isset($names[$farmId])) {
        $names[$farmId] = [];
        foreach (Db::all('SELECT code, name FROM roles WHERE farm_id = ?', [$farmId]) as $row) {
            $names[$farmId][(string)$row['code']] = (string)$row['name'];
        }
    }
    return $names[$farmId][$code] ?? role_label($code);
}

function status_label(?string $status): string
{
    $map = [
        'in_herd' => 'В стаде',
        'sold' => 'Продан / выбыл',
        'culled' => 'Выбракован',
        'died' => 'Погиб',
        'other' => 'Другое',
    ];
    return $map[$status ?? ''] ?? (string)$status;
}

function kind_label(?string $kind): string
{
    $map = [
        'calf' => 'Телята',
        'bull' => 'Бычки',
        'heifer' => 'Ремонтные тёлки',
        'pregnant_heifer' => 'Нетели',
        'dry' => 'Сухостойные',
        'dairy' => 'Дойные',
        'hospital' => 'Госпиталь',
        'other' => 'Прочие',
    ];
    return $map[$kind ?? ''] ?? 'Прочие';
}

function match_label(?string $quality): string
{
    $map = [
        'exact' => 'по номеру',
        'by_name' => 'по кличке',
        'ambiguous' => 'неоднозначно',
        'unmatched' => 'не найдено',
    ];
    return $map[$quality ?? ''] ?? (string)$quality;
}

function fmt_date(?string $date): string
{
    if ($date === null || $date === '' || $date === '0000-00-00') {
        return '—';
    }
    $ts = strtotime($date);
    return $ts === false ? (string)$date : date('d.m.Y', $ts);
}

function fmt_num($value, int $decimals = 0): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    return number_format((float)$value, $decimals, ',', ' ');
}

/** Shortcut for templates: full page with header/footer. */
function render(string $template, array $vars = []): void
{
    extract($vars, EXTR_SKIP);
    require dirname(__DIR__) . '/pages/_layout_top.php';
    require dirname(__DIR__) . '/pages/' . $template . '.php';
    require dirname(__DIR__) . '/pages/_layout_bottom.php';
}
