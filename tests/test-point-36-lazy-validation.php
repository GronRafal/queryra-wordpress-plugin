<?php
/**
 * Point 36, the other half of the same change — the lazy re-validation has to
 * be REACHABLE, not merely correct.
 *
 * Point 36 folded the outcome into the validation hash, because the notice
 * renderer keys on it and md5($key) alone meant a key that went bad produced
 * the hash of the success already announced, so the owner was never told.
 * That was right. But one $hash was written to TWO options answering two
 * different questions:
 *
 *   queryra_api_key_notified_hash  — "have I already shown THIS RESULT?"   key+outcome
 *   queryra_api_key_validated_hash — "is this still THE SAME KEY?"         key only
 *
 * maybe_lazy_validate_key() kept reading the second one as md5($key), which
 * the writer had stopped producing. The two could never be equal, so the
 * "key unchanged" branch — the 15-minute retry AND the whole
 * KEY_VALIDATION_BACKOFF schedule — was unreachable, and every qualifying
 * wp-admin page load paid for a blocking validation round trip. On a correct
 * key too: the hook is global admin_init, not a Queryra screen.
 *
 * v1.5.5 did not have this: there, both sides computed md5($key). It is a
 * regression inside this unreleased tree, which is why the fix belongs to
 * point 36 rather than to a point of its own.
 *
 * Counted in HTTP requests, through the real method, because that is the only
 * thing that distinguishes a live schedule from a dead one. Each scenario runs
 * one request PER PHP PROCESS: the method guards itself with a static, so
 * "the second visit to wp-admin" cannot be modelled inside one process.
 */

// Telemetry off for the whole file. A FAILED validation calls report_error(),
// and this test counts validation round trips, not analytics: leaving telemetry
// on would make every count here depend on a behaviour that belongs to another
// point (and that point is about to gate it anyway). The constant is read as
// the first statement of track(), so nothing analytics-related runs.
define('QUERYRA_DISABLE_ANALYTICS', true);

// --- the transport, counted ------------------------------------------------
// Installed before the plugin loads. wp-stubs.php deliberately defines no HTTP
// function at all, so a test that reaches the wire fails loudly instead of
// silently sending; this file opts in and records every URL.
if (!function_exists('wp_safe_remote_request')) {
    function wp_safe_remote_request($url, $args = array()) {
        $GLOBALS['q_http'][] = $url;
        return empty($GLOBALS['q_http_ok'])
            ? array('code' => 401, 'body' => '{"detail":"Invalid API key"}')
            : array('code' => 200, 'body' => '{"status":"ok"}');
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return isset($r['code']) ? $r['code'] : 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return isset($r['body']) ? $r['body'] : ''; }
}

require_once __DIR__ . '/bootstrap-plugin.php';

define('LAZY_KEY',  'sk_live_lazyvalidation0001');
define('OTHER_KEY', 'sk_live_adifferentkey00002');

// --- child mode: exactly one wp-admin page load ----------------------------
if (isset($argv[1]) && $argv[1] === 'request') {
    $state = json_decode(file_get_contents($argv[2]), true);
    queryra_reset();
    $GLOBALS['q_options'] = isset($state['options']) ? $state['options'] : array();
    $GLOBALS['q_http']    = array();
    $GLOBALS['q_http_ok'] = !empty($state['http_ok']);

    Queryra_Search::get_instance()->maybe_lazy_validate_key();

    file_put_contents($argv[2], json_encode(array(
        'options' => $GLOBALS['q_options'],
        'http'    => $GLOBALS['q_http'],
    )));
    exit(0);
}

/**
 * One wp-admin page load in its own process.
 *
 * @param array $options Option store the request starts from.
 * @param bool  $ok      Whether the API accepts the key on this request.
 * @return array {options, http}
 */
function admin_page_load($options, $ok = true) {
    $file = tempnam(sys_get_temp_dir(), 'queryra-lazy-');
    file_put_contents($file, json_encode(array('options' => $options, 'http_ok' => $ok)));
    $out = shell_exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__)
        . ' request ' . escapeshellarg($file) . ' 2>&1'
    );
    $state = json_decode((string) file_get_contents($file), true);
    unlink($file);
    if (!is_array($state) || !isset($state['http'])) {
        printf("FAIL  child page load returned nothing usable; output was: %s\n", trim((string) $out));
        $GLOBALS['q_fail']++;
        return array('options' => $options, 'http' => array('(child failed)'));
    }
    return $state;
}

/** Requests made by one page load starting from $options. */
function calls($options, $ok = true) {
    return count(admin_page_load($options, $ok)['http']);
}

echo "--- a good key costs one validation, once ---\n";

$first = admin_page_load(array('queryra_api_key' => LAZY_KEY), true);
check('the first page load validates', count($first['http']), 1);
check('against the status endpoint',
    (bool) preg_match('#/api/v1/status\?#', $first['http'][0]), true);
check('and records success',
    $first['options']['queryra_api_key_validation']['level'], 'success');
