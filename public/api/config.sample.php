<?php
// Copy shape for api/config.php. The deploy workflow writes the real file from
// GitHub Secrets (APP_PASSWORD, INGEST_TOKEN, OPENAI_API_KEY, GEMINI_API_KEY). Never commit config.php.
return [
    'app_password_hash' => '', // password_hash('your password', PASSWORD_DEFAULT)
    'openai_api_key' => '',
    'openai_model' => 'gpt-4o-mini',
    'gemini_api_key' => '',
    'gemini_model' => 'gemini-2.5-flash',
    'ingest_token' => '',      // shared secret with tools/gmail-sync.gs
];
