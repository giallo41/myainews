<?php
// Only used by the staging package. No credentials, production reads or network fallback.
declare(strict_types=1);
require_once __DIR__.'/staging-notion.php';

function staging_init(): void
{
    if (store_exists('staging-ready')) return;
    store_update('staging-ready',function($ready) {
        if ($ready) return $ready;
        store_write('ast-todo-token',['token'=>'offline']);
        store_write('calendar-defaults',[
            'personal'=>'https://calendar.google.com/calendar/ical/demo/public/basic.ics',
            'work'=>'https://ast-plan.teia.kr/api/feed/demo.ics',
        ]);
        store_write('notion-config',['token'=>'mock-notion','parents'=>['work'=>'parent2','gratitude'=>'parent1']]);
        $pages = [];
        foreach (['제품 검토 회의에서 모바일 화면 개선안을 논의했습니다. 변경 전후 화면을 비교해 팀과 공유하기로 했습니다.',
                  '데모 시나리오 초안 검토를 마쳤습니다. 다음 회의에서는 사용자 의견을 정리합니다.'] as $i=>$text) {
            $id = 'day'.$i;
            $pages[$id] = ['id'=>$id,'parent'=>['page_id'=>'parent2'],'title'=>date('Y-m-d',strtotime("-$i days")),
                'block'=>['type'=>'paragraph','parent'=>['page_id'=>$id],'id'=>'p'.$id,
                'paragraph'=>['rich_text'=>[['type'=>'text','plain_text'=>$text,'text'=>['content'=>$text]]]]]];
        }
        store_write('mock-pages',$pages);
        store_write('stage-tasks',[
            'demo1'=>['id'=>'demo1','done'=>false,'title'=>'사용자 의견 분류','priority'=>3,'due_date'=>date('Y-m-d'),'due_time'=>'14:00'],
            'demo2'=>['id'=>'demo2','done'=>true,'title'=>'데모 시나리오 검토','priority'=>2,'due_date'=>date('Y-m-d')],
        ]);
        return ['initialized'=>true];
    });
}

function staging_todos(string $method, string $url, array $input): array
{
    if ($method==='GET') return [200,json_encode(array_values(store_read('stage-tasks',[])))];
    $id = basename($url);
    store_update('stage-tasks',function($tasks) use ($id,$method,$input) {
        if ($method==='POST' && $id==='todos') {
            $key = bin2hex(random_bytes(8));
            $tasks[$key] = ['id'=>$key,'done'=>false]+$input;
        } elseif ($method==='POST' && $id==='links') {
            $tasks[basename(dirname($url))]['links'][] = $input;
        } elseif ($method==='PATCH' && isset($tasks[$id])) {
            $tasks[$id] = array_replace($tasks[$id],$input);
        } elseif ($method==='DELETE') {
            unset($tasks[$id]);
        }
        return $tasks;
    });
    return [204,''];
}

function staging_reply(array $request): string
{
    if (isset($request['search'])) {
        $terms = match(true) {
            str_contains($request['search'],'고객')=>['사용자','피드백','의견'],
            str_contains($request['search'],'보고')=>['리포트','결론','공유'],
            str_contains($request['search'],'회의')=>['미팅','검토','데모'],
            default=>['모바일','화면','개선'],
        };
        return json_encode(compact('terms'));
    }
    $records = $request['records'] ?? [];
    $id = array_key_first($records);
    $answer = match ($request['task']) {
        '오늘의 브리핑'=>"오늘의 브리핑\n선택 자료에서 오늘 일정과 마감 업무를 먼저 확인하세요.",
        '주간 업무보고서 초안'=>"주간 업무보고서 초안\n".date('Y-m-d',strtotime('monday this week')).' ~ '.date('Y-m-d')."\n\n주요 활동과 검토 자료",
        '할 일 추천'=>'회의 후속 조치를 검토하고 원하는 항목을 승인하세요.',
        default=>'업무 대화 · '.($request['question'] ?? ''),
    };
    foreach (array_slice($records,0,12,true) as $key=>$row) {
        $answer .= "\n\n".$row[1]." [$key]\n".mb_substr($row[2],0,130);
    }
    $memories = [];
    if ($request['task']==='업무 대화' && !empty($request['question'])) {
        $memories[] = ['title'=>'업무 대화에서 남긴 요청','kind'=>'선호',
            'text'=>mb_substr($request['question'],0,800),'tags'=>'스테이징, 업무'];
    }
    $todos = [];
    if ($id && $request['task']==='할 일 추천') {
        $todos[] = ['title'=>'검토 내용 정리 및 팀 공유','reason'=>'선택한 자료의 후속 검토를 위한 예시입니다.',
            'priority'=>2,'due_date'=>date('Y-m-d',strtotime('+1 day')),'source'=>$id];
    }
    return json_encode(['answer'=>"[모의 응답]\n".$answer,'todos'=>$todos,'memories'=>$memories]);
}

