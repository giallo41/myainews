<?php
declare(strict_types=1);
require_once __DIR__.'/agent_sources.php';

// Read a few uncached Notion pages per request so a long window can span HTTP requests.
function morning_note_batch(callable $api, string $parent, DateTimeImmutable $day, int $weeks,
                            array $blocked, array $cache, array $progress): array
{
    if (!$progress) {
        $pages = agent_note_index($api,$parent,$day,7*$weeks);
        $pages = array_values(array_filter($pages,fn($page)=>!isset($blocked['n-'.$page['id']])));
        $progress = [
            'day'=>$day->format('Y-m-d'),'weeks'=>$weeks,'parent'=>$parent,
            'total'=>count($pages),'queue'=>array_slice($pages,0,350),'rows'=>[],'failed'=>0,
        ];
    }
    $reads = 0;
    while ($progress['queue'] && $reads < 8) {
        $page = array_shift($progress['queue']);
        $id = $page['id'];
        $key = 'n-'.$id;
        if (isset($blocked[$key])) continue;
        $cached = $cache[$key] ?? [];
        if ($page['edit'] && ($cached['edit'] ?? '')===$page['edit']) {
            $body = $cached['text'];
        } else {
            $reads++;
            try {
                $body = agent_note_text($api,$id);
            } catch (Throwable $e) {
                $progress['failed']++;
                continue;
            }
        }
        if ($body==='') continue;
        $progress['rows'][] = ['source'=>'notes','key'=>$key,'title'=>text_cut($page['title'],200),
            'text'=>text_cut($body,1600),'url'=>'https://www.notion.so/'.str_replace('-','',$id)];
    }
    return $progress;
}

// Share the agent's input budget across the period instead of dropping older days first.
function morning_note_rows(array $notes, array $other, array &$warnings): array
{
    $budget = 70000;
    foreach ($other as $row) $budget -= mb_strlen($row['title'].$row['text']);
    $capacity = max(0,min(350-count($other),intdiv($budget,32)));
    $rows = array_slice($notes['rows'],0,$capacity);
    if ($notes['total'] > 350 || count($rows)<count($notes['rows'])) {
        $warnings[] = '참고 자료 한도에 따라 최신 업무노트부터 포함했습니다.';
    }
    if ($notes['failed']) $warnings[] = '업무노트 '.$notes['failed'].'건을 읽지 못했습니다.';
    if (!$rows) return [];
    $limit = intdiv($budget,count($rows));
    $shortened = false;
    foreach ($rows as &$row) {
        if (mb_strlen($row['title'].$row['text']) <= $limit) continue;
        $shortened = true;
        $row['title'] = text_cut($row['title'],intdiv($limit,3)-2);
        $row['text'] = text_cut($row['text'],$limit-mb_strlen($row['title'])-2);
    }
    unset($row);
    if ($shortened) $warnings[] = '전체 입력 한도에 맞춰 업무노트별 발췌 길이를 줄였습니다.';
    return $rows;
}
