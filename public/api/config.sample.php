<?php
// Copy shape for api/config.php. The deploy workflow writes the real file from
// GitHub Secrets (APP_PASSWORD, OPENAI_API_KEY, INGEST_TOKEN). Never commit config.php.
return [
    'app_password_hash' => '', // password_hash('your password', PASSWORD_DEFAULT)
    'openai_api_key' => '',
    'openai_model' => 'gpt-4o-mini',
    'ingest_token' => '',      // shared secret with tools/gmail-sync.gs
];
