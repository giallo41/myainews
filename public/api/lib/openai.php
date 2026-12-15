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

/**
 * Korean summary of one item via the OpenAI Chat Completions API.
 * @return array{summary:string,keyPoints:list<string>,implications:list<string>,keywords:list<string>,model:string}
 */
function openai_summarize(array $item): array
{
    $apiKey = cfg('openai_api_key');
    if (!$apiKey) {
        throw new RuntimeException('OpenAI API 키가 서버에 설정되지 않았습니다.');
    }
    $model = (string) cfg('openai_model', OPENAI_DEFAULT_MODEL);

    $isPaper = ($item['source'] ?? '') === 'arxiv';
    $kind = $isPaper ? 'AI 논문 초록' : 'AI 뉴스레터 이메일';
    $system = implode("\n", [
        '당신은 AI 분야 리서치 애널리스트입니다. 주어진 ' . $kind . '을 읽고 한국어로 정리합니다.',
        '반드시 아래 키를 가진 JSON 객체 하나만 출력하세요.',
        '- "summary": 핵심 내용을 3~5문장으로 요약한 문자열',
        '- "keyPoints": 핵심 포인트 3~5개 (문자열 배열)',
        '- "implications": 업계·연구·실무에 주는 시사점(Implication) 2~4개 (문자열 배열)',
        '- "keywords": 핵심 키워드 3~6개 (문자열 배열, 기술 용어는 영어 원어 유지 가능)',
        $isPaper
            ? '논문의 문제 정의, 제안 방법, 결과가 드러나게 요약하세요.'
            : '뉴스레터에 여러 소식이 있으면 summary에 전체 흐름을, keyPoints에 주요 소식을 하나씩 담으세요.',
        '본문에 없는 내용은 지어내지 마세요.',
    ]);
    $user = "제목: {$item['title']}\n출처: " . ($item['sourceName'] ?? '') . "\n";
    if (!empty($item['authors'])) {
        $user .= '저자: ' . implode(', ', array_slice($item['authors'], 0, 10)) . "\n";
    }
    $user .= "\n본문:\n" . text_cut((string) ($item['body'] ?? ''), OPENAI_MAX_INPUT_CHARS);

    $payload = json_encode([
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ],
        'response_format' => ['type' => 'json_object'],
    ], JSON_UNESCAPED_UNICODE);

    [$status, $body] = http_request('POST', 'https://api.openai.com/v1/chat/completions', [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
    ], $payload, 90);

    $response = json_decode($body, true);
    if ($status !== 200) {
        $message = $response['error']['message'] ?? "HTTP $status";
        throw new RuntimeException("OpenAI API 오류: $message");
    }
    $content = $response['choices'][0]['message']['content'] ?? '';
    $parsed = json_decode((string) $content, true);
    if (!is_array($parsed)) {
        throw new RuntimeException('OpenAI 응답을 해석하지 못했습니다.');
    }

    $list = function ($value): array {
        return array_values(array_filter(array_map('strval', is_array($value) ? $value : []), 'strlen'));
    };
    return [
        'summary' => (string) ($parsed['summary'] ?? ''),
        'keyPoints' => $list($parsed['keyPoints'] ?? []),
        'implications' => $list($parsed['implications'] ?? []),
        'keywords' => $list($parsed['keywords'] ?? []),
        'model' => (string) ($response['model'] ?? $model),
    ];
}
