<?php
// GET ?provider=openai|gemini [&refresh=1]: model ids available to that provider's API key.
require __DIR__ . '/_bootstrap.php';
require_login();

$provider = (string) ($_GET['provider'] ?? 'openai');
if (!isset(LLM_PROVIDERS[$provider])) {
    fail('Unknown provider', 400);
}
try {
    json_out(['provider' => $provider, 'models' => llm_models($provider, isset($_GET['refresh']))]);
} catch (Throwable $e) {
    fail($e->getMessage(), 502);
}
