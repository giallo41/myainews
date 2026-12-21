<?php
declare(strict_types=1);

function source_url(string $url): string
{
    $url = explode('#', trim($url), 2)[0];
    $p = parse_url($url);
    if (!$p || strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
        || !in_array($p['scheme'] ?? '', ['http', 'https'], true)
        || isset($p['user']) || isset($p['pass']) || isset($p['port'])
        || !filter_var($p['host'] ?? '', FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || !preg_match('/\.[a-z]{2,}$/iD', $p['host'])) {
        throw new RuntimeException('공개된 웹사이트의 http 또는 https 링크를 입력하세요.');
    }
    return $p['scheme'].'://'.strtolower($p['host']).($p['path'] ?? '/')
        .(isset($p['query']) ? '?'.$p['query'] : '');
}

function source_public_ip(string $ip): bool
{
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
        && !preg_match('/^(?:0\.|100\.(?:6[4-9]|[78]\d|9\d|1[01]\d|12[0-7])\.|192\.(?:0\.[02]|88\.99)\.|198\.(?:1[89]\.|51\.100\.)|203\.0\.113\.|2(?:2[4-9]|[3-5]\d)\.)/', $ip);
}

// Pin DNS per hop. Do not reuse authenticated API clients or follow redirects automatically.
function source_download(string $url): array
{
    for ($hop = 0; $hop <= 4; ++$hop) {
        $url = source_url($url);
        $host = parse_url($url, PHP_URL_HOST);
        $port = strpos($url, 'https:') === 0 ? 443 : 80;
        $ips = array_values(array_filter(gethostbynamel($host) ?: [], 'source_public_ip'));
        if (!$ips) {
            throw new RuntimeException('공개 서버 주소를 확인할 수 없습니다.');
        }
        $data = '';
        $large = false;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RESOLVE => ["$host:$port:{$ips[0]}"], CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'MyAINews/2.0 (personal reading archive)',
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 18,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$data, &$large) {
                if (strlen($data) + strlen($chunk) > 8 * 1024 * 1024) {
                    $large = true;
                    return 0;
                }
                $data .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!$ok) {
            throw new RuntimeException($large ? '8MB 이하의 문서만 지원합니다.' : '원문 서버에 연결하지 못했습니다.');
        }
        if ($code >= 300 && $code < 400 && ($next = curl_getinfo($ch, CURLINFO_REDIRECT_URL))) {
            $url = $next;
            continue;
        }
        if ($code !== 200) {
            throw new RuntimeException("원문을 열 수 없습니다 (HTTP $code). 공개 링크를 확인하거나 본문을 직접 붙여넣으세요.");
        }
        return [$data, (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
    }
    throw new RuntimeException('리디렉션이 너무 많습니다. 최종 링크를 사용하세요.');
}

function source_text(string $s): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $s));
}

function source_parse(string $raw, string $type): array
{
    if (substr($raw, 0, 5) === '%PDF-') {
        return ['title'=>'', 'body'=>'', 'pdf'=>$raw, 'scope'=>'PDF'];
    }
    if (!preg_match('~^(text/(html|plain)|application/xhtml\+xml)\b~i', $type)) {
        throw new RuntimeException('HTML, 텍스트 또는 PDF 링크를 입력하세요.');
    }
    if (!mb_check_encoding($raw, 'UTF-8')) {
        $raw = mb_convert_encoding($raw, 'UTF-8', 'CP949,ISO-8859-1');
    }
    if (stripos($type, 'text/plain') === 0) {
        return ['title'=>'', 'body'=>trim($raw), 'scope'=>'텍스트'];
    }
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $x = new DOMXPath($dom);
    $title = '';
    foreach (['//meta[@name="citation_title"]/@content','//meta[@property="og:title"]/@content','//h1','//title'] as $path) {
        $title = source_text($x->evaluate("string(($path)[1])"));
        if ($title !== '') break;
    }
    foreach ($x->query('//script|//style|//nav|//aside|//footer|//noscript|//form|//svg|//*[@hidden]') as $node) {
        $node->parentNode->removeChild($node);
    }
    foreach ($x->query('//p|//br|//li|//div|//h2|//h3') as $node) {
        $node->appendChild($dom->createTextNode(" \n"));
    }
    $body = '';
    $scope = '웹 본문';
    foreach (['//article','//blockquote[contains(@class,"abstract")]','//main','//*[@role="main"]','//body'] as $path) {
        foreach ($x->query($path) as $node) {
            $candidate = source_text($node->textContent);
            if (mb_strlen($candidate) > mb_strlen($body)) $body = $candidate;
        }
        if (mb_strlen($body) >= 100) {
            if (strpos($path, 'blockquote') !== false) $scope = '논문 초록';
            break;
        }
    }
    return compact('title','body','scope');
}
