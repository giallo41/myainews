<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require_method('POST');
require __DIR__.'/lib/knowledge_search.php';
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') fail('JSON required',415);
if (($_SERVER['CONTENT_LENGTH'] ?? 0)>100000) fail('요청이 너무 큽니다.',413);
$input = read_json_body();
$action = $input['action'] ?? '';
try {
    switch ($action) {
        case 'rag':
            if (array_key_exists('settings',$input)) {
                if (!is_array($input['settings'])) fail('설정값을 확인하세요.',422);
                rag_save($input['settings']);
            }
            json_out(['settings'=>rag_settings(),'periods'=>RAG_DAYS]);
        case 'work':
            rag_sync_work();
            break;
        case 'search':
            json_out(kb_search($input));
        case 'widget':
            $db = store_read('knowledge',[]);
            $items = $db['memory'] ?? [];
            uasort($items,fn($a,$b)=>strcmp($b['date'],$a['date']));
            $recent = [];
            foreach ($items as $id=>$row) {
                if (isset($db['blocked'][$id])) continue;
                $recent[] = ['id'=>$id,'title'=>$row['title'],'kind'=>$row['kind']];
                if (count($recent)===3) break;
            }
            json_out(['recent'=>$recent,'total'=>count($items),'pending'=>count(kb_pending(store_read('agent-history',[])))]);
        case 'save':
            json_out(['id'=>kb_save($input)]);
        case 'accept':
        case 'dismiss':
            kb_review($input);
            break;
        case 'block':
        case 'remove':
            kb_edit($input);
            break;
        case 'notes':
            json_out(kb_sync_notes(kb_string($input['next'] ?? '',32)));
        case 'todos':
            kb_tasks(todo_call(store_read('ast-todo-token',[])['token'] ?? '','GET'));
            break;
        default:
            fail('지원하지 않는 작업입니다.',422);
    }
    json_out(['ok'=>true]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail(match ($action) {
        'notes'=>'Notion 업무노트를 동기화하지 못했습니다. 연결을 확인하고 다시 시도하세요.',
        'work'=>'업무 캘린더를 동기화하지 못했습니다.',
        'todos'=>'AST Plan 할 일을 동기화하지 못했습니다. 연결을 확인하세요.',
        'search'=>'검색하지 못했습니다. AI 설정을 확인하거나 일반 검색을 사용하세요.',
        default=>'변경을 저장하지 못했습니다. 잠시 후 다시 시도하세요.',
    },502);
}
