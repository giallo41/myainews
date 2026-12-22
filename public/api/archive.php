<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/source.php';
require __DIR__.'/lib/archive.php';

if (isset($_GET['cleanup'])) {
    require_method('POST');
    $token = (string) cfg('ingest_token', '');
    if ($token === '' || !hash_equals($token, $_SERVER['HTTP_X_INGEST_TOKEN'] ?? '')) fail('Unauthorized', 401);
    archive_read();
    json_out(['ok'=>true]);
}
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $records = archive_read();
    if (isset($_GET['id'])) {
        $record = $records[(string) $_GET['id']] ?? null;
        if (!$record) fail('보관 기간이 지났거나 존재하지 않는 링크입니다.', 404);
        json_out($record);
    }
    $list = [];
    foreach (array_reverse($records) as $row) {
        $row['available'] = isset($row['summary']);
        if (count($list) < 4 && $row['available']) {
            $row['brief'] = text_cut(trim(preg_replace('/\s+/u',' ', $row['summary']['korean'] ?? '')),80);
        }
        unset($row['summary']);
        $list[] = $row;
    }
    json_out(['items'=>$list, 'today'=>date('Y-m-d')]);
}
require_method('POST');
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required', 415);
$input = read_json_body();
@set_time_limit(180);
try {
    $url = source_url(trim((string) ($input['url'] ?? '')));
    $id = hash('sha256', $url);
    ensure_dir(DATA_DIR.'/locks');
    $lock = fopen(DATA_DIR.'/locks/generate.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) fail('다른 링크를 요약 중입니다. 잠시 후 다시 시도하세요.', 409);
    $old = archive_read()[$id] ?? null;
    if (isset($old['summary']) && empty($input['refresh'])) json_out(['id'=>$id, 'cached'=>true]);
    $row = archive_generate($url, trim((string) ($input['text'] ?? '')), trim((string) ($input['title'] ?? '')));
    store_update('link-archive', function ($rows) use ($row, $id) {
        unset($rows[$id]);
        $rows[$id] = $row;
        return archive_prune($rows, time());
    });
    json_out(['id'=>$id, 'cached'=>false]);
} catch (RuntimeException $e) {
    fail($e->getMessage(), 422);
} catch (Throwable $e) {
    fail('원문을 처리할 수 없습니다. 본문을 직접 입력하거나 설정을 확인하세요.', 500);
}
