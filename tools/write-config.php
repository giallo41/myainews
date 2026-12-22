<?php
// Writes public/api/config.php from environment variables (used by the deploy workflow).
// Usage: APP_PASSWORD=... INGEST_TOKEN=... OPENAI_API_KEY=... GEMINI_API_KEY=... [OPENAI_MODEL=...] [GEMINI_MODEL=...] php tools/write-config.php
// At least one of OPENAI_API_KEY / GEMINI_API_KEY is needed for summaries.
$recovery = explode(':', (string) getenv('RECOVERY_VERIFIER'), 2);
$config = [
    'recovery_issued' => (int) $recovery[0],
    'recovery_digest' => $recovery[1] ?? '',
    'app_password_hash' => password_hash((string) getenv('APP_PASSWORD'), PASSWORD_DEFAULT),
    'openai_api_key' => (string) getenv('OPENAI_API_KEY'),
    'openai_model' => getenv('OPENAI_MODEL') ?: 'gpt-4o-mini',
    'gemini_api_key' => (string) getenv('GEMINI_API_KEY'),
    'gemini_model' => getenv('GEMINI_MODEL') ?: 'gemini-2.5-flash',
    'ingest_token' => (string) getenv('INGEST_TOKEN'),
];
$file = dirname(__DIR__) . '/public/api/config.php';
file_put_contents($file, "<?php\nreturn " . var_export($config, true) . ";\n");
echo "Wrote $file\n";
