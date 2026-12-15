<?php
declare(strict_types=1);

/*
 * Summary settings edited on the settings page: default provider (ChatGPT or Gemini),
 * the model for each provider, and the instruction prompts.
 * Stored in data/settings.php. Empty values fall back to the defaults below.
 * The JSON output format is fixed (SUMMARY_OUTPUT_FORMAT) because the app parses it.
 */

const DEFAULT_PROMPT_PAPER = <<<'TXT'
당신은 AI 분야 리서치 애널리스트입니다. 주어진 AI 논문의 초록과 저자 정보를 읽고 한국어로 정리합니다.
- 어느 기관(대학·기업)의 누가 수행한 연구인지 summary 첫 문장에 밝혀 주세요. 저자 소속 정보가 없으면 생략합니다.
- 논문의 문제 정의, 제안 방법, 주요 결과가 드러나게 요약하세요.
- 시사점은 연구자와 실무자 관점에서 구체적으로 적어 주세요.
- 기술 용어는 필요하면 영어 원어를 괄호로 함께 적어 주세요.
- 주어진 내용에 없는 사실은 지어내지 마세요.
TXT;

const DEFAULT_PROMPT_NEWSLETTER = <<<'TXT'
당신은 AI 분야 리서치 애널리스트입니다. 주어진 AI 뉴스레터 이메일을 읽고 한국어로 정리합니다.
- 뉴스레터에 여러 소식이 있으면 summary에 전체 흐름을, keyPoints에 주요 소식을 하나씩 담으세요.
- 광고, 구독 안내, 행사 홍보처럼 뉴스가 아닌 내용은 제외하세요.
- 시사점은 AI 업계와 실무자 관점에서 구체적으로 적어 주세요.
- 주어진 내용에 없는 사실은 지어내지 마세요.
TXT;

const SUMMARY_OUTPUT_FORMAT = <<<'TXT'
출력 형식: 반드시 아래 키를 가진 JSON 객체 하나만 출력하세요.
- "summary": 핵심 내용을 3~5문장으로 요약한 한국어 문자열
- "keyPoints": 핵심 포인트 3~5개 (문자열 배열)
- "implications": 시사점(Implication) 2~4개 (문자열 배열)
- "keywords": 핵심 키워드 3~6개 (문자열 배열)
TXT;

const SETTINGS_PROMPT_MAX = 8000;

function settings_defaults(): array
{
    return [
        'provider' => 'openai',
        'models' => [
            'openai' => (string) cfg('openai_model', OPENAI_DEFAULT_MODEL),
            'gemini' => (string) cfg('gemini_model', GEMINI_DEFAULT_MODEL),
        ],
        'prompts' => [
            'paper' => DEFAULT_PROMPT_PAPER,
            'newsletter' => DEFAULT_PROMPT_NEWSLETTER,
        ],
    ];
}

/** Effective settings: saved values, defaults where empty. */
function settings_get(): array
{
    $saved = store_read('settings', []);
    $defaults = settings_defaults();
    // Settings saved before Gemini support had a single "model" (OpenAI).
    if (!isset($saved['models']) && isset($saved['model'])) {
        $saved['models'] = ['openai' => $saved['model']];
    }
    $models = [];
    foreach ($defaults['models'] as $provider => $default) {
        $value = trim((string) ($saved['models'][$provider] ?? ''));
        $models[$provider] = $value !== '' ? $value : $default;
    }
    $prompts = [];
    foreach ($defaults['prompts'] as $key => $default) {
        $value = trim((string) ($saved['prompts'][$key] ?? ''));
        $prompts[$key] = $value !== '' ? $value : $default;
    }
    $provider = (string) ($saved['provider'] ?? '');
    return [
        'provider' => isset(LLM_PROVIDERS[$provider]) ? $provider : $defaults['provider'],
        'models' => $models,
        'prompts' => $prompts,
        'updatedAt' => $saved['updatedAt'] ?? null,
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
    $prompts = [];
    foreach ($defaults['prompts'] as $key => $default) {
        $value = trim((string) ($input['prompts'][$key] ?? ''));
        if (mb_strlen($value) > SETTINGS_PROMPT_MAX) {
            return '프롬프트는 ' . SETTINGS_PROMPT_MAX . '자 이하로 입력해 주세요.';
        }
        $prompts[$key] = $value === $default ? '' : $value;
    }
    store_write('settings', [
        'provider' => $provider,
        'models' => $models,
        'prompts' => $prompts,
        'updatedAt' => time(),
    ]);
    return null;
}
