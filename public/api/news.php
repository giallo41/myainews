<?php
// GET ?date=YYYY-MM-DD: dates with item counts, and the items of one date (latest by default).
require __DIR__ . '/_bootstrap.php';
require_login();

arxiv_refresh_if_stale(isset($_GET['refresh']));

$dates = items_dates();
$date = (string) ($_GET['date'] ?? '');
if (!valid_date($date)) {
    $date = $dates[0]['date'] ?? date('Y-m-d');
}

$items = array_map('item_public', items_for_date($date));
// Newsletters first, then papers; newest first within each.
usort($items, function (array $a, array $b): int {
    if ($a['source'] !== $b['source']) {
        return $a['source'] === 'email' ? -1 : 1;
    }
    return strcmp($b['publishedAt'], $a['publishedAt']);
});

$meta = store_read('meta', []);
json_out([
    'date' => $date,
    'dates' => $dates,
    'items' => $items,
    'status' => [
        'arxivFetchedAt' => $meta['arxivFetchedAt'] ?? null,
        'arxivError' => $meta['arxivError'] ?? null,
        'emailIngestedAt' => $meta['emailIngestedAt'] ?? null,
    ],
]);
