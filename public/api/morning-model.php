<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require __DIR__.'/lib/morning.php';

$listing = $_SERVER['REQUEST_METHOD']==='GET';
if (!$listing) {
    require_method('POST');
    if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('JSON required',415);
    $input = read_json_body();
    if (array_key_exists('noteWeeks',$input) &&
        (!is_int($input['noteWeeks']) || $input['noteWeeks']<1 || $input['noteWeeks']>MORNING_MAX_WEEKS)) {
        fail('업무노트 분석 기간을 1~'.MORNING_MAX_WEEKS.'주 사이에서 선택하세요.',422);
    }
    if (!in_array($input['action'] ?? null,['save','test'],true)) fail('지원하지 않는 작업입니다.',422);
}
if (!llm_configured()['openai']) fail('서버에 OpenAI API 키가 설정되지 않았습니다.',409);
try {
    $models = chat_models('openai',$listing && isset($_GET['refresh']));
} catch (Throwable $e) {
    fail('OpenAI 모델 목록을 불러오지 못했습니다. API 키와 연결을 확인하세요.',502);
}
if (!$models) fail('선택할 수 있는 OpenAI 모델이 없습니다.',409);

$settings = settings_get();
$fallback = $settings['models']['openai'];
if ($listing) {
    json_out(['models'=>$models,'fallback'=>$fallback,'selected'=>$settings['morningModel'],
        'noteWeeks'=>$settings['morningNoteWeeks'],'maxWeeks'=>MORNING_MAX_WEEKS,'today'=>date('Y-m-d')]);
}
$selected = $input['model'] ?? null;
$model = $selected === '' ? $fallback : $selected;
if (!is_string($model) || !in_array($model,$models,true)) {
    fail('목록을 새로고침하고 사용 가능한 OpenAI 모델을 선택하세요.',422);
}
if ($input['action']==='test') {
    // Use the same output parser without loading the profile, sources or daily cache.
    $sample = ['refs'=>['S1'=>['source'=>'todos','title'=>'예시 회의 자료 준비','text'=>'미완료 · 오늘 마감']],
        'events'=>[],'warnings'=>[],'counts'=>null];
    try {
        morning_complete($sample,date('Y-m-d'),$model,[]);
    } catch (Throwable $e) {
        fail('예시 브리핑의 응답 형식을 확인하지 못했습니다. 다른 모델을 선택해 보세요.',502);
    }
} else {
    try {
        $changes = ['morningModel'=>$selected];
        if (isset($input['noteWeeks'])) $changes['morningNoteWeeks'] = $input['noteWeeks'];
        store_update('settings',fn($saved)=>array_replace($saved,$changes));
    } catch (Throwable $e) {
        fail('브리핑 설정을 저장하지 못했습니다.',500);
    }
}
json_out(['model'=>$model]);
