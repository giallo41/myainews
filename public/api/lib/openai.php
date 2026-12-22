<?php
declare(strict_types=1);

// OpenAI (ChatGPT) provider: Chat Completions in JSON mode, and the model list.

const OPENAI_DEFAULT_MODEL = 'gpt-4o-mini';

/** @return array{text:string,model:string} the JSON text and the model that answered */
function openai_chat_json(string $apiKey, string $model, string $system, string $user, string $pdf = '', string $image = ''): array
{
    $content = $pdf === '' ? $user : [
        ['type'=>'text', 'text'=>$user],
        ['type'=>'file', 'file'=>['filename'=>'source.pdf','file_data'=>'data:application/pdf;base64,'.base64_encode($pdf)]],
    ];
    if ($image !== '') {
        $content = [
            ['type'=>'text', 'text'=>$user],
            ['type'=>'image_url', 'image_url'=>['url'=>'data:image/jpeg;base64,'.base64_encode($image)]],
        ];
    }
    $payload = json_encode([
        'model' => $model,
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $content],
        ],
        'response_format' => ['type' => 'json_object'],
    ], JSON_UNESCAPED_UNICODE);

    [$status, $body] = http_request('POST', 'https://api.openai.com/v1/chat/completions', [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
    ], $payload, 90);

    $response = json_decode($body, true);
    if ($status !== 200) {
        throw new RuntimeException("OpenAI API 오류 ($model): " . ($response['error']['message'] ?? "HTTP $status"));
    }
    return [
        'text' => (string) ($response['choices'][0]['message']['content'] ?? ''),
        'model' => (string) ($response['model'] ?? $model),
    ];
}

/** Chat-capable model ids. */
function openai_list_models(string $apiKey): array
{
    [$status, $body] = http_request('GET', 'https://api.openai.com/v1/models', [
        'Authorization: Bearer ' . $apiKey,
    ], null, 30);
    $response = json_decode($body, true);
    if ($status !== 200) {
        throw new RuntimeException('OpenAI 모델 목록 오류: ' . ($response['error']['message'] ?? "HTTP $status"));
    }
    $ids = [];
    foreach ($response['data'] ?? [] as $model) {
        $id = (string) ($model['id'] ?? '');
        // Chat families only; skip audio, image, embedding, moderation, realtime, tts.
        if (preg_match('/^(gpt-|o\d|chatgpt-)/', $id) && !preg_match('/(audio|realtime|tts|transcribe|image|embedding|moderation|search|instruct)/', $id)) {
            $ids[] = $id;
        }
    }
    sort($ids);
    return $ids;
}
