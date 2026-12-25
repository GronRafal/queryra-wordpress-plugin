<?php
/**
 * Point 12 — the dashboard widget.
 *
 * The list that needs judgement is "Found nothing": it exists so an owner can
 * see what their catalogue does not answer. A scanner probing for wp-config, a
 * bare year, or a stray character teaches them nothing and pushes a real gap
 * off a five-row list.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-dashboard-widget.php';

$noise = function ($q) { return Queryra_Dashboard_Widget::looks_like_noise($q); };

echo "--- real searches are kept ---\n";

foreach (array(
    'waterproof hiking boots',
    'merino wool lining',
    'shoes for walking downhill',
    'XL',                         // a size, and two characters
    'buty zimowe',
    '2024 collection',            // a year, but with words around it
    "children's wellingtons",
    'how to edit functions.php',  // plausible on a developer site
) as $q) {
    check(sprintf('%-28s kept', '"' . $q . '"'), $noise($q), false);
}

echo "--- bare years and numbers go ---\n";

foreach (array('2024', '1998', '42', '0', '2026') as $q) {
    check(sprintf('%-28s dropped', '"' . $q . '"'), $noise($q), true);
}

echo "--- single characters go ---\n";

foreach (array('a', 'x', '-', ' ', '') as $q) {
    check(sprintf('%-28s dropped', '"' . $q . '"'), $noise($q), true);
}

echo "--- scanners go ---\n";

foreach (array(
    '../../etc/passwd',
    'wp-config.php',
    '.env',
    '<script>alert(1)</script>',
    "' union select 1,2,3 --",
    '${jndi:ldap://x}',
    'phpinfo()',
    'javascript:alert(1)',
) as $q) {
    check(sprintf('%-28s dropped', '"' . substr($q, 0, 24) . '"'), $noise($q), true);
}

echo "--- nothing a person typed ---\n";

check('punctuation only',  $noise('!!!???'), true);
check('an emoji on its own', $noise('🙂🙂'), true);

echo "--- the lists are capped and shaped ---\n";

$take = new ReflectionMethod('Queryra_Dashboard_Widget', 'take');
$take->setAccessible(true);

$rows = array();
for ($i = 1; $i <= 20; $i++) {
    $rows[] = array('query' => 'phrase ' . $i, 'count' => 21 - $i);
}
$out = $take->invoke(null, $rows);
check('five rows, not twenty', count($out), Queryra_Dashboard_Widget::LIST_LIMIT);
check('order is kept',  $out[0]['query'], 'phrase 1');
check('counts are integers', $out[0]['count'], 20);

$mixed = array(
    array('query' => 'winter boots',  'count' => 4),
    array('query' => '2024',          'count' => 9),
    array('query' => '../etc/passwd', 'count' => 7),
    array('query' => 'merino socks',  'count' => 2),
);
$filtered = $take->invoke(null, $mixed, function ($q) {
    return !Queryra_Dashboard_Widget::looks_like_noise($q);
});
check('the filter runs before the cap',
    array_column($filtered, 'query'), array('winter boots', 'merino socks'));

check('a row with no query is skipped',
    count($take->invoke(null, array(array('count' => 3)))), 0);
check('a non-array row is skipped',
    count($take->invoke(null, array('nonsense'))), 0);
check('no rows at all',
    count($take->invoke(null, null)), 0);

echo "--- it shares one fetch with the Search History tab ---\n";

check('same transient key', Queryra_Dashboard_Widget::STATS_TRANSIENT, 'queryra_search_stats');
check('ten minutes',        Queryra_Dashboard_Widget::STATS_TTL, 600);

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-dashboard-widget.php');
check('it never calls search()', strpos($src, '->search('), false);
// Anchored on the call operator: a comment naming one of these methods used to satisfy
// this count, which is the same way a test once passed by matching its own prose.
check('only the two reporting endpoints are used',
    preg_match_all('/->get_search_stats\(|->get_stats\(/', $src), 2);
check('no "compatible plugins" link', stripos($src, 'compatible'), false);

// Counted over the code, not over the file. The widget carries a comment that
// names tracked_url() to explain why ONE link deliberately does not use it, and
// counting that comment made this assertion fail against correct code - the same
// trap the note four lines above warns about.
$code = preg_replace('/^\s*\/\/.*$/m', '', $src);
check('outbound links carry the usual UTM',
    preg_match_all('/Queryra_Search::tracked_url\(/', $code), 2);

// Guideline 11 forbids tracking referrals through dashboard advertising, and
// tracked_url() appends utm_source plus utm_content=<instance_id>. The one link
// this widget chooses the moment of showing is the help article, and it has to
// stay bare for exactly that reason.
check('the help link is a plain address',
    (bool) preg_match("#'url'\s*=>\s*'https://queryra\.com/blog/#", $code), true);
check('and nothing wrapped it after all',
    strpos($code, "tracked_url('https://queryra.com/blog/"), false);
check('the reason is written down next to it', stripos($src, 'A bare address') !== false, true);

echo "--- the widget stays away when it has nothing to say ---\n";

// Changed on 25 Dec 2026: an owner who closed the wizard had no way back, so
// without a key the widget now says one sentence, until it is dismissed.
check('without a key it is the no-account card, not the figures',
    strpos($src, "\$connected ? 'render' : 'render_no_account'") !== false, true);
check('and dismissing that card is final',
    strpos($src, 'if (!$connected && !empty(self::dismissals()[self::NO_ACCOUNT_BOX]))') !== false, true);
check('and on the capability',
    strpos($src, "current_user_can('manage_options')") !== false, true);
check('a trend against zero is not shown',
    strpos($src, '$previous > 0 && abs($trend) >= 1') !== false, true);

queryra_summary();
