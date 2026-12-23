<?php
declare(strict_types=1);
require_once __DIR__.'/organizer.php';

function todo_url(array $body): string
{
    $url = desk_string($body['url'] ?? '',2048);
    if (!preg_match('~^https?://~i',$url) || !filter_var($url,FILTER_VALIDATE_URL)) throw new InvalidArgumentException('문서 링크를 확인하세요.');
    return $url;
}

function todo_fields(array $body, bool $create): array
{
    $out = [];
    if ($create || array_key_exists('title',$body)) $out['title'] = desk_string($body['title'] ?? '',200);
    if (array_key_exists('memo',$body)) $out['memo'] = desk_string($body['memo'],5000,false);
    if (array_key_exists('due_date',$body)) {
        $out['due_date'] = $body['due_date'] === null ? null : desk_date($body['due_date']);
        if ($out['due_date'] === null) $body['due_time'] = null;
    }
    if (array_key_exists('due_time',$body)) {
        $time = $body['due_time'];
        if ($time !== null && (!is_string($time) || !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time)))
            throw new InvalidArgumentException('시간을 확인하세요.');
        $out['due_time'] = $time;
    }
    if (array_key_exists('priority',$body)) {
        if (!in_array($body['priority'],[0,1,2,3],true)) throw new InvalidArgumentException('우선순위를 확인하세요.');
        $out['priority'] = $body['priority'];
    }
    if (!$create && isset($body['done']) && is_bool($body['done'])) $out['done'] = $body['done'];
    if ($create && isset($body['url'])) $out['links'] = [['url'=>todo_url($body)]];
    if (!$out) throw new InvalidArgumentException('저장할 항목이 없습니다.');
    return $out;
}

function todo_call(string $token, string $method, string $id = '', ?array $body = null): array
{
    if (!preg_match('/^[!-~]{1,4096}$/D',$token)) throw new RuntimeException('Token',401);
    if ($id !== '' && !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$id)) throw new InvalidArgumentException('할 일 번호를 확인하세요.');
    $url = 'https://ast-plan.teia.kr/api/todos'.($id === '' ? '' : '/'.$id);
    if ($method === 'POST' && $id !== '') $url .= '/links';
    [$status,$raw] = http_request($method,$url,[
        'Authorization: Bearer '.$token, 'Accept: application/json', 'Content-Type: application/json',
    ], $body === null ? null : json_encode($body,JSON_THROW_ON_ERROR),15,false);
    if ($status < 200 || $status >= 300) throw new RuntimeException('AST Plan',$status);
    if ($method !== 'GET') return [];
    $items = json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if (!is_array($items) || !array_is_list($items)) throw new RuntimeException('Unexpected response');
    $rows = [];
    foreach ($items as $t) {
        if (!isset($t['id'],$t['title'])) throw new RuntimeException('Unexpected task');
        $row = array_intersect_key($t,array_flip(['id','title','due_date','due_time','memo','priority','done']));
        $row['links'] = [];
        foreach ($t['links'] ?? [] as $link) {
            $url = $link['url'] ?? '';
            if (is_string($url) && preg_match('~^https?://~i',$url)) $row['links'][] = ['url'=>$url,'label'=>$link['label'] ?? '링크','role'=>$link['role'] ?? ''];
        }
        $rows[] = $row;
    }
    return $rows;
}
