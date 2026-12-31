<?php
declare(strict_types=1);
require_once __DIR__.'/archive.php';

// Days ending today for summaries and notes. Work and task windows include future dates.
const RAG_WORK_RADIUS = 90;
// Zero uses the entire available source. archive_read() already enforces calendar-month expiry.
const RAG_DAYS = ['news'=>[0,7,14,30],'notes'=>[7,30,90,180,365],'todos'=>[0,7,30,90],'work'=>[7,30,90]];
const RAG_DEFAULT = ['news'=>0,'notes'=>365,'todos'=>0,'work'=>30,'limit'=>10,'agent'=>true,'morning'=>false];

function rag_settings(): array
{
    return store_read('rag-settings',[]) + RAG_DEFAULT;
}

function rag_save(array $settings): void
{
    $clean = [];
    foreach (RAG_DAYS + ['limit'=>[5,10,15],'agent'=>[true,false],'morning'=>[true,false]] as $key=>$values) {
        $value = $settings[$key] ?? null;
        if (!(isset(RAG_DAYS[$key]) && $value===false) && !in_array($value,$values,true)) {
            throw new InvalidArgumentException('자료별 기간과 적용 범위를 확인하세요.');
        }
        $clean[$key] = $value;
    }
    if (!array_filter(array_intersect_key($clean,RAG_DAYS),fn($v)=>$v!==false)) {
        throw new InvalidArgumentException('검색할 자료를 한 종류 이상 선택하세요.');
    }
    store_write('rag-settings',$clean);
}

function rag_news(): Generator
{
    // Never persist another copy of the archive or resurrect an expired summary.
    foreach (archive_read() as $id=>$item) {
        if (($item['kind'] ?? '')!=='news' || empty($item['summary']['korean'])) continue;
        $s = $item['summary'];
        $key = 'a-'.$id;
        yield $key=>['key'=>$key,'source'=>'news','title'=>$item['title'],'date'=>$item['date'],
            'url'=>$item['url'],'tags'=>implode(' · ',$item['keywords']),
            'text'=>implode("\n",[$s['korean'],'시사점 · '.implode(' ', $s['implications']),
                '적용 제안 · '.implode(' ', $s['actions']),$s['english']])];
    }
}

function rag_work_url(): string
{
    $feeds = store_read('connections',[]) + store_read('calendar-defaults',[]);
    return $feeds['work'] ?? '';
}

function rag_sync_work(): array
{
    $url = rag_work_url();
    if (!calendar_address('work',$url)) throw new RuntimeException();
    $days = agenda_days(dashboard_fetch($url),new DateTimeImmutable('today -'.RAG_WORK_RADIUS.' days'),2*RAG_WORK_RADIUS+1,true);
    $rows = agent_calendar($days,'work');
    kb_sources('work',array_column($rows,null,'key'),['feed'=>hash('sha256',$url)]);
    return $days;
}

function rag_allowed(array $row,array $settings,DateTimeImmutable $day): bool
{
    $source = $row['source'];
    $days = $settings[$source] ?? false;
    if (!isset(RAG_DAYS[$source]) || $days===false) return false;
    if ($days===0) return true;
    $both = $source==='work' || $source==='todos';
    $start = $day->modify('-'.($both ? $days : $days-1).' days')->format('Y-m-d');
    $end = ($both ? $day->modify("+$days days") : $day)->format('Y-m-d');
    return $row['date'] >= $start && $row['date'] <= $end;
}

