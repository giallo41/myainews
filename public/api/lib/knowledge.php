<?php
declare(strict_types=1);
require_once __DIR__.'/agent_sources.php';
require_once __DIR__.'/chat.php';
require_once __DIR__.'/rag.php';

const MEMORY_TYPES = ['프로필','프로젝트','의사결정','선호','관계자','목표','교훈','미결 사항'];
const KB_SOURCES = ['memory'=>'AI Memory','chat'=>'AI 대화','news'=>'뉴스 요약','work'=>'업무 일정','notes'=>'Notion 업무노트','todos'=>'AST Plan 할 일'];

function kb_string(mixed $value, int $limit): string
{
    return desk_string($value ?? '',$limit,false);
}

function kb_memory(array $input): array
{
    $kind = $input['kind'] ?? '';
    if (!in_array($kind,MEMORY_TYPES,true)) throw new InvalidArgumentException('기억 유형을 선택하세요.');
    $title = desk_string($input['title'] ?? '',150);
    $text = desk_string($input['text'] ?? '',3000);
    $tags = kb_string($input['tags'] ?? '',160);
    return compact('kind','title','text','tags');
}

function kb_candidates(mixed $items): array
{
    $out = [];
    if (!is_array($items)) return [];
    foreach (array_slice($items,0,3) as $item) {
        if (!is_array($item)) continue;
        try { $out[] = kb_memory($item); } catch (InvalidArgumentException $e) {}
    }
    return $out;
}

function kb_chat_url(string $thread,string $turn): string
{
    return '#agent/'.$thread.'/'.$turn;
}

// Candidates only exist in the originating turn. Saving or dismissing consumes one candidate.
function kb_review(array $input): void
{
    $thread = desk_string($input['thread'] ?? '',24);
    $turn = desk_string($input['turn'] ?? '',24);
    $i = $input['index'] ?? null;
    if (!is_int($i)) throw new InvalidArgumentException('제안 번호를 확인하세요.');
    $dismiss = $input['action']==='dismiss';
    if (!$dismiss && ($input['approved'] ?? false)!==true) throw new InvalidArgumentException('기억 저장 승인이 필요합니다.');
    store_update('agent-history',function($all) use($thread,$turn,$i,$input,$dismiss) {
        $n = array_search($turn,array_column($all[$thread]['turns'] ?? [],'id'),true);
        if ($n===false || !isset($all[$thread]['turns'][$n]['memories'][$i])) {
            throw new InvalidArgumentException('이미 검토했거나 삭제된 제안입니다.');
        }
        if (!$dismiss) kb_save($input, kb_chat_url($thread,$turn),$turn.'-'.$i);
        $all[$thread]['turns'][$n]['memories'][$i] = null;
        return $all;
    });
}

function kb_save(array $input,string $origin='',string $key=''): string
{
    $memory = kb_memory($input);
    $edit = $origin==='' ? kb_string($input['id'] ?? '',64) : '';
    $id = $edit ?: 'm-'.($key ?: bin2hex(random_bytes(12)));
    store_update('knowledge',function($db) use($id,$edit,$origin,$memory,$input) {
        $old = $db['memory'][$id] ?? [];
        if ($edit && (!$old || $old['version']!==($input['version'] ?? ''))) {
            throw new InvalidArgumentException('기억이 변경되었습니다. 목록을 다시 열어 주세요.');
        }
        if ($old && !$edit) return $db;
        $db['memory'][$id] = $memory + [
            'origin'=>$old['origin'] ?? $origin,'date'=>date('Y-m-d H:i:s'),
            'version'=>bin2hex(random_bytes(8)),
        ];
        return $db;
    });
    return $id;
}

function kb_sources(string $source, array $rows, array $meta=[]): void
{
    store_update('knowledge-'.$source,function($old) use($rows,$meta){
        return ['rows'=>$rows,'updated'=>date('Y-m-d H:i')]+$meta;
    });
}

function kb_tasks(array $tasks): void
{
    $rows = [];
    foreach ($tasks as $t) {
        $row = agent_tasks([$t])[0];
        $row['text'] = explode("\n",$row['text'],2)[0]."\n".($t['memo'] ?? '');
        $rows[$row['key']] = ['date'=>$t['due_date'] ?? '','done'=>!empty($t['done'])]+$row;
    }
    kb_sources('todos',$rows);
}

