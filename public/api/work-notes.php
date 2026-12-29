<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require_method('POST');
require __DIR__.'/lib/work_notes.php';
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') fail('JSON required',415);
if (($_SERVER['CONTENT_LENGTH'] ?? 0)>100000) fail('요청이 너무 큽니다.',413);
$input = read_json_body();
$action = $input['action'] ?? '';
try {
    $date = desk_date($input['date'] ?? '');
    if ($action==='add') {
        $key = work_key($input['key'] ?? null);
        $format = $input['format'] ?? 'plain';
        if (!in_array($format,['plain','markdown'],true)) fail('노트 형식을 확인하세요.',422);
        $text = $input['text'] ?? '';
        $trimmed = desk_string($text,8000);
        // Leading indentation and trailing spaces have meaning in Markdown.
        work_add($date,$key,$format==='markdown' ? $text : $trimmed,$format);
        json_out(['key'=>$key]);
    }
    $cfg = store_read('notion-config',[]);
    $parent = $cfg['parents']['work'] ?? '';
    $connected = $parent && !empty($cfg['token']);
    $api = fn($m,$path,$data=null)=>notion_request($cfg['token'],$m,$path,$data);
    if ($action==='send') {
        if (!$connected) fail('설정에서 Notion 업무노트를 연결하세요.',409);
        $page = work_send($api,$parent,$date,work_key($input['key'] ?? null));
        json_out(compact('page'));
    }
    if ($action!=='list') fail('요청을 확인하세요.',422);
    $start = (new DateTimeImmutable($date))->modify('-6 days')->format('Y-m-d');
    $remote = [];
    $message = '';
    if ($connected) {
        try {
            $remote = work_remote($api,$parent,$start,$date);
        } catch (Throwable $e) {
            $message = 'Notion을 조회하지 못해 사이트 기록만 표시합니다.';
        }
    } else $message = 'Notion을 연결하면 저장한 업무노트를 전송할 수 있습니다.';
    json_out(['items'=>work_week($date,$remote)]+compact('start','date','message'));
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail($action==='send' ? 'Notion 등록 여부를 확인하지 못했습니다. 목록에서 다시 동기화하세요.' : '업무노트를 처리하지 못했습니다.',502);
}
