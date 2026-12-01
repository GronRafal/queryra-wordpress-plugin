<?php
/**
 * Point 30 — stop asking which plan it is, ask the API.
 *
 * Three places compared $stats['plan'] against 'free'. That plan no longer
 * exists, so every comparison was quietly false: the cache strategy never ran,
 * the API was never skipped on a shut window, and the panel treated every
 * account as permanently open. A paid account the API had paused therefore
 * showed nothing at all while its visitors got keyword search.
 *
 * The API answers `available` for every plan — verified live against a dev
 * account, which returns available=true, plan=dev, message="24/7 access".
 */
require_once __DIR__ . '/bootstrap.php';

function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function post_type_exists($t) { return true; }
function get_object_taxonomies($t, $o = 'names') { return array(); }

require_once __DIR__ . '/../includes/class-queryra-search.php';
require_once __DIR__ . '/../includes/class-queryra-admin.php';

$closed = function ($status) {
    return Queryra_Search_Integration::window_closed($status);
};

echo "--- what the API actually says ---\n";

check('the real dev payload is open',
    $closed(array('available' => true, 'plan' => 'dev', 'message' => '24/7 access')), false);
check('available=false is shut',
    $closed(array('available' => false, 'plan' => 'dev')), true);
check('a paid plan can be shut too — the plan name is not consulted',
    $closed(array('available' => false, 'plan' => 'starter')), true);

echo "--- silence means open ---\n";

check('no available key at all', $closed(array('plan' => 'dev')), false);
check('an empty payload',        $closed(array()), false);
check('no payload',              $closed(null), false);
check('not even an array',       $closed('nonsense'), false);

echo "--- the countdown, where the API sends one ---\n";

check('more than two minutes away is shut',
    $closed(array('minutes_until_open' => 5)), true);
check('two minutes or less is not',
    $closed(array('minutes_until_open' => 2)), false);
check('zero is not',
    $closed(array('minutes_until_open' => 0)), false);
check('a countdown beside available=true still shuts it',
    $closed(array('available' => true, 'minutes_until_open' => 30)), true);

echo "--- only an explicit false shuts it, not a falsy value ---\n";

check('available=0 is explicit enough? no — only === false',
    $closed(array('available' => 0)), false);
check('available=null is not a refusal',
    $closed(array('available' => null)), false);

echo "--- nothing compares plan names any more ---\n";

$search = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');
$admin  = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');

check('search path has no "free" comparison', strpos($search, "'free'"), false);
check('admin has no "free" comparison',       strpos($admin, "'free'"), false);
check('and no leftover $is_free_plan',        strpos($admin, 'is_free_plan'), false);
check('both callers go through window_closed()',
    preg_match_all('/self::window_closed\(/', $search), 2);

echo "--- the panel shows usage for every plan ---\n";

check('the warning threshold is declared', Queryra_Admin::SEARCH_USAGE_WARN_PERCENT, 80);
check('the panel reads searches_this_month',
    strpos($admin, "\$stats['searches_this_month']") !== false, true);
check('and searches_limit',
    strpos($admin, "\$stats['searches_limit']") !== false, true);
check('a spent allowance is not reported as running',
    strpos($admin, '$window_open && !$searches_spent') !== false, true);
check('and the green state checks it too — found live: without this the card said '
    . '"AI search is active" while the allowance was gone',
    preg_match('/\$can_search = \$plugin_enabled && \$has_synced && \$window_open && !\$searches_spent;/', $admin), 1);
// The sentence lost its "This month's": the allowance period runs from the
// account's registration date (point 12), not from the first of the month, so
// naming a calendar month was a claim the plugin could not back up. It is also
// translatable now, like every string added in this release.
check('the exhausted state says what visitors get instead',
    strpos($admin, 'Searches are used up (%1$s of %2$s), so visitors get standard WordPress search') !== false, true);
check('and it is translatable',
    preg_match("/__\('Searches are used up \(%1\\\$s of %2\\\$s\)/", $admin), 1);
check('the window line shows only when it is shut',
    preg_match('/if \(!\$window_open\): \?>\s*\n\s*<!-- Only when it is shut/', $admin), 1);

queryra_summary();
