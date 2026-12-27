<?php
require __DIR__.'/_bootstrap.php';
require_login();
$page = store_read('mock-pages',[])[$_GET['id'] ?? ''] ?? null;
$labels = ['parent1'=>'감사노트','parent2'=>'업무노트'];
$label = $labels[$page['parent']['page_id'] ?? ''] ?? null;
header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
if (($_GET['id'] ?? '')==='parent1') exit("STAGING · 감사노트");
if (!$label) fail('찾을 수 없는 테스트 노트입니다.',404);
echo "STAGING · $label\n\n".$page['title']."\n\n";
foreach ($page['block']['paragraph']['rich_text'] as $part) echo $part['plain_text'];