// Apply time and task status as exact constraints, not weighted text matches.
function rag_rank(array $rows,string $query,DateTimeImmutable $day,array $expanded=[],string $mode=''): array
{
    $today = $day->format('Y-m-d');
    $from = $to = $done = null;
    $q = $query;
    if (preg_match('/이번\s*주|다음\s*주|지난\s*주|오늘|내일|어제|20\d\d-\d\d-\d\d/u',$q,$m)) {
        $when = preg_replace('/\s+/u','',$m[0]);
        if (str_ends_with($when,'주')) {
            $week = ['이번주'=>'this','다음주'=>'next','지난주'=>'last'][$when];
            $from = $day->modify("monday $week week")->format('Y-m-d');
            $to = $day->modify("sunday $week week")->format('Y-m-d');
        } else {
            $from = $to = match($when) {
                '오늘'=>$today,'어제'=>$day->modify('-1 day')->format('Y-m-d'),
                '내일'=>$day->modify('+1 day')->format('Y-m-d'),default=>$when,
            };
        }
        $q = str_replace($m[0],' ',$q);
    }
    if (preg_match('/미완료|완료된|완료한|완료|끝낸|남은\s*할\s*일/u',$q,$m)) {
        $done = !str_starts_with($m[0],'미') && !str_starts_with($m[0],'남은');
        $q = str_replace($m[0],' ',$q);
    }
    $types = $done!==null ? ['todos'=>true] : [];
    foreach (['news'=>'뉴스|기사','notes'=>'업무\s*노트|회의록','work'=>'(?:업무\s*)?(?:일정|캘린더)',
              'todos'=>'할\s*일|마감|to-?do'] as $type=>$pattern) {
        $q = preg_replace('/(?:'.$pattern.')(?:들)?(?:에서|으로|까지|하고|이랑|와|과|을|를|은|는|에|이|가)?/iu',' ',$q,-1,$found);
        if ($found) $types[$type] = true;
    }
    if (isset($types['todos'])) $q = str_replace('업무',' ',$q);
    $q = preg_replace('/[?,.？]|(?:알려|보여|정리해|찾아)\s*(?:줘|주세요)|몇\s*건(?:이야)?|목록|주세요|어떤|있어/u',' ',$q);
    $q = trim(preg_replace('/(?:^|\s)(?:이|을|를|에|의|가|중|인|은|는|은요|및|관련|관련된|관련해서)(?=\s|$)/u',' ',$q));
    $queryEmpty = $query==='';
    if ($mode==='weekly' && !$from) {
        $from = $day->modify('monday this week')->format('Y-m-d');
        $to = $today;
    }
    $rows = array_filter($rows,function($r) use($queryEmpty,$from,$to,$done,$types,$mode,$today) {
        if ($from && ($r['date']<$from || $r['date']>$to)) return false;
        if ($types && !isset($types[$r['source']])) return false;
        if ($r['source']==='todos' && $done!==null && ($r['done'] ?? str_starts_with($r['text'],'완료'))!==$done) return false;
        if ($queryEmpty && $mode==='brief' && $r['source']==='todos' && !empty($r['done'])) return false;
        if ($queryEmpty && $mode==='brief' && $r['source']==='work' && $r['date']<$today) return false;
        return true;
    });
    $ranked = kb_rank($rows,$q==='' ? [] : kb_terms($q,$expanded));
    if ($q==='') {
        // Upcoming events are more useful than distant ones. Overdue tasks come first.
        uasort($ranked,function($a,$b) use($today) {
            $key = fn($r)=>match($r['source']) {
                'work'=>[$r['date']<$today ? 2 : 0,$r['date'],$r['text']],
                'todos'=>[!empty($r['done']) ? 2 : 0,$r['date'] ?: '9999',$r['title']],
                default=>[1,-strtotime($r['date']),$r['title']],
            };
            return $key($a)<=>$key($b);
        });
    }
    // Reserve one place per matching source before filling by relevance.
    $first = [];
    foreach ($ranked as $key=>$row) $first[$row['source']] ??= $key;
    return array_intersect_key($ranked,array_flip($first)) + $ranked;
}

// The daily brief keeps its own task counts, note window and agenda. Only add
// context that matches those live inputs, never previous chats or personal feeds.
function rag_morning(array $rows,array $calendar,array $settings,array $blocked,DateTimeImmutable $day): array
{
    $terms = $candidates = $seen = [];
    $remaining = 70000;
    foreach ($rows as $row) {
        $remaining -= mb_strlen($row['title'].$row['text']);
        $seen[$row['key']] = true;
        $source = $row['source'];
        if ($settings[$source]===false) continue;
        $date = match ($source) {
            'todos'=>$row['due'], 'notes'=>substr($row['title'],0,10),default=>$row['date'],
        };
        if (!rag_allowed(['source'=>$source,'date'=>$date],$settings,$day)) continue;
        $topic = $source==='notes' ? mb_substr($row['text'],0,200) : $row['title'];
        foreach (kb_terms($topic) as $word=>$weight) {
            if (count($terms)>=80) break;
            if (($weight>=3 && str_contains($topic,' ')) || preg_match('/^\d|^(회의|검토|공유|업무|준비|오늘|확인|정리|자료|진행|완료|미완료)$/u',(string)$word)) continue;
            $terms[$word] = $weight;
        }
    }
    if (!$terms) return [];
    if ($settings['news']!==false) {
        foreach (rag_news() as $id=>$row) {
            if (!isset($blocked[$id]) && rag_allowed($row,$settings,$day)) $candidates[$id] = $row;
        }
    }
    foreach (agent_calendar($calendar,'work') as $row) {
        $id = $row['key'];
        $row['source'] = 'work';
        if (!isset($seen[$id]) && !isset($blocked[$id]) && rag_allowed($row,$settings,$day)) $candidates[$id] = $row;
    }
    $extra = [];
    foreach (kb_rank($candidates,$terms) as $row) {
        if (count($extra)>=$settings['limit'] || count($rows)+count($extra)>=350) break;
        $row['text'] = kb_excerpt($row,$row['offset']);
        $length = mb_strlen($row['title'].$row['text']);
        if ($remaining<$length) continue;
        $remaining -= $length;
        $extra[] = array_intersect_key($row,array_flip(['source','key','title','text','url','date']));
    }
    return $extra;
}
