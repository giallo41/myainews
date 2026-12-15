<?php
// Writes public/api/config.php from environment variables (used by the deploy workflow).
// Usage: APP_PASSWORD=... OPENAI_API_KEY=... INGEST_TOKEN=... [OPENAI_MODEL=...] php tools/write-config.php
$config = [
    'app_password_hash' => password_hash((string) getenv('APP_PASSWORD'), PASSWORD_DEFAULT),
    'openai_api_key' => (string) getenv('OPENAI_API_KEY'),
    'openai_model' => getenv('OPENAI_MODEL') ?: 'gpt-4o-mini',
    'ingest_token' => (string) getenv('INGEST_TOKEN'),
];
$file = dirname(__DIR__) . '/public/api/config.php';
file_put_contents($file, "<?php\nreturn " . var_export($config, true) . ";\n");
echo "Wrote $file\n";
