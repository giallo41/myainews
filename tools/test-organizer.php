<?php
require __DIR__.'/../public/api/_bootstrap.php';
require __DIR__.'/../public/api/lib/organizer.php';
require __DIR__.'/../public/api/lib/dashboard.php';

function expect_desk($v, $msg) {
    if (!$v) throw new RuntimeException($msg);
    echo "PASS $msg\n";
}
$events = agenda_days(<<<ICS
BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:meeting
DTSTART:20261221T153000Z
DTEND:20261221T163000Z
RRULE:FREQ=DAILY;COUNT=3
SUMMARY:Midnight
END:VEVENT
BEGIN:VEVENT
UID:day
DTSTART;VALUE=DATE:20261223
DTEND;VALUE=DATE:20261224
SUMMARY:All day
END:VEVENT
BEGIN:VEVENT
UID:skip
DTSTART:20261222T123000Z
DTEND:20261222T133000Z
STATUS:CANCELLED
SUMMARY:Cancelled
END:VEVENT
END:VCALENDAR
ICS,new DateTimeImmutable('2026-12-22'));
expect_desk(count($events['2026-12-22'])===1 && $events['2026-12-22'][0]['time']==='00:30','KST and cancellation');
expect_desk(count($events['2026-12-23'])===2 && in_array('',array_column($events['2026-12-23'],'time'),true),'recurring and all-day');
expect_desk(!calendar_address('personal','https://calendar.google.com.example.com/anything'),'reject other hosts');
$input=['action'=>'save','kind'=>'fixed','amount'=>32000,'months'=>3,'title'=>'월 정액','date'=>'2026-12-31','category'=>'구독'];
$rows=desk_change([],$input);
$id=array_key_first($rows);
$rows=desk_change($rows,['id'=>$id,'amount'=>10000]+$input);
expect_desk(count($rows)===1 && $rows[$id]['amount']===10000,'edit');
expect_desk(!desk_change($rows,['action'=>'delete','id'=>$id]),'delete');
foreach ([['months'=>0],['amount'=>0],['date'=>'2026-02-29'],['amount'=>1.5]] as $invalid) {
    try {desk_change([],$invalid+$input);throw new Exception('invalid input');} catch(InvalidArgumentException $e){}
}

$stock=['kind'=>'asset','market'=>'KS','ticker'=>'005930','quantity'=>3,'amount'=>123]+$input;
$rows=desk_change([],$stock);
$id=array_key_first($rows);
expect_desk($rows[$id]['ticker']==='005930.KS' && !isset($rows[$id]['amount']), 'ticker and no manual override');
$rows=desk_change($rows,['quantity'=>1.25,'id'=>$id]+$stock);
expect_desk($rows[$id]['quantity']===1.25 && count($rows)===1, 'fractional shares');
expect_desk(stock_symbol('KQ','247540.KQ')==='247540.KQ' && stock_symbol('US','brk.b')==='BRK-B','market notation');
foreach ([['quantity'=>0],['quantity'=>-2],['ticker'=>'005930.KQ'],['ticker'=>'ABC/DEF'],['market'=>'ZZ']] as $invalid) {
    try {desk_change([],$invalid+$stock);throw new Exception('invalid stock');} catch(InvalidArgumentException $e){}
}
$quote=['currency'=>'USD','symbol'=>'AAPL','regularMarketPrice'=>123,'regularMarketTime'=>time(),'instrumentType'=>'EQUITY'];
expect_desk(stock_metadata($quote,'AAPL','US')['price']===123.0,'US quote');
try {stock_metadata($quote,'005930.KS','KS'); throw new Exception('wrong quote');} catch(RuntimeException $e){}
$rows=desk_change($rows,['kind'=>'asset','id'=>$id,'title'=>'예금','category'=>'예금','amount'=>50900]+$input);
expect_desk(!isset($rows[$id]['ticker']) && $rows[$id]['amount']===50900, 'manual asset conversion');
expect_desk(!desk_change($rows,['action'=>'delete','id'=>$id]), 'asset deletion');

