<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/dashboard.php';
require __DIR__.'/lib/stocks.php';
require_login();
require_method('GET');
try {
    json_out(stock_price((string)($_GET['market'] ?? ''), (string)($_GET['ticker'] ?? '')));
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(), 422);
} catch (Throwable $e) {
    fail('시세를 조회할 수 없습니다. 시장과 티커를 확인하세요.', 503);
}
