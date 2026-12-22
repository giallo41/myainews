<?php
declare(strict_types=1);

// Google Gemini provider: generateContent with JSON output, and the model list.
// API reference: https://ai.google.dev/api/generate-content

const GEMINI_DEFAULT_MODEL = 'gemini-2.5-flash';
const GEMINI_API_BASE = 'https://generativelanguage.googleapis.com/v1beta';

/** @return array{text:string,model:string} the JSON text and the model that answered */
function gemini_generate_json(string $apiKey, string $model, string $system, string $user, string $pdf = '', string $image = ''): array
{
    $name = preg_replace('#^models/#', '', $model);
    $parts = [['text'=>$user]];
    if ($pdf !== '') $parts[] = ['inlineData'=>['mimeType'=>'application/pdf','data'=>base64_encode($pdf)]];
    if ($image !== '') $parts[] = ['inlineData'=>['mimeType'=>'image/jpeg','data'=>base64_encode($image)]];
    $payload = json_encode([
        'systemInstruction' => ['parts' => [['text' => $system]]],
        'contents' => [['role' => 'user', 'parts' => $parts]],
        'generationConfig' => ['responseMimeType' => 'application/json'],
    ], JSON_UNESCAPED_UNICODE);

    [$status, $body] = http_request('POST', GEMINI_API_BASE . '/models/' . rawurlencode($name) . ':generateContent', [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $apiKey,
    ], $payload, 90);

    $response = json_decode($body, true);
    if ($status !== 200) {
        throw new RuntimeException("Gemini API 오류 ($name): " . ($response['error']['message'] ?? "HTTP $status"));
    }
    $candidate = $response['candidates'][0] ?? null;
    if ($candidate === null) {
        $reason = $response['promptFeedback']['blockReason'] ?? '응답 없음';
        throw new RuntimeException("Gemini가 요약을 반환하지 않았습니다 ($reason).");
    }
    $text = '';
    foreach ($candidate['content']['parts'] ?? [] as $part) {
        if (empty($part['thought'])) { // skip "thinking" parts some models return
            $text .= (string) ($part['text'] ?? '');
        }
    }
    return ['text' => $text, 'model' => (string) ($response['modelVersion'] ?? $name)];
}

/** Model ids that support generateContent. */
function gemini_list_models(string $apiKey): array
{
    [$status, $body] = http_request('GET', GEMINI_API_BASE . '/models?pageSize=1000', [
        'x-goog-api-key: ' . $apiKey,
    ], null, 30);
    $response = json_decode($body, true);
    if ($status !== 200) {
        throw new RuntimeException('Gemini 모델 목록 오류: ' . ($response['error']['message'] ?? "HTTP $status"));
    }
    $ids = [];
    foreach ($response['models'] ?? [] as $model) {
        $id = preg_replace('#^models/#', '', (string) ($model['name'] ?? ''));
        if (in_array('generateContent', $model['supportedGenerationMethods'] ?? [], true)
            && strpos($id, 'gemini') === 0
            && !preg_match('/(embedding|image|tts|audio|live)/', $id)) {
            $ids[] = $id;
        }
    }
    sort($ids);
    return $ids;
}
