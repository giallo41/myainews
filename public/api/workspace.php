<?php
declare(strict_types=1);
require __DIR__.'/_bootstrap.php';
require_login();

// Store original ChatGPT locations only. Never fetch links or retain query strings.
function workspace_destination(mixed $value): array
{
    if (!is_string($value) || strlen($value)>4096) throw new InvalidArgumentException('주소를 확인하세요.');
    $url = rtrim(preg_split('/[?#]/',trim($value),2)[0],'/');
    $root = 'https://chatgpt.com';
    if (!str_starts_with($url,$root.'/')) throw new InvalidArgumentException('https://chatgpt.com/ 주소를 입력하세요.');
    $path = substr($url,strlen($root));
    $group = '/g/g-[a-zA-Z0-9][a-zA-Z0-9_.%\p{L}\p{N}-]*';
    if (preg_match('~^'.$group.'/project$~uD',$path)) {
        $kind = 'project';
    } elseif (preg_match('~^(?:'.$group.')?/c/[a-zA-Z0-9_-]+$~uD',$path)) {
        $kind = 'conversation';
    } else {
        throw new InvalidArgumentException('프로젝트 또는 대화를 연 뒤 주소창의 원본 주소를 복사하세요. 공유 링크는 저장할 수 없습니다.');
    }
    return compact('url','kind');
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $links = store_read('chatgpt-links',[]);
    } else {
        require_method('POST');
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') fail('JSON required',415);
        $body = read_json_body();
        $links = store_update('chatgpt-links',function($links) use ($body) {
            $id = $body['id'] ?? '';
            if (!is_string($id) || ($id !== '' && !isset($links[$id]))) {
                throw new InvalidArgumentException('바로가기가 변경되었습니다. 목록을 다시 확인하세요.');
            }
            if (($body['action'] ?? '') === 'delete' && $id !== '') {
                unset($links[$id]);
                return $links;
            }
            if (($body['action'] ?? '') !== 'save') throw new InvalidArgumentException('잘못된 요청입니다.');
            $title = $body['title'] ?? '';
            if (!is_string($title) || trim($title)==='' || mb_strlen($title)>80) {
                throw new InvalidArgumentException('이름은 1~80자로 입력하세요.');
            }
            $target = workspace_destination($body['url'] ?? null);
            foreach ($links as $existing) {
                if ($existing['id'] !== $id && $existing['url'] === $target['url']) {
                    throw new InvalidArgumentException('이미 등록한 주소입니다.');
                }
            }
            if ($id === '') $id = bin2hex(random_bytes(12));
            $links[$id] = ['id'=>$id,'title'=>trim($title)] + $target;
            return $links;
        });
    }
    json_out(['links'=>array_values($links)]);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(),422);
} catch (Throwable $e) {
    fail('바로가기를 처리하지 못했습니다. 잠시 후 다시 시도하세요.',500);
}
