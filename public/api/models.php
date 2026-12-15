<?php
// GET [?refresh=1]: chat model ids available to the server's OpenAI API key.
require __DIR__ . '/_bootstrap.php';
require_login();

try {
    json_out(['models' => openai_models(isset($_GET['refresh']))]);
} catch (Throwable $e) {
    fail($e->getMessage(), 502);
}
