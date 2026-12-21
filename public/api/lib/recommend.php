<?php
declare(strict_types=1);

/*
 * Recommendations from what was clicked in the last 30 days.
 *
 * Every opened item is recorded in data/clicks.php with the terms of its title and
 * abstract / email text. The interest profile is the sum of the TF-IDF vectors of the
 * clicked items (weighted by how often each was opened). Each item in the 7-day list is
 * scored by cosine similarity with that profile. IDF is computed over the current list
 * plus the clicked items, so terms that appear everywhere ("model", "learning") count little.
 */

const CLICK_WINDOW_DAYS = 30;
const CLICK_REPEAT_SECONDS = 30 * 60;   // opening the same item again within 30 min counts once
const CLICK_WEIGHT_CAP = 5;             // an item opened very often doesn't drown out the rest
const TERMS_PER_DOC = 80;               // terms kept per clicked item
const TERMS_CACHE_VERSION = 2;          // bump when the tokenizer changes

const STOPWORDS = [
    // English function words
    'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'any', 'can', 'had', 'her', 'was', 'one',
    'our', 'out', 'has', 'have', 'his', 'how', 'its', 'may', 'new', 'now', 'old', 'see', 'two', 'who',
    'did', 'get', 'got', 'let', 'say', 'she', 'too', 'use', 'used', 'uses', 'using', 'this', 'that',
    'these', 'those', 'with', 'from', 'into', 'onto', 'than', 'then', 'them', 'they', 'their', 'there',
    'here', 'what', 'when', 'where', 'which', 'while', 'will', 'would', 'could', 'should', 'been',
    'being', 'were', 'also', 'such', 'more', 'most', 'many', 'much', 'some', 'each', 'other', 'over',
    'under', 'about', 'after', 'before', 'between', 'both', 'only', 'very', 'just', 'like', 'well',
    'via', 'per', 'yet', 'does', 'doing', 'done', 'make', 'makes', 'made', 'your', 'yours', 'ours',
    'without', 'within', 'across', 'through', 'however', 'thus', 'therefore', 'whether', 'because',
    'since', 'until', 'upon', 'among', 'along', 'still', 'even', 'ever', 'every', 'again', 'further',
    'often', 'why', 'whose', 'whom', 'him', 'own', 'same', 'few', 'less',
    'least', 'first', 'second', 'third', 'last', 'next', 'week', 'today', 'year', 'years', 'day', 'days',
    // Academic boilerplate
    'paper', 'propose', 'proposed', 'proposes', 'present', 'presents', 'presented', 'show', 'shows',
    'shown', 'demonstrate', 'demonstrates', 'result', 'results', 'approach', 'approaches', 'method',
    'methods', 'novel', 'existing', 'based', 'work', 'works', 'study', 'studies', 'introduce',
    'introduces', 'framework', 'achieve', 'achieves', 'significantly', 'significant', 'experiments',
    'experimental', 'extensive', 'furthermore', 'moreover', 'respectively', 'state', 'art', 'code',
    'available', 'github', 'outperform', 'outperforms', 'performance', 'improve', 'improves', 'task',
    'tasks', 'evaluate', 'evaluation', 'problem', 'problems', 'key', 'different', 'various', 'specific',
    // Newsletter boilerplate
    'http', 'https', 'www', 'com', 'org', 'html', 'email', 'emails', 'newsletter', 'subscribe',
    'unsubscribe', 'subscribed', 'subscription', 'click', 'view', 'browser', 'read', 'reading',
    'sponsor', 'sponsored', 'privacy', 'preferences', 'update', 'updates', 'share', 'link',
    'links', 'online', 'free', 'sign', 'signup', 'forward', 'forwarded', 'reply', 'inbox', 'post',
    'posts', 'issue', 'edition', 'minute', 'minutes', 'want', 'know', 'need', 'help',
    'team', 'thanks', 'thank', 'hello', 'hey', 'welcome', 'latest', 'news', 'image',
    // Korean particles / filler that survive as separate words
    '그리고', '하지만', '그러나', '또한', '이번', '대한', '위한', '통해', '있는', '있습니다', '합니다',
];

/** Plain text of an email: links, image placeholders and separator lines removed. */
function email_clean_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = (string) preg_replace('/<\s*https?:\/\/[^>\s]*>/i', '', $text);  // "Title <https://...>"
    $text = (string) preg_replace('/\(\s*https?:\/\/[^)\s]*\)/i', '', $text); // "[Title](https://...)"
    $text = (string) preg_replace('/https?:\/\/\S+/i', '', $text);
    $text = (string) preg_replace('/\[image:[^\]]*\]/i', '', $text);
    $text = (string) preg_replace('/^[ \t]*[-=_*#~•|]{3,}[ \t]*$/m', '', $text); // ---- lines
    $text = (string) preg_replace('/[ \t\x{00A0}\x{200C}\x{034F}\x{FEFF}]+/u', ' ', $text);
    $text = (string) preg_replace('/^ +| +$/m', '', $text);
    $text = (string) preg_replace('/\n{3,}/', "\n\n", $text);
    return trim($text);
}

