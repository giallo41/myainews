<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/organizer.php';
require __DIR__.'/lib/notion.php';

function note_error(Throwable $e): string
{
    return match ($e->getCode()) {
        401,403=>'noah_agent 토큰과 읽기·추가·수정 권한을 확인하세요.',
        404=>'Notion 페이지 또는 본문이 이동·삭제되었거나 접근 권한이 없습니다.',
        409=>'같은 이름의 페이지가 여러 개입니다. Notion에서 확인하세요.',
        412=>'사이트 노트가 변경되었습니다. 새로고침한 뒤 다시 확인하세요.',
        413=>'Notion 첫 문단이 8,000자를 넘습니다.',
        422=>'링크나 멘션이 있는 문단은 Notion에서 수정하세요.',
        429=>'Notion 요청이 많습니다. 잠시 후 다시 시도하세요.',
        default=>'Notion 연결을 확인하고 다시 시도하세요.',
    };
}

require_method('POST');
$configure = isset($_GET['configure']);
if ($configure) {
    $key = (string)cfg('ingest_token','');
    if (!$key || !hash_equals($key,$_SERVER['HTTP_X_INGEST_TOKEN'] ?? '')) fail('Unauthorized',401);
} else {
    require_login();
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required',415);
}
try {
    $input = $configure ? [] : read_json_body();
    $config = store_read('notion-config',[]);
    $token = $configure ? trim((string)file_get_contents('php://input')) : ($config['token'] ?? '');
    $api = fn($method,$path,$data=null)=>notion_request($token,$method,$path,$data);
    if (!$token) json_out(['connected'=>false,'message'=>'Notion 토큰이 설정되지 않았습니다.']);
    $action = $input['action'] ?? '';
    if ($configure || $action === 'check') {
        $api('GET','users/me');
        $parents = $config['parents'] ?? [];
        $errors = [];
        foreach (NOTE_PARENTS as $field=>$name) {
            try {
                $parents[$field] = notion_parent($api,$name,$parents[$field] ?? null);
            } catch (Throwable $e) {
                $errors[] = $name.' · '.note_error($e);
            }
        }
        store_write('notion-config',compact('token','parents'));
        if ($configure) json_out(['ok'=>true,'connected'=>!$errors]);
        json_out(['connected'=>!$errors,'message'=>$errors ? implode(' / ',$errors) : '감사노트 · 업무노트 연결됨']);
    }
    if (!in_array($action,['pull','sync','resolve'],true)) fail('요청을 확인하세요.');
    $date = desk_date($input['date'] ?? null);
    $fields = NOTE_PARENTS;
    if ($action === 'resolve' || isset($input['field'])) {
        $field = $input['field'] ?? '';
        if (!isset($fields[$field]) || ($action==='resolve' && !in_array($input['choice'] ?? '',['remote','local'],true))) fail('선택을 확인하세요.');
        $fields = [$field=>$fields[$field]];
    }
    $result = [];
    // Serialize remote writes per day without holding the shared ledger lock across HTTP calls.
    store_update('notion-days/'.$date,function($links) use (&$result,$fields,$date,$api,$config,$action,$input) {
        $id = 'note-'.$date;
        foreach ($fields as $field=>$name) {
            $parent = $config['parents'][$field] ?? null;
            if (!$parent) {
                $result[$field] = ['status'=>'error','message'=>$name.' 접근 권한을 확인한 후 설정에서 다시 연결하세요.'];
                continue;
            }
            $link = $links[$field] ?? [];
            try {
                $local = store_read('organizer',[])[$id][$field] ?? '';
                if ($action === 'resolve' && ($input['local'] ?? null) !== $local) throw new RuntimeException('',412);
                $before = $link;
                $item = notion_sync($api,$parent,$date,$local,$link,$action !== 'pull',
                    $action === 'resolve' ? $input['choice'] : null,$input['remote'] ?? null);
                if (isset($item['value']) && $item['value'] !== $local) {
                    $next = $link;
                    $link = $before;
                    store_update('organizer',function($rows) use ($id,$field,$date,$local,$item) {
                        if (($rows[$id][$field] ?? '') !== $local) throw new RuntimeException('',412);
                        $rows[$id] ??= ['kind'=>'note','date'=>$date,'gratitude'=>'','work'=>''];
                        $rows[$id][$field] = $item['value'];
                        return $rows;
                    });
                    $link = $next;
                }
                $result[$field] = $item;
            } catch (Throwable $e) {
                $result[$field] = ['status'=>'error','message'=>note_error($e)];
            }
            $links[$field] = $link;
            $result[$field]['page'] = $link['page'] ?? $parent;
        }
        return $links;
    });
    json_out(['connected'=>true,'notes'=>$result]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail(note_error($e),502);
}
