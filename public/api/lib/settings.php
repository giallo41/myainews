<?php
declare(strict_types=1);

function settings_defaults(): array
{
    return [
        'provider' => cfg('openai_api_key') || !cfg('gemini_api_key') ? 'openai' : 'gemini',
        'models' => [
            'openai' => (string) cfg('openai_model', OPENAI_DEFAULT_MODEL),
            'gemini' => (string) cfg('gemini_model', GEMINI_DEFAULT_MODEL),
        ],
    ];
}

function settings_get(): array
{
    $saved = store_read('settings', []);
    $defaults = settings_defaults();
    if (!isset($saved['models']) && isset($saved['model'])) {
        $saved['models'] = ['openai' => $saved['model']];
    }
    $models = [];
    foreach ($defaults['models'] as $provider => $default) {
        $value = trim((string) ($saved['models'][$provider] ?? ''));
        $models[$provider] = $value !== '' ? $value : $default;
    }
    $provider = (string) ($saved['provider'] ?? '');
    return [
        'provider' => isset(LLM_PROVIDERS[$provider]) ? $provider : $defaults['provider'],
        'models' => $models,
    ];
}

/** Validates and saves. Returns an error message, or null on success. */
function settings_save(array $input): ?string
{
    $defaults = settings_defaults();
    $provider = (string) ($input['provider'] ?? $defaults['provider']);
    if (!isset(LLM_PROVIDERS[$provider])) {
        return '요약 모델은 ChatGPT 또는 Gemini 중에서 골라 주세요.';
    }
    $models = [];
    foreach ($defaults['models'] as $key => $default) {
        $model = trim((string) ($input['models'][$key] ?? ''));
        if ($model !== '' && !preg_match('/^[A-Za-z0-9._:\/-]{1,100}$/', $model)) {
            return '모델 이름에는 영문, 숫자, . _ : / - 만 쓸 수 있습니다.';
        }
        // Saving the default verbatim stores "use default", so later default updates apply.
        $models[$key] = $model === $default ? '' : $model;
    }
    store_update('settings', function ($saved) use ($provider, $models) {
        return array_replace($saved, ['provider'=>$provider, 'models'=>$models, 'updatedAt'=>time()]);
    });
    return null;
}
