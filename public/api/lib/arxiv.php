<?php
declare(strict_types=1);

const ARXIV_REFRESH_SECONDS = 3 * 3600;   // re-fetch at most every 3 hours
const ARXIV_RETRY_SECONDS = 10 * 60;      // after a failure, wait 10 minutes
const ARXIV_PAGE = 200;
const ARXIV_MAX_PAGES = 5;                // at most 1,000 papers per refresh

/**
 * cs.AI papers submitted since $since (unix time), newest first. Pages through the API
 * until it reaches $since, so the first run fills the whole 7-day list; later runs
 * usually need one page.
 */
function arxiv_fetch_since(int $since): array
{
    $all = [];
    for ($page = 0; $page < ARXIV_MAX_PAGES; $page++) {
        if ($page > 0) {
            sleep(3); // arXiv asks for 3 seconds between API calls
        }
        $items = arxiv_fetch(ARXIV_PAGE, $page * ARXIV_PAGE);
        $all = array_merge($all, $items);
        $oldest = $items ? strtotime((string) end($items)['publishedAt']) : 0;
        if (count($items) < ARXIV_PAGE || $oldest < $since) {
            break;
        }
    }
    return $all;
}

/** One page of the latest cs.AI papers from the arXiv API, newest submissions first. */
function arxiv_fetch(int $max = ARXIV_PAGE, int $start = 0): array
{
    $url = 'https://export.arxiv.org/api/query?' . http_build_query([
        'search_query' => 'cat:cs.AI',
        'sortBy' => 'submittedDate',
        'sortOrder' => 'descending',
        'start' => $start,
        'max_results' => $max,
    ]);
    [$status, $body] = http_request('GET', $url, [], null, 45);
    if ($status !== 200) {
        throw new RuntimeException("arXiv API returned HTTP $status");
    }
    $feed = @simplexml_load_string($body);
    if ($feed === false) {
        throw new RuntimeException('arXiv API returned invalid XML');
    }

    $items = [];
    foreach ($feed->entry as $entry) {
        $absId = preg_replace('#^.*/abs/#', '', (string) $entry->id);
        $baseId = preg_replace('/v\d+$/', '', $absId);
        if ($baseId === '') {
            continue;
        }
        $authors = [];
        foreach ($entry->author as $author) {
            $authors[] = trim((string) $author->name);
        }
        $published = (string) $entry->published;
        $items[] = [
            'id' => "arxiv:$baseId",
            'source' => 'arxiv',
            'sourceName' => 'arXiv cs.AI',
            'title' => latex_unescape(squash_space((string) $entry->title)),
            'url' => "https://arxiv.org/abs/$baseId",
            'date' => kst_date($published),
            'publishedAt' => $published,
            'authors' => $authors,
            'body' => latex_unescape(squash_space((string) $entry->summary)),
        ];
    }
    return $items;
}

function squash_space(string $text): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** arXiv abstracts keep some LaTeX escapes ("29.8\%", "\&"); show them as plain text. */
function latex_unescape(string $text): string
{
    return strtr($text, ['\\%' => '%', '\\&' => '&', '\\$' => '$', '\\#' => '#', '\\_' => '_']);
}

/** Fetch new papers if the cache is stale. Never throws: errors are recorded in meta. */
function arxiv_refresh_if_stale(bool $force = false): void
{
    $meta = store_read('meta', []);
    $now = time();
    $fresh = ($now - (int) ($meta['arxivFetchedAt'] ?? 0)) < ARXIV_REFRESH_SECONDS;
    $recentlyTried = ($now - (int) ($meta['arxivAttemptedAt'] ?? 0)) < ARXIV_RETRY_SECONDS;
    if (!$force && ($fresh || $recentlyTried)) {
        return;
    }

    // Only one request refreshes at a time; others just serve the cache.
    ensure_dir(DATA_DIR . '/locks');
    $lock = fopen(DATA_DIR . '/locks/arxiv-refresh.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return;
    }
    try {
        store_update('meta', function ($m) use ($now) {
            $m['arxivAttemptedAt'] = $now;
            return $m;
        });
        // Back to the previous fetch (minus a day for late announcements), never past the list window.
        $dates = recent_dates();
        $windowStart = (new DateTime(end($dates) . ' 00:00:00', new DateTimeZone(APP_TZ)))->getTimestamp();
        $since = max($windowStart, (int) ($meta['arxivFetchedAt'] ?? 0) - 86400);
        @set_time_limit(120);
        $added = items_merge(arxiv_fetch_since($since));
        store_update('meta', function ($m) use ($now, $added) {
            $m['arxivFetchedAt'] = $now;
            $m['arxivAdded'] = $added;
            unset($m['arxivError']);
            return $m;
        });
    } catch (Throwable $e) {
        store_update('meta', function ($m) use ($e) {
            $m['arxivError'] = $e->getMessage();
            return $m;
        });
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
