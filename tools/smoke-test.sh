#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
# Always use a throwaway web root. Stub only the outbound provider transport.
work=$(mktemp -d)
mkdir -p "$work/public/data" "$work/tools"
cp -R public/api "$work/public/"
cp public/reset.php public/index.html "$work/public/"
cp -R public/assets "$work/public/"
cp tools/fixtures/notion.php "$work/tools/"
cp tools/write-config.php "$work/tools/"
cd "$work"
# Replace the calendar transport in the temporary copy only.
php -r '$f="public/api/lib/dashboard.php";file_put_contents($f,str_replace("function dashboard_fetch(","function unused_dashboard_fetch(",file_get_contents($f)));'
APP_PASSWORD=test-pass OPENAI_API_KEY=mock GEMINI_API_KEY=mock INGEST_TOKEN=test-token php tools/write-config.php
cat > public/api/lib/http.php <<'PHP'
<?php
require APP_ROOT.'/../tools/notion.php';
function dashboard_fetch(string $url): string {
    $title=str_contains($url,'calendar.google.com') ? 'PRIVATE-CANARY' : '업무 일정 테스트';
    $day=date('Ymd');
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:test\r\nDTSTART:".$day."T090000\r\nDTEND:".$day."T100000\r\nSUMMARY:$title\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
}
function http_request($method,$url,$headers,$body,$timeout) {
    if (str_starts_with($url,'https://api.notion.com/v1/')) return mock_notion($method,$url,$headers,$body);
    if (str_starts_with($url,'https://ast-plan.teia.kr/api/todos')) {
        if (!in_array('Authorization: Bearer mock-ast', $headers, true)) return [401,''];
        $rows=store_read('mock-ast',[]);
        if ($method==='GET') return [200,json_encode(array_values($rows))];
        $id=basename($url);
        if ($method==='POST') {
            $id=(string)(count($rows)+1);
            $rows[$id]=['id'=>$id,'done'=>false]+json_decode($body,true);
        } elseif ($method==='PATCH') {
            $rows[$id]=array_replace($rows[$id],json_decode($body,true));
        } elseif ($method==='DELETE') unset($rows[$id]);
        store_write('mock-ast',$rows);
        return [204,''];
    }
    $payload = json_decode($body ?? '{}', true);
    if ($method==='GET' && str_contains($url,'/models')) {
        if (str_contains($url,'openai.com')) return [200,'{"data":[{"id":"gpt-4o-mini"},{"id":"gpt-test"},{"id":"gpt-image"},{"id":"gpt-unavailable"}]}'];
        return [200,'{"models":[{"name":"models/gemini-2.5-flash","supportedGenerationMethods":["generateContent"]},{"name":"models/gemini-test","supportedGenerationMethods":["generateContent"]}]}'];
    }
    if (isset($payload['instructions']) || isset($payload['systemInstruction']) && isset($payload['generationConfig']['maxOutputTokens'])) {
        $open=isset($payload['instructions']);
        $context=json_decode($payload['input'][0]['content'] ?? $payload['contents'][0]['parts'][0]['text'],true);
        if (str_contains(json_encode($context),'PRIVATE-CANARY')) return [400,''];
        $answer=json_encode(['answer'=>'브리핑 결과 [S1] '.count($context['previous'] ?? []).'회',
          'sources'=>['S1'],'todos'=>[['title'=>'제안 업무','priority'=>3,'source'=>'S1','reason'=>'회의 후속 조치']]]);
        $out=json_decode($answer,true);
        $out['memories']=[['kind'=>'선호','title'=>'기억제안','text'=>'주간 결론 먼저','approved'=>true]];
        if(isset($context['search'])) {
            if(array_keys($context)!==['search','format']) return [400,''];
            $out=['terms'=>['후속','회의']];
        }
        if(isset($context['records']['S1']) && $context['records']['S1'][0]==='AI Memory') $out['answer']=$context['records']['S1'][2].' [S1]';
        if (($context['task'] ?? '')==='아침 업무 브리핑') {
            if (!$open || $payload['store']!==false || empty($context['records']) ||
                !empty($context['previous']) || ($context['outputFormat'] ?? '')!=='JSON') return [400,''];
            if (($context['noteInfo']['weeks'] ?? 0)===2) {
                $notes=array_filter($context['records'],fn($r)=>$r[0]==='Notion 업무노트');
                if (count($notes)!==14 || !in_array("업무노트 13",array_column($notes,2),true) ||
                    in_array("업무노트 14",array_column($notes,2),true)) return [400,''];
            }
            if ($payload['model']==='gpt-unavailable') return [400,''];
            if ($context['records']['S1'][1]==='예시 회의 자료 준비') {
                if ($context['profile']!==[] || count($context['records'])!==1 || $payload['model']!=='gpt-test') return [400,''];
            } elseif (($context['profile']['role'] ?? '')!=='담당자') return [400,''];
            $out = ['summary'=>'아침 테스트','focus'=>[['source'=>'S999','title'=>'가짜'],['source'=>'S1','title'=>'준비','reason'=>'근거']]];
        }
        $answer=json_encode($out);
        $result=$open ? ['output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$answer]]]]]
            : ['candidates'=>[['content'=>['parts'=>[['text'=>$answer]]]]]];
        return [200,json_encode($result)];
    }
    if ($url==='https://api.openai.com/v1/responses') {
        $turns=$payload['input'];
        if ($payload['store']!==false || !in_array('Authorization: Bearer mock',$headers,true)) return [403,''];
        if ($turns[0]['content']==='limit') return [429,''];
        $text=$payload['model'].' '.implode(',',array_column($turns,'role'));
        return [200,json_encode(['output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>$text]]]]])];
    }
    if (isset($payload['contents']) && !isset($payload['systemInstruction'])) {
        if (!in_array('x-goog-api-key: mock',$headers,true)) return [403,''];
        $text=implode(',',array_column($payload['contents'],'role'));
        return [200,json_encode(['candidates'=>[['content'=>['parts'=>[['thought'=>true,'text'=>'hidden'],['text'=>$text]]]]]])];
    }
    $instructions = $payload['messages'][0]['content'] ?? $payload['systemInstruction']['parts'][0]['text'];
    if (is_file(APP_ROOT.'/check-prompt') && (strpos($instructions, 'custom request') === false || strpos($instructions, 'keywords:') === false)) {
        throw new Exception('Missing prompt or output contract');
    }
    $summary = json_encode(['title'=>'Research report', 'kind'=>'paper','english'=>'A study of retrieval.','korean'=>'검색 모델을 분석한 연구입니다.','implications'=>['검색 품질을 평가할 필요가 있습니다.'],'actions'=>['검색 정확도를 비교합니다.'],'keywords'=>['retrieval','research']]);
    if (isset($payload['messages'][1]['content'][1]['image_url']) || isset($payload['contents'][0]['parts'][1]['inlineData'])) {
        $summary=json_encode(['amount'=>17300,'title'=>'테스트 상점','category'=>'장보기','date'=>date('Y-m-d')]);
    }
    $result = strpos($url, 'openai.com') !== false
        ? ['choices'=>[['message'=>['content'=>$summary]]]]
        : ['candidates'=>[['content'=>['parts'=>[['text'=>$summary]]]]]];
    return [200,json_encode($result)];
}
PHP
php -S 127.0.0.1:8089 -t public >server.log 2>&1 &
pid=$!
trap 'kill "$pid" 2>/dev/null || true; cd /; rm -rf "$work"' EXIT
base=http://127.0.0.1:8089/api
sleep 1
kill -0 "$pid"
check(){
  local name=$1 path=$2 expected=$3
  shift 3
  result=$(curl -sS --max-time 10 -b cookies -c cookies -H 'Content-Type: application/json' "$@" "$base/$path")
  [[ "$result" == *"$expected"* ]] || { echo "FAIL $name $result"; exit 1; }
  echo "PASS $name"
}
check health health.php '"dataWritable":true'
check quotes-protected 'stock.php?market=US&ticker=AAPL' '로그인이 필요'
check wealth-protected wealth.php '로그인이 필요' -d '{}'
check daily-protected 'wealth.php?daily=1' 'Unauthorized' -d '{}'
check daily 'wealth.php?daily=1' '{"ok":true}' -H 'X-Ingest-Token: test-token' -d '{}'
check todo-protected todos.php '로그인이 필요'
check token-protected 'todos.php?configure=1' 'Unauthorized' -d 'mock-ast'
check worknote-protected work-notes.php '로그인이 필요' -d '{}'
check notion-protected notion.php '로그인이 필요' -d '{}'
check notion-token 'notion.php?configure=1' 'Unauthorized' -d 'mock-notion'
check workspace-protected workspace.php '로그인이 필요'
check knowledge-protected knowledge.php '로그인이 필요' -d '{"action":"search"}'
check morning-model-protected morning-model.php '로그인이 필요'
check morning-protected morning.php '로그인이 필요' -d '{"action":"open"}'
check agent-protected agent.php '로그인이 필요' -d '{"action":"list"}'
check chat-protected 'chat.php?provider=openai' '로그인이 필요' -d '{}'
check desk-protected organizer.php '로그인이 필요'
check dashboard-protected dashboard.php '로그인이 필요'
check ocr-protected receipt.php '로그인이 필요' -d '{}'
check feeds-protected calendar-defaults.php 'Unauthorized' -d '{}'
check unauthorized archive.php '로그인이 필요'
check retired ingest.php '종료'
check protected 'archive.php?cleanup=1' 'Unauthorized' -d '{}'
check locked password.php '로그인이 필요' -d '{}'
check login login.php '"loggedIn":true' -d '{"password":"test-pass"}'
check memory organizer.php '"verse":{"ref":'
check layout-invalid organizer.php '위젯' -d '{"action":"layout","layout":[[],[],[],[],[]]}'
check layout-save organizer.php '"layout":[["tasks"]' -d '{"action":"layout","layout":[["tasks"],["markets","agenda"],["money","news"],["scripture","notes"],[]]}'
check layout-load organizer.php '"layout":[["tasks"]'
check layout-reset organizer.php '"layout":[["markets"]' -d '{"action":"layout","layout":[["markets"],["agenda","tasks"],["money","news"],["scripture","notes"],[]]}'
check category-list organizer.php '"income":["급여","이자","배당","연금","기타"],"expense":["장보기","외식","카페","쇼핑","생활","교통","유틸리티","차량운영","보험","기부헌금","투자","저축","문화","SW구독","기타"]'
check loan organizer.php '"kind":"loan"' -d '{"action":"save","kind":"loan","title":"대출","category":"기타","amount":300,"date":"2026-01-01"}'
check negative-net wealth.php '"net":-300' -d '{}'
loanId=$(php -r 'require "public/api/_bootstrap.php"; echo array_key_first(store_read("organizer"));')
check remove-loan organizer.php '"items":[]' -d "{\"action\":\"delete\",\"id\":\"$loanId\"}"
check after-payoff wealth.php '"net":0' -d '{}'
check todo-local todos.php '"connected":false'
check bad-token 'todos.php?configure=1' '토큰' -H 'X-Ingest-Token: test-token' -d 'invalid'
check todo-setup 'todos.php?configure=1' '"ok":true' -H 'X-Ingest-Token: test-token' -d 'mock-ast'
check todo-create todos.php '"ok":true' -d '{"action":"create","title":"test","due_date":"2026-12-23","due_time":"15:00","priority":3}'
check todo-read todos.php '"title":"test"'
check todo-invalid todos.php '시간' -d '{"action":"edit","id":"1","due_time":"25:01"}'
check todo-patch todos.php '"ok":true' -d '{"action":"edit","id":"1","done":true}'
check todo-done todos.php '"done":true'
check todo-remove todos.php '"ok":true' -d '{"action":"delete","id":"1"}'
check todo-empty todos.php '"items":[]'
check tasks organizer.php '"kind":"todo"' -d '{"action":"tasks","title":"회의 준비","date":"2025-01-01"}'
check note organizer.php '테스트' -d '{"action":"save","kind":"note","gratitude":"테스트","date":"2025-01-01"}'
check worknote-local work-notes.php '"key"' -d '{"action":"add","date":"2025-01-07","key":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","text":"첫 회의\n본문"}'
check worknote-offline work-notes.php '"text":"첫 회의' -d '{"action":"list","date":"2025-01-07"}'
check notion-setup 'notion.php?configure=1' '"connected":true' -H 'X-Ingest-Token: test-token' -d 'mock-notion'
check notion-check notion.php '업무노트 연결됨' -d '{"action":"check"}'
check notion-pending notion.php '"status":"pending"' -d '{"action":"pull","date":"2025-01-01"}'
check notion-new notion.php '"page":"day0"' -d '{"action":"sync","date":"2025-01-01"}'
check notion-empty notion.php '"status":"empty"' -d '{"action":"sync","date":"2025-01-01"}'
check notion-edit organizer.php '수정' -d '{"action":"save","kind":"note","gratitude":"수정","work":"업무","date":"2025-01-01"}'
check notion-update notion.php '"page":"day1"' -d '{"action":"sync","date":"2025-01-01"}'
php -r 'require "public/api/_bootstrap.php"; $p=store_read("mock-pages"); if(count($p)!==2 || $p["day0"]["title"]!=="2025-01-01 (수)" || $p["day0"]["block"]["paragraph"]["rich_text"][0]["plain_text"]!=="수정") exit(1); $p["day0"]["block"]["paragraph"]["rich_text"][0]["plain_text"]="모바일"; store_write("mock-pages",$p);'
check notion-pull notion.php '모바일' -d '{"action":"pull","date":"2025-01-01"}'
check notion-import organizer.php '"gratitude":"모바일"'
check notion-stale organizer.php '다른 곳' -d '{"action":"save","kind":"note","date":"2025-01-01","previous":{"gratitude":"수정","work":"업무"}}'
check note-conflict organizer.php '사이트' -d '{"action":"save","kind":"note","date":"2025-01-01","gratitude":"사이트","work":"업무"}'
php -r 'require "public/api/_bootstrap.php"; $p=store_read("mock-pages"); $p["day0"]["block"]["paragraph"]["rich_text"][0]["plain_text"]="원격"; store_write("mock-pages",$p);'
check notion-conflict notion.php '"status":"conflict"' -d '{"action":"sync","date":"2025-01-01"}'
check notion-stale-choice notion.php '"status":"conflict"' -d '{"action":"resolve","field":"gratitude","choice":"local","local":"사이트","remote":"이전","date":"2025-01-01"}'
check notion-resolve notion.php '"value":"원격"' -d '{"action":"resolve","field":"gratitude","choice":"remote","local":"사이트","remote":"원격","date":"2025-01-01"}'
check invalid-entry organizer.php '금액' -d '{"action":"save","kind":"income","date":"2026-01-01","category":"급여","amount":-1,"title":"test"}'
check link dashboard.php 'notion.so' -d '{"notion":"https://www.notion.so/notes"}'
check ocr-image-required receipt.php '사진' -H 'X-Receipt: confirm' -d '{}'
check empty archive.php '"items":[]'
check invalid archive.php '공개된' -d '{"url":"file:///tmp/a"}'
check model settings.php 'openai'
check workspace-empty workspace.php '"links":[]'
check workspace-external workspace.php 'chatgpt.com/ 주소' -d '{"action":"save","title":"bad","url":"https://chatgpt.com.example.org/c/123"}'
check workspace-share workspace.php '공유 링크' -d '{"action":"save","title":"bad","url":"https://chatgpt.com/share/test"}'
check workspace-create workspace.php '"url":"https://chatgpt.com/g/g-p-123-업무/project"' -d '{"action":"save","title":"업무","url":"https://chatgpt.com/g/g-p-123-업무/project/?test=1"}'
check workspace-duplicate workspace.php '이미 등록' -d '{"action":"save","title":"다른 이름","url":"https://chatgpt.com/g/g-p-123-업무/project"}'
linkid=$(php -r 'require "public/api/_bootstrap.php"; echo array_key_first(store_read("chatgpt-links"));')
check workspace-edit workspace.php '"kind":"conversation"' -d "{\"action\":\"save\",\"id\":\"$linkid\",\"title\":\"대화\",\"url\":\"https://chatgpt.com/g/g-p-123-test/c/test-123\"}"
check workspace-load workspace.php '"title":"대화"'
check workspace-delete workspace.php '"links":[]' -d "{\"action\":\"delete\",\"id\":\"$linkid\"}"
check chat-models 'chat.php?provider=gemini' 'gemini-test'
check chat-openai 'chat.php?provider=openai' '"text":"gpt-test user,assistant,user"' -d '{"model":"gpt-test","messages":["a","b","c"]}'
check chat-gemini 'chat.php?provider=gemini' '"text":"user,model,user"' -d '{"model":"gemini-test","messages":["a","b","c"]}'
check chat-role 'chat.php?provider=openai' '메시지' -d '{"model":"gpt-test","messages":[{"role":"system"}]}'
check chat-invalid 'chat.php?provider=openai' '모델 목록' -d '{"model":"gpt-image","messages":["a"]}'
check chat-limit 'chat.php?provider=openai' '한도' -d '{"model":"gpt-test","messages":["limit"]}'
check agent-profile agent.php '담당자' -d '{"action":"profile","role":"담당자"}'
check agent-feeds dashboard.php '"personal":true' -d '{"personal":"https://calendar.google.com/calendar/ical/test/public/basic.ics","work":"https://ast-plan.teia.kr/api/feed/mock.ics"}'
check agent-work agent.php '업무 일정 테스트' -d '{"action":"source","source":"work"}'
check agent-personal agent.php 'PRIVATE-CANARY' -d '{"action":"source","source":"personal"}'
day=$(php -r 'require "public/api/_bootstrap.php"; echo date("Y-m-d");')
check agent-note organizer.php '후속' -d "{\"action\":\"save\",\"kind\":\"note\",\"date\":\"$day\",\"work\":\"회의 후속 확인\",\"gratitude\":\"PRIVATE-CANARY\"}"
check agent-sync notion.php '"status":"synced"' -d "{\"action\":\"sync\",\"date\":\"$day\"}"
check agent-notes agent.php '회의 후속 확인' -d '{"action":"source","source":"notes"}'
revision=$(php -r 'require "public/api/_bootstrap.php";echo store_read("agent-preview-notes")["revision"];')
selection="{\"notes\":{\"indices\":[0],\"revision\":\"$revision\"}}"
check agent-stale agent.php '새로고침' -d '{"action":"run","mode":"brief","selection":{"notes":{"indices":[0],"revision":"stale"}}}'
check agent-unknown-index agent.php '선택 항목' -d "{\"action\":\"run\",\"mode\":\"brief\",\"selection\":{\"notes\":{\"indices\":[99],\"revision\":\"$revision\"}}}"
check agent-brief agent.php '"status":"suggested"' -d "{\"action\":\"run\",\"mode\":\"brief\",\"provider\":\"openai\",\"model\":\"gpt-test\",\"selection\":$selection}"
check agent-no-write todos.php '"items":[]'
read -r thread turn < <(php -r 'require "public/api/_bootstrap.php";$t=array_values(store_read("agent-history"))[0]; echo $t["id"]." ".$t["turns"][0]["id"].PHP_EOL;')
check agent-report agent.php '1회' -d "{\"action\":\"run\",\"mode\":\"weekly\",\"provider\":\"gemini\",\"model\":\"gemini-test\",\"id\":\"$thread\",\"continue\":true,\"selection\":$selection}"
check agent-search agent.php '"count":2' -d '{"action":"list","search":"브리핑 결과"}'
approval="{\"action\":\"approve\",\"id\":\"$thread\",\"turn\":\"$turn\",\"index\":0,\"title\":\"승인한 업무\""
check agent-needs-approval agent.php '승인' -d "$approval}"
check agent-approve agent.php '"status":"registered"' -d "$approval,\"approved\":true}"
check agent-replay agent.php '이미 처리' -d "$approval,\"approved\":true}"
second=$(php -r 'require "public/api/_bootstrap.php";echo array_values(store_read("agent-history"))[0]["turns"][1]["id"];')
check agent-duplicate agent.php '같은 제목' -d "${approval/$turn/$second},\"approved\":true}"
check kb-notes knowledge.php '"total":1' -d '{"action":"notes"}'
check kb-todos knowledge.php '"ok":true' -d '{"action":"todos"}'
check kb-drafts knowledge.php '"memory":0' -d '{"action":"search"}'
check kb-not-automatic knowledge.php '"total":0' -d '{"action":"search","auto":true,"query":"기억제안"}'
check kb-semantic knowledge.php '회의 후속' -d '{"action":"search","query":"미팅","expand":true,"provider":"openai"}'
check kb-chat knowledge.php '"total":2' -d '{"action":"search","filter":"chat","query":"브리핑"}'
check kb-tasks knowledge.php '승인한 업무' -d '{"action":"search","filter":"todos"}'
review="{\"thread\":\"$thread\",\"turn\":\"$turn\",\"index\":0,\"kind\":\"선호\",\"title\":\"보고서 양식\",\"text\":\"결론 먼저 작성\""
check kb-consent knowledge.php '승인' -d "$review,\"action\":\"accept\"}"
check kb-accept knowledge.php '"ok":true' -d "$review,\"action\":\"accept\",\"approved\":true}"
check kb-replay knowledge.php '이미 검토' -d "$review,\"action\":\"accept\",\"approved\":true}"
check kb-widget knowledge.php '"pending":1' -d '{"action":"widget"}'
check kb-dismiss knowledge.php '"ok":true' -d "${review/$turn/$second},\"action\":\"dismiss\"}"
check kb-memory knowledge.php '결론 먼저 작성' -d '{"action":"search","auto":true,"query":"보고서"}'
kb=$(php -r 'require "public/api/_bootstrap.php";require "public/api/lib/knowledge_search.php";$row=kb_search(["filter"=>"memory"])["rows"][0];echo json_encode([array_intersect_key($row,array_flip(["id","revision","offset"]))]);')
run="{\"action\":\"run\",\"mode\":\"brief\",\"provider\":\"openai\",\"model\":\"gpt-test\",\"knowledge\":$kb}"
check kb-context agent.php '결론 먼저 작성' -d "$run"
check kb-exclude knowledge.php '"ok":true' -d "{\"action\":\"block\",\"id\":\"m-$turn-0\",\"blocked\":true}"
check kb-stale agent.php '제외' -d "$run"
check kb-blocked knowledge.php '"total":0' -d '{"action":"search","auto":true,"filter":"memory"}'
check kb-derived knowledge.php '"total":0' -d '{"action":"search","auto":true,"query":"결론 먼저 작성"}'
check kb-remove knowledge.php '"ok":true' -d "{\"action\":\"remove\",\"id\":\"m-$turn-0\"}"
check kb-removed knowledge.php '"total":0' -d '{"action":"search","filter":"memory"}'
check agent-clear agent.php '"ok":true' -d "{\"action\":\"delete\",\"id\":\"$thread\"}"
check morning-model-list 'morning-model.php?refresh=1' '"selected":""'
[[ "$result" == *'gpt-test'* && "$result" != *'gpt-image'* ]]
[[ "$result" == *'"noteWeeks":1,'* ]]
for span in 0 13 1.5 '"2"' null; do
  check morning-week-invalid morning-model.php '분석 기간' -d "{\"action\":\"save\",\"model\":\"gpt-test\",\"noteWeeks\":$span}"
done
check morning-model-invalid morning-model.php '사용 가능한' -d '{"action":"save","model":"gpt-image"}'
check morning-model-incompatible morning-model.php '다른 모델' -d '{"action":"test","model":"gpt-unavailable"}'
check morning-model-test morning-model.php '"model":"gpt-test"' -d '{"action":"test","model":"gpt-test"}'
check morning-model-unchanged morning-model.php '"selected":""'
[[ ! -f public/data/morning-day.php ]]
check morning-off morning.php '"status":"off"' -d '{"action":"open"}'
php -r '
require "public/api/_bootstrap.php";
$items=store_read("mock-ast",[]);
foreach (["today","today","sunday this week","monday next week"] as $i=>$due) {
    $id="week".$i;
    $items[$id]=["id"=>$id,"title"=>"이번 주 점검","done"=>$i===1,"due_date"=>date("Y-m-d",strtotime($due))];
}
foreach (["late"=>8,"older"=>12,"done"=>10,"blocked"=>14] as $id=>$days) {
    $items[$id]=["id"=>$id,"title"=>"overdue-$id","done"=>$id==="done","due_date"=>date("Y-m-d",strtotime("-$days days"))];
}
store_update("knowledge",function($db){ $db["blocked"]["t-blocked"]=true; return $db; });
store_write("mock-ast",$items);'
check rag-settings knowledge.php '"morning":false' -d '{"action":"rag"}'
check rag-invalid knowledge.php '기간' -d '{"action":"rag","settings":{"news":99}}'
check rag-work knowledge.php '"ok":true' -d '{"action":"work"}'
check rag-tasks knowledge.php '"ok":true' -d '{"action":"todos"}'
check rag-week knowledge.php '"total":2' -d '{"action":"search","query":"이번 주 미완료","rag":true}'
check rag-calendar knowledge.php '업무 일정 테스트' -d '{"action":"search","query":"오늘 일정","rag":true}'
[[ "$result" != *'PRIVATE-CANARY'* ]]
php -r '
require "public/api/_bootstrap.php";
$news=["kind"=>"news","title"=>"점검 업무 테스트","date"=>date("Y-m-d",strtotime("-60 days")),"saved"=>strtotime("-60 days"),
"url"=>"https://example.org/test","keywords"=>["점검"],"summary"=>["korean"=>"점검 뉴스","english"=>"Check","actions"=>["테스트"],"implications"=>["제안"]]];
store_write("link-archive",["demo"=>$news,"expired"=>["saved"=>strtotime("-100 days"),"date"=>date("Y-m-d",strtotime("-100 days"))]+$news]);'
check archive-retained 'archive.php?id=demo' '점검 뉴스'
check archive-expired 'archive.php?id=expired' '점검 업무 테스트'
[[ "$result" != *'"summary"'* ]]
check rag-news knowledge.php '"total":1' -d '{"action":"search","filter":"news","rag":true}'
kb=$(printf '%s' "$result" | php -r '$row=json_decode(stream_get_contents(STDIN),true)["rows"][0];echo json_encode([array_intersect_key($row,array_flip(["id","revision","offset"]))]);')
run="{\"action\":\"run\",\"mode\":\"ask\",\"rag\":true,\"question\":\"점검\",\"provider\":\"openai\",\"model\":\"gpt-test\",\"knowledge\":$kb}"
check rag-cite agent.php '"source":"news"' -d "$run"
check rag-block knowledge.php '"ok":true' -d '{"action":"block","id":"a-demo","blocked":true}'
check rag-blocked-agent agent.php '제외' -d "$run"
check rag-blocked-search knowledge.php '"total":0' -d '{"action":"search","filter":"news","rag":true}'
check rag-allow knowledge.php '"ok":true' -d '{"action":"block","id":"a-demo","blocked":false}'
check rag-disable-news knowledge.php '"news":false' -d '{"action":"rag","settings":{"agent":true,"morning":true,"limit":5,"news":false,"work":30,"notes":90,"todos":0}}'
check rag-stale agent.php '제외' -d "$run"
check rag-enable-news knowledge.php '"news":30' -d '{"action":"rag","settings":{"agent":true,"morning":true,"limit":5,"news":30,"work":30,"notes":90,"todos":0}}'
check rag-short-news knowledge.php '"total":0' -d '{"action":"search","filter":"news","rag":true}'
check rag-full-news knowledge.php '"news":0' -d '{"action":"rag","settings":{"agent":true,"morning":true,"limit":5,"news":0,"work":30,"notes":90,"todos":0}}'
check rag-retained-news knowledge.php '"total":1' -d '{"action":"search","filter":"news","rag":true}'
check morning-enable morning.php '"status":' -d '{"action":"configure","enabled":true}'
if [[ "$result" == *'"early"'* ]]; then
  check morning-manual morning.php '아침 테스트' -d '{"action":"refresh"}'
fi
[[ "$result" == *'아침 테스트'* && "$result" != *'가짜'* ]]
[[ "$result" == *'점검 업무 테스트'* ]]
printf '%s' "$result" | php -r '
$data=json_decode(stream_get_contents(STDIN),true);
if ($data["counts"]["late"]!==2 || array_column($data["overdue"],"title")!==["overdue-older","overdue-late"]) exit(1);'
echo "PASS morning-overdue-list"
php -r 'require "public/api/_bootstrap.php";store_write("link-archive",[]);'
brief=$(printf '%s' "$result" | php -r 'echo json_decode(stream_get_contents(STDIN),true)["thread"];')
[[ -n "$brief" ]]
[[ "$result" == *'"model":"gpt-4o-mini"'* ]]
check morning-model-save morning-model.php '"model":"gpt-test"' -d '{"action":"save","model":"gpt-test"}'
check morning-model-persist morning-model.php '"selected":"gpt-test"'
check morning-summary-unchanged settings.php '"openai":"gpt-4o-mini"'
check morning-cache morning.php "$brief" -d '{"action":"open"}'
[[ "$result" == *'"week":2'* ]]
# A pre-upgrade briefing must not display the old all-time count as this week's count.
php -r '
require "public/api/_bootstrap.php";
$cache=store_read("morning-day");
$id=$cache["thread"];
unset($cache["tasks"]);
store_write("morning-day",$cache);
$history=store_read("agent-history");
if (isset($history[$id]["turns"][0]["morning"]["overdue"])) exit(1);
$counts=&$history[$id]["turns"][0]["morning"]["counts"];
unset($counts["week"]);
$counts["open"]=99;
store_write("agent-history",$history);'
check morning-week-upgrade morning.php '"week":2' -d '{"action":"open"}'
[[ "$result" == *"$brief"* && "$result" == *'overdue-older'* ]]
php -r 'require "public/api/_bootstrap.php";store_update("mock-ast",function($items){$items["older"]["done"]=true;return $items;});'
check morning-overdue-cache morning.php 'overdue-older' -d '{"action":"open"}'
check morning-delete agent.php '"ok":true' -d "{\"action\":\"delete\",\"id\":\"$brief\"}"
check morning-no-replay morning.php '"deleted"' -d '{"action":"open"}'
check morning-model-switch morning-model.php '"model":"gpt-unavailable"' -d '{"action":"save","model":"gpt-unavailable"}'
check morning-model-failure morning.php '다른 모델' -d '{"action":"refresh"}'
check morning-model-recover morning-model.php '"model":"gpt-test"' -d '{"action":"save","model":"gpt-test"}'
check morning-regenerate morning.php '아침 테스트' -d '{"action":"refresh"}'
[[ "$result" == *'"late":1'* && "$result" != *'overdue-older'* ]]
[[ "$result" == *'"model":"gpt-test"'* ]]
check morning-period-save morning-model.php '"model":"gpt-test"' -d '{"action":"save","model":"gpt-test","noteWeeks":2}'
check morning-period-selected morning-model.php '"noteWeeks":2'
check morning-period-cache morning.php '"weeks":1' -d '{"action":"open"}'
php -r '
require "public/api/_bootstrap.php";
$pages=store_read("mock-pages",[]);
foreach (range(1,14) as $i) {
    $id="span".$i;
    $pages[$id]=["id"=>$id,"parent"=>["page_id"=>"parent2"],"title"=>date("Y-m-d",strtotime("-$i days")),
        "block"=>["type"=>"paragraph","paragraph"=>["rich_text"=>[["plain_text"=>"업무노트 $i"]]]]];
}
store_write("mock-pages",$pages);'
check morning-batch-start morning.php '"remaining":6' -d '{"action":"refresh"}'
check morning-batch-finish morning.php '"noteInfo":{"weeks":2,"count":14}' -d '{"action":"open"}'
check morning-batch-cache morning.php '"noteInfo":{"weeks":2,"count":14}' -d '{"action":"open"}'
php -r '
require "public/api/_bootstrap.php";
if (store_read("morning-progress")) exit(1);
$pages=store_read("mock-pages",[]);
foreach (range(1,14) as $i) unset($pages["span".$i]);
store_write("mock-pages",$pages);'
check morning-disable morning.php '"off"' -d '{"action":"configure","enabled":false}'
check agent-task todos.php '승인한 업무'
check worknote-empty work-notes.php '내용을 확인' -d '{"action":"add","key":"cccccccccccccccccccccccccccccccc","date":"2025-01-07","text":" "}'
check worknote-replay work-notes.php '"key"' -d '{"action":"add","date":"2025-01-07","key":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","text":"첫 회의\n본문"}'
check worknote-mismatch work-notes.php '이미 저장' -d '{"action":"add","date":"2025-01-07","key":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","text":"다른 글"}'
for _ in 1 2; do
  check worknote-send work-notes.php '"page":"day' -d '{"action":"send","date":"2025-01-07","key":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"}'
done
check worknote-second work-notes.php '"key"' -d '{"action":"add","date":"2025-01-07","key":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","text":"두 번째 회의"}'
check worknote-new work-notes.php '"page":"day' -d '{"action":"send","date":"2025-01-07","key":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"}'
check worknote-gratitude organizer.php '"work":"업무"' -d '{"action":"save","kind":"note","field":"gratitude","gratitude":"감사 수정","previous":{"gratitude":"원격"},"date":"2025-01-01"}'
check worknote-isolated notion.php '"page":"day0"' -d '{"action":"sync","date":"2025-01-01","field":"gratitude"}'
[[ "$result" != *'"work":'* ]]
check worknote-week work-notes.php '"start":"2025-01-01"' -d '{"action":"list","date":"2025-01-07"}'
printf '%s' "$result" | php -r '
  $items=json_decode(stream_get_contents(STDIN),true)["items"];
  if (array_column($items,"title")!==["두 번째 회의","첫 회의","업무"] ||
      count(array_unique(array_column($items,"page")))!==3 || array_column($items,"text")) exit(1);'
check worknote-cutoff work-notes.php '"start":"2025-01-02"' -d '{"action":"list","date":"2025-01-08"}'
[[ "$result" != *'"legacy"'* ]]
check worknote-md work-notes.php '"key"' -d '{"action":"add","date":"2025-01-08","key":"dddddddddddddddddddddddddddddddd","format":"markdown","text":"## **검토 회의**\n\n- [ ] 자료 준비  \n    세부 항목\n"}'
check worknote-md-send work-notes.php '"page":"day' -d '{"action":"send","date":"2025-01-08","key":"dddddddddddddddddddddddddddddddd"}'
printf '%s' "$result" | php -r '
  require "public/api/_bootstrap.php";
  $id = json_decode(stream_get_contents(STDIN),true)["page"];
  $page = store_read("mock-pages")[$id];
  if (!str_ends_with($page["title"]," · 검토 회의") || $page["markdown"]!=="## **검토 회의**\n\n- [ ] 자료 준비  \n    세부 항목\n") exit(1);'
check worknote-md-list work-notes.php '"title":"검토 회의"' -d '{"action":"list","date":"2025-01-08"}'
check custom settings.php '"prompt":"custom request"' -d '{"provider":"openai","prompt":"custom request"}'
touch public/check-prompt
payload='{"url":"https://example.org/test","text":"A research paper on retrieval systems. This sample is long enough to exercise the full archive path without calling a paid API."}'
check create archive.php '"cached":false' -d "$payload"
id=$(php -r 'echo hash("sha256","https://example.org/test");')
check duplicate archive.php '"cached":true' -d "$payload"
check list archive.php '"available":true'
check detail "archive.php?id=$id" '"english":"A study'
check settings settings.php '"provider":"gemini"' -d '{"provider":"gemini"}'
check refresh archive.php '"cached":false' -d "${payload%\}},\"refresh\":true}"
check gemini "archive.php?id=$id" '"model":"gemini'
rm public/check-prompt
check restore settings.php '"prompt":"AI 산업' -d '{"provider":"gemini","prompt":""}'
check morning-model-independent morning-model.php '"selected":"gpt-test"'
check morning-model-default morning-model.php '"model":"gpt-4o-mini"' -d '{"action":"save","model":""}'
check morning-period-preserved morning-model.php '"noteWeeks":2'
check saved settings.php '"prompt":"AI 산업'
curl -fsS -c other -H 'Content-Type: application/json' -d '{"password":"test-pass"}' "$base/login.php" >/dev/null
check wrong password.php '현재 비밀번호가 올바르지' -d '{"current":"wrong","password":"another-test-pass","confirm":"another-test-pass"}'
check mismatch password.php '일치하지' -d '{"current":"test-pass","password":"another-test-pass","confirm":"different-test-pass"}'
check short password.php '12자' -d '{"current":"test-pass","password":"short","confirm":"short"}'
check change password.php '"changed":true' -d '{"current":"test-pass","password":"another-test-pass","confirm":"another-test-pass"}'
check retained session.php '"loggedIn":true'
curl -fsS -b other "$base/session.php" | grep -q '"loggedIn":false'
check signout logout.php '"loggedIn":false' -d '{}'
check previous login.php '올바르지' -d '{"password":"test-pass"}'
check changed login.php '"loggedIn":true' -d '{"password":"another-test-pass"}'
check rotate password.php '"changed":true' -d '{"current":"another-test-pass","password":"test-pass-again","confirm":"test-pass-again"}'
check cleanup 'archive.php?cleanup=1' '"ok":true' -H 'X-Ingest-Token: test-token' -d '{}'
check logout logout.php '"loggedIn":false' -d '{}'
check private "archive.php?id=$id" '로그인이 필요'
verifier=$(php -r 'echo hash("sha256","test-reset-code");')
reset_config() {
  RECOVERY_VERIFIER="$1:$verifier" APP_PASSWORD=test-pass OPENAI_API_KEY=mock GEMINI_API_KEY=mock INGEST_TOKEN=test-token php tools/write-config.php
}
reset_config "$(( $(date +%s) - 3700 ))"
reset='{"recovery":true,"current":"test-reset-code","password":"changed-after-reset","confirm":"changed-after-reset"}'
check expired password.php '만료' -d "$reset"
sleep 1
reset_config "$(date +%s)"
check invalid-code password.php '만료' -d "${reset/test-reset-code/not-the-code}"
check recover password.php '"changed":true' -d "$reset"
check still-private session.php '"loggedIn":false'
check replay password.php '만료' -d "$reset"
check reset-login login.php '"loggedIn":true' -d '{"password":"changed-after-reset"}'
check restored password.php '"changed":true' -d '{"current":"changed-after-reset","password":"test-pass-again","confirm":"test-pass-again"}'
check exit logout.php '"loggedIn":false' -d '{}'
if grep -Ei 'fatal|warning|notice|deprecated' server.log; then exit 1; fi
if [[ -n "${BROWSER_TEST:-}" ]]; then node "$BROWSER_TEST"; fi
