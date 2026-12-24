<?php
/**
 * readme.txt must survive the plugin directory's own parser.
 *
 * On 2 Dec 2026 the directory reported, to the plugin authors only: "The
 * Description section is too long and was truncated. A maximum of 2,500 words
 * is supported." The Description section in readme.txt held 1,690 words, so
 * nothing in the file looked wrong.
 *
 * The cause is a rule the file does not show. The directory recognises exactly
 * seven section names, and ANY OTHER SECTION IS FOLDED INTO THE DESCRIPTION
 * before the words are counted — `class-parser.php` collects unknown sections
 * as `other_notes` and then does
 *
 *     $this->sections['description'] .= "\n" . $this->sections['other_notes'];
 *
 * In 1.5.6 that meant Description (1,690) + Privacy (1,249) + Additional
 * Information (38) = 3,040 words against a 2,500 limit, so the last 540 words
 * never reached the plugin page: the whole "What Queryra NEVER sends" list, the
 * store owner's controls, and the security links. The cut landed immediately
 * after the long list of what IS sent, which is the worst place in that section
 * for a privacy disclosure to stop. Those paragraphs also stopped existing as
 * originals on translate.wordpress.org, which silently orphaned translations
 * the Spanish team had already approved.
 *
 * Nothing in the repository would have caught it: the truncation is silent on
 * the public page, and the warning is visible only to committers, on a page
 * nobody opens between releases. So this file reproduces the parser's rules
 * over readme.txt, with the exact regular expressions and word-counting it
 * uses, and fails BEFORE a release instead of after one.
 *
 * It also keeps a margin. A section at 2,499 words passes the directory and
 * breaks on the next paragraph anyone adds, so the limits asserted here are
 * deliberately lower than the real ones (see HEADROOM below) — a failure is
 * then a reminder to move text, not a fire.
 *
 * Rules ported from (read on 2 Dec 2026):
 *   wordpress.org/.../plugin-directory/readme/class-parser.php
 *   wordpress.org/.../plugin-directory/readme/class-validator.php
 * The directory's own form is at
 *   https://wordpress.org/plugins/developers/readme-validator/
 *
 * Static analysis over readme.txt: no WordPress, no execution, no network.
 */
require_once __DIR__ . '/wp-stubs.php';

$root = dirname(__DIR__);

/**
 * Normally the repository's own readme.txt. A path may be passed instead, which
 * is how this file was checked against the 1.5.6 readme that the directory
 * actually truncated:
 *
 *     php test-readme-directory-limits.php ~/queryra-plugin-backup/readme.txt.przed-limitem-2026-12-02
 */
$readme_path = (isset($argv[1]) && $argv[1] !== '') ? $argv[1] : $root . '/readme.txt';
$readme      = file_get_contents($readme_path);
if ($readme === false) {
    fwrite(STDERR, "cannot read {$readme_path}\n");
    exit(1);
}
if ($readme_path !== $root . '/readme.txt') {
    printf("reading %s\n\n", $readme_path);
}

/* ------------------------------------------------------------------ *
 * The parser's own rules, ported.
 * ------------------------------------------------------------------ */

/** Sections the directory knows. Everything else becomes other_notes. */
$expected_sections = array(
    'description', 'installation', 'faq', 'screenshots',
    'changelog', 'upgrade_notice', 'other_notes',
);

/** from => to */
$alias_sections = array(
    'frequently_asked_questions' => 'faq',
    'change_log'                 => 'changelog',
    'screenshot'                 => 'screenshots',
);

/** The directory's real limits, in words. 'section' is the fallback. */
$maximum_field_lengths = array(
    'short_description' => 150,   // characters, not words
    'section'           => 2500,
    'section-changelog' => 5000,
    'section-faq'       => 5000,
);

/**
 * What this project allows itself, leaving room to add a paragraph.
 *
 * Description is the tight one, because every non-standard section lands in it.
 */
$headroom = array(
    'description' => 2300,
    'faq'         => 4700,
    'changelog'   => 4700,
);

$ignore_tags = array('plugin', 'wordpress');

/**
 * Split readme.txt into sections the way class-parser.php does.
 *
 * Returns array($sections, $headers, $short_description, $titles_folded).
 */
