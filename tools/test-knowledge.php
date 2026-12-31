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

$day = new DateTimeImmutable('2026-12-31');
$documents = [];
foreach (['news','work','notes','todos'] as $source) {
    $documents[$source] = ['source'=>$source,'title'=>'모바일 리뷰','date'=>'2026-12-31','text'=>'화면','done'=>false];
}
$documents['next'] = ['date'=>'2027-01-04']+$documents['todos'];
$documents['done'] = ['done'=>true]+$documents['todos'];
$documents['undated'] = ['date'=>'']+$documents['todos'];
$documents['last'] = ['date'=>'2026-12-27']+$documents['work'];
kb_test(array_keys(rag_rank($documents,'이번 주 미완료 할 일 알려줘',$day))===['todos'],'unfinished by due date over year boundary');
kb_test(array_keys(rag_rank($documents,'이번 주 완료된 업무',$day))===['done'],'completed tasks only');
kb_test(array_keys(rag_rank($documents,'지난주 일정',$day))===['last'],'previous calendar week');
kb_test(array_keys(rag_rank($documents,'오늘 업무 일정',$day))===['work'],'agenda by date');
kb_test(count(array_unique(array_column(array_slice(rag_rank($documents,'모바일',$day),0,4),'source')))===4,'four sources represented');
kb_test(!rag_allowed($documents['news'],['news'=>false]+RAG_DEFAULT,$day)
    && rag_allowed(['date'=>'2026-11-01']+$documents['news'],RAG_DEFAULT,$day)
    && !rag_allowed(['date'=>'2026-12-01']+$documents['news'],['news'=>30]+RAG_DEFAULT,$day)
    && rag_allowed(['date'=>'2026-12-02']+$documents['news'],['news'=>30]+RAG_DEFAULT,$day),'full news archive and optional shorter search');
kb_test(rag_allowed($documents['undated'],RAG_DEFAULT,$day) && !rag_allowed($documents['undated'],['todos'=>7]+RAG_DEFAULT,$day),'undated tasks only in full range');
foreach (['private','personal','chat','memory'] as $source)
    kb_test(!rag_allowed(compact('source'),RAG_DEFAULT,$day),'excluded '.$source);
kb_test(count(array_unique(array_column(rag_rank($documents,'모바일 관련 뉴스, 업무노트, 할 일과 일정을 찾아줘',$day),'source')))===4,'multiple source names in one request');
kb_test(array_keys(rag_rank($documents,'이번 주 미완료 할 일은 몇 건이야?',$day))===['todos'],'count phrasing');
