<?php
// GET: current summary settings and defaults. POST {model, prompts:{paper, newsletter}}: save.
// Empty fields mean "use the default".
require __DIR__ . '/_bootstrap.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $error = settings_save(read_json_body());
    if ($error !== null) {
        fail($error, 422);
    }
}

json_out([
    'settings' => settings_get(),
    'defaults' => settings_defaults(),
    'outputFormat' => SUMMARY_OUTPUT_FORMAT,
]);
