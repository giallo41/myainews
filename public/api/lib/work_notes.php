<?php
declare(strict_types=1);
require_once __DIR__.'/notion.php';
require_once __DIR__.'/organizer.php';

function work_key(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D',$value)) {
        throw new InvalidArgumentException('업무노트 번호를 확인하세요.');
    }
    return $value;
}

// A stable browser-generated key distinguishes a retried request from another save.
function work_add(string $date, string $key, string $text, string $format='plain'): array
{
    $rows = store_update('work-notes/'.$date,function($rows) use($date,$key,$text,$format) {
        if (isset($rows[$key])) {
            if ($rows[$key]['text']!==$text || ($rows[$key]['format'] ?? 'plain')!==$format) throw new InvalidArgumentException('이미 저장된 요청입니다. 목록을 새로고침하세요.');
            return $rows;
        }
        $time = date('H:i:s');
        $first = trim(preg_split('/\R/u',trim($text),2)[0]);
        if ($format==='markdown') {
            $label = preg_replace('/^(?:#{1,6}|>|[-+*]|\d+[.)])\s+(?:\[[ xX]\]\s+)?/u','',$first);
            $label = preg_replace('/(\*\*|__|~{2}|\x60)(.+?)\1/u','$2',$label);
            if (trim($label)!=='') $first = trim($label);
        }
        $title = text_cut($first,64);
        $number = count($rows)+1;
        $pageTitle = notion_title($date).' '.substr($time,0,5).' #'.$number.' · '.$title;
        $rows[$key] = compact('date','time','title','text','format','number','pageTitle');
        return $rows;
    });
    return $rows[$key];
}

function work_create_page(callable $api,string $parent,array $row): string
{
    // A previous POST may have succeeded even if its response was lost.
    if (!empty($row['attempted'])) {
        $found = null;
        foreach (notion_list($api,"blocks/$parent/children") as $block) {
            if (!empty($block['archived']) || !empty($block['in_trash'])) continue;
            if (($block['child_page']['title'] ?? '')!==$row['pageTitle']) continue;
            if ($found!==null) throw new RuntimeException('',409);
            $found = $block['id'];
        }
        if ($found) return $found;
    }
    $content = ($row['format'] ?? 'plain')==='markdown'
        ? ['markdown'=>$row['text'],'markdown_version'=>'v2']
        : ['children'=>[['object'=>'block','type'=>'paragraph','paragraph'=>['rich_text'=>notion_rich($row['text'])]]]];
    $page = $api('POST','pages',[
        'parent'=>['type'=>'page_id','page_id'=>$parent],
        'properties'=>['title'=>['type'=>'title','title'=>notion_rich($row['pageTitle'])]],
    ] + $content);
    return $page['id'] ?? throw new RuntimeException();
}

function work_send(callable $api,string $parent,string $date,string $key): string
{
    $name = 'work-notes/'.$date;
    $record = null;
    // Mark the attempt durably before the network call. Never lock the ledger across I/O.
    store_update($name,function($rows) use($key,&$record) {
        $record = $rows[$key] ?? throw new InvalidArgumentException('저장된 업무노트를 찾을 수 없습니다.');
        $rows[$key]['attempted'] = true;
        return $rows;
    });
    $rows = store_update($name,function($rows) use($api,$parent,$key,$record) {
        if (empty($rows[$key]['page'])) {
            $rows[$key]['page'] = work_create_page($api,$parent,$record);
        }
        return $rows;
    });
    return $rows[$key]['page'];
}

function work_remote(callable $api,string $parent,string $start,string $end): array
{
    $out = [];
    foreach (notion_list($api,"blocks/$parent/children") as $block) {
        if (!isset($block['child_page']) || !empty($block['archived']) || !empty($block['in_trash'])) continue;
        $title = trim($block['child_page']['title'] ?? '') ?: '제목 없는 업무노트';
        $created = strtotime($block['created_time'] ?? '');
        $time = $created ? date('H:i:s',$created) : '';
        // Keep notes entered for a chosen date on that date, even when backfilled.
        if (preg_match('/^(20\d\d-\d\d-\d\d)(?:\s|\(|$)/u',$title,$m)) {
            $date = $m[1];
        } elseif ($created) {
            $date = date('Y-m-d',$created);
        } else continue;
        if ($date<$start || $date>$end) continue;
        $page = $block['id'];
        $out[$page] = compact('page','date','time','title');
    }
    return $out;
}

function work_week(string $end,array $remote): array
{
    $legacy = store_read('organizer',[]);
    $last = new DateTimeImmutable($end);
    $result = [];
    for ($i=0;$i<7;$i++) {
        $date = $last->modify("-$i days")->format('Y-m-d');
        foreach (store_read('work-notes/'.$date,[]) as $key=>$row) {
            $page = $row['page'] ?? '';
            if (isset($remote[$page]) && $remote[$page]['title']!==$row['pageTitle']) {
                $row['title'] = $remote[$page]['title'];
            }
            if ($page) unset($row['text']);
            unset($remote[$page],$row['pageTitle'],$row['attempted']);
            $result[] = ['key'=>(string)$key]+$row;
        }
        $text = $legacy['note-'.$date]['work'] ?? '';
        if ($text==='') continue;
        $page = store_read('notion-days/'.$date,[])['work']['page'] ?? '';
        if (!$page) {
            foreach ($remote as $id=>$row) {
                if (in_array($row['title'],[$date,notion_title($date)],true)) {
                    $page = $id;
                    break;
                }
            }
        }
        $time = $remote[$page]['time'] ?? '';
        unset($remote[$page]);
        $title = text_cut(preg_split('/\R/u',$text,2)[0],64);
        $result[] = ['legacy'=>true]+compact('date','time','title','page')+($page ? [] : ['text'=>$text]);
    }
    $items = array_merge($result,array_values($remote));
    usort($items,fn($a,$b)=>[$b['date'],$b['time'],$b['number'] ?? 0]<=>[$a['date'],$a['time'],$a['number'] ?? 0]);
    return $items;
}
