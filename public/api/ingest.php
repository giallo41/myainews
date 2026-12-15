<?php
// POST from the Gmail Apps Script (tools/gmail-sync.gs).
// Header X-Ingest-Token: <INGEST_TOKEN>; body {messages: [{id, subject, from, date, body, link}]}
require __DIR__ . '/_bootstrap.php';
require_method('POST');

$token = (string) cfg('ingest_token', '');
$given = (string) ($_SERVER['HTTP_X_INGEST_TOKEN'] ?? '');
if ($token === '' || !hash_equals($token, $given)) {
    fail('Unauthorized', 401);
}

$body = read_json_body();
$messages = is_array($body['messages'] ?? null) ? $body['messages'] : [];

$items = [];
foreach (array_slice($messages, 0, 200) as $m) {
    $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($m['id'] ?? ''));
    $subject = trim((string) ($m['subject'] ?? ''));
    $sentAt = (string) ($m['date'] ?? '');
    if ($id === '' || $subject === '' || $sentAt === '') {
        continue;
    }
    try {
        $date = kst_date($sentAt);
    } catch (Exception $e) {
        continue;
    }
    $items[] = [
        'id' => "gmail:$id",
        'source' => 'email',
        'sourceName' => sender_name((string) ($m['from'] ?? '')),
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
json_out(['received' => count($items), 'added' => $added]);

/** "TLDR AI <dan@tldrnewsletter.com>" -> "TLDR AI" */
function sender_name(string $from): string
{
    if (preg_match('/^\s*"?([^"<]+?)"?\s*</', $from, $match)) {
        return trim($match[1]);
    }
    return trim($from, " <>");
}
