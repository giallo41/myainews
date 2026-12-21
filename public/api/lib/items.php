<?php
declare(strict_types=1);

/*
 * News items, one file per day: data/items/YYYY-MM-DD.php = { "<id>": item, ... }
 * item: id, source ("arxiv" | "email"), sourceName, title, url, date (KST, Y-m-d),
 *       publishedAt (ISO 8601), authors (list), body (abstract / email text, server-side only),
 *       sender (email only: sender's domain, e.g. "tldrnewsletter.com")
 */

const LIST_DAYS = 7; // the list shows the last 7 days (today included)

function kst_date(string $iso): string
{
    $dt = new DateTime($iso);
    $dt->setTimezone(new DateTimeZone(APP_TZ));
    return $dt->format('Y-m-d');
}

function valid_date(string $date): bool
{
    return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $date);
}

/** Merge items into their day files. Existing items keep their stored fields. Returns how many were new. */
function items_merge(array $items): int
{
    $byDate = [];
    $dates = recent_dates();
    foreach ($items as $item) {
        if (!in_array($item['date'], $dates, true)) {
            continue;
        }
        $byDate[$item['date']][$item['id']] = $item;
    }
    $added = 0;
    foreach ($byDate as $date => $dayItems) {
        store_update("items/$date", function ($existing) use ($dayItems, &$added) {
            $existing = is_array($existing) ? $existing : [];
            foreach ($dayItems as $id => $item) {
                if (!isset($existing[$id])) {
                    $existing[$id] = $item;
                    $added++;
                }
            }
            return $existing;
        });
    }
    return $added;
}

/** @return list<array{date:string,count:int}> newest first */
function items_dates(int $limit = 60): array
{
    $files = glob(DATA_DIR . '/items/*.php') ?: [];
    $dates = [];
    foreach ($files as $file) {
        $date = basename($file, '.php');
        if (valid_date($date)) {
            $dates[] = $date;
        }
    }
    rsort($dates);
    $result = [];
    foreach (array_slice($dates, 0, $limit) as $date) {
        $result[] = ['date' => $date, 'count' => count(store_read("items/$date", []))];
    }
    return $result;
}

/** Dates of the list window, newest first. */
function recent_dates(int $days = LIST_DAYS): array
{
    $dates = [];
    $day = new DateTime('today', new DateTimeZone(APP_TZ));
    for ($i = 0; $i < $days; $i++) {
        $dates[] = $day->format('Y-m-d');
        $day->modify('-1 day');
    }
    return $dates;
}

/** Items of the last 7 days, id => item. Emails from senders no longer on the list are left out. */
function items_recent(array $senders): array
{
    $items = [];
    foreach (recent_dates() as $date) {
        foreach (store_read("items/$date", []) as $id => $item) {
            if (!item_allowed($item, $senders)) {
                continue;
            }
            $items[$id] = $item;
        }
    }
    return $items;
}

/** "TLDR AI <dan@tldrnewsletter.com>" -> "tldrnewsletter.com" */
function sender_domain(string $from): string
{
    if (preg_match('/<([^<>]+)>/', $from, $m)) {
        $from = $m[1];
    }
    $at = strrpos($from, '@');
    return $at === false ? '' : strtolower(trim(substr($from, $at + 1), " \t>\"'"));
}

/** True when the domain is one of the news senders or a subdomain of one ("mail.deeplearning.ai"). */
function sender_allowed(string $domain, array $senders): bool
{
    $domain = strtolower($domain);
    foreach ($senders as $allowed) {
        if ($domain === $allowed || substr($domain, -strlen($allowed) - 1) === '.' . $allowed) {
            return true;
        }
    }
    return false;
}

function items_for_date(string $date): array
{
    return valid_date($date) ? array_values(store_read("items/$date", [])) : [];
}

function item_allowed(array $item, array $senders): bool
{
    return $item['source'] === 'arxiv' || sender_allowed($item['sender'] ?? '', $senders);
}

function item_find(string $id, string $date): ?array
{
    if (!in_array($date, recent_dates(), true)) {
        return null;
    }
    $items = store_read("items/$date", []);
    return isset($items[$id]) && item_allowed($items[$id], news_senders()) ? $items[$id] : null;
}

function summary_key(string $id): string
{
    return 'summaries/' . sha1($id);
}

/** What the list view needs (no body). */
function item_public(array $item): array
{
    return [
        'id' => $item['id'],
        'source' => $item['source'],
        'sourceName' => $item['sourceName'] ?? '',
        'title' => $item['title'],
        'url' => $item['url'] ?? '',
        'date' => $item['date'],
        'publishedAt' => $item['publishedAt'] ?? '',
        'authors' => array_slice($item['authors'] ?? [], 0, 4),
        'authorCount' => count($item['authors'] ?? []),
        'summarized' => store_exists(summary_key($item['id'])),
    ];
}

/** The short text shown for an email: the newsletter with links and separators removed. */
function email_brief(array $item, int $max = 1500): string
{
    return text_cut(email_clean_text((string) ($item['body'] ?? '')), $max);
}
