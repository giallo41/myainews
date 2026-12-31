<?php
declare(strict_types=1);
require_once __DIR__.'/notion.php';
require_once __DIR__.'/todos.php';
require_once __DIR__.'/dashboard.php';

const AGENT_SOURCES = ['notes'=>'Notion 업무노트','todos'=>'AST Plan 할 일','work'=>'업무 일정','personal'=>'개인 일정'];

function agent_note_index(callable $api, string $parent, DateTimeImmutable $day, int $days=30): array
{
    $first = $day->modify('-'.($days-1).' days')->format('Y-m-d');
    $last = $day->format('Y-m-d');
    $pages = [];
    foreach (notion_list($api,"blocks/$parent/children") as $block) {
        $title = trim($block['child_page']['title'] ?? '');
        if (!preg_match('/^(20\d\d-\d\d-\d\d)(?:\s|\(|$)/u',$title,$m)) continue;
        if ($m[1] < $first || $m[1] > $last || !empty($block['in_trash']) || !empty($block['archived'])) continue;
        $pages[] = ['date'=>$m[1],'id'=>$block['id'],'title'=>$title,'edit'=>$block['last_edited_time'] ?? ''];
    }
    usort($pages,fn($a,$b)=>strcmp($b['date'],$a['date']));
    return $pages;
}

// Read only text in the work notebook. Never follow embedded links or other pages.
function agent_note_text(callable $api, string $id): string
{
    $lines = [];
    foreach (notion_list($api,"blocks/$id/children") as $block) {
        $type = $block['type'] ?? '';
        $text = trim(notion_text($block[$type]['rich_text'] ?? []));
        if ($text === '') continue;
        if ($type === 'to_do') $text = ($block[$type]['checked'] ? '[완료] ' : '[미완료] ').$text;
        $lines[] = $text;
    }
    return trim(implode("\n",$lines));
}

function agent_calendar(array $days, string $source): array
{
    $rows = [];
    foreach ($days as $date=>$events) {
        if (!$events) continue;
        usort($events,fn($a,$b)=>strcmp($a['time'],$b['time']));
        $lines = [];
        foreach ($events as $event) {
            $time = $event['time'] ?: '종일';
            if ($event['end']) $time .= '–'.$event['end'];
            if ($source==='work') {
                $rows[] = ['key'=>$event['key'] ?? 'w-'.hash('sha256',$date.'|'.$time.'|'.$event['title']),
                    'date'=>$date,'title'=>$date.' '.$event['title'],'text'=>$time.' '.$event['title'],
                    'url'=>'https://ast-plan.teia.kr/'];
            } else $lines[] = $time.' '.$event['title'];
        }
        if (!$lines) continue;
        $url = 'https://calendar.google.com/calendar/u/0/r/day/'.str_replace('-','/',$date);
        $rows[] = ['title'=>$date.' '.AGENT_SOURCES[$source],'text'=>implode("\n",$lines),'url'=>$url];
    }
    return $rows;
}

function agent_tasks(array $tasks): array
{
    $rows = [];
    foreach ($tasks as $t) {
        $due = trim(($t['due_date'] ?? '').' '.($t['due_time'] ?? ''));
        $priority = ['미지정','낮음','보통','높음'][$t['priority'] ?? 0] ?? '미지정';
        $rows[] = [
            'key'=>'t-'.$t['id'],'title'=>text_cut($t['title'],200),
            'text'=>(!empty($t['done']) ? '완료' : '미완료').' · 마감 '.($due ?: '미정').' · 중요도 '.$priority."\n".text_cut($t['memo'] ?? '',300),
            'url'=>'https://ast-plan.teia.kr/#/todo',
        ];
    }
    return $rows;
}

