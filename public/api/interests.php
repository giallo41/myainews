<?php
// GET: interest keywords from the items opened in the last 30 days, and the opened items.
// POST {reset: true}: forget all clicks (recommendations start over).
require __DIR__ . '/_bootstrap.php';
require_login();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $body = read_json_body();
    if (empty($body['reset'])) {
        fail('reset: true 가 필요합니다.');
    }
    clicks_reset();
}

$clicks = clicks_recent();
$rec = recommend_recent(items_recent(news_senders()), $clicks); // same IDF as the list
$opened = array_values(array_map(function (array $entry): array {
    return [
        'id' => $entry['id'],
        'title' => $entry['title'],
        'source' => $entry['source'],
        'clicks' => count($entry['clicks']),
        'lastAt' => max($entry['clicks']),
    ];
}, $clicks));
usort($opened, function (array $a, array $b): int {
    return $b['lastAt'] <=> $a['lastAt'];
});

json_out([
    'keywords' => $rec['profile'],
    'clickedItems' => $rec['clickedItems'],
    'clicks' => $rec['clicks'],
    'days' => CLICK_WINDOW_DAYS,
    'hasViews' => (bool) recent_views(store_read('views', [])),
    'opened' => array_slice($opened, 0, 50),
]);