// Only publish a complete snapshot. A failed or interrupted refresh keeps the prior one.
function kb_sync_notes(string $next): array
{
    $cfg = store_read('notion-config',[]);
    $parent = $cfg['parents']['work'] ?? '';
    if (!$parent) throw new RuntimeException();
    $api = fn($m,$path)=>notion_request($cfg['token'],$m,$path);
    $day = new DateTimeImmutable('today');
    $today = $day->format('Y-m-d');
    if (!$next) {
        $pages = agent_note_index($api,$parent,$day,365);
        $cache = store_read('knowledge-notes',[]);
        $previous = ($cache['parent'] ?? '')===$parent ? $cache['rows'] : [];
        $rows = $queue = [];
        foreach ($pages as $page) {
            $key = 'n-'.$page['id'];
            if ($page['edit'] && ($previous[$key]['edit'] ?? '')===$page['edit']) {
                $rows[$key] = $previous[$key];
            } else $queue[] = $page;
        }
        $state = compact('parent','today','rows','queue')+['total'=>count($pages)];
    } else {
        $state = store_read('knowledge-progress',[]);
        if (($state['next'] ?? '')!==$next || $state['parent']!==$parent || $state['today']!==$today) {
            throw new InvalidArgumentException('다른 동기화가 시작되었습니다. 다시 시도하세요.');
        }
    }
    foreach (array_splice($state['queue'],0,4) as $page) {
        $text = agent_note_text($api,$page['id']);
        if ($text!=='') {
            $key = 'n-'.$page['id'];
            $state['rows'][$key] = [
                'key'=>$key,'date'=>$page['date'],'title'=>$page['title'],'text'=>text_cut($text,16000),
                'edit'=>$page['edit'],'url'=>'https://www.notion.so/'.str_replace('-','',$page['id']),
            ];
        }
    }
    $remaining = count($state['queue']);
    $total = $state['total'];
    $cursor = $remaining ? bin2hex(random_bytes(12)) : '';
    store_update('knowledge-progress',function($old) use($next,$state,$parent,$cursor) {
        if ($next && ($old['next'] ?? '')!==$next) throw new InvalidArgumentException('동기화를 다시 시작하세요.');
        if (!$cursor) {
            kb_sources('notes',$state['rows'],compact('parent'));
            return [];
        }
        return ['next'=>$cursor]+$state;
    });
    return ['next'=>$cursor]+compact('remaining','total');
}

function kb_pending(array $history): array
{
    $items = [];
    foreach (array_reverse($history) as $thread=>$data) {
        foreach (array_reverse($data['turns']) as $t) {
            foreach ($t['memories'] ?? [] as $index=>$item) {
                if (!$item) continue;
                $items[] = $item+['thread'=>$thread,'turn'=>$t['id'],'index'=>$index,
                    'origin'=>kb_chat_url($thread,$t['id']),'date'=>$t['date']];
            }
        }
    }
    return $items;
}

function kb_documents(array $db,array $history): Generator
{
    foreach ($db['memory'] ?? [] as $key=>$row) {
        yield $key=>['source'=>'memory','url'=>'#knowledge/'.$key]+$row;
    }
    foreach ($history as $thread=>$data) {
        foreach ($data['turns'] as $t) {
            $key = 'c-'.$t['id'];
            yield $key=>['source'=>'chat','title'=>$t['question'],'text'=>$t['answer'],
                'date'=>$t['date'],'url'=>kb_chat_url($thread,$t['id']),'thread'=>$thread,
                'private'=>kb_private_turn($t),'restricted'=>kb_restricted($t,$db),'dependencies'=>$t['dependencies'] ?? []];
        }
    }
    $cutoff = date('Y-m-d',strtotime('-364 days'));
    yield from rag_news();
    foreach (['notes','todos','work'] as $source) {
        $cache = store_read('knowledge-'.$source,[]);
        if ($source==='work' && ($cache['feed'] ?? '')!==hash('sha256',rag_work_url())) continue;
        if ($source==='notes' && ($cache['parent'] ?? '')!==(store_read('notion-config',[])['parents']['work'] ?? '')) continue;
        foreach ($cache['rows'] ?? [] as $key=>$row) {
            if ($source==='notes' && $row['date']<$cutoff) continue;
            yield $key=>['source'=>$source]+$row;
        }
    }
}

function kb_restricted(array $turn,array $db): bool
{
    foreach ($turn['dependencies'] ?? [] as $id) {
        if (isset($db['blocked'][$id]) || (str_starts_with($id,'m-') && !isset($db['memory'][$id]))) return true;
    }
    return false;
}

function kb_private_turn(array $turn): bool
{
    // Earlier versions did not record every input. Require explicit inclusion for old chats.
    return $turn['private'] ?? true;
}

function kb_revision(string $id,array $row): string
{
    return hash('sha256',json_encode([$id,$row],JSON_THROW_ON_ERROR));
}

function kb_edit(array $input): void
{
    $id = desk_string($input['id'] ?? '',150);
    $action = $input['action'];
    if ($action==='remove' && (str_starts_with($id,'n-') || str_starts_with($id,'t-'))) {
        $source = str_starts_with($id,'n-')?'notes':'todos';
        store_update('knowledge-'.$source,function($cache) use($id) {
            unset($cache['rows'][$id]);
            return $cache;
        });
        return;
    }
    $history = store_read('agent-history',[]);
    store_update('knowledge',function($db) use($id,$action,$input,$history) {
        if ($action==='remove') {
            if (!isset($db['memory'][$id])) throw new InvalidArgumentException('기억을 찾을 수 없습니다.');
            unset($db['memory'][$id],$db['blocked'][$id]);
        } else {
            foreach (kb_documents($db,$history) as $key=>$row) {
                if ($key!==$id) continue;
                if (($input['blocked'] ?? null)===true) $db['blocked'][$id]=true;
                elseif (($input['blocked'] ?? null)===false) {
                    if (!empty($row['private']) || !empty($row['restricted'])) throw new InvalidArgumentException('참조가 제한된 대화입니다.');
                    unset($db['blocked'][$id]);
                } else throw new InvalidArgumentException('참조 상태를 확인하세요.');
                return $db;
            }
            throw new InvalidArgumentException('자료를 찾을 수 없습니다.');
        }
        return $db;
    });
}
