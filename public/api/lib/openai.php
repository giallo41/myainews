<?php
declare(strict_types=1);

const OPENAI_DEFAULT_MODEL = 'gpt-4o-mini';
const OPENAI_MAX_INPUT_CHARS = 12000;

function text_cut(string $text, int $max): string
{
    if (function_exists('mb_substr')) {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . ' …' : $text;
    }
    return strlen($text) > $max ? substr($text, 0, $max) . ' …' : $text;
}

function openai_key(): string
{
    $key = (string) cfg('openai_api_key', '');
    if ($key === '') {
        throw new RuntimeException('OpenAI API 키가 서버에 설정되지 않았습니다.');
    }
    return $key;
}

/**
 * Korean summary of one item with the model and prompt from the settings page.
 * $authorInfo: affiliation lines for papers (from the arXiv HTML page), may be empty.
 * @return array{summary:string,keyPoints:list<string>,implications:list<string>,keywords:list<string>,model:string}
 */
function openai_summarize(array $item, string $authorInfo = ''): array
{
    $settings = settings_get();
    $isPaper = ($item['source'] ?? '') === 'arxiv';
    $system = ($isPaper ? $settings['prompts']['paper'] : $settings['prompts']['newsletter'])
        . "\n\n" . SUMMARY_OUTPUT_FORMAT;

    $user = "제목: {$item['title']}\n출처: " . ($item['sourceName'] ?? '') . "\n";
    if ($authorInfo !== '') {
        $user .= "\n저자 및 소속:\n" . text_cut($authorInfo, 3000) . "\n";
    } elseif (!empty($item['authors'])) {
        $user .= '저자: ' . implode(', ', array_slice($item['authors'], 0, 15)) . "\n";
    }
    $user .= "\n" . ($isPaper ? '초록' : '본문') . ":\n" . text_cut((string) ($item['body'] ?? ''), OPENAI_MAX_INPUT_CHARS);

    $payload = json_encode([
        'model' => $settings['model'],
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
        'response_format' => ['type' => 'json_object'],
    ], JSON_UNESCAPED_UNICODE);

    [$status, $body] = http_request('POST', 'https://api.openai.com/v1/chat/completions', [
        'Content-Type: application/json',
        'Authorization: Bearer ' . openai_key(),
    ], $payload, 90);

    $response = json_decode($body, true);
    if ($status !== 200) {
        $message = $response['error']['message'] ?? "HTTP $status";
        throw new RuntimeException("OpenAI API 오류 ({$settings['model']}): $message");
    }
    $content = $response['choices'][0]['message']['content'] ?? '';
    $parsed = json_decode((string) $content, true);
    if (!is_array($parsed)) {
        throw new RuntimeException('OpenAI 응답을 해석하지 못했습니다. 설정의 프롬프트가 JSON 출력을 막고 있지 않은지 확인해 주세요.');
    }

    $list = function ($value): array {
        return array_values(array_filter(array_map('strval', is_array($value) ? $value : []), 'strlen'));
    };
    return [
        'summary' => (string) ($parsed['summary'] ?? ''),
        'keyPoints' => $list($parsed['keyPoints'] ?? []),
        'implications' => $list($parsed['implications'] ?? []),
        'keywords' => $list($parsed['keywords'] ?? []),
        'model' => (string) ($response['model'] ?? $settings['model']),
    ];
}

/** Chat model ids available to this API key (cached for a day). */
function openai_models(bool $refresh = false): array
{
    $cached = store_read('models', []);
    if (!$refresh && !empty($cached['ids']) && (time() - (int) ($cached['fetchedAt'] ?? 0)) < 86400) {
        return $cached['ids'];
    }
    [$status, $body] = http_request('GET', 'https://api.openai.com/v1/models', [
        'Authorization: Bearer ' . openai_key(),
    ], null, 30);
    $response = json_decode($body, true);
    if ($status !== 200) {
        throw new RuntimeException('OpenAI 모델 목록 오류: ' . ($response['error']['message'] ?? "HTTP $status"));
    }
    $ids = [];
    foreach ($response['data'] ?? [] as $model) {
        $id = (string) ($model['id'] ?? '');
        // Chat-capable families only; skip audio, image, embedding, moderation, realtime, tts.
        if (preg_match('/^(gpt-|o\d|chatgpt-)/', $id) && !preg_match('/(audio|realtime|tts|transcribe|image|embedding|moderation|search|instruct)/', $id)) {
            $ids[] = $id;
        }
    }
    sort($ids);
    store_write('models', ['ids' => $ids, 'fetchedAt' => time()]);
    return $ids;
}

/** Author lines for the summary prompt, from parsed arXiv details. */
function author_info_text(array $details): string
{
    if (empty($details['found'])) {
        return '';
    }
    $lines = [];
    foreach ($details['authors'] as $author) {
        $lines[] = $author['name'] . ($author['lines'] ? ' — ' . implode('; ', $author['lines']) : '');
    }
    return implode("\n", array_merge($lines, $details['notes'] ?? []));
}
