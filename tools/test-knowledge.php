<?php
require __DIR__.'/../public/api/_bootstrap.php';
require __DIR__.'/../public/api/lib/agent.php';
function kb_test(bool $ok,string $why): void {
    if (!$ok) throw new Exception($why);
    echo "PASS $why\n";
}
$day = new DateTimeImmutable('2026-12-24');
$api = fn()=>['results'=>array_map(fn($d)=>['child_page'=>['title'=>$d],'id'=>$d],
    ['2025-12-24','2025-12-25','2026-12-24','2026-12-25'])];
kb_test(array_column(agent_note_index($api,'test',$day,365),'date')===['2026-12-24','2025-12-25'],'365 day window');
$rows=[
    'one'=>['title'=>'보고서 양식','text'=>'업무 정리','date'=>'2026-12-22'],
    'two'=>['title'=>'노트','text'=>str_repeat('기록',1800).' 회의 결과','date'=>'2026-12-23'],
    'three'=>['title'=>'발표','text'=>'보고서','date'=>'2026-12-24'],
];
$hits=kb_rank($rows,kb_terms('미팅'));
kb_test(array_keys($hits)===['two']&&str_contains(kb_excerpt($rows['two'],$hits['two']['offset']),'회의'),'concept match and snippet');
kb_test(array_key_first(kb_rank($rows,kb_terms('보고서')))==='one','title weighting');
kb_test(count(kb_rank($rows,kb_terms('안건',['회의'])))===1,'expanded terms');
kb_test(kb_candidates([false,['kind'=>'새 유형','text'=>'bad'],['title'=>'선호','kind'=>'선호','text'=>'간단히','approved'=>true]])===
    [['kind'=>'선호','title'=>'선호','text'=>'간단히','tags'=>'']],'candidate validation ignores model actions');
kb_test(kb_private_turn([]) && kb_private_turn(['private'=>true]) && !kb_private_turn(['private'=>false]),'private and legacy history defaults');
