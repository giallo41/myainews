<?php
declare(strict_types=1);

const NOTE_PARENTS = ['gratitude'=>'감사노트', 'work'=>'업무노트'];

function notion_request(string $token, string $method, string $path, ?array $body = null): array
{
    if (!preg_match('/^[A-Za-z0-9._-]{10,512}$/D', $token)) throw new RuntimeException('',401);
    $send = fn()=>http_request($method, 'https://api.notion.com/v1/'.$path, [
        'Authorization: Bearer '.$token, 'Notion-Version: 2025-09-03', 'Content-Type: application/json',
    ], $body === null ? null : json_encode($body,JSON_THROW_ON_ERROR), 10, false);
    [$status,$raw] = $send();
    // Retry explicit rate limits only. Never replay a timed-out creation.
    if ($status === 429) {
        sleep(1);
        [$status,$raw] = $send();
    }
    if ($status < 200 || $status >= 300) throw new RuntimeException('', $status);
    $data = json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($data)) throw new RuntimeException();
    return $data;
}

function notion_list(callable $api, string $path, ?array $query = null): Generator
{
    $cursor = null;
    do {
        $params = ['page_size'=>100];
        if ($cursor) $params['start_cursor'] = $cursor;
        $data = $query === null ? $api('GET',$path.'?'.http_build_query($params))
            : $api('POST',$path,$query + $params);
        if (!is_array($data['results'] ?? null)) throw new RuntimeException();
        yield from $data['results'];
        $cursor = $data['next_cursor'] ?? null;
        if (!empty($data['has_more']) && !$cursor) throw new RuntimeException();
    } while ($cursor);
}

function notion_text(array $parts): string
{
    return implode('',array_column($parts,'plain_text'));
}

function notion_parent(callable $api, string $name, ?string $pinned): string
{
    if ($pinned) {
        $page = $api('GET','pages/'.$pinned);
        if (empty($page['in_trash']) && empty($page['archived']) && ($page['id'] ?? '') === $pinned) return $pinned;
        throw new RuntimeException('',404);
    }
    $matches = [];
    foreach (notion_list($api,'search',['query'=>$name,'filter'=>['property'=>'object','value'=>'page']]) as $page) {
        if (!empty($page['archived']) || !empty($page['in_trash'])) continue;
        if (notion_text($page['properties']['title']['title'] ?? []) === $name) $matches[$page['id']] = true;
    }
    if (count($matches) !== 1) throw new RuntimeException('', $matches ? 409 : 404);
    return array_key_first($matches);
}

function notion_rich(string $text): array
{
    // Keep even supplementary Unicode characters below the per-part limit.
    return array_map(fn($s)=>['type'=>'text','text'=>['content'=>$s]],mb_str_split($text,1000));
}

function notion_title(string $date): string
{
    return $date.' ('.mb_substr('일월화수목금토',(int)date('w',strtotime($date)),1).')';
}

function notion_day(callable $api, string $parent, string $date): ?string
{
    $found = null;
    foreach (notion_list($api,"blocks/$parent/children") as $block) {
        $title = trim($block['child_page']['title'] ?? '');
        if (!preg_match('/^'.$date.'(?:\s*\([일월화수목금토]\))?$/uD',$title)) continue;
        if ($found !== null) throw new RuntimeException('',409);
        $found = $block['id'];
    }
    return $found;
}

// Only the linked paragraph belongs to the dashboard. Never replace the page.
function notion_sync(callable $api, string $parent, string $date, string $local, array &$link,
                     bool $push, ?string $resolve = null, ?string $expected = null): array
{
    $page = $link['page'] ?? notion_day($api,$parent,$date);
    if (!$page) {
        if (!$push || $local === '') return ['status'=>$local === '' ? 'empty' : 'pending'];
        $created = $api('POST','pages',[
            'parent'=>['type'=>'page_id','page_id'=>$parent],
            'properties'=>['title'=>['type'=>'title','title'=>notion_rich(notion_title($date))]],
            'children'=>[['object'=>'block','type'=>'paragraph','paragraph'=>['rich_text'=>notion_rich($local)]]],
        ]);
        $page = $created['id'] ?? throw new RuntimeException();
        $link = ['page'=>$page,'base'=>$local];
    } else {
        $info = $api('GET','pages/'.$page);
        if (($info['parent']['page_id'] ?? '') !== $parent || !empty($info['in_trash']) || !empty($info['archived'])) {
            throw new RuntimeException('',404);
        }
        $link['page'] = $page;
    }
    if (isset($link['block'])) {
        $block = $api('GET','blocks/'.$link['block']);
    } else {
        $block = null;
        foreach (notion_list($api,"blocks/$page/children") as $candidate) {
            if ($candidate['type'] !== 'paragraph') continue;
            $block = $candidate;
            break;
        }
    }
    if (!$block && isset($link['base'])) throw new RuntimeException('',404);
    if (!$block) {
        if (!$push || $local === '') return ['status'=>$local === '' ? 'empty' : 'pending'];
        $added = $api('PATCH',"blocks/$page/children",['children'=>[
            ['object'=>'block','type'=>'paragraph','paragraph'=>['rich_text'=>notion_rich($local)]],
        ]]);
        $block = $added['results'][0] ?? throw new RuntimeException();
    }
    if (($block['parent']['page_id'] ?? '') !== $page || !empty($block['archived']) || !empty($block['in_trash'])
        || ($block['type'] ?? '') !== 'paragraph' || !isset($block['paragraph']['rich_text'])) {
        throw new RuntimeException('',404);
    }
    $link['block'] = $block['id'];
    $parts = $block['paragraph']['rich_text'];
    $remote = notion_text($parts);
    if (mb_strlen($remote) > 8000) throw new RuntimeException('',413);
    $base = $link['base'] ?? null;
    if ($local !== $remote) {
        // Three-way comparison. A stale conflict prompt cannot authorize a new edit.
        $choice = null;
        if ($resolve !== null) {
            if ($expected === $remote) $choice = $resolve;
        } elseif ($base === $local || ($base === null && $local === '' && !$push)) {
            $choice = 'remote';
        } elseif ($base === $remote) {
            $choice = 'local';
        }
        if (!$choice) return ['status'=>'conflict','remote'=>$remote];
        if ($choice === 'remote') {
            $local = $remote;
        } else {
            if (!$push) return ['status'=>'pending'];
            foreach ($parts as $part) {
                if ($part['type'] !== 'text' || !empty($part['href'])) throw new RuntimeException('',422);
            }
            $api('PATCH','blocks/'.$block['id'],['paragraph'=>['rich_text'=>notion_rich($local)]]);
        }
    }
    $link['base'] = $local;
    return ['status'=>'synced','value'=>$local];
}
