<?php
declare(strict_types=1);

function agenda_days(string $ics, DateTimeImmutable $today, int $count = 2, bool $workKeys = false): array
{
    require_once __DIR__.'/../vendor/autoload.php';
    $zone = $today->getTimezone();
    $calendar = Sabre\VObject\Reader::read($ics, Sabre\VObject\Reader::OPTION_FORGIVING);
    if ($calendar->name !== 'VCALENDAR') throw new RuntimeException('Invalid feed');
    $days = [];
    for ($i=0;$i<$count;$i++) $days[$today->modify("+$i days")->format('Y-m-d')] = [];
    $calendar = $calendar->expand($today->modify('-1 day'), $today->modify('+'.($count+1).' days'), $zone);
    foreach ($calendar->select('VEVENT') as $event) {
        if (!isset($event->DTSTART) || (string)$event->STATUS === 'CANCELLED') continue;
        $all = !$event->DTSTART->hasTime();
        $start = $event->DTSTART->getDateTime($zone)->setTimezone($zone);
        $end = isset($event->DTEND) ? $event->DTEND->getDateTime($zone)->setTimezone($zone)
            : (isset($event->DURATION) ? $start->add($event->DURATION->getDateInterval()) : $start->modify($all ? '+1 day' : '+1 second'));
        foreach ($days as $date=>$_) {
            $day = new DateTimeImmutable($date,$zone);
            $next = $day->modify('+1 day');
            if ($start >= $next || ($end <= $day && $start < $day)) continue;
            $identity = [];
            if ($workKeys) {
                $uid = (string)$event->UID ?: (string)$event->SUMMARY.'|'.$start->format('c');
                $identity['key'] = 'w-'.hash('sha256',$uid.'|'.$date);
            }
            $days[$date][] = $identity + [
                'title'=>text_cut((string)$event->SUMMARY ?: '일정', 160),
                'time'=>$all ? '' : ($start < $day ? '00:00' : $start->format('H:i')),
                'end'=>$all || $end <= $start->modify('+1 second') ? '' : ($end >= $next ? '24:00' : $end->format('H:i')),
            ];
        }
    }
    return $days;
}

function calendar_address(string $key, string $url): bool
{
    $pattern = $key === 'personal'
        ? '~^https://calendar\.google\.com/calendar/ical/[a-zA-Z0-9%+_.@-]+/(?:private-[a-zA-Z0-9_-]+|public)/basic\.ics$~D'
        : '~^https://ast-plan\.teia\.kr/api/feed/[a-zA-Z0-9_-]+\.ics$~D';
    return (bool) preg_match($pattern,$url);
}

function dashboard_fetch(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>9, CURLOPT_CONNECTTIMEOUT=>4,
        CURLOPT_ENCODING=>'', CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; personal dashboard)',
        CURLOPT_HTTPHEADER=>['X-Timezone: Asia/Seoul'],
    ]);
    $body = curl_exec($ch);
    if (!$body || curl_getinfo($ch,CURLINFO_RESPONSE_CODE) !== 200 || strlen($body)>12000000) {
        throw new RuntimeException('Feed unavailable');
    }
    return $body;
}

function dashboard_quote(array $result): array
{
    $meta = $result['meta'] ?? [];
    $closes = array_values(array_filter($result['indicators']['quote'][0]['close'] ?? [], 'is_numeric'));
    $last = $meta['regularMarketPrice'] ?? null;
    $previous = $meta['previousClose'] ?? ($closes[count($closes)-2] ?? null);
    if (!is_numeric($last) || empty($meta['regularMarketTime'])) throw new RuntimeException('Quote unavailable');
    return [
        'price'=>(float)$last,
        'change'=>$previous ? round(($last/$previous-1)*100,2) : null,
        'asOf'=>date('m.d H:i',$meta['regularMarketTime']),
    ];
}

function market_chart(string $symbol): array
{
    $data = json_decode(dashboard_fetch('https://query1.finance.yahoo.com/v8/finance/chart/'.rawurlencode($symbol).'?interval=1d&range=5d'),true);
    return $data['chart']['result'][0] ?? [];
}

function dashboard_load(string $key, string $url, string $today): array
{
    if (in_array($key,['personal','work'],true)) {
        if (!calendar_address($key,$url)) throw new RuntimeException('No calendar');
        return agenda_days(dashboard_fetch($url),new DateTimeImmutable($today,new DateTimeZone(APP_TZ)));
    }
    if ($key === 'qt') {
        $json = json_decode(dashboard_fetch('https://bibleqt.org/api/index.php?r=day&date='.$today),true);
        $qt = $json['qt'] ?? [];
        if (($qt['date'] ?? '') !== $today) throw new RuntimeException('No QT');
        return ['title'=>(string)$qt['title'],'reference'=>(string)$qt['reference'],'passage'=>text_cut((string)$qt['passage'],130)];
    }
    $symbol = ['nasdaq'=>'^IXIC','usd'=>'KRW=X','eur'=>'EURKRW=X'][$key];
    return dashboard_quote(market_chart($symbol));
}