function queryra_parse_readme($readme, $expected_sections, $alias_sections) {
    $lines   = explode("\n", str_replace(array("\r\n", "\r"), "\n", $readme));
    $headers = array();
    $name    = '';

    // Plugin name: === Name ===
    foreach ($lines as $i => $line) {
        if (preg_match('/^===\s*(.+?)\s*===/', trim($line), $m)) {
            $name = $m[1];
            unset($lines[$i]);
            break;
        }
        if (trim($line) !== '') {
            break;   // something other than the name header came first
        }
    }
    $lines = array_values($lines);

    // Header block: the keys the directory reads, until the first line that is
    // not one of them.
    $header_keys = 'Contributors|Tags|Requires at least|Tested up to|Stable tag'
        . '|Requires PHP|License URI|License|Donate link';
    foreach ($lines as $i => $line) {
        $trimmed = trim($line);
        if ($trimmed === '') {
            continue;
        }
        if (!preg_match('/^(' . $header_keys . '):\s*(.*)$/i', $trimmed, $m)) {
            break;
        }
        $headers[strtolower($m[1])] = trim($m[2]);
        unset($lines[$i]);
    }
    $lines = array_values($lines);

    // Short description: the text before the first == Section ==.
    $short = '';
    foreach ($lines as $line) {
        if (preg_match('/^\s*==[^=]/', $line)) {
            break;
        }
        $short .= $line . "\n";
    }
    $short = trim($short);

    // Sections, with unknown ones folded into other_notes.
    $sections = array();
    $folded   = array();
    $section  = null;
    $current  = '';
    foreach ($lines as $line) {
        if (preg_match('/^\s*(={2,})\s*(.+?)\s*=+\s*$/', $line, $m)) {
            if ($section !== null) {
                $sections[$section] = (isset($sections[$section]) ? $sections[$section] : '') . trim($current);
            }
            $current = '';
            $title   = trim($m[2]);
            $key     = strtolower(str_replace(' ', '_', $title));
            if (isset($alias_sections[$key])) {
                $key = $alias_sections[$key];
            }
            if (!in_array($key, $expected_sections, true)) {
                // The parser keeps the title as an <h3> inside other_notes.
                $current .= '<h3>' . $title . '</h3>';
                $folded[] = $title;
                $key      = 'other_notes';
            }
            $section = $key;
            continue;
        }
        if ($section !== null) {
            $current .= $line . "\n";
        }
    }
    if ($section !== null) {
        $sections[$section] = (isset($sections[$section]) ? $sections[$section] : '') . trim($current);
    }

    // "Suffix the Other Notes section to the description."
    if (!empty($sections['other_notes'])) {
        $sections['description'] = $sections['description'] . "\n" . $sections['other_notes'];
        unset($sections['other_notes']);
    }

    return array($sections, $headers, $short, $folded, $name);
}

/**
 * The parser's word count: it splits on whitespace KEEPING the separators and
 * compares the number of pieces with twice the limit. Counting words another
 * way gives a number that is close but not the one that decides the cut.
 */
