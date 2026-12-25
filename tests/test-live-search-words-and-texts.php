<?php
/**
 * Live search, 1 Dec 2026: every word on its own, and three texts the owner owns.
 *
 * TWO changes, one dropdown, so one file.
 *
 * 1. The Store API's `search` is one contiguous LIKE. Measured on a 221-product
 *    shop: "cocolo gel" returns nothing although "Cocolo Shower Gel" is on sale,
 *    while the shop's own results page finds thirteen products for the same
 *    words. So the dropdown said "No products matched" and the page one click
 *    away disagreed. The fix is deliberately NOT "send one word and filter the
 *    rest in the browser": "cocolo" matches 50 products, the route hands back 20
 *    of them in DATE order, and that filter finds one gel out of three. The
 *    phrase goes first, exactly as today, and only a zero buys a second request.
 *
 * 2. A Czech or Greek shop has no language pack for this plugin, so its
 *    dropdown is in English whatever the shop is in. Three fields in the panel
 *    fix that, and let any owner pick their own wording.
 *
 * What a PHP suite can hold of a JavaScript dropdown is the source of the
 * module plus everything that is decided in PHP, so that is what this file
 * does: real calls where the stubs reach (strings(), sanitize_text()), and
 * assertions over comment-stripped JS where they do not.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

$js  = file_get_contents(__DIR__ . '/../js/live-search.js');
$php = file_get_contents(__DIR__ . '/../includes/class-queryra-live-search.php');

/** Whole-line comments out: this module explains itself in prose that names
 *  the very strings being asserted on. */
$code = preg_replace('/^\s*\/\/.*$/m', '', $js);

echo "--- the phrase still goes first, and still costs one request ---\n";

/** One method's body: from its signature to whatever prototype comes next. */
$body_of = function ($name) use ($code) {
    $at = strpos($code, 'Instance.prototype.' . $name . ' = function');
    if ($at === false) {
        return '';
    }
    $rest = substr($code, $at + 1);
    $end  = strpos($rest, 'Instance.prototype.');

    return $end === false ? $rest : substr($rest, 0, $end);
};

$fetch = $body_of('fetch');

check('fetch() is still there', $fetch !== '', true);
check('the first ask carries the whole term',
    strpos($fetch, 'this.ask(term, this.cfg.fetch, signal)') !== false, true);

// Both halves of the brief's requirement: a query that works today must cost
// what it costs today, and must not come back in a different order.
check('a phrase that found something returns straight away',
    strpos($fetch, 'if (first.products.length || list.length < 2)') !== false, true);
check('so a single word never reaches the second request',
    strpos($fetch, 'list.length < 2') !== false, true);

echo "\n--- and only a zero buys the second one ---\n";

check('the second ask is wider than the first',
    strpos($fetch, 'self.cfg.fetchWide') !== false, true);
check('it searches one word, not the phrase',
    strpos($fetch, 'var probe = longestWord(list);') !== false, true);
check('the rest of the words are filtered here',
    strpos($fetch, 'hasEveryWord(product, rest)') !== false, true);

// One signal for the whole chain. Two controllers would let a newer keystroke
// kill one request and leave the other to answer into a panel that has moved on.
check('both requests share one abort signal',
    substr_count($fetch, ', signal'), 2);
check('and the signal is made once',
    strpos($fetch, 'var signal = controller ? controller.signal : undefined;') !== false, true);

echo "\n--- 100 is not a guess ---\n";

check('the wide limit is 100', Queryra_Live_Search::FETCH_WIDE_LIMIT, 100);
check('the narrow one is unchanged', Queryra_Live_Search::FETCH_LIMIT, 20);
check('the browser is told both',
    strpos($php, "'fetchWide'    => self::FETCH_WIDE_LIMIT,") !== false, true);

echo "\n--- the words themselves ---\n";

// Split on whitespace and nothing else. A \W+ split cuts "sk-001" into "sk"
// and "001", and a shopper typing a code is the case this dropdown already
// handles well. It also means Chinese, Japanese and Thai arrive as one word
// and keep exactly today's behaviour.
check('split on whitespace', strpos($code, "split(/\\s+/)") !== false, true);
// Checked as a call, not as text: the comment above it in the module explains
// why \W+ is wrong, and the word is therefore in the file on purpose.
check('never on word boundaries', (bool) preg_match('/split\(\/\\\\W/', $code), false);
check('the longest word is the probe',
    (bool) preg_match('/function longestWord\(list\)/', $code), true);

echo "\n--- the filter folds accents, because the database does ---\n";

// wp-test runs utf8mb4_unicode_520_ci, where "klicenka" = "Klíčenka" is true.
// A browser-side filter that did not fold would throw away rows the server had
// just matched, so the fix would introduce the bug it was written to remove.
check('fold() strips the combining marks',
    strpos($code, "normalize('NFD').replace(/[\\u0300-\\u036f]/g, '')") !== false, true);
