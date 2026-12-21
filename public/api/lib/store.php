<?php
declare(strict_types=1);

/*
 * JSON file storage under public/data/.
 * The web root is the FTP home folder on this host, so data files live inside it.
 * Every file is saved as .php starting with an exit guard: requesting one over HTTP
 * runs the guard and returns 404 instead of the JSON, even if .htaccess is ignored.
 */

const STORE_GUARD = '<?php http_response_code(404); exit; ?>';

function ensure_dir(string $dir): void
{
    if (is_dir($dir)) {
        return;
    }
    if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new RuntimeException("Cannot create directory: $dir");
    }
    // Block directory listings even where .htaccess isn't honoured.
    @file_put_contents($dir . '/index.html', '');
}

function store_path(string $name): string
{
    if (!preg_match('#^[a-z0-9_-]+(/[a-zA-Z0-9_.-]+)*$#', $name) || strpos($name, '..') !== false) {
        throw new InvalidArgumentException("Bad store name: $name");
    }
    return DATA_DIR . '/' . $name . '.php';
}

function store_read(string $name, $default = null)
{
    $file = store_path($name);
    if (!is_file($file)) {
        return $default;
    }
    $raw = (string) file_get_contents($file);
    $newline = strpos($raw, "\n");
    $data = json_decode($newline === false ? '' : substr($raw, $newline + 1), true);
    return $data === null ? $default : $data;
}

function store_write(string $name, $data): void
{
    $file = store_path($name);
    ensure_dir(dirname($file));
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmp, STORE_GUARD . "\n" . $json) === false || !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException("Cannot write $name");
    }
}

/** Read-modify-write under an exclusive lock. $fn receives the current value and returns the new one. */
function store_update(string $name, callable $fn, $default = [])
{
    ensure_dir(DATA_DIR . '/locks');
    $lock = fopen(DATA_DIR . '/locks/' . md5($name) . '.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException("Cannot open lock for $name");
    }
    flock($lock, LOCK_EX);
    try {
        $value = $fn(store_read($name, $default));
        store_write($name, $value);
        return $value;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function store_exists(string $name): bool
{
    return is_file(store_path($name));
}
