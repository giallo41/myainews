<?php
declare(strict_types=1);

function chat_models(string $provider, bool $refresh = false): array
{
    return array_values(array_filter(llm_models($provider,$refresh),
        fn($id)=>!preg_match('/(codex|deep-research|computer-use|robotics|native-audio|customtools)/i',$id)));
}

function chat_reply(string $provider, string $model, array $messages, string $instructions = ''): array
{
    $key = llm_key($provider);
    $headers = ['Content-Type: application/json'];
    $turns = [];
    $openai = $provider === 'openai';
    foreach ($messages as $i=>$text) {
        $turns[] = $openai
            ? ['role'=>$i%2 ? 'assistant':'user', 'content'=>$text]
            : ['role'=>$i%2 ? 'model':'user', 'parts'=>[['text'=>$text]]];
    }
    if ($openai) {
        $url = 'https://api.openai.com/v1/responses';
        $headers[] = 'Authorization: Bearer '.$key;
        $payload = ['model'=>$model,'input'=>$turns,'store'=>false,'max_output_tokens'=>4096];
    } else {
        $url = GEMINI_API_BASE.'/models/'.rawurlencode($model).':generateContent';
        $headers[] = 'x-goog-api-key: '.$key;
        $payload = ['contents'=>$turns,'generationConfig'=>['maxOutputTokens'=>4096]];
    }
    if ($instructions !== '') {
        if ($openai) {
            $payload['instructions'] = $instructions;
            $payload['text'] = ['format'=>['type'=>'json_object']];
        } else {
            $payload['systemInstruction'] = ['parts'=>[['text'=>$instructions]]];
            $payload['generationConfig']['responseMimeType'] = 'application/json';
        }
    }
    try {
        [$status,$body] = http_request('POST',$url,$headers,json_encode($payload,JSON_THROW_ON_ERROR),90,false);
        $data = json_decode($body,true);
        if ($status !== 200) {
            fail(match ($status) {
                400,404=>'이 모델에서 요청을 처리하지 못했습니다. 다른 모델을 선택하세요.',
                401,403=>'API 키와 모델 접근 권한을 확인하세요.',
                429=>'API 사용량 또는 요청 한도를 확인하세요.',
                default=>'응답을 받지 못했습니다. 잠시 후 다시 시도하세요.',
            },502);
        }
        $text = '';
        if ($openai) {
            foreach ($data['output'] ?? [] as $item) {
                if (($item['type'] ?? '') !== 'message') continue;
                foreach ($item['content'] ?? [] as $part) {
                    $text .= match ($part['type'] ?? '') {
                        'output_text'=>$part['text'], 'refusal'=>$part['refusal'], default=>'',
                    };
                }
            }
            $limited = ($data['status'] ?? '') === 'incomplete';
        } else {
            $candidate = $data['candidates'][0] ?? [];
            foreach ($candidate['content']['parts'] ?? [] as $part) {
                if (empty($part['thought'])) $text .= $part['text'] ?? '';
            }
            $limited = ($candidate['finishReason'] ?? '') === 'MAX_TOKENS';
        }
        if (trim($text)==='') fail('텍스트 응답이 없습니다. 질문이나 모델을 변경해 보세요.',502);
        return ['text'=>$text,'limited'=>$limited];
    } catch (Throwable $e) {
        fail('채팅 서비스에 연결하지 못했습니다. 잠시 후 다시 시도하세요.',502);
    }
}
