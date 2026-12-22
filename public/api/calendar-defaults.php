<?php
// Provision private feed addresses over HTTPS separately from FTP deployment.
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/dashboard.php';
require_method('POST');
$token = (string) cfg('ingest_token','');
if (!$token || !hash_equals($token,$_SERVER['HTTP_X_INGEST_TOKEN'] ?? '')) fail('Unauthorized',401);
$body=read_json_body();
$defaults=[];
foreach (['personal','work'] as $key) {
    if (!is_string($body[$key] ?? null) || !calendar_address($key,$body[$key])) fail('Invalid calendar',422);
    $defaults[$key]=$body[$key];
}
store_write('calendar-defaults',$defaults);
// Report reachability only. Never include feed addresses, titles or notes in deployment logs.
$checks = [];
foreach (['work','personal','qt','nasdaq','usd','eur'] as $key) {
    try {
        dashboard_load($key, $defaults[$key] ?? '', date('Y-m-d'));
        $checks[$key] = true;
    } catch (Throwable $e) {
        $checks[$key] = false;
    }
}
json_out(['ok'=>true, 'sources'=>$checks]);
