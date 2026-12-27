<?php
declare(strict_types=1);
require_once __DIR__.'/stocks.php';

function desk_string($value, int $max, bool $required = true): string
{
    if (!is_string($value) || mb_strlen($value) > $max || ($required && trim($value) === '')) {
        throw new InvalidArgumentException("내용을 확인하세요. 최대 {$max}자까지 입력할 수 있습니다.");
    }
    return trim($value);
}

function desk_date($date): string
{
    if (!is_string($date) || !preg_match('/^20\d\d-\d\d-\d\d$/D', $date)
        || !checkdate((int) substr($date,5,2), (int) substr($date,8), (int) substr($date,0,4))) {
        throw new InvalidArgumentException('날짜를 확인하세요.');
    }
    return $date;
}

function desk_record(array $input): array
{
    $kind = $input['kind'] ?? '';
    $date = desk_date($input['date'] ?? null);
    if ($kind === 'todo') {
        $priority = $input['priority'] ?? 0;
        $time = $input['due_time'] ?? '';
        if (!in_array($priority,[0,1,2,3],true) || !is_string($time) || ($time !== '' && !preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D',$time))) {
            throw new InvalidArgumentException('시간과 우선순위를 확인하세요.');
        }
        return compact('kind','date','priority') + [
            'title'=>desk_string($input['title'] ?? '',300), 'done'=>($input['done'] ?? false) === true,
            'memo'=>desk_string($input['memo'] ?? '',5000,false),'due_time'=>$time,
            'undated'=>($input['undated'] ?? false) === true,
        ];
    }
    if ($kind === 'note') {
        return compact('kind','date') + [
            'gratitude'=>desk_string($input['gratitude'] ?? '', 8000, false),
            'work'=>desk_string($input['work'] ?? '', 8000, false),
        ];
    }
    if (!in_array($kind, ['expense','income','fixed','asset','loan'], true)) {
        throw new InvalidArgumentException('지원하지 않는 항목입니다.');
    }
    if ($kind === 'asset' && isset($input['currency'])) {
        $currency = $input['currency'];
        $balance = $input['balance'] ?? null;
        if (!in_array($currency, ['USD','EUR'], true) || !empty($input['market'])) {
            throw new InvalidArgumentException('외화자산은 USD 또는 EUR로 입력하세요.');
        }
        if ((!is_int($balance) && !is_float($balance)) || !is_finite($balance)
            || $balance <= 0 || $balance > 1000000000 || round($balance, 2) != $balance) {
            throw new InvalidArgumentException('외화 잔액은 0보다 크게 소수점 둘째 자리까지 입력하세요.');
        }
        $title = desk_string($input['title'] ?? '', 100, false) ?: $currency.' 잔액';
        return compact('kind','date','title','currency','balance') + ['category'=>'외화 · '.$currency];
    }
    if ($kind === 'asset' && !empty($input['market'])) {
        $market = desk_string($input['market'], 2);
        $ticker = stock_symbol($market, desk_string($input['ticker'] ?? '', 16));
        $quantity = $input['quantity'] ?? null;
        if ((!is_int($quantity) && !is_float($quantity)) || !is_finite($quantity)
            || $quantity <= 0 || $quantity > 1000000000 || round($quantity, 8) != $quantity) {
            throw new InvalidArgumentException('보유 수량을 0보다 크게, 소수점 8자리 이내로 입력하세요.');
        }
        $title = desk_string($input['title'] ?? '', 100, false) ?: $ticker;
        return compact('kind','date','title','market','ticker','quantity') + ['category'=>'주식'];
    }
    $title = desk_string($input['title'] ?? '', 100);
    $category = desk_string($input['category'] ?? '', 32);
    $amount = $input['amount'] ?? 0;
    if (!is_int($amount) || $amount < ($kind === 'loan' ? 0 : 1) || $amount > 9999999999999) {
        throw new InvalidArgumentException($kind === 'loan' ? '대출 잔액은 0원 이상으로 입력하세요.' : '금액을 원 단위의 양의 정수로 입력하세요.');
    }
    $months = $kind === 'fixed' ? ($input['months'] ?? 0) : 1;
    if (!is_int($months) || $months < 1 || $months > 600) {
        throw new InvalidArgumentException('반복 기간은 1~600개월입니다.');
    }
    return compact('kind','date','title','category','amount','months');
}

function desk_change(array $rows, array $input): array
{
    $action = $input['action'] ?? '';
    $id = desk_string($input['id'] ?? '', 40, false);
    if ($id !== '' && !isset($rows[$id])) {
        throw new InvalidArgumentException('항목이 삭제되었습니다. 새로고침하세요.');
    }
    if ($action === 'delete' && $id !== '') {
        unset($rows[$id]);
    } elseif ($action === 'tasks') {
        $titles = preg_split('/\R/u',desk_string($input['title'] ?? '', 6000));
        foreach ($titles as $title) {
            if (trim($title) === '') continue;
            $rows[bin2hex(random_bytes(12))] = desk_record(['kind'=>'todo','title'=>$title,'date'=>$input['date'] ?? '']);
        }
    } elseif ($action === 'save') {
        $row = desk_record($input);
        if ($row['kind'] === 'note') {
            $id = 'note-'.$row['date'];
            $gratitudeOnly = ($input['field'] ?? '')==='gratitude';
            if ($gratitudeOnly) $row['work'] = $rows[$id]['work'] ?? '';
            if (isset($input['previous'])) {
                foreach ($gratitudeOnly ? ['gratitude'] : ['gratitude','work'] as $field) {
                    if (($input['previous'][$field] ?? null) !== ($rows[$id][$field] ?? '')) {
                        throw new InvalidArgumentException('다른 곳에서 노트가 변경됐습니다. 작성한 내용을 복사한 뒤 새로고침하세요.');
                    }
                }
            }
        }
        if (isset($rows[$id]) && $row['kind'] !== $rows[$id]['kind']) {
            throw new InvalidArgumentException('항목 종류를 변경할 수 없습니다.');
        }
        $rows[$id ?: bin2hex(random_bytes(12))] = $row;
    } else {
        throw new InvalidArgumentException('요청을 확인하세요.');
    }
    return $rows;
}
