<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/organizer.php';
require __DIR__.'/lib/home.php';
require_login();
require __DIR__.'/lib/categories.php';

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required', 415);
        $input = read_json_body();
        if (($input['action'] ?? '') === 'layout') {
            $layout = home_layout($input['layout'] ?? null);
            store_write('widget-layout',$layout);
            json_out(['layout'=>$layout]);
        }
        $rows = store_update('organizer', fn($rows) => desk_change($rows,$input));
    } else {
        require_method('GET');
        $rows = store_read('organizer', []);
    }
    $items = [];
    foreach ($rows as $id=>$row) $items[] = ['id'=>(string)$id] + $row;
    $today = date('Y-m-d');
    json_out([
        'items'=>$items, 'today'=>$today,
        'home'=>home_settings($today),
        'categories'=>['income'=>INCOME_CATEGORIES, 'expense'=>EXPENSE_CATEGORIES],
    ]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail('기록을 처리하지 못했습니다. 잠시 후 다시 시도하세요.',500);
}
