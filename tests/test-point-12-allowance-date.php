<?php
/**
 * Point 12 — the allowance line says WHEN the allowance renews.
 *
 * The period runs from the last reset, not from the first of the month, so
 * "this month" was a calendar claim the plugin could not back up.
 * The API now sends `allowance_resets_at` (ISO-8601 UTC) on
 * /api/v1/records/stats, and it MAY be null — an account whose period the
 * backend cannot name yet gets null rather than a guess.
 *
 * Two sentences per state, and the decisive property is that a null and an
 * absent field take the same branch: isset() is false for null, so there is no
 * second condition anywhere that could disagree with the first.
 */

if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.test' . $path; }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}

require_once __DIR__ . '/bootstrap-plugin.php';

/** The widget's own renewal_date(), which is where every shape is decided. */
function renews_for($value) {
    $account = array('searches_this_month' => 1, 'searches_limit' => 100);
    if ($value !== 'ABSENT') {
        $account['allowance_resets_at'] = $value;
    }
    return queryra_call_on('Queryra_Dashboard_Widget', 'renewal_date', array($account));
}

echo "--- what counts as a date ---\n";

// gmdate() stands in for wp_date() in the stubs, so the expectation is the
// same instant rendered with the site's date_format.
queryra_reset(array('date_format' => 'j F Y'));

// A renewal day that is still ahead whichever day this test runs on. A fixed
// date would pass until it arrived and then fail for good: the reader drops a
// day that has already gone — see the stale-cache section below — and that is
// a rule the test suite has to be able to state without rotting.
$SOON      = gmdate('Y-m-d', time() + 7 * 86400);
$SOON_LONG = gmdate('j F Y', (int) strtotime($SOON . 'T00:00:00Z'));

check('an ISO-8601 UTC instant',        renews_for($SOON . 'T00:00:00Z'), $SOON_LONG);
check('with an offset',                 renews_for($SOON . 'T02:00:00+02:00'), $SOON_LONG);
check('a plain date',                   renews_for($SOON), $SOON_LONG);
check('the site date format is used',   (function () use ($SOON) {
    $GLOBALS['q_options']['date_format'] = 'Y-m-d';
    return renews_for($SOON . 'T00:00:00Z');
})(), $SOON);

queryra_reset(array('date_format' => 'j F Y'));

echo "--- and what does not ---\n";

check('null',                     renews_for(null), '');
check('the field is absent',      renews_for('ABSENT'), '');
check('an empty string',          renews_for(''), '');
check('whitespace',               renews_for('   '), '');
check('prose instead of a date',  renews_for('soon'), '');
check('a number, not a string',   renews_for(1796000000), '');
check('an array',                 renews_for(array('2026-12-18')), '');
check('a boolean',                renews_for(true), '');
check('the unix epoch is not a renewal date', renews_for('1970-01-01T00:00:00Z'), '');
check('nor is a negative instant', renews_for('1969-07-20T20:17:00Z'), '');

echo "--- a date the cache kept past its day ---\n";

// The one case where a real instant is the wrong thing to print. The
// `queryra_cached_stats` option is the last-known-good fallback, it never
// expires, and it is served whenever the API cannot be reached — so a site
// that lost its connection before the period rolled over keeps offering the
// date that has since gone by. Dropping it needs no second API call: the
// sentences already have a form that names no date.
queryra_reset(array('date_format' => 'j F Y'));

check('yesterday is not a renewal date',
    renews_for(gmdate('Y-m-d', time() - 86400) . 'T00:00:00Z'), '');
check('nor is last week',
    renews_for(gmdate('Y-m-d\TH:i:s\Z', time() - 7 * 86400)), '');
check('nor a date-only value from before today',
    renews_for(gmdate('Y-m-d', time() - 3 * 86400)), '');

