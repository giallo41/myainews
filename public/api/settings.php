<?php
require __DIR__ . '/_bootstrap.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
        fail('JSON 요청이 필요합니다.', 415);
    }
    $input = read_json_body();
    $error = settings_save(array_intersect_key($input, ['provider'=>true,'models'=>true,'prompt'=>true]));
    if ($error !== null) {
        fail($error, 422);
    }
}

$providers = [];
$configured = llm_configured();
foreach (LLM_PROVIDERS as $id => $info) {
    $providers[$id] = ['label' => $info['label'], 'vendor' => $info['vendor'], 'configured' => $configured[$id]];
}

json_out([
    'settings' => settings_get(),
    'defaultPrompt' => DEFAULT_ARCHIVE_PROMPT,
    'defaults' => settings_defaults()['models'],
    'providers' => $providers,
]);