/** Lower-cased words: English (3+ chars, simple plural folding) and Korean (2+ syllables). */
function text_terms(string $text): array
{
    static $stop = null;
    if ($stop === null) {
        $stop = array_flip(STOPWORDS);
    }
    $text = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
    $text = (string) preg_replace('/https?:\/\/\S+/', ' ', $text);
    preg_match_all('/[a-z][a-z0-9]*(?:-[a-z0-9]+)*|[가-힣]{2,}/u', $text, $m);
    $terms = [];
    foreach ($m[0] as $word) {
        if (strlen($word) < 3 || isset($stop[$word])) {
            continue;
        }
        // "models" -> "model", "policies" -> "policy", "gpus" -> "gpu";
        // leaves "loss", "focus", "corpus", "analysis", "robotics"
        if (strlen($word) > 3 && substr($word, -1) === 's' && !preg_match('/(ss|is|ics)$/', $word)
            && !(strlen($word) > 4 && substr($word, -2) === 'us')) {
            if (substr($word, -3) === 'ies') {
                $word = substr($word, 0, -3) . 'y';
            } elseif (substr($word, -4) === 'sses') { // "losses", "classes", "processes"
                $word = substr($word, 0, -2);
            } else {
                $word = substr($word, 0, -1);
            }
        }
        if (isset($stop[$word])) {
            continue;
        }
        $terms[] = $word;
    }
    return $terms;
}

/** Term counts of an item: the title counts twice, then the abstract / start of the email. */
function item_terms(array $item): array
{
    $body = (string) ($item['body'] ?? '');
    if (($item['source'] ?? '') === 'email') {
        $body = text_cut(email_clean_text($body), 4000);
    }
    $title = (string) ($item['title'] ?? '');
    $counts = array_count_values(text_terms($title . "\n" . $title . "\n" . $body));
    arsort($counts);
    return $counts;
}

/** Term counts for every item of one day, cached until the day file changes. */
function day_terms(string $date): array
{
    $file = store_path("items/$date");
    if (!is_file($file)) {
        return [];
    }
    $mtime = (int) filemtime($file);
    $cache = store_read("terms/$date", []);
    if (($cache['mtime'] ?? 0) === $mtime && ($cache['version'] ?? 0) === TERMS_CACHE_VERSION) {
        return $cache['terms'] ?? [];
    }
    $terms = [];
    foreach (store_read("items/$date", []) as $id => $item) {
        $terms[$id] = array_slice(item_terms($item), 0, 200, true);
    }
    try {
        store_write("terms/$date", ['mtime' => $mtime, 'version' => TERMS_CACHE_VERSION, 'terms' => $terms]);
    } catch (Throwable $e) {
        // A missing cache only costs time.
    }
    return $terms;
}

/** Click records from the last 30 days: id => {id, title, source, terms, clicks: [unix time, ...]} */
function clicks_recent(): array
{
    return clicks_prune(store_read('clicks', []));
}

function clicks_prune(array $clicks): array
{
    $cutoff = time() - CLICK_WINDOW_DAYS * 86400;
    $result = [];
    foreach ($clicks as $id => $entry) {
        $times = array_values(array_filter((array) ($entry['clicks'] ?? []), function ($t) use ($cutoff) {
            return (int) $t >= $cutoff;
        }));
        if ($times) {
            $entry['clicks'] = $times;
            $result[$id] = $entry;
        }
    }
    return $result;
}

/** Records that an item was opened. Returns false when it was a repeat within 30 minutes. */
function click_record(array $item): bool
{
    $now = time();
    $counted = false;
    store_update('clicks', function ($clicks) use ($item, $now, &$counted) {
        $clicks = clicks_prune(is_array($clicks) ? $clicks : []);
        $id = $item['id'];
        $entry = $clicks[$id] ?? [
            'id' => $id,
            'title' => $item['title'],
            'source' => $item['source'],
            'terms' => array_slice(item_terms($item), 0, TERMS_PER_DOC, true),
            'clicks' => [],
        ];
        $last = $entry['clicks'] ? max($entry['clicks']) : 0;
        if ($now - $last >= CLICK_REPEAT_SECONDS) {
            $entry['clicks'][] = $now;
            $counted = true;
        }
        $clicks[$id] = $entry;
        return $clicks;
    });
    return $counted;
}

function clicks_reset(): void
{
    store_write('clicks', []);
    store_write('views', []);
}

/** Keep only the timestamps and keywords of titles seen in the last 30 days. */
function recent_views(array $views): array
{
    $cutoff = time() - CLICK_WINDOW_DAYS * 86400;
    foreach ($views as $id => $view) {
        $times = array_values(array_filter($view['times'], function ($t) use ($cutoff) {
            return $t >= $cutoff;
        }));
        if ($times) {
            $views[$id]['times'] = $times;
        } else {
            unset($views[$id]);
        }
    }
    return $views;
}

