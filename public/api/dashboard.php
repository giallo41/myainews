<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/dashboard.php';
require_login();
$settings = store_read('connections', []);
$settings += store_read('calendar-defaults', []);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required',415);
    $body = read_json_body();
    $updates = [];
    foreach (['personal','work'] as $key) {
        $url = trim((string)($body[$key] ?? ''));
        if ($url === '') continue;
        if (!calendar_address($key,$url)) fail('캘린더의 iCal 주소를 확인하세요.',422);
        try {
            dashboard_load($key,$url,date('Y-m-d'));
        } catch (Throwable $e) {
            fail('캘린더에서 일정을 읽지 못했습니다. 주소와 공유 설정을 확인하세요.',422);
        }
        $updates[$key]=$url;
    }
    if (isset($body['notion'])) {
        $url = trim((string)$body['notion']);
        if ($url !== '' && !preg_match('~^https://(?:[a-z0-9-]+\.)*notion\.(?:so|site|com)/[^\s]+$~iD',$url)) fail('Notion 페이지 주소를 확인하세요.',422);
        $updates['notion']=$url;
    }
    store_update('connections',fn($old)=>array_replace($old,$updates));
    $settings = array_replace($settings,$updates);
}
$key = $_GET['feed'] ?? '';
if (!$key) json_out(['notion'=>$settings['notion'] ?? '', 'personal'=>!empty($settings['personal']), 'work'=>!empty($settings['work'])]);
if (!in_array($key,['personal','work','qt','nasdaq','usd','eur'],true)) fail('알 수 없는 데이터입니다.');
$today = date('Y-m-d');
$url = $settings[$key] ?? '';
if ($key === 'work' && isset($_GET['start'])) {
    require_method('GET');
    $start = $_GET['start'];
    if (!is_string($start) || !preg_match('/^20\d{2}-\d{2}-\d{2}$/D',$start)) fail('날짜를 확인하세요.',422);
    try {
        $day = new DateTimeImmutable($start);
        if ($day->format('Y-m-d') !== $start || !calendar_address('work',$url)) throw new RuntimeException();
        json_out(['data'=>agenda_days(dashboard_fetch($url),$day,42)]);
    } catch (Throwable $e) {
        fail('업무 캘린더를 확인할 수 없습니다.',503);
    }
}
$name = 'dash-'.$key;
$cache = store_read($name,[]);
$fingerprint = hash('sha256',$url.$today);
if (($cache['key'] ?? '') !== $fingerprint) $cache=[];
if (time()-($cache['timestamp'] ?? 0) > 600) {
    try {
        $data = dashboard_load($key,$url,$today);
        $cache=['data'=>$data,'timestamp'=>time(),'key'=>$fingerprint];
        store_write($name,$cache);
    } catch (Throwable $e) {
        if (!$cache) fail('자료를 불러오지 못했습니다.',503);
        $cache['stale']=true;
    }
}
unset($cache['key']);
json_out($cache);
