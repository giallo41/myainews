<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();
require_method('POST');
require __DIR__.'/lib/agent.php';
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('JSON required',415);
if (($_SERVER['CONTENT_LENGTH'] ?? 0)>100000) fail('요청이 너무 큽니다.',413);
$input = read_json_body();
$action = $input['action'] ?? '';
try {
    if ($action==='source') {
        json_out(agent_preview(desk_string($input['source'] ?? '',20),desk_string($input['next'] ?? '',64,false)));
    }
    if ($action==='profile') {
        $profile = agent_profile($input);
        store_write('agent-profile',$profile);
        json_out(['profile'=>$profile]);
    }
    $all = store_read('agent-history',[]);
    if ($action==='list') {
        json_out(['history'=>agent_history($all,desk_string($input['search'] ?? '',120,false)),
            'profile'=>store_read('agent-profile',[]),'today'=>date('Y-m-d')]);
    }
    $id = desk_string($input['id'] ?? '',24,$action!=='run');
    if ($id!=='' && !isset($all[$id])) fail('대화를 찾을 수 없습니다.',404);
    if ($action==='read') json_out($all[$id]);
    if ($action==='delete') {
        store_update('agent-history',function($threads) use ($id) {
            foreach ($threads[$id]['turns'] ?? [] as $turn) {
                foreach ($turn['todos'] as $task) {
                    if (($task['pendingAt'] ?? 0) > time()-300) {
                        throw new InvalidArgumentException('할 일 등록이 끝난 뒤 다시 시도하세요.');
                    }
                }
            }
            unset($threads[$id]);
            return $threads;
        });
        json_out(['ok'=>true]);
    }
    if ($action==='approve') json_out(agent_approve($id,$input));
    if ($action!=='run') fail('지원하지 않는 작업입니다.');
    $new = $id==='';
    $turn = agent_generate($input,$all[$id] ?? []);
    if ($new) $id = bin2hex(random_bytes(12));
    $saved = store_update('agent-history',function($threads) use ($new,$id,$turn) {
        if (!$new && !isset($threads[$id])) throw new InvalidArgumentException('삭제된 대화입니다.');
        $thread = $threads[$id] ?? ['id'=>$id,'turns'=>[]];
        $thread['turns'][] = $turn;
        unset($threads[$id]);
        $threads[$id] = $thread;
        return $threads;
    });
    json_out($saved[$id]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (UnexpectedValueException $e) {
    fail('응답이 잘렸거나 형식이 올바르지 않습니다. 요청 범위를 줄여 주세요.',502);
} catch (Throwable $e) {
    fail(match ($action) {
        'source'=>'자료를 읽지 못했습니다. 설정에서 연결과 권한을 확인하세요.',
        'approve'=>'AST Plan에서 등록 여부를 확인하세요. 자동 재시도하지 않았습니다.',
        default=>'처리하지 못했습니다. 모델과 연결을 확인하세요.',
    },502);
}
