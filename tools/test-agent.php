<?php
require __DIR__.'/../public/api/_bootstrap.php';
require __DIR__.'/../public/api/lib/agent.php';

function check_agent(bool $test,string $why): void {
    if (!$test) throw new Exception($why);
    echo "PASS $why\n";
}
$today=new DateTimeImmutable('2026-12-24');
$mock=fn()=>['results'=>array_map(fn($d)=>['child_page'=>['title'=>$d],'id'=>$d],
    ['2026-11-24','2026-11-25 (수)','2026-12-24','2026-12-25','other'])];
check_agent(count(agent_note_index($mock,'work',$today))===2,'30 Korean calendar days inclusive');
$mock=fn()=>['results'=>[
    ['type'=>'paragraph','paragraph'=>['rich_text'=>[['plain_text'=>'회의']]]],
    ['type'=>'to_do','to_do'=>['checked'=>false,'rich_text'=>[['plain_text'=>'결과 정리']]]],
]];
check_agent(agent_note_text($mock,'p')==="회의\n[미완료] 결과 정리",'multiple Notion blocks');
$ics="BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:x\r\nDTSTART:20261223T150000Z\r\nDTEND:20261223T153000Z\r\nSUMMARY:일정\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$days=agenda_days($ics,$today);
check_agent(str_contains(agent_calendar($days,'personal')[0]['url'],'2026/12/24') && str_contains(agent_calendar($days,'work')[0]['text'],'00:00'),'both calendars KST');
$ref=['S1'=>['title'=>'회의','text'=>'내용','source'=>'notes','url'=>'https://www.notion.so/page']];
$out=agent_response('{"answer":"[S1] [S9]","sources":["unknown"],"todos":[{"title":"권한 없음","source":"S9"},{"title":"보고서","source":"S1","status":"registered","due_date":"2025-02-30"}]}',$ref);
check_agent(count($out['sources'])===1 && !isset($out['sources']['S1']['text']) && str_contains($out['answer'],'확인 필요'),'only known references');
check_agent(count($out['todos'])===1 && $out['todos'][0]['status']==='suggested' && $out['todos'][0]['due_date']===null,'reject invented source and execution status');
