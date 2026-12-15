<?php
// POST {id, date, refresh?}: Korean summary of one item (cached after the first call).
require __DIR__ . '/_bootstrap.php';
require_method('POST');
require_login();

$body = read_json_body();
$id = (string) ($body['id'] ?? '');
$date = (string) ($body['date'] ?? '');
$item = item_find($id, $date);
if ($item === null) {
    fail('항목을 찾을 수 없습니다.', 404);
}

$key = summary_key($id);
if (empty($body['refresh'])) {
    $cached = store_read($key);
    if (is_array($cached)) {
        json_out($cached + ['cached' => true]);
    }
}

@set_time_limit(120);
try {
    $summary = openai_summarize($item);
} catch (Throwable $e) {
    fail($e->getMessage(), 502);
}
$summary['id'] = $id;
$summary['createdAt'] = date(DATE_ATOM);
store_write($key, $summary);
json_out($summary + ['cached' => false]);
