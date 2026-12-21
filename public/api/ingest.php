<?php
// Gmail IMAP / Apps Script endpoint. Header X-Ingest-Token: <INGEST_TOKEN>.
// GET: the news sender domains to search Gmail for (edited on the settings page).
// POST {messages: [{id, subject, from, date, body, link}]}: store emails from those senders.
require __DIR__ . '/_bootstrap.php';

$token = (string) cfg('ingest_token', '');
$given = (string) ($_SERVER['HTTP_X_INGEST_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    fail('Unauthorized', 401);
}

$senders = news_senders();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $config = ['senders' => $senders, 'days' => LIST_DAYS];
    if (isset($_GET['known'])) {
        $config['known'] = [];
        foreach (items_recent($senders) as $id => $item) {
            if ($item['source'] === 'email' && strpos($id, 'gmail:') === 0) {
                $config['known'][] = substr($id, 6);
            }
        }
    }
    json_out($config);
}
require_method('POST');

$body = read_json_body();
$messages = is_array($body['messages'] ?? null) ? $body['messages'] : [];

$dates = recent_dates();
$items = [];
$skipped = 0;
foreach (array_slice($messages, 0, 200) as $m) {
    $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($m['id'] ?? ''));
    $subject = trim((string) ($m['subject'] ?? ''));
    $sentAt = (string) ($m['date'] ?? '');
    $from = (string) ($m['from'] ?? '');
    if ($id === '' || $subject === '' || $sentAt === '') {
        continue;
    }
    $domain = sender_domain($from);
    if (!sender_allowed($domain, $senders)) {
        $skipped++;
        continue;
    }
    try {
        $date = kst_date($sentAt);
    } catch (Exception $e) {
        continue;
    }
    if (!in_array($date, $dates, true)) {
        $skipped++;
        continue;
    }
    $items[] = [
        'id' => "gmail:$id",
        'source' => 'email',
        'sourceName' => sender_name($from),
        'sender' => $domain,
        'title' => $subject,
        'url' => (string) ($m['link'] ?? ''),
        'date' => $date,
        'publishedAt' => (new DateTime($sentAt))->format(DATE_ATOM),
        'authors' => [],
        'body' => text_cut((string) ($m['body'] ?? ''), 30000),
    ];
}

$added = items_merge($items);
store_update('meta', function ($meta) use ($added) {
    $meta['emailIngestedAt'] = time();
    $meta['emailAdded'] = $added;
    return $meta;
});
json_out(['received' => count($items), 'added' => $added, 'skipped' => $skipped]);

/** "TLDR AI <dan@tldrnewsletter.com>" -> "TLDR AI" */
function sender_name(string $from): string
{
    if (preg_match('/^\s*"?([^"<]+?)"?\s*</', $from, $match)) {
        return trim($match[1]);
    }
    return trim($from, " <>");
}