check('and falls back rather than throwing on an old browser',
    strpos($code, 'if (!String.prototype.normalize)') !== false, true);
check('the word filter compares folded strings',
    (bool) preg_match('/function hasEveryWord\(product, list\).*?fold\(product && product\.name\).*?fold\(product && product\.sku\)/s', $code), true);
check('it checks the code as well as the name',
    strpos($code, "fold(product && product.sku)") !== false, true);

// Folding is for comparing only. NFD changes the string's length, so an index
// found in a folded name would slice the real one in the wrong place.
check('nothing is sliced by a folded index',
    (bool) preg_match('/function nameNodes\(name, term\)[\s\S]{0,900}?matchIndex\(name, term\)/', $code), true);

echo "\n--- the rows that come back are ranked, not just listed ---\n";

$rank = $body_of('rank');
check('rank() is still there', $rank !== '', true);

// 0-3 are the whole phrase and are untouched, so nothing that ranks today can
// be pushed below something that does not. 4 and 5 are the new rows.
foreach (array(0, 1, 2, 3, 4, 5, 6) as $tier) {
    check(sprintf('tier %d exists', $tier),
        strpos($rank, 'score = ' . $tier . ';') !== false, true);
}
check('every word in the name outranks every word in the code',
    strpos($rank, 'score = 4;') < strpos($rank, 'score = 5;'), true);
check('and both outrank "we cannot see where it matched"',
    strpos($rank, 'score = 5;') < strpos($rank, 'score = 6;'), true);

echo "\n--- the highlight follows the words ---\n";

// Before this, nameNodes() marked one contiguous range of the whole phrase, so
// every row the fallback brings back would have rendered with no <mark> at all.
check('the phrase is tried first, so today\'s highlight is unchanged',
    (bool) preg_match('/var at = matchIndex\(name, term\);\s*if \(at >= 0\)/', $code), true);
check('then each word',
    (bool) preg_match('/var wordAt = matchIndex\(name, list\[i\]\);/', $code), true);
check('overlapping marks are merged before anything is sliced',
    strpos($code, 'ranges[j][0] <= last[1]') !== false, true);

echo "\n--- the server says how big the match really is ---\n";

// The route sends X-WP-Total while handing back per_page rows. Without reading
// it, a word that matches more products than we asked for ends in a flat "No
// products matched" that the server has already contradicted.
check('X-WP-Total is read', strpos($code, "response.headers.get('X-WP-Total')") !== false, true);
check('a missing or unparsable header is treated as nothing known',
    strpos($code, 'isNaN(total) ? 0 : total') !== false, true);
check('nothing shown plus more held back means truncated',
    strpos($code, 'var truncated = !ranked.length && answer.total > 0;') !== false, true);
check('and then the "no products" line is not printed, nor under a row that offers AI',
    strpos($code, 'if (!truncated && !this.cfg.ai) {') !== false, true);
check('nor announced to a screen reader',
    strpos($code, 'if (!count && (truncated || this.cfg.ai)) {') !== false, true);
check('the row to the results page stays either way',
    substr_count($code, 'list.appendChild(aiRow);') >= 2, true);

echo "\n--- the cache holds the answer, not half of it ---\n";

check('what is stored is the merged result',
    strpos($code, 'self.memory[term] = { rows: ranked, truncated: truncated };') !== false, true);
check('and it is read back with its flag',
    strpos($code, 'this.render(term, this.memory[term].rows, this.memory[term].truncated);') !== false, true);

echo "\n=== the three texts ===\n";

echo "\n--- empty means the translated default ---\n";

$GLOBALS['q_options'] = array();
$s = Queryra_Live_Search::strings();

check('the AI row',      $s['withAi'], 'Search with AI: “%s”');
check('the plain row',   $s['plain'],  'Search: “%s”');
check('nothing matched', $s['none'],   'No products matched');

// The quotation marks used to be added by the script, which meant a Polish shop
// got English ones whatever its language pack said, and an owner writing their
// own text could not change them.
check('the quotes are part of the sentence now',
    strpos($s['withAi'], '“%s”') !== false, true);
check('so the script no longer adds its own',
    strpos($code, "'\u{201c}' + term + '\u{201d}'"), false);
check('and substitutes the bare term',
    strpos($code, "pattern.replace('%s', function () { return term; })") !== false, true);

echo "\n--- filled means the owner's words, untranslated ---\n";

update_option('queryra_ls_text_ai', 'Szukaj z AI: „%s”');
update_option('queryra_ls_text_plain', 'Szukaj: „%s”');
update_option('queryra_ls_text_none', 'Brak produktów');
$s = Queryra_Live_Search::strings();

check('the AI row',      $s['withAi'], 'Szukaj z AI: „%s”');
check('the plain row',   $s['plain'],  'Szukaj: „%s”');
check('nothing matched', $s['none'],   'Brak produktów');

