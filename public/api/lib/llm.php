<?php
declare(strict_types=1);

// Summaries with the provider chosen on the settings page: "openai" (ChatGPT) or "gemini".

const LLM_PROVIDERS = [
    'openai' => ['label' => 'ChatGPT', 'vendor' => 'OpenAI', 'keyConfig' => 'openai_api_key'],
    'gemini' => ['label' => 'Gemini', 'vendor' => 'Google', 'keyConfig' => 'gemini_api_key'],
];
const LLM_MAX_INPUT_CHARS = 12000;

function text_cut(string $text, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . ' …' : $text;
    }
    return strlen($text) > $max ? substr($text, 0, $max) . ' …' : $text;
}

function llm_key(string $provider): string
{
    $info = LLM_PROVIDERS[$provider] ?? null;
    if ($info === null) {
        throw new InvalidArgumentException("Unknown provider: $provider");
    }
    $key = (string) cfg($info['keyConfig'], '');
    if ($key === '') {
        throw new RuntimeException("{$info['label']} API 키가 서버에 설정되지 않았습니다.");
    }
    return $key;
}

/** Which providers have an API key on the server. */
function llm_configured(): array
{
    $result = [];
    foreach (LLM_PROVIDERS as $provider => $info) {
        $result[$provider] = (bool) cfg($info['keyConfig']);
    }
    return $result;
}

/**
 * Korean summary of one item with the default provider, model and prompt from the settings page.
 * $authorInfo: affiliation lines for papers (from the arXiv HTML page), may be empty.
 */
function summarize_item(array $item, string $authorInfo = ''): array
{
    $settings = settings_get();
    $provider = $settings['provider'];
    $model = $settings['models'][$provider];
    $isPaper = ($item['source'] ?? '') === 'arxiv';

    $system = ($isPaper ? $settings['prompts']['paper'] : $settings['prompts']['newsletter'])
        . "\n\n" . SUMMARY_OUTPUT_FORMAT;
    $user = "제목: {$item['title']}\n출처: " . ($item['sourceName'] ?? '') . "\n";
    if ($authorInfo !== '') {
        $user .= "\n저자 및 소속:\n" . text_cut($authorInfo, 3000) . "\n";
    } elseif (!empty($item['authors'])) {
        $user .= '저자: ' . implode(', ', array_slice($item['authors'], 0, 15)) . "\n";
    }
    $body = $isPaper ? (string) ($item['body'] ?? '') : email_clean_text((string) ($item['body'] ?? ''));
    $user .= "\n" . ($isPaper ? '초록' : '본문') . ":\n" . text_cut($body, LLM_MAX_INPUT_CHARS);

    $key = llm_key($provider);
    $result = $provider === 'gemini'
        ? gemini_generate_json($key, $model, $system, $user)
        : openai_chat_json($key, $model, $system, $user);

    $parsed = json_decode(strip_code_fence($result['text']), true);
    if (!is_array($parsed)) {
        throw new RuntimeException(LLM_PROVIDERS[$provider]['label'] . ' 응답을 해석하지 못했습니다. 설정의 프롬프트가 JSON 출력을 막고 있지 않은지 확인해 주세요.');
    }
    $list = function ($value): array {
        return array_values(array_filter(array_map('strval', is_array($value) ? $value : []), 'strlen'));
    };
    return [
        'summary' => (string) ($parsed['summary'] ?? ''),
        'keyPoints' => $list($parsed['keyPoints'] ?? []),
        'implications' => $list($parsed['implications'] ?? []),
        'keywords' => $list($parsed['keywords'] ?? []),
        'provider' => $provider,
        'model' => $result['model'],
    ];
}

/** Some models wrap JSON in ```json fences even in JSON mode. */
function strip_code_fence(string $text): string
{
    $text = trim($text);
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $m)) {
        return $m[1];
    }
    return $text;
}

/** Model ids available to the provider's API key (cached for a day). */
function llm_models(string $provider, bool $refresh = false): array
{
    $key = llm_key($provider);
    $cacheName = 'models-' . $provider;
    $cached = store_read($cacheName, []);
    if (!$refresh && !empty($cached['ids']) && (time() - (int) ($cached['fetchedAt'] ?? 0)) < 86400) {
        return $cached['ids'];
    }
    $ids = $provider === 'gemini' ? gemini_list_models($key) : openai_list_models($key);
    store_write($cacheName, ['ids' => $ids, 'fetchedAt' => time()]);
    return $ids;
}

/** Author lines for the summary prompt, from parsed arXiv details (emails left out). */
function author_info_text(array $details): string
{
    if (empty($details['found'])) {
        return '';
    }
    $details = details_without_emails($details);
    $lines = [];
    foreach ($details['authors'] as $author) {
        $lines[] = $author['name'] . ($author['lines'] ? ' — ' . implode('; ', $author['lines']) : '');
    }
    return implode("\n", array_merge($lines, $details['notes'] ?? []));
}
