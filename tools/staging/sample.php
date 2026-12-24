<?php
require __DIR__.'/_bootstrap.php';
require_login();
$page = store_read('mock-pages',[])[$_GET['id'] ?? ''] ?? null;
if (!$page || $page['parent']['page_id']!=='parent2') fail('찾을 수 없는 테스트 노트입니다.',404);
header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo "STAGING · 업무노트\n\n".$page['title']."\n\n";
foreach ($page['block']['paragraph']['rich_text'] as $part) echo $part['plain_text'];