// One field filled and the others empty is a dropdown in two languages, which
// is the owner's call to make — but each field must stand on its own.
$GLOBALS['q_options'] = array('queryra_ls_text_none' => 'Brak produktów');
$s = Queryra_Live_Search::strings();
check('one field filled leaves the others at their default', $s['withAi'], 'Search with AI: “%s”');
check('and the filled one is still the owner\'s', $s['none'], 'Brak produktów');

// Whitespace is not a text. An owner who clears a field by pressing space must
// get the default back, not a blank row.
$GLOBALS['q_options'] = array('queryra_ls_text_none' => "   \n\t ");
check('whitespace counts as empty', Queryra_Live_Search::strings()['none'], 'No products matched');

$GLOBALS['q_options'] = array('queryra_ls_text_none' => array('not', 'a', 'string'));
check('and so does a value that is not a string', Queryra_Live_Search::strings()['none'], 'No products matched');

$GLOBALS['q_options'] = array();

echo "\n--- what the field accepts ---\n";

check('the limit is 120 characters', Queryra_Live_Search::TEXT_MAX, 120);

// Counted in CHARACTERS, cut with mb_substr. substr() would slice a multibyte
// character in half and hand every later hop a string that is not valid UTF-8.
$long = str_repeat('ą', 200);
$cut  = Queryra_Live_Search::sanitize_text($long);
check('a long text is cut to the limit', mb_strlen($cut), 120);
check('and is still valid UTF-8', (bool) preg_match('//u', $cut), true);
check('every character survived whole', $cut, str_repeat('ą', 120));

check('tags are removed', Queryra_Live_Search::sanitize_text('<b>Search</b>: %s'), 'Search: %s');
check('and a script tag with it',
    strpos(Queryra_Live_Search::sanitize_text('<script>alert(1)</script>Search'), '<'), false);
check('a non-string becomes empty', Queryra_Live_Search::sanitize_text(array('x')), '');
check('and so does null', Queryra_Live_Search::sanitize_text(null), '');

// The owner's text is never run through sprintf, here or anywhere: one stray
// "%" is a ValueError on PHP 8, and a fatal inside a settings save is a white
// screen. Substitution happens in the browser, against the literal "%s".
check('a lone percent survives untouched',
    Queryra_Live_Search::sanitize_text('100% cotton: %s'), '100% cotton: %s');
check('so does a positional placeholder, as literal text',
    Queryra_Live_Search::sanitize_text('%1$s and %d'), '%1$s and %d');
check('nothing in the class calls sprintf on a stored text',
    (bool) preg_match('/sprintf\s*\(\s*\$?(value|text)/i', $php), false);

echo "\n--- plumbing ---\n";

check('three options, named once',
    Queryra_Live_Search::TEXT_OPTIONS,
    array('queryra_ls_text_ai', 'queryra_ls_text_plain', 'queryra_ls_text_none'));

$admin = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');

// setting_args() returns array() for an option it does not know, and
// register_setting() with no sanitize_callback stores whatever arrives. Leaving
// one of these out would fail open, and silently.
foreach (Queryra_Live_Search::TEXT_OPTIONS as $option) {
    check(sprintf('%-22s is registered in the live search group', $option),
        in_array($option, Queryra_Admin::SETTINGS_GROUPS['queryra_settings_live_search'], true), true);
    check(sprintf('%-22s has a sanitiser of its own', $option),
        (bool) preg_match('/' . preg_quote($option, '/') . "' => array\(\s*'type' => 'string',\s*'sanitize_callback' => array\('Queryra_Live_Search', 'sanitize_text'\)/", $admin), true);
    check(sprintf('%-22s is submitted by that tab\'s own form', $option),
        strpos($admin, 'name="' . $option . '"') !== false, true);
    check(sprintf('%-22s is capped in the browser too', $option),
        (bool) preg_match('/id="' . preg_quote($option, '/') . '"[\s\S]{0,400}?maxlength="<\?php echo esc_attr\(Queryra_Live_Search::TEXT_MAX\)/', $admin), true);
}

// The owner typed these words, often in a language this plugin has no pack for.
// uninstall.php keeps every user-configured setting on purpose, and these are
// settings — deleting them hands a Czech shop back an English dropdown.
$uninstall = file_get_contents(__DIR__ . '/../uninstall.php');

foreach (Queryra_Live_Search::TEXT_OPTIONS as $option) {
    check(sprintf('%-22s is NOT on the delete list', $option),
        (bool) preg_match("/^\s*'" . preg_quote($option, '/') . "',/m", $uninstall), false);
}
check('and they are named in the "kept on purpose" note',
    strpos($uninstall, 'queryra_ls_text_ai, queryra_ls_text_plain, queryra_ls_text_none') !== false, true);

queryra_summary();
