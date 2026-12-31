<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require_method('POST');
require __DIR__.'/lib/morning.php';
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('JSON required',415);
$input = read_json_body();
$action = $input['action'] ?? '';
if (!in_array($action,['open','refresh','configure'],true)) fail('지원하지 않는 작업입니다.');
try {
    $day = new DateTimeImmutable('today');
    $today = $day->format('Y-m-d');
    $enabled = store_read('morning-enabled',false) === true;
    if ($action==='configure') {
        if (!is_bool($input['enabled'] ?? null)) fail('설정값을 확인하세요.');
        $enabled = $input['enabled'];
        store_write('morning-enabled',$enabled);
    }
    if (!$enabled) json_out(['status'=>'off']);
    // Hold a dedicated lock only. Other dashboard requests and AI conversations stay usable.
    ensure_dir(DATA_DIR.'/locks');
    $lock = fopen(DATA_DIR.'/locks/morning.lock','c');
    if (!$lock) throw new RuntimeException();
    if (!flock($lock,LOCK_EX|LOCK_NB)) json_out(['status'=>'busy']);
    $weeks = settings_get()['morningNoteWeeks'];
    $progress = store_read('morning-progress',[]);
    if ($progress && ($progress['day']!==$today || $progress['weeks']!==$weeks || $progress['at']<time()-900)) {
        $progress = [];
        store_write('morning-progress',[]);
    }
    $cache = store_read('morning-day',[]);
    if (($cache['day'] ?? '')!==$today) $cache = ['day'=>$today];
    $thread = $cache['thread'] ?? '';
    if (!$progress && $action!=='refresh') {
        if ($thread) {
            $turn = store_read('agent-history',[])[$thread]['turns'][0] ?? null;
            if (!$turn) json_out(['status'=>'deleted']);
            // Backfill the list and counts together for briefs created before the upgrade.
            if (!isset($cache['tasks']) && isset($turn['morning']['counts'])) {
                try {
                    $tasks = morning_open_tasks(store_read('knowledge',[])['blocked'] ?? []);
                    $cache['tasks'] = morning_task_status($tasks,$day);
                    store_write('morning-day',$cache);
                } catch (Throwable $e) {
                    $turn['morning']['warnings'][] = '기한이 지난 할 일 목록을 불러오지 못했습니다.';
                }
            }
        } elseif (isset($cache['status'])) {
            json_out($cache);
        } elseif ((int)date('G')<5) {
            json_out(['status'=>'early']);
        }
    }
    if (!isset($turn)) {
        // Persist an attempt before external calls, even if PHP exits on a timeout.
        if (!$thread) store_write('morning-day',['day'=>$today,'status'=>'failed']);
        $config = store_read('notion-config',[]);
        $parent = $config['parents']['work'] ?? '';
        try {
            if (!$parent) throw new RuntimeException();
            $api = fn($method,$path)=>notion_request($config['token'],$method,$path);
            $cacheNotes = store_read('knowledge-notes',[]);
            $notes = morning_note_batch($api,$parent,$day,$weeks,store_read('knowledge',[])['blocked'] ?? [],
                ($cacheNotes['parent'] ?? '')===$parent ? $cacheNotes['rows'] : [],
                ($progress['parent'] ?? '')===$parent ? $progress : []);
        } catch (Throwable $e) {
            $notes = ['weeks'=>$weeks];
        }
        if (!empty($notes['queue']) && (!store_read('morning-enabled',false) || $today!==date('Y-m-d'))) {
            if ($progress) store_write('morning-progress',[]);
            json_out(['status'=>'off']);
        }
        if (!empty($notes['queue'])) {
            store_write('morning-progress',['at'=>time()]+$notes);
            json_out(['status'=>'busy','remaining'=>count($notes['queue'])]);
        }
        if ($progress) store_write('morning-progress',[]);
        $data = morning_sources($day,$notes);
        if (!$data['refs']) {
            $empty = ['day'=>$today,'status'=>'empty','warnings'=>$data['warnings']];
            if (!$thread) store_write('morning-day',$empty);
            json_out($empty);
        }
        if (!store_read('morning-enabled',false) || $today!==date('Y-m-d')) json_out(['status'=>'off']);
        // The full overdue list belongs only in the daily cache.
        $taskStatus = ['counts'=>$data['counts'],'overdue'=>$data['overdue']];
        unset($data['overdue']);
        try {
            $turn = morning_generate($data,$today);
        } catch (JsonException|InvalidArgumentException|UnexpectedValueException $e) {
            fail('브리핑 응답이 잘렸거나 형식이 올바르지 않습니다. 브리핑 모델을 확인하고 다시 생성하세요.',502);
        }
        $thread = bin2hex(random_bytes(12));
        store_update('agent-history',function($threads) use ($thread,$turn) {
            $threads[$thread] = ['id'=>$thread,'turns'=>[$turn]];
            return $threads;
        });
        $cache = ['day'=>$today,'thread'=>$thread,'tasks'=>$taskStatus];
        store_write('morning-day',$cache);
    }
    json_out(['status'=>'ready','thread'=>$thread,'date'=>$turn['date'],'model'=>$turn['model']] + ($cache['tasks'] ?? []) + $turn['morning']);
} catch (Throwable $e) {
    fail('브리핑을 만들지 못했습니다. 연결과 OpenAI 모델 설정을 확인하세요.',502);
}
