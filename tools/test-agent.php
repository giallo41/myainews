<?php
require __DIR__.'/../public/api/_bootstrap.php';
require __DIR__.'/../public/api/lib/morning.php';

require_once __DIR__.'/../public/api/lib/work_notes.php';

function check_agent(bool $test,string $why): void {
    if (!$test) throw new Exception($why);
    echo "PASS $why\n";
}
$deadlines = array_map(fn($due)=>['due_date'=>$due,'title'=>'점검'],[
    '2026-12-27','2026-12-28','2026-12-31','2027-01-03','2027-01-04',null,'',
]);
foreach (['2026-12-28'=>1,'2026-12-31'=>2,'2027-01-03'=>3] as $date=>$late) {
    $status = morning_task_status($deadlines,new DateTimeImmutable($date));
    check_agent(array_column($status['overdue'],'due')===array_slice(array_column($deadlines,'due_date'),0,$late),
        "overdue list excludes today, future and undated tasks on $date");
    check_agent($status['counts'] ===
        ['late'=>$late,'today'=>1,'week'=>3],"Monday through Sunday across New Year on $date");
}
check_agent(morning_task_status([['due_date'=>'2027-01-03','title'=>'점검'],[]],new DateTimeImmutable('2027-01-04'))['counts'] ===
    ['late'=>1,'today'=>0,'week'=>0],'weekly count resets on Monday without dropping past deadlines');
$today=new DateTimeImmutable('2026-12-24');
$many = array_fill(0,65,['due_date'=>'2026-12-23','title'=>'이전 할 일','memo'=>'상세 메모']);
$status = morning_task_status($many,$today);
check_agent($status['counts']['late']===65 && count($status['overdue'])===65 &&
    $status['overdue'][64]===['due'=>'2026-12-23','title'=>'이전 할 일'],'overdue list exceeds AI limit without memos');
check_agent(morning_task_status([],$today)['overdue']===[],'empty overdue list');
$mock=fn()=>['results'=>array_map(fn($d)=>['child_page'=>['title'=>$d],'id'=>$d],
    ['2026-11-24','2026-11-25 (수)','2026-12-24','2026-12-25','other'])];
check_agent(count(agent_note_index($mock,'work',$today))===2,'30 Korean calendar days inclusive');
$title = '2026-12-24 (목) 12:15 #1 · 회의';
$mock = fn($method,$path)=>str_contains($path,'start_cursor=next') ? ['results'=>[
    ['id'=>'direct','child_page'=>['title'=>'기획'],'created_time'=>'2026-12-17T15:00:00Z'],
    ['id'=>'old','child_page'=>['title'=>'지난 주'],'created_time'=>'2026-12-17T14:59:59Z'],
    ['id'=>'trash','child_page'=>['title'=>$title],'in_trash'=>true],
    ['id'=>'another','child_page'=>['title'=>'2026-12-24 (목) 14:30 #2 · 검토']],
]] : ['results'=>[['id'=>'first','child_page'=>['title'=>$title]]],'next_cursor'=>'next','has_more'=>true];
$week = work_remote($mock,'work','2026-12-18','2026-12-24');
check_agent(array_keys($week)===['first','direct','another'] && $week['direct']['date']==='2026-12-18','work pages, pagination and KST cutoff');
check_agent(count(agent_note_index($mock,'work',$today))===2,'agent includes both same-day work notes');
check_agent(work_create_page($mock,'work',['attempted'=>true,'pageTitle'=>$title])==='first','recover lost Notion creation response');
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

$notesDay = new DateTimeImmutable('2027-01-03');
$blocks = [];
foreach ([0,6,7,13,14,83,84,-1] as $age) {
    $blocks[] = ['id'=>'p'.$age,'child_page'=>['title'=>$notesDay->modify((-1*$age).' days')->format('Y-m-d')],
        'last_edited_time'=>'v1'];
}
$read = function($method,$path) use ($blocks) {
    if (str_starts_with($path,'blocks/parent/')) return ['results'=>$blocks];
    if (str_starts_with($path,'blocks/p7/')) throw new RuntimeException();
    return ['results'=>[['type'=>'paragraph','paragraph'=>['rich_text'=>[['plain_text'=>'새 본문']]]]]];
};
$cache = ['n-p0'=>['edit'=>'v1','text'=>'저장된 본문'],'n-p6'=>['edit'=>'v0','text'=>'옛 본문']];
$window = morning_note_batch($read,'parent',$notesDay,1,[],$cache,[]);
check_agent(array_column($window['rows'],'text')===['저장된 본문','새 본문'],'reuse only matching work note revisions in seven days');
$window = morning_note_batch($read,'parent',$notesDay,12,['n-p13'=>true],[],[]);
check_agent(array_column($window['rows'],'key')===['n-p0','n-p6','n-p14','n-p83'] && $window['failed']===1,
    '84-day window excludes blocked and future pages and skips a failed page');
$many = array_fill(0,84,['title'=>'2026-12-31','text'=>str_repeat('가',1600)]);
$warnings = [];
$trimmed = morning_note_rows(['rows'=>$many,'total'=>84,'failed'=>0],[],$warnings);
check_agent(count($trimmed)===84 && $warnings && array_sum(array_map(fn($n)=>mb_strlen($n['title'].$n['text']),$trimmed))<=70000,
    'share the input budget across long weeks of notes');
