<?php
declare(strict_types=1);

function stock_symbol(string $market, string $ticker): string
{
    $code = strtoupper(trim($ticker));
    if ($market === 'US' && preg_match('/^[A-Z]{1,6}([.-][A-Z])?$/D', $code) && !preg_match('/\.(KS|KQ)$/D', $code)) {
        return str_replace('.', '-', $code);
    }
    if (in_array($market, ['KS','KQ'], true) && preg_match('/^([0-9A-Z]{6})(?:\.(KS|KQ))?$/D', $code, $parts)
        && ($parts[2] ?? $market) === $market) {
        return $parts[1].'.'.$market;
    }
    throw new InvalidArgumentException('시장과 티커를 확인하세요. 미국은 AAPL, 국내는 005930처럼 입력합니다.');
}

function stock_metadata(array $meta, string $symbol, string $market): array
{
    $currency = $market === 'US' ? 'USD' : 'KRW';
    if (($meta['symbol'] ?? '') !== $symbol || ($meta['currency'] ?? '') !== $currency
        || !in_array($meta['instrumentType'] ?? '', ['EQUITY','ETF'], true)
        || !is_numeric($meta['regularMarketPrice'] ?? null) || $meta['regularMarketPrice'] <= 0
        || empty($meta['regularMarketTime'])) {
        throw new RuntimeException('Invalid quote');
    }
    return [
        'symbol'=>$symbol, 'currency'=>$currency,
        'name'=>$meta['longName'] ?? $meta['shortName'] ?? $symbol,
        'price'=>(float)$meta['regularMarketPrice'],
        'asOf'=>date('Y.m.d H:i', (int)$meta['regularMarketTime']),
    ];
}

function stock_price(string $market, string $ticker): array
{
    $symbol = stock_symbol($market, $ticker);
    $key = 'quotes/'.hash('sha256', $symbol);
    $cache = store_read($key, []);
    if (($cache['fetched'] ?? 0) > time()-600) return $cache;
    try {
        $result = market_chart($symbol);
        $quote = stock_metadata($result['meta'] ?? [], $symbol, $market);
        $quote['fetched'] = time();
        store_write($key, $quote);
        return $quote;
    } catch (Throwable $e) {
        if (($cache['fetched'] ?? 0) > time()-86400) return $cache + ['stale'=>true];
        throw new RuntimeException('시세를 불러오지 못했습니다. 시장과 티커를 확인하고 다시 시도하세요.');
    }
}
