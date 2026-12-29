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
if (isset($page['markdown'])) {
    header('Content-Type: text/html; charset=utf-8');
    $escape = fn($text)=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    ?>
    <!doctype html>
    <html lang="ko">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>STAGING · 업무노트</title>
    <link rel="stylesheet" href="../assets/style.css">
    <link rel="stylesheet" href="../assets/desk.css?v=29">
    <main style="max-width:720px;padding:24px;margin:auto">
      <small>STAGING · 업무노트 미리보기</small>
      <h2><?= $escape($page['title']) ?></h2>
      <article class="work-markdown"><?= $escape($page['markdown']) ?></article>
    </main>
    <script src="../assets/vendor/markdown-it.min.js?v=15.2.2"></script>
    <script src="../assets/work-markdown.js?v=1"></script>
    <script>
      const target = document.querySelector("article");
      renderWorkMarkdown(target, target.textContent);
    </script>
    </html>
    <?php
    exit;
}
echo "STAGING · $label\n\n".$page['title']."\n\n";
foreach ($page['block']['paragraph']['rich_text'] as $part) echo $part['plain_text'];
