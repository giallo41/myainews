<?php
declare(strict_types=1);

const HOME_LAYOUT = [
    ['markets'], ['agenda','tasks'], ['money','news','memory'], ['scripture','notes'], ['gemini','openai'],
];

function home_layout(mixed $layout): array
{
    if (!is_array($layout) || !array_is_list($layout) || count($layout) !== count(HOME_LAYOUT)) {
        throw new InvalidArgumentException('배치 영역을 확인하세요.');
    }
    $remaining = array_merge(...HOME_LAYOUT);
    foreach ($layout as $lane) {
        if (!is_array($lane) || !array_is_list($lane)) throw new InvalidArgumentException('배치를 확인하세요.');
        foreach ($lane as $id) {
            $key = array_search($id, $remaining, true);
            if ($key === false) throw new InvalidArgumentException('중복되거나 알 수 없는 위젯입니다.');
            unset($remaining[$key]);
        }
    }
    // Upgrade both earlier layouts without moving the user's existing widgets.
    if (in_array('memory',$remaining,true)) {
        $layout[2][] = 'memory';
        unset($remaining[array_search('memory',$remaining,true)]);
    }
    if (array_values($remaining) === ['gemini','openai']) {
        array_push($layout[4],'gemini','openai');
        return $layout;
    }
    if ($remaining) throw new InvalidArgumentException('빠진 위젯이 있습니다.');
    return $layout;
}

// Draw once per KST date. Keep the unused references until the full set is exhausted.
function memory_draw(array $state, array $verses, string $today): array
{
    if (($state['date'] ?? '') === $today && isset($verses[$state['ref'] ?? ''])) return $state;
    $remaining = array_values(array_intersect($state['remaining'] ?? [], array_keys($verses)));
    if (!$remaining) {
        $remaining = array_keys($verses);
        shuffle($remaining);
        if (count($remaining)>1 && end($remaining) === ($state['ref'] ?? '')) {
            array_unshift($remaining, array_pop($remaining));
        }
    }
    $ref = array_pop($remaining);
    return ['date'=>$today,'ref'=>$ref,'remaining'=>$remaining];
}

function home_settings(string $today): array
{
    $verses = require __DIR__.'/verses.php';
    $state = store_read('daily-memory',[]);
    if (($state['date'] ?? '') !== $today || !isset($verses[$state['ref'] ?? ''])) {
        $state = store_update('daily-memory',fn($old)=>memory_draw($old,$verses,$today));
    }
    return [
        'layout'=>home_layout(store_read('widget-layout', HOME_LAYOUT)),
        'defaults'=>HOME_LAYOUT,
        'verse'=>['ref'=>$state['ref'], 'text'=>$verses[$state['ref']]],
    ];
}
