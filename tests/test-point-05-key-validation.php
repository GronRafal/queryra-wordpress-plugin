<?php
/**
 * Point 5 — unsolicited key re-validation must not punish every page load.
 *
 * The retry used to be a flat 15 minutes with no end to it, on a filter
 * attached to global admin_init, with the default 30-second timeout. A key the
 * API kept refusing therefore bought the owner a blocking request on every
 * wp-admin screen, four times an hour, indefinitely.
 *
 * Loads the real plugin, because this logic lives on the main class.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

function backoff_after($failures) {
    $GLOBALS['q_options']['queryra_api_key_validation_failures'] = $failures;
    return queryra_call_on('Queryra_Search', 'key_validation_backoff');
}

echo "--- the schedule grows, then stops growing ---\n";

queryra_reset();

check('no failures recorded yet', backoff_after(0), 15 * MINUTE_IN_SECONDS);
check('first failure',             backoff_after(1), 15 * MINUTE_IN_SECONDS);
check('second failure',            backoff_after(2), HOUR_IN_SECONDS);
check('third failure',             backoff_after(3), 6 * HOUR_IN_SECONDS);
check('fourth failure caps',       backoff_after(4), DAY_IN_SECONDS);
check('and stays capped',          backoff_after(5), DAY_IN_SECONDS);
check('however many there are',    backoff_after(99), DAY_IN_SECONDS);
check('a nonsense negative count', backoff_after(-3), 15 * MINUTE_IN_SECONDS);

echo "--- it is a schedule, not a single value ---\n";

$steps = Queryra_Search::KEY_VALIDATION_BACKOFF;
check('four steps', count($steps), 4);
check('strictly increasing', $steps === array_values(array_unique($steps)) && $steps == array(900, 3600, 21600, 86400), true);
check('the old flat 15 minutes is no longer the whole story',
    count(array_unique($steps)) > 1, true);

echo "--- an unsolicited check gets a short budget ---\n";

check('lazy timeout is well under the default 30s',
    Queryra_Search::LAZY_VALIDATION_TIMEOUT < 30, true);
check('and matches the search path budget',
    Queryra_Search::LAZY_VALIDATION_TIMEOUT, 8);

$src = file_get_contents(__DIR__ . '/../queryra-ai-search.php');
check('the hardcoded 15-minute retry is gone',
    strpos($src, '15 * MINUTE_IN_SECONDS') === false, true);
check('the lazy path passes its own timeout',
    preg_match_all('/verify_api_key\(\$key, self::LAZY_VALIDATION_TIMEOUT\)/', $src), 2);

echo "--- fixing the key is felt immediately ---\n";

check('a key change clears the failure counter',
    strpos($src, "delete_option('queryra_api_key_validation_failures')") !== false, true);

queryra_summary();
