<?php
declare(strict_types=1);

// Summaries with the provider chosen on the settings page: "openai" (ChatGPT) or "gemini".

const LLM_PROVIDERS = [
    'openai' => ['label' => 'ChatGPT', 'vendor' => 'OpenAI', 'keyConfig' => 'openai_api_key'],
    'gemini' => ['label' => 'Gemini', 'vendor' => 'Google', 'keyConfig' => 'gemini_api_key'],
];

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