// Deliberately a calendar day, not an instant: midnight today is already past
// by the time most owners look at the screen, and "renewing on <today>" is
// true all day.
check('today still counts, whatever o\'clock it is',
    renews_for(gmdate('Y-m-d') . 'T00:00:00Z'), gmdate('j F Y'));
check('and so does tomorrow',
    renews_for(gmdate('Y-m-d', time() + 86400) . 'T00:00:00Z'),
    gmdate('j F Y', time() + 86400));

echo "--- the sentence the owner reads ---\n";

/**
 * Render the widget with a prepared /records/stats body.
 *
 * Both fetches read a transient first, so nothing here reaches the network —
 * wp-stubs.php defines no HTTP function, which is what would make that loud.
 */
function widget_says($account) {
    queryra_reset(array(
        'queryra_api_key' => 'sk_live_allowancedate0001',
        'date_format'     => 'j F Y',
    ));
    set_transient(Queryra_Dashboard_Widget::STATS_TRANSIENT, array(
        'total_searches' => 42,
        'period'         => 'Last 30 days',
    ), 600);
    set_transient(Queryra_Dashboard_Widget::ACCOUNT_TRANSIENT, $account, 600);

    $widget = new Queryra_Dashboard_Widget();
    ob_start();
    $widget->render();
    return (string) ob_get_clean();
}

function says($haystack, $needle) {
    return strpos(preg_replace('/\s+/', ' ', $haystack), $needle) !== false;
}

$with_date = widget_says(array(
    'searches_this_month' => 120,
    'searches_limit'      => 1000,
    'allowance_resets_at' => $SOON . 'T00:00:00Z',
));
check('used-of-limit is still there',  says($with_date, '120 of 1,000 searches used'), true);
check('and now names the date',        says($with_date, 'renewing on ' . $SOON_LONG), true);
check('the calendar-month claim is gone', says($with_date, 'this month'), false);

$stale_date = widget_says(array(
    'searches_this_month' => 120,
    'searches_limit'      => 1000,
    'allowance_resets_at' => gmdate('Y-m-d\T00:00:00\Z', time() - 2 * 86400),
));
check('a date the cache kept too long is not printed',
    says($stale_date, 'renewing on'), false);
check('the figures beside it still are',
    says($stale_date, '120 of 1,000 searches used'), true);

$no_date = widget_says(array(
    'searches_this_month' => 120,
    'searches_limit'      => 1000,
    'allowance_resets_at' => null,
));
check('without a date, just the numbers', says($no_date, '120 of 1,000 searches used'), true);
check('no date is invented',              says($no_date, 'renewing on'), false);
check('and still no "this month"',        says($no_date, 'this month'), false);

$spent_with_date = widget_says(array(
    'searches_this_month' => 1000,
    'searches_limit'      => 1000,
    'allowance_resets_at' => $SOON . 'T00:00:00Z',
));
check('a spent allowance says so',    says($spent_with_date, 'Searches are used up (1,000 of 1,000)'), true);
check('and when it comes back',       says($spent_with_date, 'renews on ' . $SOON_LONG), true);
check('with the route to plans',      says($spent_with_date, 'See plans'), true);
check('and no "This month\'s"',       says($spent_with_date, 'This month'), false);

$spent_no_date = widget_says(array(
    'searches_this_month' => 1000,
    'searches_limit'      => 1000,
));
check('spent, no date: the honest fallback',
    says($spent_no_date, 'until the allowance resets'), true);
check('no invented date there either', says($spent_no_date, 'renews on'), false);

echo "--- the old wording is gone from the source ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-dashboard-widget.php');
check('"searches this month" is gone',          strpos($src, 'searches this month') === false, true);
check('"This month\'s searches" is gone',       strpos($src, "This month\\'s searches") === false, true);
check('four sentences, one per state',
    preg_match_all('/queryra-ai-search\'\),\s*$/m', $src) >= 4, true);

echo "--- nothing was asked of the network ---\n";

check('no HTTP function was needed', function_exists('wp_safe_remote_request'), false);

queryra_summary();
