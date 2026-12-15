<?php
// POST {id, date}: create a Korean summary with the default provider (ChatGPT or Gemini),
// model and prompt from the settings page.
// Always calls OpenAI (the "요약하기" / "다시 요약" button); the result replaces the cached one.
require __DIR__ . '/_bootstrap.php';
require_method('POST');
require_login();

$body = read_json_body();
$id = (string) ($body['id'] ?? '');
$item = item_find($id, (string) ($body['date'] ?? ''));
if ($item === null) {
    fail('항목을 찾을 수 없습니다.', 404);
}

@set_time_limit(150);
try {
    $authorInfo = $item['source'] === 'arxiv' ? author_info_text(arxiv_details($id)) : '';
    $summary = summarize_item($item, $authorInfo);
} catch (Throwable $e) {
    fail($e->getMessage(), 502);
}
$summary['id'] = $id;
$summary['createdAt'] = date(DATE_ATOM);
store_write(summary_key($id), $summary);
json_out($summary);
