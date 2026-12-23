<?php
require __DIR__.'/_bootstrap.php';
require __DIR__.'/lib/todos.php';
try {
    if (isset($_GET['configure'])) {
        require_method('POST');
        $key = (string)cfg('ingest_token','');
        if (!$key || !hash_equals($key,$_SERVER['HTTP_X_INGEST_TOKEN'] ?? '')) fail('Unauthorized',401);
        $token = trim((string)file_get_contents('php://input'));
        todo_call($token,'GET');
        store_write('ast-todo-token',['token'=>$token]);
        json_out(['ok'=>true]);
    }
    require_login();
    $token = store_read('ast-todo-token',[])['token'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        json_out(['connected'=>$token !== '', 'today'=>date('Y-m-d'), 'items'=>$token ? todo_call($token,'GET') : []]);
    }
    require_method('POST');
    if (!$token) fail('AST Plan 토큰을 설정하세요.',409);
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) fail('JSON required',415);
    $body = read_json_body();
    $action = $body['action'] ?? '';
    $id = desk_string($body['id'] ?? '',100,$action !== 'create');
    match ($action) {
        'create'=>todo_call($token,'POST','',todo_fields($body,true)),
        'edit'=>todo_call($token,'PATCH',$id,todo_fields($body,false)),
        'link'=>todo_call($token,'POST',$id,['url'=>todo_url($body)] + (($body['result'] ?? false) === true ? ['role'=>'result'] : [])),
        'delete'=>todo_call($token,'DELETE',$id),
        default=>throw new InvalidArgumentException('지원하지 않는 요청입니다.'),
    };
    json_out(['ok'=>true]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail(match ($e->getCode()) {
        401,403=>'AST Plan 토큰과 할 일 읽기·쓰기 권한을 확인하세요.',
        404=>'AST Plan에서 해당 항목을 찾을 수 없습니다. 새로고침하세요.',
        400,422=>'AST Plan에서 입력을 거절했습니다. 날짜와 내용을 확인하세요.',
        default=>'AST Plan 연결을 확인하세요. 다시 저장하기 전에 목록을 새로고침하세요.',
    },502);
}
