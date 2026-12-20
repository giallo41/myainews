<?php
// GET ?id=&date=: one item for the detail panel.
// Papers: abstract + authors with affiliations (from the arXiv HTML page; emails are not shown).
// News: the newsletter text with links removed. Includes the cached summary, if any (never calls an LLM).
// Opening an item is a click for the recommendations, so it's recorded here (unless &track=0).
require __DIR__ . '/_bootstrap.php';
require_login();

$id = (string) ($_GET['id'] ?? '');
$item = item_find($id, (string) ($_GET['date'] ?? ''));
if ($item === null) {
    fail('항목을 찾을 수 없습니다.', 404);
}

if (($_GET['track'] ?? '1') !== '0') {
    try {
        click_record($item);
    } catch (Throwable $e) {
        // Recommendations are a nice-to-have; the detail still opens.
    }
}

$result = item_public($item);
$result['authors'] = $item['authors'] ?? [];
if ($item['source'] === 'arxiv') {
    $result['abstract'] = latex_unescape((string) ($item['body'] ?? '')); // also fixes papers stored before the fetch did this
    $result['details'] = details_without_emails(arxiv_details($id));
    $result['pdfUrl'] = str_replace('/abs/', '/pdf/', (string) $item['url']);
} else {
    $result['preview'] = email_brief($item);
}
$summary = store_read(summary_key($id));
$result['summary'] = is_array($summary) ? $summary : null;
json_out($result);
