<?php
declare(strict_types=1);

const MORNING_MAX_WEEKS = 12;

const DEFAULT_ARCHIVE_PROMPT = <<<'TXT'
AI 산업과 연구를 분석하는 독자를 위해 원문의 핵심 주장, 근거, 한계를 중심으로 정리하세요.
영어와 한국어 요약은 각각 3~5문장으로 작성하고 두 요약에 동일한 사실을 담으세요.
AI 업계 시사점은 어떤 근거가 어떤 변화나 제약을 시사하는지 구체적으로 설명하세요.
실무 적용점은 무엇을 어떻게 검증할지, 확인할 지표와 주의점을 포함하세요.
키워드는 포괄적인 표현보다 원문에 등장하는 구체적인 기술·제품·기관을 우선하세요.
TXT;

function settings_defaults(): array
{
    return [
        'prompt' => DEFAULT_ARCHIVE_PROMPT,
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
        'prompt' => ($saved['archivePrompt'] ?? '') !== '' ? $saved['archivePrompt'] : DEFAULT_ARCHIVE_PROMPT,
        'provider' => isset(LLM_PROVIDERS[$provider]) ? $provider : $defaults['provider'],
        'models' => $models,
        'morningModel' => $saved['morningModel'] ?? '',
        'morningNoteWeeks' => $saved['morningNoteWeeks'] ?? 1,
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
    $prompt = null;
    if (array_key_exists('prompt', $input)) {
        if (!is_string($input['prompt']) || mb_strlen($input['prompt']) > 8000) {
            return '요약 프롬프트는 8,000자 이내로 입력하세요.';
        }
        $prompt = trim($input['prompt']);
        if ($prompt === DEFAULT_ARCHIVE_PROMPT) $prompt = '';
    }
    store_update('settings', function ($saved) use ($provider, $models, $prompt) {
        if ($prompt !== null) $saved['archivePrompt'] = $prompt;
        return array_replace($saved, ['provider'=>$provider, 'models'=>$models, 'updatedAt'=>time()]);
    });
    return null;
}
