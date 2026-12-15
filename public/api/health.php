<?php
// GET: server readiness (no login, no secrets). Used by the deploy smoke test.
require __DIR__ . '/_bootstrap.php';

$writable = false;
try {
    ensure_dir(DATA_DIR);
    store_write('health', ['checkedAt' => time()]);
    $writable = true;
} catch (Throwable $e) {
}

json_out([
    'ok' => true,
    'php' => PHP_VERSION,
    'extensions' => [
        'curl' => function_exists('curl_init'),
        'simplexml' => function_exists('simplexml_load_string'),
        'mbstring' => function_exists('mb_substr'),
    ],
    'dataWritable' => $writable,
    'configured' => [
        'password' => (bool) cfg('app_password_hash'),
        'openai' => (bool) cfg('openai_api_key'),
        'gemini' => (bool) cfg('gemini_api_key'),
        'ingest' => (bool) cfg('ingest_token'),
    ],
]);
