<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();

$provider = $_GET['provider'] ?? '';
if (!is_string($provider) || !isset(LLM_PROVIDERS[$provider])) fail('채팅 서비스를 선택하세요.',422);
if (!llm_configured()[$provider]) fail('서버에 API 키가 설정되지 않았습니다.',409);

$listing = $_SERVER['REQUEST_METHOD'] === 'GET';
if (!$listing) {
    require_method('POST');
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('JSON required',415);
    if (($_SERVER['CONTENT_LENGTH'] ?? 0) > 400000) fail('대화가 너무 깁니다.',413);
    $input = read_json_body();
    $messages = $input['messages'] ?? null;
    if (!is_array($messages) || !array_is_list($messages) || count($messages)>21 || count($messages)%2 !== 1) {
        fail('대화 순서를 확인하세요.',422);
    }
    // The client sends text only. Roles alternate, ending with the new question.
    $length = 0;
    foreach ($messages as $message) {
        if (!is_string($message) || trim($message)==='') fail('메시지를 입력하세요.',422);
        $length += mb_strlen($message);
    }
    if ($length>32000 || mb_strlen(end($messages))>8000) fail('메시지가 너무 깁니다.',422);
}
try {
    $models = array_values(array_filter(llm_models($provider,$listing && isset($_GET['refresh'])),
        fn($id)=>!preg_match('/(codex|deep-research|computer-use|robotics|native-audio|customtools)/i',$id)));
} catch (Throwable $e) {
    fail('모델 목록을 가져올 수 없습니다. API 키를 확인하거나 다시 시도하세요.',502);
}
if (!$models) fail('사용 가능한 채팅 모델이 없습니다.',409);
if ($listing) json_out(['models'=>$models,'preferred'=>settings_get()['models'][$provider]]);

$model = $input['model'] ?? '';
if (!in_array($model,$models,true)) fail('모델 목록을 갱신하고 다시 선택하세요.',422);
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
    json_out(['text'=>$text,'limited'=>$limited]);
} catch (Throwable $e) {
    fail('채팅 서비스에 연결하지 못했습니다. 잠시 후 다시 시도하세요.',502);
}
