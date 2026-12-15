<?php
declare(strict_types=1);

/*
 * News items, one file per day: data/items/YYYY-MM-DD.php = { "<id>": item, ... }
 * item: id, source ("arxiv" | "email"), sourceName, title, url, date (KST, Y-m-d),
 *       publishedAt (ISO 8601), authors (list), body (abstract / email text, server-side only)
 */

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
    foreach ($items as $item) {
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

function items_for_date(string $date): array
{
    return valid_date($date) ? array_values(store_read("items/$date", [])) : [];
}

function item_find(string $id, string $date): ?array
{
    if (!valid_date($date)) {
        return null;
    }
    $items = store_read("items/$date", []);
    return $items[$id] ?? null;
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