function queryra_pieces($text) {
    $pieces = @preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($pieces === false) {
        $pieces = preg_split('/(\s+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    }
    return $pieces;
}

function queryra_words($text) {
    $n = 0;
    foreach (queryra_pieces($text) as $piece) {
        if (trim($piece) !== '') {
            $n++;
        }
    }
    return $n;
}

/** True when the directory would trim this section. */
function queryra_would_trim($text, $limit) {
    return count(queryra_pieces($text)) >= $limit * 2;
}

list($sections, $headers, $short_description, $folded, $plugin_name) =
    queryra_parse_readme($readme, $expected_sections, $alias_sections);

/* ------------------------------------------------------------------ *
 * 1. The rule that is invisible in the file
 * ------------------------------------------------------------------ */

echo "--- sections the directory folds into the Description ---\n";

// Documented, not forbidden: Privacy belongs in the readme. What matters is
// that whoever edits it knows those words are spent from the Description's
// budget, which is what nobody knew in 1.5.6.
check('readme has sections the directory folds into the Description',
    count($folded) > 0, true);
printf("     folded: %s\n", $folded ? implode(', ', $folded) : '(none)');
check('the Description section is parsed',
    isset($sections['description']), true);

/* ------------------------------------------------------------------ *
 * 2. Word limits, as the directory applies them
 * ------------------------------------------------------------------ */

echo "\n--- nothing is truncated ---\n";

foreach ($sections as $section => $content) {
    $key   = isset($maximum_field_lengths["section-{$section}"])
        ? "section-{$section}" : 'section';
    $limit = $maximum_field_lengths[$key];
    $words = queryra_words($content);

    check(sprintf('%s is not truncated (%d words, limit %d)', $section, $words, $limit),
        queryra_would_trim($content, $limit), false);
}

echo "\n--- and keeps room for one more paragraph ---\n";

foreach ($headroom as $section => $allowed) {
    if (!isset($sections[$section])) {
        continue;
    }
    $words = queryra_words($sections[$section]);
    check(sprintf('%s stays under this project\'s own %d words (%d now)', $section, $allowed, $words),
        $words <= $allowed, true);
}

/* ------------------------------------------------------------------ *
 * 3. Short description: 150 CHARACTERS, measured decoded
 * ------------------------------------------------------------------ */

echo "\n--- short description ---\n";

$short_len = mb_strlen(html_entity_decode($short_description) ?: $short_description);
check('a short description is present', $short_description !== '', true);
check(sprintf('short description fits 150 characters (%d now)', $short_len),
    $short_len <= $maximum_field_lengths['short_description'], true);
check('short description is one paragraph',
    strpos($short_description, "\n\n") === false, true);

/* ------------------------------------------------------------------ *
 * 4. Headers the directory reads, and the shapes it accepts
 * ------------------------------------------------------------------ */

echo "\n--- headers ---\n";

check('plugin name header is present', $plugin_name !== '', true);

foreach (array(
    'contributors', 'tags', 'requires at least', 'tested up to',
    'stable tag', 'requires php', 'license',
) as $required) {
    check(sprintf('header "%s" is present', $required),
        isset($headers[$required]) && $headers[$required] !== '', true);
}

// sanitize_tested() / sanitize_requires(): x.y or x.y.z, after -RC and friends
// are stripped. "7.2-RC3" is accepted, "7.2.0.1" and "latest" are not.
//
// One half of that rule cannot be checked here. The directory also refuses
// anything above the current stable WordPress + 0.1, so "Tested up to: 7.2" is
// accepted while 7.1 is stable and would be silently ignored if the field ever
// ran further ahead than one release. Knowing which version is stable needs the
// network, and these tests run offline, so that one is on whoever bumps the
// field: check it against the directory's own validator at
// https://wordpress.org/plugins/developers/readme-validator/
$version_shape = '!^\d+\.\d(\.\d+)?$!';
foreach (array('tested up to', 'requires at least') as $field) {
    if (!isset($headers[$field])) {
        continue;
    }
    $value = $headers[$field];
    foreach (array('WP', 'WordPress', 'latest', 'trunk') as $phrase) {
        $value = trim(str_ireplace($phrase, '', $value));
    }
    list($value) = explode('-', $value);
    check(sprintf('"%s: %s" is a shape the directory accepts', $field, $headers[$field]),
        (bool) preg_match($version_shape, $value), true);
}

// sanitize_requires_php(): x.y or x.y.z only.
if (isset($headers['requires php'])) {
    check(sprintf('"Requires PHP: %s" is a shape the directory accepts', $headers['requires php']),
        (bool) preg_match('!^\d+(\.\d+){1,2}$!', trim($headers['requires php'])), true);
}

// A "trunk" stable tag means the plugin cannot be rolled back.
if (isset($headers['stable tag'])) {
    check('Stable tag is a real tag, not trunk',
        strpos($headers['stable tag'], 'trunk') === false, true);
}

// The directory ignores everything past the fifth tag, and two tags outright.
$tags = array();
if (isset($headers['tags'])) {
    foreach (explode(',', $headers['tags']) as $tag) {
        $tag = trim($tag);
        if ($tag !== '') {
            $tags[] = $tag;
        }
    }
}
check(sprintf('at most 5 tags (%d now)', count($tags)), count($tags) <= 5, true);
check('no tag the directory refuses outright',
    array_values(array_intersect(array_map('strtolower', $tags), $ignore_tags)), array());

/* ------------------------------------------------------------------ *
 * 5. Sections the directory expects to find
 * ------------------------------------------------------------------ */

echo "\n--- sections the directory looks for ---\n";

foreach (array('faq', 'changelog', 'upgrade_notice', 'screenshots', 'installation') as $section) {
    check(sprintf('section "%s" is present', $section),
        isset($sections[$section]) && trim($sections[$section]) !== '', true);
}

/* ------------------------------------------------------------------ *
 * 6. Stable tag against the version the code announces
 * ------------------------------------------------------------------ */

echo "\n--- stable tag matches the plugin header ---\n";

// version_tag_mismatch: the directory compares the Version: header in the main
// plugin file with the SVN tag it imported, and refuses the release on a
// mismatch. Stable tag is the local proxy for that tag.
$main = file_get_contents($root . '/queryra-ai-search.php');
preg_match('/^\s*\*\s*Version:\s*(.+)$/m', $main, $m);
$code_version = isset($m[1]) ? trim($m[1]) : '';
check('plugin file declares a version', $code_version !== '', true);
if (isset($headers['stable tag']) && $code_version !== '') {
    check(sprintf('Stable tag (%s) matches Version: (%s)', $headers['stable tag'], $code_version),
        $headers['stable tag'] === $code_version, true);
}

// Three places hold the number and each is read by someone else: release.sh
// reads the Version: header, the directory compares it with the imported tag,
// and QUERYRA_VERSION is what the plugin itself reports — in asset URLs, in the
// activation report, in support threads. A bump that misses one of them ships a
// plugin whose own version is wrong, and nothing in the release path notices.
preg_match("/define\('QUERYRA_VERSION',\s*'([^']+)'\)/", $main, $cv);
$const_version = isset($cv[1]) ? trim($cv[1]) : '';
check('the code declares a version constant', $const_version !== '', true);
if ($const_version !== '' && $code_version !== '') {
    check(sprintf('QUERYRA_VERSION (%s) matches Version: (%s)', $const_version, $code_version),
        $const_version === $code_version, true);
}

// changelog.txt is the full history, newest first. Its top entry has to be the
// version being shipped: an entry left behind is how a release goes out
// carrying the previous version's notes, which is worse than none at all.
$changelog = file_get_contents($root . '/changelog.txt');
preg_match('/^(\d{4}-\d{2}-\d{2}) - version (.+)$/m', (string) $changelog, $cl);
check('changelog.txt opens with a dated entry', isset($cl[2]), true);
if (isset($cl[2]) && $code_version !== '') {
    check(sprintf('newest changelog entry (%s) is this version (%s)', trim($cl[2]), $code_version),
        trim($cl[2]) === $code_version, true);
    check(sprintf('and carries a real date (%s)', $cl[1]), (bool) strtotime($cl[1]), true);
}

/* ------------------------------------------------------------------ *
 * 7. Screenshot captions against the files that exist
 * ------------------------------------------------------------------ */

echo "\n--- screenshots ---\n";

// The captions are numbered; the images live in the SVN assets folder, which is
// a sibling checkout and may not be present. Skipped rather than failed then,
// so the file still runs in a bare clone.
$assets = $root . '/queryra-ai-search/assets';
$numbers = array();
if (isset($sections['screenshots'])) {
    preg_match_all('/^\s*(\d+)\.\s+\S/m', $sections['screenshots'], $mm);
    $numbers = array_map('intval', $mm[1]);
}
check('screenshot captions are numbered', count($numbers) > 0, true);
check('caption numbers run 1..n with no gaps',
    $numbers, range(1, count($numbers)));

if (is_dir($assets)) {
    $files = glob($assets . '/screenshot-*.png');
    $have  = array();
    foreach ($files as $file) {
        if (preg_match('/screenshot-(\d+)\.png$/', $file, $m)) {
            $have[] = (int) $m[1];
        }
    }
    sort($have);
    check(sprintf('every caption has an image (%d captions, %d images)', count($numbers), count($have)),
        array_values(array_diff($numbers, $have)), array());
    check('no image is left without a caption',
        array_values(array_diff($have, $numbers)), array());
} else {
    echo "     (assets checkout not present, image comparison skipped)\n";
}

printf("\n%d passed, %d failed\n", $GLOBALS['q_pass'], $GLOBALS['q_fail']);
exit($GLOBALS['q_fail'] > 0 ? 1 : 0);
