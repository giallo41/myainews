<?php
declare(strict_types=1);

/*
 * Author, affiliation and email details from a paper's arXiv HTML page (https://arxiv.org/html/<id>).
 * The arXiv API only gives author names; the HTML rendering of the LaTeX source carries the
 * author block as written in the paper. Papers lay it out in many ways (per-author notes,
 * one combined block, numbered affiliations under the abstract, "thanks" footnotes), so this
 * keeps each author's lines as written and collects every email separately.
 */

const ARXIV_DETAILS_RETRY_SECONDS = 24 * 3600; // re-check papers that had no HTML version yet

const AFFILIATION_HINT = '/@|universit|institut|college|school|department|dept\.|laborator|\blab\b|research|academy|'
    . '\binc\b|corp|company|centre|center|hospital|foundation|google|microsoft|meta\b|nvidia|openai|deepmind|'
    . 'amazon|apple|alibaba|tencent|baidu|bytedance|huawei|samsung|naver|kaist|대학|연구|大学|研究/iu';

/** Cached details for one paper, fetching the HTML page when needed. */
function arxiv_details(string $itemId): array
{
    $baseId = preg_replace('/^arxiv:/', '', $itemId);
    $key = 'papers/' . sha1($itemId);
    $cached = store_read($key);
    if (is_array($cached)) {
        $fresh = !empty($cached['found'])
            || (time() - (int) ($cached['fetchedAt'] ?? 0)) < ARXIV_DETAILS_RETRY_SECONDS;
        if ($fresh) {
            return $cached;
        }
    }

    $url = 'https://arxiv.org/html/' . rawurlencode($baseId);
    try {
        [$status, $html] = http_request('GET', $url, [], null, 30);
    } catch (Throwable $e) {
        return ['found' => false, 'reason' => 'arXiv HTML 요청 실패: ' . $e->getMessage(), 'url' => $url];
    }
    if ($status === 200) {
        $details = arxiv_parse_html($html);
        $details['reason'] = $details['found'] ? null : '논문 HTML에서 저자 정보를 찾지 못했습니다.';
    } else {
        $details = ['found' => false, 'reason' => $status === 404
            ? '이 논문은 arXiv HTML 버전이 없어 소속·이메일을 가져오지 못했습니다.'
            : "arXiv HTML 응답 오류 (HTTP $status)"];
    }
    $details['url'] = $url;
    $details['fetchedAt'] = time();
    if ($status === 200 || $status === 404) {
        store_write($key, $details);
    }
    return $details;
}

/**
 * @return array{found:bool,authors:list<array{name:string,lines:list<string>}>,notes:list<string>,emails:list<string>}
 */
function arxiv_parse_html(string $html): array
{
    $empty = ['found' => false, 'authors' => [], 'notes' => [], 'emails' => []];
    $doc = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $loaded = $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded) {
        return $empty;
    }
    $xpath = new DOMXPath($doc);
    $authorsDiv = $xpath->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' ltx_authors ')]")->item(0);
    if (!$authorsDiv instanceof DOMElement) {
        return $empty;
    }

    $emails = [];
    // mailto links are the most reliable email source.
    foreach ($xpath->query('.//a[starts-with(@href, "mailto:")]', $authorsDiv) as $a) {
        collect_emails(substr($a->getAttribute('href'), 7), $emails);
    }
    // Labels, footnote marks and web links (project pages etc.) only add noise to the text.
    foreach ($xpath->query(".//*[contains(@class, 'ltx_contact_name') or contains(@class, 'ltx_note_type') or contains(@class, 'ltx_note_mark') or contains(@class, 'ltx_tag_note')] | .//a[starts-with(@href, 'http')]", $authorsDiv) as $noise) {
        $noise->parentNode->removeChild($noise);
    }

    $authors = [];
    foreach ($xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' ltx_role_author ')]", $authorsDiv) as $creator) {
        // Name = first line of the person name; everything else in the creator block
        // (author notes, "thanks" footnotes, combined affiliation lines) is kept as written.
        $nameNode = $xpath->query(".//*[contains(@class, 'ltx_personname')]", $creator)->item(0);
        $nameLines = $nameNode ? text_lines($nameNode) : [];
        $name = $nameLines[0] ?? '';
        $lines = text_lines($creator);
        if ($name !== '' && ($lines[0] ?? null) === $name) {
            array_shift($lines);
        }
        if ($name === '' && !$lines) {
            continue;
        }
        foreach (array_merge([$name], $lines) as $line) {
            collect_emails($line, $emails);
        }
        $authors[] = ['name' => $name, 'lines' => array_values(array_unique($lines))];
    }

    // Affiliations printed after the abstract (numbered lists, emails), up to the first section.
    $notes = [];
    for ($node = $authorsDiv->nextSibling; $node !== null; $node = $node->nextSibling) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $class = ' ' . $node->getAttribute('class') . ' ';
        if ($node->nodeName === 'section' || strpos($class, ' ltx_section ') !== false) {
            break;
        }
        if (preg_match('/ ltx_(abstract|dates|keywords|classification|figure|table|float|title) /', $class)) {
            continue;
        }
        foreach ($xpath->query('.//a[starts-with(@href, "mailto:")]', $node) as $a) {
            collect_emails(substr($a->getAttribute('href'), 7), $emails);
        }
        foreach ($xpath->query(".//*[contains(@class, 'ltx_figure') or contains(@class, 'ltx_table') or contains(@class, 'ltx_caption')]", $node) as $skip) {
            $skip->parentNode->removeChild($skip);
        }
        foreach (text_lines($node) as $line) {
            $line = trim((string) preg_replace('/^\S{0,3}footnotetext:\s*/', '', $line));
            if ($line === '' || preg_match('/^[0-9*†‡§¶⁰¹²³⁴⁵⁶⁷⁸⁹˒,\s]+$/u', $line)) {
                continue;
            }
            if (count($notes) >= 15 || mb_strlen($line) > 300 || preg_match('/^(figure|table|index terms|keywords)\b/i', $line)) {
                continue;
            }
            if (preg_match(AFFILIATION_HINT, $line) || preg_match('/^[0-9*†‡§¶⁰¹²³⁴⁵⁶⁷⁸⁹]/u', $line)) {
                $notes[] = $line;
                collect_emails($line, $emails);
            }
        }
    }

    return [
        'found' => (bool) $authors,
        'authors' => $authors,
        'notes' => array_values(array_unique($notes)),
        'emails' => array_values(array_unique($emails)),
    ];
}

