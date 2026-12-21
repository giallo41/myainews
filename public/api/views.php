<?php
// POST {items: [{id, date}]} for titles visible in the list. Resolve all terms server-side.
require __DIR__ . '/_bootstrap.php';
require_method('POST');
require_login();

$rows = read_json_body()['items'] ?? null;
if (!is_array($rows) || count($rows) > 100) {
    fail('한 번에 최대 100개 항목을 보낼 수 있습니다.');
}
$dates = recent_dates();
$senders = news_senders();
$byDate = [];
foreach ($rows as $row) {
    if (in_array($row['date'] ?? null, $dates, true) && is_string($row['id'] ?? null)) {
        $byDate[$row['date']][$row['id']] = true;
    }
}
$items = [];
foreach ($byDate as $date => $ids) {
    foreach (array_intersect_key(store_read("items/$date", []), $ids) as $item) {
        if (item_allowed($item, $senders)) {
            $items[] = $item;
        }
    }
}
json_out(['added' => $items ? record_views($items) : 0]);
