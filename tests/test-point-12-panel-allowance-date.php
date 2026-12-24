<?php
/**
 * Point 12 on the settings panel — the same allowance line, the same date.
 *
 * The widget learned to say WHEN the allowance renews (test-point-12-allowance-date.php);
 * the panel did not. Its status card still printed a hardcoded, untranslatable
 * "Searches: X of Y this month" — the calendar claim the rest of the plugin had
 * already dropped, because the period runs from the last reset.
 *
 * Two properties are worth more than the wording itself:
 *
 *   1. ONE reader for the date. The panel asks the widget rather than parsing
 *      `allowance_resets_at` a second time, so the two screens cannot disagree
 *      about what counts as a date — or print a date on one and none on the other.
 *   2. NO new msgids. Every dated sentence here is the widget's, byte for byte,
 *      so translators have nothing new to do and the panel's own pre-existing
 *      dateless sentence keeps its translations instead of being reworded.
 *
 * The panel itself is a 200-line template inside the settings screen, so the
 * wiring is asserted against the source the way points 30 and 32-34 do; what
 * can be executed — the shared reader — is executed.
 */

if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.test' . $path; }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}

require_once __DIR__ . '/bootstrap-plugin.php';

$admin  = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');
$widget = file_get_contents(__DIR__ . '/../includes/class-queryra-dashboard-widget.php');

/** The four sentences this point is about. */
$DATED_USAGE  = '%1$s of %2$s searches used, renewing on %3$s';
$PLAIN_USAGE  = '%1$s of %2$s searches used';
$DATED_SPENT  = 'Searches are used up (%1$s of %2$s). Visitors get standard WordPress search until your allowance renews on %3$s.';
$PANEL_SPENT  = 'Searches are used up (%1$s of %2$s), so visitors get standard WordPress search until the allowance resets.';

echo "--- the reader the panel calls is reachable and unchanged ---\n";

queryra_reset(array('date_format' => 'j F Y'));

$ref = new ReflectionMethod('Queryra_Dashboard_Widget', 'renewal_date');
check('renewal_date() is public, so the panel can call it', $ref->isPublic(), true);
check('and static, so it needs no widget instance',         $ref->isStatic(), true);

// Called for real, without reflection — the way the panel calls it.
// Relative, like the reader's own test: a day that has passed is no longer a
// renewal date, so a hardcoded one would expire with the calendar.
$soon = gmdate('Y-m-d', time() + 7 * 86400);

check('an instant still formats in the site format',
    Queryra_Dashboard_Widget::renewal_date(array('allowance_resets_at' => $soon . 'T00:00:00Z')),
    gmdate('j F Y', (int) strtotime($soon . 'T00:00:00Z')));
check('a day the cache kept past its own is no date, so the panel names none',
    Queryra_Dashboard_Widget::renewal_date(array('allowance_resets_at' => gmdate('Y-m-d\T00:00:00\Z', time() - 2 * 86400))),
    '');
check('null is still no date',
    Queryra_Dashboard_Widget::renewal_date(array('allowance_resets_at' => null)), '');
check('an absent field is still no date',
    Queryra_Dashboard_Widget::renewal_date(array('searches_limit' => 1000)), '');
check('and a non-array body cannot crash the panel',
    Queryra_Dashboard_Widget::renewal_date(null), '');

echo "--- the panel asks, it does not parse ---\n";

check('the panel reads the date through the widget',
    strpos($admin, 'Queryra_Dashboard_Widget::renewal_date($stats)') !== false, true);
check('guarded, so a load-order change cannot fatal the screen',
    strpos($admin, "class_exists('Queryra_Dashboard_Widget'))\n                                ? Queryra_Dashboard_Widget::renewal_date(\$stats)\n                                : '';") !== false, true);
check('worked out once for the whole screen',
    preg_match_all('/\$searches_renews\s*=/', $admin), 1);
check('only when the figures are known',
    strpos($admin, '$searches_renews = ($searches_known && ') !== false, true);
check('the panel never touches the raw field itself',
    strpos($admin, 'allowance_resets_at') === false, true);
check('nor dates anything with strtotime()',
    strpos($admin, 'strtotime(') === false, true);

echo "--- point 1: the status card ---\n";

check('the hardcoded English line is gone',
    strpos($admin, "'%s of %s this month'") === false, true);
check('no un-i18n number_format is left on those figures',
    strpos($admin, 'number_format($searches_used)') === false, true);
check('the card now uses the dated sentence',
    strpos($admin, "__('" . $DATED_USAGE . "', 'queryra-ai-search')") !== false, true);
check('and the dateless one when the API said nothing',
    strpos($admin, "__('" . $PLAIN_USAGE . "', 'queryra-ai-search')") !== false, true);

echo "--- point 2: the exhausted line keeps its old string as the fallback ---\n";

check('the dated variant was added',
    strpos($admin, "__('" . $DATED_SPENT . "', 'queryra-ai-search')") !== false, true);
check('the existing sentence is untouched, so its translations hold',
    strpos($admin, "__('" . $PANEL_SPENT . "', 'queryra-ai-search')") !== false, true);

echo "--- both lines choose on the same emptiness, not on a second rule ---\n";

check('two sentence pairs, both switched by the date being empty',
    preg_match_all("/\\\$searches_renews !== ''/", $admin), 2);
check('nothing checks the date a third way',
    preg_match_all('/\$searches_renews/', $admin), 5);   // 1 assignment + 2 tests + 2 arguments

echo "--- no new strings for translators ---\n";

foreach (array('dated usage' => $DATED_USAGE, 'dateless usage' => $PLAIN_USAGE, 'dated spent' => $DATED_SPENT) as $label => $msgid) {
    check('the ' . $label . ' sentence is the widget\'s, byte for byte',
        strpos($widget, "__('" . $msgid . "', 'queryra-ai-search')") !== false, true);
}
check('the panel\'s own spent sentence stays panel-only (it was never reworded)',
    strpos($widget, $PANEL_SPENT) === false, true);

echo "--- every placeholder is actually passed ---\n";

// A %3$s with only two arguments is an ArgumentCountError on PHP 8 — a fatal on
// the settings screen, in the one state the owner most needs it to render.
$offset = 0;
$dated  = 0;
while (($at = strpos($admin, '%3$s', $offset)) !== false) {
    $dated++;
    check('the dated sentence at offset ' . $at . ' is given the date',
        strpos(substr($admin, $at, 400), '$searches_renews') !== false, true);
    $offset = $at + 1;
}
check('both dated sentences were checked', $dated, 2);
check('no sentence asks for a fourth argument',
    strpos($admin, '%4$s') === false, true);