check('and stores the hash of that result',
    $first['options']['queryra_api_key_validated_hash'],
    Queryra_Search::key_validation_hash(LAZY_KEY, true));

// This is the assertion the bug made impossible.
check('the SECOND page load with the same good key makes no request',
    calls($first['options']), 0);
$third = admin_page_load($first['options']);
check('nor the third', count($third['http']), 0);
check('and nothing in the stored state drifted',
    $third['options'] == $first['options'], true);

echo "\n--- a different key is a new question ---\n";

$changed = $first['options'];
$changed['queryra_api_key'] = OTHER_KEY;
check('changing the key validates again', calls($changed), 1);

$no_hash = $first['options'];
unset($no_hash['queryra_api_key_validated_hash']);
check('a missing hash is treated as a new key', calls($no_hash), 1);

echo "\n--- a bad key is retried on the schedule, not on every page load ---\n";

$bad = admin_page_load(array('queryra_api_key' => LAZY_KEY), false);
check('a bad key is validated once', count($bad['http']), 1);
check('and recorded as an error',
    $bad['options']['queryra_api_key_validation']['level'], 'error');
check('with one failure counted',
    (int) $bad['options']['queryra_api_key_validation_failures'], 1);
check('the next page load does not retry', count(admin_page_load($bad['options'], false)['http']), 0);

/** Page loads $seconds after a failed validation, with $failures recorded. */
function retry_after($bad, $failures, $seconds) {
    $o = $bad['options'];
    $o['queryra_api_key_validation_failures'] = $failures;
    $o['queryra_api_key_validation']['validated_at'] = time() - $seconds;
    return calls($o, false);
}

check('1 failure, 14 min — nothing',    retry_after($bad, 1, 14 * 60), 0);
check('1 failure, 16 min — one retry',  retry_after($bad, 1, 16 * 60), 1);
check('2 failures, 55 min — nothing',   retry_after($bad, 2, 55 * 60), 0);
check('2 failures, 65 min — one retry', retry_after($bad, 2, 65 * 60), 1);
check('3 failures, 5 h — nothing',      retry_after($bad, 3, 5 * 3600), 0);
check('3 failures, 7 h — one retry',    retry_after($bad, 3, 7 * 3600), 1);
check('4 failures, 23 h — nothing',     retry_after($bad, 4, 23 * 3600), 0);
check('4 failures, 25 h — one retry',   retry_after($bad, 4, 25 * 3600), 1);
check('9 failures, 23 h — still nothing, the schedule stops growing',
    retry_after($bad, 9, 23 * 3600), 0);
check('9 failures, 25 h — one retry',   retry_after($bad, 9, 25 * 3600), 1);

echo "\n--- and a key that comes back is free again ---\n";

$aged = $bad['options'];
$aged['queryra_api_key_validation']['validated_at'] = time() - 16 * 60;
$recovered = admin_page_load($aged, true);
check('the retry that succeeds makes one request', count($recovered['http']), 1);
check('it records success',
    $recovered['options']['queryra_api_key_validation']['level'], 'success');
check('and clears the failure counter',
    isset($recovered['options']['queryra_api_key_validation_failures']), false);
check('after recovery, page loads are free again', calls($recovered['options']), 0);

echo "\n--- one validation per request, whatever calls it ---\n";

// Why every scenario above is its own process: the static guard inside the
// method means a second call in the SAME request is not a second page load.
queryra_reset();
$GLOBALS['q_options'] = array('queryra_api_key' => LAZY_KEY);
$GLOBALS['q_http']    = array();
$GLOBALS['q_http_ok'] = true;
$instance = Queryra_Search::get_instance();
$instance->maybe_lazy_validate_key();
$after_one = count($GLOBALS['q_http']);
$instance->maybe_lazy_validate_key();
$instance->maybe_lazy_validate_key();
check('a second call inside one request adds nothing', count($GLOBALS['q_http']), $after_one);

echo "\n--- the two sides of the hash cannot drift apart again ---\n";

$src = file_get_contents(__DIR__ . '/../queryra-ai-search.php');
check('nothing computes a bare md5 of the key any more',
    (bool) preg_match('/md5\(\s*\(string\)\s*\$key\s*\)/', $src), false);
check('the lazy reader derives both hashes through the same function',
    preg_match_all('/self::key_validation_hash\(\$key,\s*(?:true|false)\)/', $src), 2);
check('the writer still derives it from the outcome',
    (bool) preg_match('/\$hash\s*=\s*self::key_validation_hash\(\$key,\s*\$result === true\)/', $src), true);
check('the lazy check still hangs off admin_init',
    (bool) preg_match("/add_action\('admin_init',\s*array\(\\\$this, 'maybe_lazy_validate_key'\)\)/", $src), true);
check('a success hash and a failure hash are different values',
    Queryra_Search::key_validation_hash(LAZY_KEY, true)
        === Queryra_Search::key_validation_hash(LAZY_KEY, false), false);

queryra_summary();
