<?php
// GET: news (email) and papers (arXiv) of the last 7 days, each with a recommendation score
// from the items opened in the last 30 days (TF-IDF, see lib/recommend.php).
require __DIR__ . '/_bootstrap.php';
require_login();

arxiv_refresh_if_stale(isset($_GET['refresh']));

$items = items_recent(news_senders());
$clicks = clicks_recent();
$rec = recommend_recent($items, $clicks);

$list = [];
foreach ($items as $id => $item) {
    $row = item_public($item);
    $row['score'] = $rec['scores'][$id]['score'] ?? 0;
    $row['matched'] = $rec['scores'][$id]['terms'] ?? [];
    $row['read'] = isset($clicks[$id]);
    $list[] = $row;
}
usort($list, function (array $a, array $b): int {
    return strcmp($b['publishedAt'], $a['publishedAt']);
});

$meta = store_read('meta', []);
$dates = recent_dates();
json_out([
    'from' => end($dates),
    'to' => $dates[0],
    'items' => $list,
    'interests' => [
        'keywords' => $rec['profile'],
        'clickedItems' => $rec['clickedItems'],
        'clicks' => $rec['clicks'],
        'days' => CLICK_WINDOW_DAYS,
    ],
    'status' => [
        'arxivFetchedAt' => $meta['arxivFetchedAt'] ?? null,
        'arxivError' => $meta['arxivError'] ?? null,
        'emailIngestedAt' => $meta['emailIngestedAt'] ?? null,
    ],
]);
