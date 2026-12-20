<?php
// GET: settings, defaults and providers.
// POST {provider, models:{openai, gemini}, prompts:{paper, newsletter}, senders:[domain, ...]}: save.
// Empty model / prompt fields mean "use the default"; senders left out keep the saved list.
require __DIR__ . '/_bootstrap.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $error = settings_save(read_json_body());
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
    'defaults' => settings_defaults(),
    'providers' => $providers,
    'outputFormat' => SUMMARY_OUTPUT_FORMAT,
]);
