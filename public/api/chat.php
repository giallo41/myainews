<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require_once __DIR__.'/lib/chat.php';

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
    $models = chat_models($provider,$listing && isset($_GET['refresh']));
} catch (Throwable $e) {
    fail('모델 목록을 가져올 수 없습니다. API 키를 확인하거나 다시 시도하세요.',502);
}
if (!$models) fail('사용 가능한 채팅 모델이 없습니다.',409);
if ($listing) json_out(['models'=>$models,'preferred'=>settings_get()['models'][$provider]]);

$model = $input['model'] ?? '';
if (!in_array($model,$models,true)) fail('모델 목록을 갱신하고 다시 선택하세요.',422);
json_out(chat_reply($provider,$model,$messages));