require __DIR__.'/../public/api/lib/wealth.php';
$loan = ['kind'=>'loan','category'=>'대출','amount'=>100000]+$input;
$rows = desk_change($rows,$loan);
$loanId = array_key_last($rows);
$rows = desk_change($rows,['market'=>'US','ticker'=>'AAPL','quantity'=>1.25]+$stock);
$day = wealth_snapshot($rows, fn()=>['price'=>10], fn()=>1400);
expect_desk($day['gross']===68400 && $day['net']===-31600,'loan and USD net worth');
$rows = desk_change($rows,['id'=>$loanId,'amount'=>0]+$loan);
expect_desk($rows[$loanId]['amount']===0,'loan repayment');
try {desk_change([],['amount'=>-1]+$loan);throw new Exception('negative loan');} catch(InvalidArgumentException $e){}
try {wealth_snapshot($rows,fn()=>['stale'=>true],fn()=>1400);throw new Exception('stale');} catch(RuntimeException $e){}
$days = wealth_history(['2023-12-31'=>$day,'2024-01-01'=>$day],'2026-12-23',$day);
expect_desk(count($days)===2 && !isset($days['2023-12-31']),'36 months including current month');
expect_desk(wealth_history($days,'2026-12-23',null)===$days,'incomplete price preserves last value');
$empty = wealth_snapshot([],fn()=>null,fn()=>null);
$days = wealth_history($days,'2026-12-23',$empty);
expect_desk(count($days)===2 && $days['2026-12-23']['net']===0 && $days['2024-01-01']['net']===-31600,'last daily balance and deletion');

$usd = ['kind'=>'asset','currency'=>'USD','balance'=>100.25,'amount'=>1]+$input;
$eur = ['currency'=>'EUR','balance'=>20]+$usd;
$wallet = desk_change([], $usd);
$cashId = array_key_first($wallet);
expect_desk(!isset($wallet[$cashId]['amount']) && $wallet[$cashId]['balance']===100.25,'preserve foreign balance without manual KRW');
$wallet = desk_change($wallet, $eur);
$wallet = desk_change($wallet, ['market'=>'US','ticker'=>'AAPL','quantity'=>2]+$stock);
$wallet = desk_change($wallet, $loan);
$calls = [];
$valuation = wealth_snapshot($wallet,fn()=>['price'=>10],function($currency) use (&$calls) {
    $calls[]=$currency;
    return ['USD'=>1400,'EUR'=>1600][$currency];
});
expect_desk($calls===['USD','EUR'] && $valuation['gross']===200350 && $valuation['net']===100350
    && $valuation['assets']['외화 · USD']===140350 && $valuation['assets']['외화 · EUR']===32000, 'separate FX balances, stock and debt');
try {wealth_snapshot($wallet,fn()=>['price'=>10],fn()=>0);throw new Exception('missing rate');} catch(RuntimeException $e){}
foreach ([['currency'=>'JPY'],['balance'=>-1],['balance'=>1.234],['market'=>'US'],['balance'=>'100']] as $bad) {
    try {desk_record($bad+$usd);throw new Exception('invalid currency input');} catch(InvalidArgumentException $e){}
}

require __DIR__.'/../public/api/lib/home.php';
$verses = require __DIR__.'/../public/api/lib/verses.php';
expect_desk(count($verses)===119 && count(array_filter($verses))===119,'119 distinct verses from 100 passages');
$selection = $seen = [];
for ($i = 0; $i < 120; $i++) {
    $date = (new DateTimeImmutable('2026-12-23'))->modify("+$i days")->format('Y-m-d');
    $previous = $selection['ref'] ?? '';
    $selection = memory_draw($selection,$verses,$date);
    if ($previous === $selection['ref'] || $selection !== memory_draw($selection,$verses,$date)) throw new Exception('daily memory');
    if ($i < 119) $seen[$selection['ref']] = true;
}
expect_desk(count($seen)===119,'same day stays fixed, full rotation without repeats');
$layout = [[],['tasks'],[],['notes','money'],['news','markets','scripture','agenda']];
$upgraded = home_layout($layout);
expect_desk($upgraded[4] === [...$layout[4],'gemini','openai'] && $upgraded[1] === ['tasks'], 'upgrade existing layout');
$layout[2] = ['openai','gemini'];
expect_desk(home_layout($layout)[2]===['openai','gemini','memory'],'upgrade existing chat layout');
$layout[2][] = 'memory';
expect_desk(home_layout($layout)===$layout, 'reorder all dashboard widgets');
foreach ([null, [], [[],[],[],[],[]], [...HOME_LAYOUT,[]], [['tasks'],...array_slice(HOME_LAYOUT,1)], [['bogus'],...array_slice(HOME_LAYOUT,1)]] as $invalid) {
    try { home_layout($invalid);throw new Exception('invalid layout'); } catch (InvalidArgumentException $e) {}
}