function record_views(array $items): int
{
    $added = 0;
    store_update('views', function ($views) use ($items, &$added) {
        $views = recent_views($views);
        $now = time();
        foreach ($items as $item) {
            $id = $item['id'];
            if (!isset($views[$id])) {
                $views[$id] = [
                    'terms' => array_slice(array_keys(item_terms($item)), 0, TERMS_PER_DOC),
                    'times' => [],
                ];
            }
            $times = $views[$id]['times'];
            if (!$times || $now - max($times) >= CLICK_REPEAT_SECONDS) {
                $views[$id]['times'][] = $now;
                $added++;
            }
        }
        return $views;
    });
    return $added;
}

/** A click implies a view even when the browser missed the impression. */
function keyword_rates(array $views, array $clicks): array
{
    $seen = $opened = [];
    foreach ($views + $clicks as $id => $entry) {
        $hits = count($clicks[$id]['clicks'] ?? []);
        $viewsCount = max($hits, count($entry['times'] ?? []));
        $terms = isset($views[$id]) ? $entry['terms'] : array_keys($entry['terms']);
        foreach ($terms as $term) {
            $seen[$term] = ($seen[$term] ?? 0) + $viewsCount;
            $opened[$term] = ($opened[$term] ?? 0) + $hits;
        }
    }
    $rates = [];
    foreach ($opened as $term => $hits) {
        // Beta(1, 1) smoothing limits the effect of a single impression.
        $rates[$term] = ($hits + 1) / ($seen[$term] + 2);
    }
    return $rates;
}

/** recommend() for the current 7-day list (items_recent()). */
function recommend_recent(array $items, array $clicks): array
{
    $itemTerms = [];
    foreach (recent_dates() as $date) {
        foreach (day_terms($date) as $id => $terms) {
            if (isset($items[$id])) {
                $itemTerms[$id] = $terms;
            }
        }
    }
    return recommend($itemTerms, $clicks, recent_views(store_read('views', [])));
}

/** Sublinear TF-IDF, L2-normalised. */
function tfidf_vector(array $counts, array $idf): array
{
    $vec = [];
    $norm = 0.0;
    foreach ($counts as $term => $tf) {
        $w = (1 + log((float) $tf)) * ($idf[$term] ?? 0.0);
        if ($w > 0) {
            $vec[$term] = $w;
            $norm += $w * $w;
        }
    }
    if ($norm > 0) {
        $norm = sqrt($norm);
        foreach ($vec as $term => $w) {
            $vec[$term] = $w / $norm;
        }
    }
    return $vec;
}

/**
 * Scores items against the click profile.
 * $itemTerms: id => term counts for the listed items.
 * Returns [scores: id => {score, terms: top matching terms}, profile: [{term, weight}], clickedItems, clicks].
 */
function recommend(array $itemTerms, array $clicks, array $views = []): array
{
    // Documents for IDF: the listed items plus clicked items no longer listed.
    $docs = $itemTerms;
    foreach ($clicks as $id => $entry) {
        if (!isset($docs[$id])) {
            $docs[$id] = (array) ($entry['terms'] ?? []);
        }
    }
    $n = count($docs);
    $df = [];
    foreach ($docs as $counts) {
        foreach ($counts as $term => $_) {
            $df[$term] = ($df[$term] ?? 0) + 1;
        }
    }
    $idf = [];
    foreach ($df as $term => $count) {
        $idf[$term] = log((1 + $n) / (1 + $count)) + 1;
    }

    $profile = [];
    $totalClicks = 0;
    foreach ($clicks as $id => $entry) {
        $weight = min(count($entry['clicks']), CLICK_WEIGHT_CAP);
        $totalClicks += count($entry['clicks']);
        foreach (tfidf_vector($docs[$id], $idf) as $term => $w) {
            $profile[$term] = ($profile[$term] ?? 0.0) + $weight * $w;
        }
    }
    if ($views) {
        foreach (keyword_rates($views, $clicks) as $term => $rate) {
            if (isset($profile[$term])) {
                $profile[$term] *= 1 + $rate;
            }
        }
    }
    arsort($profile);
    $profileNorm = sqrt(array_sum(array_map(function ($w) { return $w * $w; }, $profile)));

    $scores = [];
    if ($profileNorm > 0) {
        foreach ($itemTerms as $id => $counts) {
            $score = 0.0;
            $parts = [];
            foreach (tfidf_vector($counts, $idf) as $term => $w) {
                if (isset($profile[$term])) {
                    $part = $w * $profile[$term] / $profileNorm;
                    $score += $part;
                    $parts[$term] = $part;
                }
            }
            arsort($parts);
            $scores[$id] = ['score' => round($score, 4), 'terms' => array_slice(array_keys($parts), 0, 3)];
        }
    }

    // Shown keywords: words that also occur in other items (one-off words match nothing).
    $shown = array_filter($profile, function ($term) use ($df) {
        return ($df[$term] ?? 0) >= 2;
    }, ARRAY_FILTER_USE_KEY) ?: $profile;
    $top = [];
    $max = $shown ? reset($shown) : 0;
    foreach (array_slice($shown, 0, 20, true) as $term => $w) {
        $top[] = ['term' => (string) $term, 'weight' => round($w / $max, 3)];
    }
    return ['scores' => $scores, 'profile' => $top, 'clickedItems' => count($clicks), 'clicks' => $totalClicks];
}
