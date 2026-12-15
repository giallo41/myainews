<?php
// Checks the arXiv author parser against saved paper pages (tools/fixtures/arxiv).
// Usage: php tools/test-arxiv-parser.php
declare(strict_types=1);

define('DATA_DIR', sys_get_temp_dir());
require __DIR__ . '/../public/api/lib/arxiv_html.php';

$cases = [
    // per-author affiliation + mailto email
    '2612.20320v1' => ['authors' => 4, 'emails' => ['yifanx14@illinois.edu', 'liang94@illinois.edu', 'zpchen@tsinghua.edu.cn', 'yilingl@illinois.edu'],
        'author0' => ['Yifan Xiong', 'University of Illinois Urbana-Champaign, Urbana, USA']],
    // affiliation lines with a plain-text email
    '2612.20329v1' => ['authors' => 2, 'emails' => ['xz296@njit.edu', 'gwang@njit.edu'],
        'author0' => ['Xuan Zhang', 'New Jersey Institute of Technology']],
    // numbered affiliations printed under the abstract
    '2612.20339v1' => ['authors' => 3, 'emails' => ['yunwei356@gmail.com', 'wenhuizhang@roblox.com', 'contact@multikernel.io'],
        'notes' => ['¹University of California, Santa Cruz, CA, USA', '²Roblox, San Mateo, CA, USA']],
    // one combined block with superscript markers
    '2612.20135v1' => ['authors' => 1, 'emails' => ['litian.li@polyu.edu.hk', 'chenghqiu2-c@my.cityu.edu.hk'],
        'author0' => ['Chulong Zhang¹ Guang Yang² Jiaming Wu¹', '¹Department of Health Technology and Informatics'], 'noNotes' => true],
    // "{a, b}@host" grouped emails
    '2612.20218v1' => ['authors' => 3, 'emails' => ['faisal.ahmed@utsa.edu', 'john.quarles@utsa.edu', 'kevin.desai@utsa.edu'], 'noNotes' => true],
    // email with URLs glued on
    '2612.20219v1' => ['authors' => 3, 'emails' => ['d.ulmer@mailbox.org'], 'author0' => ['Dennis Ulmer', 'd.ulmer@mailbox.org']],
    // affiliations in a "thanks" footnote
    '2612.20152v1' => ['authors' => 5, 'emails' => [], 'author4' => ['Christian Esteve Rothenberg', 'C. E. Rothenberg is with the University of Campinas (UNICAMP), Brazil.']],
    // shared affiliation after a group of authors; figure caption must not become a note
    '2612.20271v1' => ['authors' => 7, 'emails' => [], 'author0' => ['Saif Punjwani', 'NVIDIA Columbia University'], 'noNotes' => true],
    '2612.20239v1' => ['authors' => 8, 'emails' => [], 'author0' => ['Pinqiao Wang', 'School of Data Science, University of Virginia'], 'noNotes' => true],
];

$failures = 0;
$fail = function (string $id, string $message) use (&$failures): void {
    echo "FAIL  $id: $message\n";
    $failures++;
};

foreach ($cases as $id => $expect) {
    $result = arxiv_parse_html((string) file_get_contents(__DIR__ . "/fixtures/arxiv/$id.html"));
    $before = $failures;
    if (!$result['found']) {
        $fail($id, 'author block not found');
        continue;
    }
    if (count($result['authors']) !== $expect['authors']) {
        $fail($id, 'expected ' . $expect['authors'] . ' authors, got ' . count($result['authors']));
    }
    if ($result['emails'] !== $expect['emails']) {
        $fail($id, 'emails ' . json_encode($result['emails']) . ' != ' . json_encode($expect['emails']));
    }
    foreach ($expect as $key => $value) {
        if (preg_match('/^author(\d+)$/', $key, $m)) {
            $author = $result['authors'][(int) $m[1]] ?? ['name' => '', 'lines' => []];
            if ($author['name'] !== $value[0]) {
                $fail($id, "author {$m[1]} name '{$author['name']}' != '{$value[0]}'");
            }
            if (!in_array($value[1], $author['lines'], true)) {
                $fail($id, "author {$m[1]} lines " . json_encode($author['lines'], JSON_UNESCAPED_UNICODE) . " lack '{$value[1]}'");
            }
        }
    }
    foreach ($expect['notes'] ?? [] as $note) {
        if (!in_array($note, $result['notes'], true)) {
            $fail($id, 'notes ' . json_encode($result['notes'], JSON_UNESCAPED_UNICODE) . " lack '$note'");
        }
    }
    if (!empty($expect['noNotes']) && $result['notes']) {
        $fail($id, 'unexpected notes ' . json_encode($result['notes'], JSON_UNESCAPED_UNICODE));
    }
    if ($failures === $before) {
        echo "PASS  $id\n";
    }
}

// Display copy must not contain email addresses.
foreach (array_keys($cases) as $id) {
    $shown = details_without_emails(arxiv_parse_html((string) file_get_contents(__DIR__ . "/fixtures/arxiv/$id.html")));
    $json = json_encode($shown, JSON_UNESCAPED_UNICODE);
    if (isset($shown['emails']) || preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}|\}@/', $json)) {
        $fail($id, 'display details still contain emails: ' . $json);
    }
}
$shown = details_without_emails(arxiv_parse_html((string) file_get_contents(__DIR__ . '/fixtures/arxiv/2612.20329v1.html')));
if ($shown['authors'][0]['lines'] !== ['Department of Computer Science', 'New Jersey Institute of Technology', 'Newark, NJ, USA']) {
    $fail('2612.20329v1', 'email-free lines wrong: ' . json_encode($shown['authors'][0]['lines']));
}
$shown = details_without_emails(arxiv_parse_html((string) file_get_contents(__DIR__ . '/fixtures/arxiv/2612.20135v1.html')));
if (!in_array('Tian Li', $shown['authors'][0]['lines'], true) || !in_array('Chenghao Qiu', $shown['authors'][0]['lines'], true)) {
    $fail('2612.20135v1', 'corresponding author name lost: ' . json_encode($shown['authors'][0]['lines'], JSON_UNESCAPED_UNICODE));
}

if ($failures) {
    echo "$failures failure(s)\n";
    exit(1);
}
echo "All parser checks passed\n";
