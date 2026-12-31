<?php
require __DIR__.'/../public/api/_bootstrap.php';
require __DIR__.'/../public/api/lib/source.php';
require __DIR__.'/../public/api/lib/archive.php';

function verify($ok, $test) {
    if (!$ok) throw new Exception($test);
    echo "PASS $test\n";
}

foreach (['file:///tmp/test', 'http://localhost', 'http://127.0.0.1', 'https://name@a.org/', 'https://example.org:8080'] as $url) {
    try { source_url($url); throw new Exception('accepted '.$url); }
    catch (RuntimeException $e) {}
}
foreach (['127.0.0.1','10.2.3.4','169.254.169.254','100.64.1.2','192.168.0.5','198.18.0.2','::1','224.0.0.1'] as $ip) {
    verify(!source_public_ip($ip), 'blocked nonpublic IP '.$ip);
}
verify(source_public_ip('8.8.8.8'), 'public IP');
verify(source_url('https://Example.org/a#x')==='https://example.org/a', 'normalized URL');
$source = source_parse('<html><head><title>언어 모델</title></head><body><nav>secret</nav><article><p>'.str_repeat('Retrieval 검색 테스트 ',14).'</p><script>secret</script></article></body></html>', 'text/html');
verify($source['title']==='언어 모델' && strpos($source['body'],'secret')===false && strpos($source['body'],'검색')!==false, 'article text');
verify(source_parse('%PDF-test','application/pdf')['scope']==='PDF', 'PDF');
$data = ['english'=>'Test','korean'=>'테스트','implications'=>['시사점'],'actions'=>['검토'],'keywords'=>['Retrieval','retrieval','검색','unrelated']];
$row = archive_parse($source,json_encode($data));
verify(count($row['keywords'])===2 && !isset($row['body']), 'keyword deduplication and grounding');
verify($row['mentions']->retrieval === 14, 'literal mention count');
foreach (['{}','{"insufficient":true}','invalid'] as $bad) {
    try {archive_parse($source,$bad);throw new Exception('invalid summary accepted');} catch(RuntimeException $e){}
}
$now = strtotime('2026-12-21 12:00:00');
$before = $now-30*86400;
$rows = archive_prune([
    ['kind'=>'paper','saved'=>$before+1]+$row, ['kind'=>'paper','saved'=>$before]+$row,
    ['saved'=>strtotime('-2 years',$now)]+$row,
    ['saved'=>strtotime('-2 years',$now)+1]+$row,
],$now);
verify(isset($rows[0]['summary']) && !isset($rows[1]['summary']) && isset($rows[1]['keywords']), 'papers expire after 30 days');
verify(!isset($rows[2]) && isset($rows[3]['title']), 'two years');

foreach ([
    '2026-01-31'=>'2026-04-30',
    '2026-07-01'=>'2026-10-01',
    '2026-11-30'=>'2027-02-28',
    '2027-11-30'=>'2028-02-29',
    '2028-02-29'=>'2028-05-29',
] as $start=>$end) {
    $news = ['kind'=>'news','saved'=>strtotime("$start 14:37:21")]+$row;
    $expiry = strtotime("$end 14:37:21");
    $before = archive_prune([$news],$expiry-1);
    $after = archive_prune([$news],$expiry);
    verify($before[0] === $news && !isset($after[0]['summary']) && $after[0]['keywords']===$news['keywords'],
        "news retention $start to $end at the same KST time");
}
