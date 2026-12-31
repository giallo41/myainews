<?php
// Only used by the staging package. No credentials, production reads or network fallback.
declare(strict_types=1);
require_once __DIR__.'/staging-notion.php';

function staging_init(): void
{
    if (!store_exists('staging-ready')) staging_seed();
    staging_morning();
    if (!store_exists('stage-retention-seed')) {
        store_update('stage-retention-seed',function($ready) {
            if ($ready) return $ready;
            store_update('link-archive',function($rows) {
                $saved = strtotime('-60 days');
                $url = 'https://example.org/onboarding';
                $id = hash('sha256',$url);
                $sample = compact('id','url','saved') + [
                    'kind'=>'news','title'=>'[예시] 온보딩 절차를 간소화한 서비스 사례',
                    'date'=>date('Y-m-d',$saved),'keywords'=>['온보딩','가입','안내'],
                    'mentions'=>['온보딩'=>2,'가입'=>1,'안내'=>1],
                    'summary'=>['model'=>'STAGING','scope'=>'보관 기간 확인용 모의 데이터',
                        'korean'=>'가입 과정에서 필수 입력 항목을 줄이고 첫 사용 안내를 개선한 온보딩 사례입니다.',
                        'english'=>'A sample onboarding flow with fewer required fields and clearer guidance.',
                        'implications'=>['첫 사용 과정에서 이탈이 많은 단계를 파악할 수 있습니다.'],
                        'actions'=>['온보딩 단계별 이탈률을 비교합니다.']],
                ];
                return [$id=>$sample]+$rows;
            });
            return true;
        });
    }
    if (!store_exists('stage-rag-seed')) {
        store_update('stage-rag-seed',function($ready) {
            if ($ready) return $ready;
            if (!store_exists('rag-settings')) store_write('rag-settings',['morning'=>true]);
            store_update('link-archive',function($rows) {
                $id = hash('sha256','rag-demo-news');
                $rows[$id] = [
                    'id'=>$id,'url'=>'https://example.org/mobile-review','kind'=>'news',
                    'title'=>'[예시] 모바일 화면 개선을 위한 사용자 테스트',
                    'date'=>date('Y-m-d'),'saved'=>time(),'keywords'=>['모바일','화면','사용자'],
                    'mentions'=>['모바일'=>2,'화면'=>2,'사용자'=>1],
                    'summary'=>['model'=>'STAGING','scope'=>'모의 데이터',
                        'korean'=>'사용자 의견으로 모바일 화면의 탐색 단계를 줄이는 제품 검토 사례입니다.',
                        'english'=>'An example of improving mobile navigation with user feedback.',
                        'implications'=>['화면 개선에 앞서 사용자가 이탈하는 단계를 확인합니다.'],
                        'actions'=>['제품 검토 회의에서 변경 전후 화면과 탐색 단계를 비교합니다.']],
                ];
                return $rows;
            });
            return true;
        });
    }
}

function staging_seed(): void
{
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

function staging_morning(): void
{
    if (!store_exists('stage-overdue-seed')) {
        store_update('stage-overdue-seed',function($ready) {
            if ($ready) return $ready;
            store_update('stage-tasks',function($tasks) {
                foreach ([8=>'파트너사 계약 조건 확인',4=>'분기별 비용 내역 검토',2=>'디자인팀에 수정 요청 전달'] as $days=>$title) {
                    $id = 'overdue'.$days;
                    $tasks[$id] ??= compact('id','title') + ['done'=>false,'priority'=>2,'due_date'=>date('Y-m-d',strtotime("-$days days"))];
                }
                return $tasks;
            });
            return true;
        });
    }
    if (!store_exists('stage-morning-seed')) {
        store_update('stage-morning-seed',function($ready) {
            if ($ready) return $ready;
            store_update('stage-tasks',function($tasks) {
                foreach ([
                    ['고객사에 견적 수정본 보내기','yesterday','17:00',3],
                    ['모바일 화면 비교 자료 준비','today','10:00',3],
                    ['사용자 의견 요약 공유','today','16:00',2],
                    ['다음 주 데모 일정 조율','+3 days','11:00',2],
                ] as $i=>[$title,$when,$due_time,$priority]) {
                    $id = 'morning'.$i;
                    $tasks[$id] ??= compact('id','title','due_time','priority') +
                        ['done'=>false,'due_date'=>date('Y-m-d',strtotime($when))];
                }
                return $tasks;
            });
            if (!store_exists('morning-enabled')) store_write('morning-enabled',true);
            return ['initialized'=>true];
        });
    }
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
    if ($request['task']==='아침 업무 브리핑') {
        $focus = [];
        $follow = null;
        $reasons = [
            '파트너사 계약 조건 확인'=>'계약 조건 중 아직 합의하지 않은 조항을 정리하세요.',
            '분기별 비용 내역 검토'=>'예산과 실제 지출의 차이를 확인하세요.',
            '디자인팀에 수정 요청 전달'=>'제품 검토 회의 전에 수정할 항목을 공유하세요.',
            '고객사에 견적 수정본 보내기'=>'기한이 지난 건입니다. 발송 여부를 확인하고 고객사에 회신하세요.',
            '모바일 화면 비교 자료 준비'=>'10시 30분 제품 검토 회의에서 변경 전후 화면을 비교할 수 있게 정리하세요.',
            '사용자 의견 요약 공유'=>'내일 회의에서 결정할 항목을 추려 팀에 먼저 공유하세요.',
            '사용자 의견 분류'=>'내일 피드백 회의에 쓸 의견을 주제별로 묶어 두세요.',
        ];
        foreach ($records as $source=>[$kind,$title,$body]) {
            if ($kind==='AST Plan 할 일' && count($focus)<3) {
                $reason = $reasons[$title] ?? '마감과 중요도를 확인하고 다음 작업을 정하세요.';
                $focus[] = compact('source','title','reason');
            }
            if ($kind==='업무 일정' && str_contains($body,'사용자 피드백 회의')) {
                $follow = ['source'=>$source,'text'=>'내일 사용자 피드백 회의에서 결정해야 할 쟁점과 담당자를 미리 확인하세요.'];
            }
        }
        $summary = $focus ? '오늘은 ‘'.$focus[0]['title'].'’부터 시작하세요.' : '오늘의 업무 일정과 최근 노트를 확인하세요.';
        if (in_array('모바일 화면 비교 자료 준비',array_column($focus,'title'),true))
            $summary .= ' 제품 검토 회의 전에는 모바일 화면 비교 자료를 준비하세요.';
        foreach ($records as $source=>[$kind,$title,$body]) {
            if ($kind==='뉴스 요약') {
                $follow = ['source'=>$source,'text'=>'제품 검토 회의 전, 모바일 화면 개선 사례와 사용자 의견을 비교하세요.'];
                break;
            }
        }
        return json_encode(compact('summary','focus','follow'));
    }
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
    if (!$personal) {
        $ics .= "BEGIN:VEVENT\r\nUID:mobile\r\nDTSTART:".date('Ymd',strtotime('-3 days'))."T110000\r\nDURATION:PT30M\r\nSUMMARY:모바일 화면 개선 회의\r\nEND:VEVENT\r\n";
        $ics .= "BEGIN:VEVENT\r\nUID:review\r\nDTSTART:".date('Ymd')."T150000\r\nDURATION:PT30M\r\nSUMMARY:개발팀 진행 상황 공유\r\nEND:VEVENT\r\n";
    }
    return $ics."END:VCALENDAR\r\n";
}
