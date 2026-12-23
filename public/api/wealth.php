<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/dashboard.php';
require __DIR__.'/lib/stocks.php';
require __DIR__.'/lib/wealth.php';

require_method('POST');
$scheduled = isset($_GET['daily']);
if ($scheduled) {
    $token = (string) cfg('ingest_token', '');
    if ($token === '' || !hash_equals($token, $_SERVER['HTTP_X_INGEST_TOKEN'] ?? '')) fail('Unauthorized',401);
} else {
    require_login();
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required',415);
}
$rows = wealth_rows();
$snapshot = null;
try {
    $snapshot = wealth_snapshot($rows, 'stock_price', 'wealth_rate');
} catch (Throwable $e) {
    // An incomplete quote must not turn into an apparent loss.
}
$today = date('Y-m-d');
$days = store_update('wealth', function ($days) use ($today,$rows,&$snapshot) {
    if ($rows !== wealth_rows()) $snapshot = null;
    return wealth_history($days,$today,$snapshot);
});
if ($scheduled) {
    if ($snapshot === null) fail('Incomplete valuation',503);
    json_out(['ok'=>true]);
}
if (isset($_GET['save'])) json_out(['complete'=>$snapshot !== null]);
json_out(['days'=>$days,'today'=>$today,'complete'=>$snapshot !== null]);
