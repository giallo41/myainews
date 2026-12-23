<?php
declare(strict_types=1);

// Preserve the last complete valuation of each KST day. Never reprice old positions.
function wealth_snapshot(array $rows, callable $quote, callable $exchange): array
{
    $assets = $loans = [];
    $rates = [];
    foreach ($rows as $row) {
        $category = $row['category'] ?? '';
        if ($row['kind'] === 'loan') {
            $loans[$category] = ($loans[$category] ?? 0) + $row['amount'];
        } elseif ($row['kind'] === 'asset') {
            $currency = $row['currency'] ?? null;
            if (isset($row['market'])) {
                $price = $quote($row['market'], $row['ticker']);
                if (!empty($price['stale'])) throw new RuntimeException('Stale quote');
                $amount = $row['quantity'] * $price['price'];
                if ($row['market'] === 'US') $currency = 'USD';
            } else {
                $amount = $currency ? $row['balance'] : $row['amount'];
            }
            if ($currency) {
                $rates[$currency] ??= $exchange($currency);
                if (!($rates[$currency] > 0)) throw new RuntimeException('Missing rate');
                $amount *= $rates[$currency];
            }
            $amount = round($amount);
            if (!is_finite($amount) || $amount > 9007199254740991) throw new RuntimeException('Invalid value');
            $assets[$category] = ($assets[$category] ?? 0) + (int)$amount;
        }
    }
    $gross = array_sum($assets);
    $debt = array_sum($loans);
    return compact('assets','loans','gross','debt') + ['net'=>$gross-$debt];
}

function wealth_history(array $days, string $today, ?array $snapshot): array
{
    $start = (new DateTimeImmutable(substr($today,0,7).'-01'))->modify('-35 months')->format('Y-m-d');
    if ($snapshot !== null && ($snapshot['assets'] || $snapshot['loans'] || $days)) {
        $days[$today] = $snapshot;
    }
    return array_filter($days, fn($date) => $date >= $start && $date <= $today, ARRAY_FILTER_USE_KEY);
}

function wealth_rows(): array
{
    return array_filter(store_read('organizer', []), fn($r) => in_array($r['kind'], ['asset','loan'], true));
}

function wealth_rate(string $currency): float
{
    $key = match ($currency) { 'USD'=>'usd', 'EUR'=>'eur' };
    $cache = store_read('dash-'.$key, []);
    $data = ($cache['timestamp'] ?? 0) > time()-600
        ? $cache['data'] : dashboard_load($key,'',date('Y-m-d'));
    if (!($data['price'] > 0)) throw new RuntimeException('Missing rate');
    return $data['price'];
}