/** Visible text of a node split into trimmed lines (<br> and block elements break lines). */
function text_lines(DOMNode $node): array
{
    $text = node_text($node);
    $lines = [];
    foreach (preg_split('/\n+/', $text) as $line) {
        // Drop web addresses (also ones glued to an email: "a@b.orghttps://...").
        $line = (string) preg_replace('#(?:https?://|www\.)\S*#i', '', (string) preg_replace('#(https?://|www\.)#i', ' $1', $line));
        $line = trim((string) preg_replace('/[\s\p{Zs}]+/u', ' ', $line), " \t,;");
        if ($line !== '' && !preg_match('/^(and|,|&)$/i', $line)) {
            $lines[] = $line;
        }
    }
    return $lines;
}

function node_text(DOMNode $node): string
{
    if ($node instanceof DOMText) {
        return $node->nodeValue; // source line breaks inside author blocks are the author's own
    }
    if (!$node instanceof DOMElement) {
        return '';
    }
    $tag = strtolower($node->nodeName);
    if ($tag === 'br' || ($tag === 'span' && strpos($node->getAttribute('class'), 'ltx_break') !== false)) {
        return "\n";
    }
    if (in_array($tag, ['script', 'style', 'math', 'svg'], true)) {
        return $tag === 'math' ? $node->getAttribute('alttext') : '';
    }
    $text = '';
    foreach ($node->childNodes as $child) {
        $text .= node_text($child);
    }
    if ($tag === 'sup') {
        // Affiliation markers: "Zhang<sup>1,*</sup>" -> "Zhang¹˒*"
        return strtr(trim($text), ['0' => '⁰', '1' => '¹', '2' => '²', '3' => '³', '4' => '⁴', '5' => '⁵',
            '6' => '⁶', '7' => '⁷', '8' => '⁸', '9' => '⁹', ',' => '˒']);
    }
    $class = ' ' . $node->getAttribute('class') . ' ';
    $block = in_array($tag, ['p', 'div', 'li', 'tr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)
        || preg_match('/ ltx_(p|para|contact|role_affiliation|role_address|role_email|author_notes|note_outer|note_content|creator) /', $class);
    return $block ? "\n" . $text . "\n" : $text;
}

/** Adds the emails found in $text to $emails, expanding "{a, b}@host" and dropping URLs glued on. */
function collect_emails(string $text, array &$emails): void
{
    $text = (string) preg_replace_callback('/\{([^{}]+)\}\s*@\s*([A-Za-z0-9.-]+)/', function (array $m): string {
        $out = [];
        foreach (preg_split('/\s*[,;|]\s*/', trim($m[1])) as $local) {
            if ($local !== '') {
                $out[] = $local . '@' . $m[2];
            }
        }
        return ' ' . implode(' ', $out) . ' ';
    }, $text);
    // Glued URLs: "name@mailbox.orghttps://..." -> "name@mailbox.org https://..."
    $text = (string) preg_replace('#(https?://|www\.)#i', ' $1', $text);
    if (preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', $text, $matches)) {
        foreach ($matches[0] as $email) {
            $email = strtolower(rtrim($email, '.'));
            if (!in_array($email, $emails, true)) {
                $emails[] = $email;
            }
        }
    }
}

/**
 * Details for display: email addresses removed from every line, lines that held only
 * emails dropped, and no separate email list.
 */
function details_without_emails(array $details): array
{
    $strip = function (array $lines): array {
        $out = [];
        foreach ($lines as $line) {
            $line = (string) preg_replace('/\{[^{}]*\}\s*@\s*[A-Za-z0-9.-]+/', '', $line);
            $line = (string) preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', '', $line);
            $line = (string) preg_replace('/\(\s*\)|\s*(email|e-mail)\s*:?\s*$/i', '', $line);
            $line = trim((string) preg_replace('/\s+/u', ' ', $line), " \t,;:|/");
            // Leftovers where an email was cut out: "Tian Li and", "Chenghao Qiu ."
            $line = trim((string) preg_replace('/(\s+(and|or|&))+$|\s+[.,;]+$/i', '', $line));
            if ($line !== '' && !preg_match('/^(and|or|&)$/i', $line)) {
                $out[] = $line;
            }
        }
        return array_values(array_unique($out));
    };
    foreach ($details['authors'] ?? [] as $i => $author) {
        $details['authors'][$i]['lines'] = $strip($author['lines']);
    }
    $details['notes'] = $strip($details['notes'] ?? []);
    unset($details['emails']);
    return $details;
}