// One bounded preview per source. Only IDs from the reviewed version may be used.
function agent_preview(string $source, string $next = ''): array
{
    if (!isset(AGENT_SOURCES[$source])) throw new InvalidArgumentException('자료 종류를 확인하세요.');
    $blocked = store_read('knowledge',[])['blocked'] ?? [];
    $day = new DateTimeImmutable('today');
    $key = 'agent-preview-'.$source;
    $rows = $pages = [];
    $skipped = 0;
    if ($source === 'notes') {
        $config = store_read('notion-config',[]);
        $parent = $config['parents']['work'] ?? '';
        if (!$parent) throw new RuntimeException();
        $api = fn($method,$path)=>notion_request($config['token'],$method,$path);
        if ($next !== '') {
            $prev = store_read($key,[]);
            if (($prev['revision'] ?? '') !== $next || ($prev['parent'] ?? '') !== $parent ||
                ($prev['day'] ?? '') !== date('Y-m-d') || empty($prev['pages'])) {
                throw new InvalidArgumentException('업무노트를 다시 불러오세요.');
            }
            $pages = $prev['pages'];
            $rows = $prev['rows'];
            $skipped = $prev['skipped'];
        } else {
            $pages = agent_note_index($api,$parent,$day);
        }
        foreach (array_splice($pages,0,5) as $page) {
            try {
                $body = agent_note_text($api,$page['id']);
                if ($body !== '') $rows[] = [
                    'key'=>'n-'.$page['id'],'title'=>$page['title'],'text'=>text_cut($body,1600),
                    'url'=>'https://www.notion.so/'.str_replace('-','',$page['id']),
                ];
            } catch (Throwable $e) {
                $skipped++;
            }
        }
    } elseif ($source === 'todos') {
        $tasks = todo_call(store_read('ast-todo-token',[])['token'] ?? '','GET');
        kb_tasks($tasks);
        $rows = agent_tasks($tasks);
    } elseif ($source==='work') {
        $rows = agent_calendar(array_slice(rag_sync_work(),RAG_WORK_RADIUS-6,14,true),'work');
    } else {
        $settings = store_read('connections',[]) + store_read('calendar-defaults',[]);
        $url = $settings[$source] ?? '';
        if (!calendar_address($source,$url)) throw new RuntimeException();
        $rows = agent_calendar(agenda_days(dashboard_fetch($url),$day->modify('-6 days'),14),$source);
    }
    $rows = array_values(array_filter($rows,fn($r)=>!isset($blocked[$r['key'] ?? ''])));
    $revision = hash('sha256',json_encode([$source,date('Y-m-d'),$rows,$pages,$skipped],JSON_THROW_ON_ERROR));
    $snapshot = compact('revision','rows','skipped','pages') + [
        'parent'=>$parent ?? '', 'day'=>date('Y-m-d'), 'at'=>time(),
    ];
    store_write($key,$snapshot);
    return compact('rows','revision','skipped') + ['remaining'=>count($pages)];
}

function agent_context(mixed $selection): array
{
    if (!is_array($selection)) throw new InvalidArgumentException('참고 자료를 확인하세요.');
    $blocked = store_read('knowledge',[])['blocked'] ?? [];
    $refs = [];
    $size = 0;
    foreach ($selection as $type=>$choice) {
        if (!isset(AGENT_SOURCES[$type]) || !is_array($choice['indices'] ?? null)) throw new InvalidArgumentException('참고 자료를 확인하세요.');
        $cache = store_read('agent-preview-'.$type,[]);
        if (!isset($cache['revision']) || $cache['revision'] !== ($choice['revision'] ?? null) ||
            $cache['day'] !== date('Y-m-d') || time()-$cache['at']>3600 || $cache['pages']) {
            throw new InvalidArgumentException(AGENT_SOURCES[$type].' 자료가 변경되었거나 만료됐습니다. 새로고침하세요.');
        }
        foreach (array_unique($choice['indices'],SORT_REGULAR) as $i) {
            if (!is_int($i) || !isset($cache['rows'][$i])) throw new InvalidArgumentException('선택 항목을 확인하세요.');
            $row = $cache['rows'][$i];
            if (isset($blocked[$row['key'] ?? '']) || (in_array($type,['notes','todos','work'],true) && empty($row['key']))) {
                throw new InvalidArgumentException('참조 설정이 바뀌었습니다. 참고 자료를 새로고침하세요.');
            }
            $size += mb_strlen($row['title'].$row['text']);
            if ($size > 70000 || count($refs)>=350) throw new InvalidArgumentException('참고 자료가 많습니다. 체크한 항목을 줄여 주세요.');
            $refs['S'.(count($refs)+1)] = ['source'=>$type] + $row;
        }
    }
    return $refs;
}