function http_request(string $method,string $url,array $headers=[],?string $body=null,int $timeout=30,bool $follow=true): array
{
    if (str_starts_with($url,'https://api.notion.com/v1/')) return mock_notion($method,$url,$headers,$body);
    $p = json_decode($body ?? '{}',true);
    if (str_starts_with($url,'https://ast-plan.teia.kr/api/todos')) return staging_todos($method,$url,$p);
    $open = str_starts_with($url,'https://api.openai.com/');
    if (!$open && !str_starts_with($url,'https://generativelanguage.googleapis.com/')) return [503,''];
    if ($method==='GET') {
        return [200,json_encode($open ? ['data'=>[['id'=>'gpt-4o-mini'],['id'=>'gpt-4.1']]]
            : ['models'=>array_map(fn($id)=>['name'=>'models/'.$id,'supportedGenerationMethods'=>['generateContent']],
                ['gemini-2.5-flash','gemini-2.5-pro'])])];
    }
    $text = '[모의 응답] 스테이징에서 대화 전송을 확인했습니다.';
    if (isset($p['instructions']) || isset($p['systemInstruction'],$p['generationConfig']['maxOutputTokens'])) {
        $text = staging_reply(json_decode($p['input'][0]['content'] ?? $p['contents'][0]['parts'][0]['text'],true));
    } elseif (isset($p['messages']) || isset($p['systemInstruction'])) {
        $receipt = isset($p['messages'][1]['content'][1]['image_url']) || isset($p['contents'][0]['parts'][1]['inlineData']);
        $text = json_encode($receipt ? ['amount'=>8000,'title'=>'예시 카페','category'=>'카페','date'=>date('Y-m-d')]
            : ['title'=>'[예시] AI 서비스 검토','kind'=>'news','english'=>'Sample summary.','korean'=>'테스트용 예시 요약입니다.',
               'implications'=>['서비스 검토 예시'],'actions'=>['시나리오 검토'],'keywords'=>['AI','서비스']]);
    }
    if (!$open) return [200,json_encode(['candidates'=>[['content'=>['parts'=>[['text'=>$text]]]]]])];
    if (isset($p['messages'])) return [200,json_encode(['choices'=>[['message'=>['content'=>$text]]]])];
    return [200,json_encode(['output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]]]])];
}

function source_download(string $url): array
{
    return [str_repeat('Staging article for workflow testing only. ',25),'text/plain'];
}

function dashboard_fetch(string $url): string
{
    $host = parse_url($url,PHP_URL_HOST);
    if ($host==='bibleqt.org') return json_encode(['qt'=>['date'=>date('Y-m-d'),'title'=>'오늘의 묵상 예시','reference'=>'테스트','passage'=>'샘플 묵상 카드입니다.']]);
    if ($host==='query1.finance.yahoo.com') {
        $symbol = rawurldecode(basename(parse_url($url,PHP_URL_PATH)));
        $price = ['^IXIC'=>21000,'KRW=X'=>1400,'EURKRW=X'=>1600][$symbol] ?? 120;
        $meta = ['symbol'=>$symbol,'currency'=>preg_match('/\.K[QS]$/',$symbol)?'KRW':'USD','instrumentType'=>'EQUITY',
            'regularMarketTime'=>time(),'regularMarketPrice'=>$price,'previousClose'=>$price-1];
        return json_encode(['chart'=>['result'=>[compact('meta')]]]);
    }
    $personal = $host==='calendar.google.com';
    $ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\n";
    foreach (['today','tomorrow'] as $when) {
        $day = date('Ymd',strtotime($when));
        $time = $personal ? '080000' : '103000';
        $title = $personal ? '아침 산책' : ($when==='today' ? '제품 검토 회의' : '사용자 피드백 회의');
        $ics .= "BEGIN:VEVENT\r\nUID:$day\r\nDTSTART:".$day."T$time\r\nDURATION:PT30M\r\nSUMMARY:$title\r\nEND:VEVENT\r\n";
    }
    return $ics."END:VCALENDAR\r\n";
}
