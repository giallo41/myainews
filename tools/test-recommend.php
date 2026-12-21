<?php
// Tests for the tokenizer, email cleaning and TF-IDF recommendations (lib/recommend.php).
// Run: php tools/test-recommend.php
declare(strict_types=1);

define('APP_TZ', 'Asia/Seoul');
require __DIR__ . '/../public/api/lib/llm.php';
require __DIR__ . '/../public/api/lib/items.php';
require __DIR__ . '/../public/api/lib/recommend.php';

$failures = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . ($ok ? '' : ': ' . json_encode($detail, JSON_UNESCAPED_UNICODE)) . "\n";
    if (!$ok) {
        $failures++;
    }
}

// Tokenizer
$terms = text_terms('The proposed Agents use Retrieval-Augmented policies on H100 GPUs; see https://x.com/abc 에이전트 연구');
check('drops stopwords', !in_array('the', $terms, true) && !in_array('proposed', $terms, true), $terms);
check('folds plurals', in_array('agent', $terms, true) && in_array('policy', $terms, true) && in_array('gpu', $terms, true), $terms);
check('keeps hyphenated words', in_array('retrieval-augmented', $terms, true), $terms);
check('keeps model names with digits', in_array('h100', $terms, true), $terms);
check('drops urls', !in_array('abc', $terms, true), $terms);
check('keeps Korean words', in_array('에이전트', $terms, true) && in_array('연구', $terms, true), $terms);
check('folds -sses plurals', text_terms('losses classes') === ['loss', 'class'], text_terms('losses classes'));
check('leaves analysis/loss alone', text_terms('analysis loss robotics') === ['analysis', 'loss', 'robotics'], text_terms('analysis loss robotics'));

// Email cleaning
$clean = email_clean_text("Big news <https://track.example/abc>\r\n\r\n\r\n-----\n[image: logo]\nRead more (https://a.b/c) at https://x.y/z\n");
check('email: links and separators removed', $clean === "Big news\n\nRead more at", $clean);

// Recommendations
$items = [
    'a' => ['id' => 'a', 'source' => 'arxiv', 'title' => 'Multi-agent reinforcement learning for robot control', 'body' => 'We study multi-agent reinforcement learning with robots.'],
    'b' => ['id' => 'b', 'source' => 'arxiv', 'title' => 'Retrieval augmented generation for legal question answering', 'body' => 'Retrieval improves legal answers with a retriever.'],
    'c' => ['id' => 'c', 'source' => 'arxiv', 'title' => 'Robot manipulation with reinforcement learning', 'body' => 'Reinforcement learning policies for robot arms.'],
    'd' => ['id' => 'd', 'source' => 'email', 'title' => 'This week: retrieval and legal AI', 'body' => "Legal retrieval tools <https://x.y/z>\nUnsubscribe here"],
];
$itemTerms = array_map('item_terms', $items);
check('title counts twice', ($itemTerms['b']['legal'] ?? 0) === 3, $itemTerms['b']);

$none = recommend($itemTerms, []);
check('no clicks: no scores', $none['scores'] === [] && $none['profile'] === [] && $none['clicks'] === 0, $none);

$clicks = ['a' => ['id' => 'a', 'title' => $items['a']['title'], 'source' => 'arxiv', 'terms' => $itemTerms['a'], 'clicks' => [time()]]];
$rec = recommend($itemTerms, $clicks);
check('similar item scores above unrelated', $rec['scores']['c']['score'] > $rec['scores']['b']['score'], $rec['scores']);
check('unrelated item scores 0', $rec['scores']['b']['score'] == 0, $rec['scores']['b']);
check('matched terms explain the score', in_array('robot', $rec['scores']['c']['terms'], true) || in_array('reinforcement', $rec['scores']['c']['terms'], true), $rec['scores']['c']);
check('profile has interest keywords', in_array('robot', array_column($rec['profile'], 'term'), true), $rec['profile']);

// Clicks on legal/retrieval items, opened more often, take over.
$now = time();
$clicks['b'] = ['id' => 'b', 'title' => $items['b']['title'], 'source' => 'arxiv', 'terms' => $itemTerms['b'], 'clicks' => [$now - 3600, $now - 7200, $now - 9000]];
$rec = recommend($itemTerms, $clicks);
check('frequent clicks weigh more', $rec['scores']['d']['score'] > $rec['scores']['c']['score'], $rec['scores']);
$order = array_column($rec['profile'], 'term');
check('keywords of frequent clicks rank first', array_search('legal', $order, true) < array_search('robot', $order, true), $order);

// Clicked items no longer listed still shape the profile.
$old = ['old' => ['id' => 'old', 'title' => 'x', 'source' => 'arxiv', 'terms' => ['robot' => 3, 'grasping' => 2], 'clicks' => [$now]]];
$rec = recommend(['c' => $itemTerms['c'], 'b' => $itemTerms['b']], $old);
check('old clicks still count', $rec['scores']['c']['score'] > 0 && $rec['scores']['b']['score'] == 0, $rec['scores']);

// 30-day window
$pruned = clicks_prune(['x' => ['clicks' => [$now - 31 * 86400]], 'y' => ['clicks' => [$now - 31 * 86400, $now - 86400]]]);
check('clicks older than 30 days are dropped', array_keys($pruned) === ['y'] && count($pruned['y']['clicks']) === 1, $pruned);

// Equal clicks and TF-IDF, but robot appeared in more unclicked titles.
$equal = ['r' => ['robot' => 1], 'l' => ['legal' => 1]];
$history = [
    'r' => ['terms' => $equal['r'], 'clicks' => [$now]],
    'l' => ['terms' => $equal['l'], 'clicks' => [$now]],
];
$views = [
    'ignored' => ['terms' => ['robot'], 'times' => [$now, $now - 3600]],
    'expired' => ['terms' => ['legal'], 'times' => [$now - 31 * 86400]],
];
$views = recent_views($views);
check('expired views removed', array_keys($views) === ['ignored']);
$rank = recommend($equal, $history, $views);
check('higher keyword CTR wins a tie', $rank['scores']['l']['score'] > $rank['scores']['r']['score']);
check('missing impressions count at least the clicks', keyword_rates([], $history)['legal'] === 2 / 3);

// Sender domains
check('sender domain', sender_domain('"TLDR AI" <dan@tldrnewsletter.com>') === 'tldrnewsletter.com');
check('sender domain without name', sender_domain('news@mail.deeplearning.ai') === 'mail.deeplearning.ai');
$senders = ['deeplearning.ai', 'substack.com'];
check('sender subdomain allowed', sender_allowed('mail.deeplearning.ai', $senders));
check('sender exact allowed', sender_allowed('substack.com', $senders));
check('lookalike domain refused', !sender_allowed('notdeeplearning.ai', $senders) && !sender_allowed('substack.com.evil.io', $senders));

[$status, $count] = [$failures === 0, $failures];
echo $status ? "All recommendation tests passed\n" : "$count test(s) failed\n";
exit($status ? 0 : 1);
