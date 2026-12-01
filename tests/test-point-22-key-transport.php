<?php
/**
 * Point 22 — the API key leaves the URL.
 *
 * Today the key is part of the request address, and addresses get written down
 * in places nobody treats as a credential store: our own access logs record
 * the full query string, APM names transactions by URL, and the address is
 * what somebody pastes into a support ticket. Moving the key into a header
 * closes those. It does NOT hide the key from other plugins on the same site —
 * WordPress hands pre_http_request/http_api_debug both the URL and these
 * headers — and it was never visible on the wire, since HTTPS encrypts the
 * path and query. This file proves the move, not a security boundary that
 * isn't there.
 *
 * Two halves ship separately: the API must accept BOTH carriers in production
 * before the plugin stops sending ?key=. So the carrier is one switch —
 * Queryra_API::SEND_KEY_IN_QUERY_DEFAULT in code, overridden in both
 * directions by QUERYRA_SEND_KEY_IN_QUERY in wp-config.php (the manual escape
 * hatch for a host that strips unknown X- headers). A constant can be defined
 * once per process, so this file runs itself in three modes: the default, the
 * constant forcing the query string, and the constant forcing the header.
 *
 * The decisive assertion is the PAIRING: in default mode the carrier must
 * match what the class constant says. A flip done in half — constant changed,
 * request() not, or the other way round — fails here.
 */

// This file counts request carriers, not analytics. A failed validation calls
// report_error(), which belongs to point 21 and would only add noise.
define('QUERYRA_DISABLE_ANALYTICS', true);

define('Q_KEY',     'sk_live_point22testkey0001');
define('Q_REF_KEY', 'sk_live_point22partner0002:ref=partner123');

$mode = isset($argv[1]) ? $argv[1] : 'parent';

// --- parent: run the three modes, each in its own process ------------------
if ($mode === 'parent') {
    $status = 0;
    foreach (array('default', 'query', 'header') as $child) {
        $out = array();
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $child . ' 2>&1', $out, $code);
        echo implode("\n", $out) . "\n";
        if ($code !== 0) {
            $status = 1;
        }
    }
    exit($status);
}

if ($mode === 'query')  { define('QUERYRA_SEND_KEY_IN_QUERY', true); }
if ($mode === 'header') { define('QUERYRA_SEND_KEY_IN_QUERY', false); }

// --- the transport, captured ----------------------------------------------
// wp-stubs.php deliberately defines no HTTP function, so a test that reaches
// the wire fails loudly instead of silently sending. This file opts in and
// records the URL and the headers of every request.
if (!function_exists('wp_safe_remote_request')) {
    function wp_safe_remote_request($url, $args = array()) {
        $GLOBALS['q_http'][] = array('url' => $url, 'args' => $args);
        return $GLOBALS['q_http_reply'];
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return isset($r['code']) ? $r['code'] : 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return isset($r['body']) ? $r['body'] : ''; }
}
if (!function_exists('get_site_url')) {
    function get_site_url() { return 'https://shop.example.test'; }
}
if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://shop.example.test' . $path; }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}

require_once __DIR__ . '/bootstrap-plugin.php';

$GLOBALS['q_http']       = array();
$GLOBALS['q_http_reply'] = array('code' => 200, 'body' => '{"status":"ok"}');

/** Query parameters of a built URL, as the server would read them. */
function q_query_of($url) {
    $parts = parse_url($url);
    $params = array();
    if (isset($parts['query'])) {
        parse_str($parts['query'], $params);
    }
    return $params;
}

/** The key as this request carries it: 'query', 'header', 'both' or 'none'. */
function q_carrier($req) {
    $in_query  = isset(q_query_of($req['url'])['key']);
    $in_header = isset($req['args']['headers'][Queryra_API::KEY_HEADER]);

    if ($in_query && $in_header) { return 'both'; }
    if ($in_query)  { return 'query'; }
    if ($in_header) { return 'header'; }
    return 'none';
}

/** The key value this request carries, whichever way it travels. */
function q_carried_key($req) {
    $params = q_query_of($req['url']);
    if (isset($params['key'])) {
        return $params['key'];
    }
    return isset($req['args']['headers'][Queryra_API::KEY_HEADER])
        ? $req['args']['headers'][Queryra_API::KEY_HEADER]
        : null;
}

/**
 * Drive every endpoint the client has, once, with the given stored key.
 *
 * @return array array($results_by_method, $requests_sent)
 */
function q_exercise($key) {
    queryra_reset(array(
        'queryra_api_key'     => $key,
        'queryra_instance_id' => 'inst-point22',
        'queryra_api_url'     => 'https://queryra.com',
    ));
    $GLOBALS['q_http'] = array();

    $api = new Queryra_API();

    $results = array();
    $results['test_connection']  = $api->test_connection();
    $results['get_status']       = $api->get_status();
    $results['sync_records']     = $api->sync_records(array(array('id' => 'wp-1', 'title' => 'Buty')));
    $results['delete_record']    = $api->delete_record('wp-1');
    $results['get_stats']        = $api->get_stats();
    $results['search']           = $api->search('buty na zime', 999, array('pa_color' => 'czarny'));
    $results['get_search_stats'] = $api->get_search_stats('30');

    return array($results, $GLOBALS['q_http']);
}

// What this mode expects, and why it expects it.
if ($mode === 'query') {
    $expected       = 'query';
    $expect_in_query = true;
} elseif ($mode === 'header') {
    $expected       = 'header';
    $expect_in_query = false;
} else {
    // No constant: the class default decides. Deriving the expectation from the
    // constant is the point — behaviour and declaration are asserted together.
    $expect_in_query = (bool) Queryra_API::SEND_KEY_IN_QUERY_DEFAULT;
    $expected        = $expect_in_query ? 'query' : 'header';
}

echo "=== mode: {$mode} (expecting the key in the {$expected}) ===\n";

echo "--- the switch ---\n";

check('send_key_in_query() agrees with this mode',
    Queryra_API::send_key_in_query(), $expect_in_query);
check('the header name is the one in the API brief',
    Queryra_API::KEY_HEADER, 'X-Queryra-Key');
check('the default is a plain bool',
    is_bool(Queryra_API::SEND_KEY_IN_QUERY_DEFAULT), true);

if ($mode === 'default') {
    check('nothing overrides it, so the class constant is what runs',
        Queryra_API::send_key_in_query(), (bool) Queryra_API::SEND_KEY_IN_QUERY_DEFAULT);
}
if ($mode !== 'default') {
    check('wp-config.php wins over the class default',
        Queryra_API::send_key_in_query() === (bool) Queryra_API::SEND_KEY_IN_QUERY_DEFAULT,
        (bool) QUERYRA_SEND_KEY_IN_QUERY === (bool) Queryra_API::SEND_KEY_IN_QUERY_DEFAULT);
}

echo "--- every endpoint, one carrier each ---\n";

list($results, $http) = q_exercise(Q_KEY);

check('seven requests went out', count($http), 7);

foreach ($http as $i => $req) {
    $label = $req['args']['method'] . ' ' . parse_url($req['url'], PHP_URL_PATH);
    check("#{$i} {$label} — carrier", q_carrier($req), $expected);
    check("#{$i} {$label} — key value intact", q_carried_key($req), Q_KEY);

    // The one that matters most: never both at once. 'both' would mean the key
    // is in the URL AND in the header, which is the leak we are removing plus
    // a second copy of it.
    check("#{$i} {$label} — not both at once", q_carrier($req) === 'both', false);

    if ($expected === 'header') {
        check("#{$i} {$label} — key appears nowhere in the URL",
            strpos($req['url'], Q_KEY) === false, true);
        check("#{$i} {$label} — no key parameter at all",
            array_key_exists('key', q_query_of($req['url'])), false);
    } else {
        // The escape hatch has to actually work, not merely not crash.
        check("#{$i} {$label} — the hatch really does put it in the URL",
            strpos($req['url'], 'key=' . Q_KEY) !== false, true);
        check("#{$i} {$label} — and then not in the header",
            isset($req['args']['headers'][Queryra_API::KEY_HEADER]), false);
    }
}

echo "--- the call sites are enumerated from the source, not from memory ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-api.php');

preg_match_all("/\\\$this->request\(\s*'([A-Z]+)',\s*'([^']+)'/", $src, $sites, PREG_SET_ORDER);
check('seven request call sites in the client', count($sites), 7);
check('no call site carries the key any more',
    preg_match("/'key'\s*=>\s*\\\$this->api_key/", $src), 0);
check('one place attaches it instead',
    preg_match_all("/\\\$query_params\['key'\] = \\\$key;/", $src), 1);

// Every endpoint the source knows about must have been exercised above — so a
// new endpoint added without a header fails this file instead of shipping.
$sent = array();
foreach ($http as $req) {
    $sent[] = $req['args']['method'] . ' ' . parse_url($req['url'], PHP_URL_PATH);
}
foreach ($sites as $site) {
    $needle = $site[1] . ' ' . $site[2];
    $found = false;
    foreach ($sent as $one) {
        if (strpos($one, $needle) === 0) {
            $found = true;
            break;
        }
    }
    check("exercised: {$needle}", $found, true);
}

echo "--- what stays in the query string stays there ---\n";

$by_path = array();
foreach ($http as $req) {
    $by_path[$req['args']['method'] . ' ' . parse_url($req['url'], PHP_URL_PATH)] = q_query_of($req['url']);
}

$status_params = $by_path['GET /api/v1/status'];
check('status still carries instance_id', isset($status_params['instance_id']) ? $status_params['instance_id'] : null, 'inst-point22');
check('status still carries plugin_type', isset($status_params['plugin_type']) ? $status_params['plugin_type'] : null, 'wp');
check('a plain key gets no site_url',     isset($status_params['site_url']), false);

$search_params = $by_path['GET /api/v1/search'];
check('search still carries q',      isset($search_params['q']) ? $search_params['q'] : null, 'buty na zime');
check('search still carries limit',  isset($search_params['limit']) ? $search_params['limit'] : null, '999');
check('search still carries filters', isset($search_params['filter_pa_color']) ? $search_params['filter_pa_color'] : null, 'czarny');

$stats_params = $by_path['GET /api/v1/records/search-stats'];
check('search-stats still carries period', isset($stats_params['period']) ? $stats_params['period'] : null, '30');

echo "--- a partner key travels unchanged ---\n";

list($results, $http) = q_exercise(Q_REF_KEY);

$ref_status = null;
foreach ($http as $req) {
    if (parse_url($req['url'], PHP_URL_PATH) === '/api/v1/status') {
        $ref_status = $req;
        break;
    }
}

check('the :ref= key is carried verbatim, no re-encoding', q_carried_key($ref_status), Q_REF_KEY);
check('and still adds site_url', isset(q_query_of($ref_status['url'])['site_url'])
    ? q_query_of($ref_status['url'])['site_url'] : null, 'https://shop.example.test');

if ($expected === 'header') {
    check('no :ref= anywhere in the address',
        strpos($ref_status['url'], ':ref=') === false, true);
    // This is why the header is X-Queryra-Key and not Authorization: Bearer —
    // token68 allows neither the colon nor a mid-string '='.
    check('the value Bearer could not have carried',
        preg_match('/^[A-Za-z0-9\-._~+\/]+=*$/', Q_REF_KEY), 0);
}

echo "--- no key, no request ---\n";

list($results, $http) = q_exercise('');

check('nothing leaves a keyless install', count($http), 0);
check('test_connection says so', $results['test_connection']['success'], false);
foreach (array('get_status', 'sync_records', 'delete_record', 'get_stats', 'search', 'get_search_stats') as $method) {
    check("{$method} refuses", is_wp_error($results[$method]) ? $results[$method]->get_error_code() : 'sent', 'no_api_key');
}

echo "--- a masked value is still refused before the wire ---\n";

list($results, $http) = q_exercise('•••• •••• ••••');

check('nothing leaves with a masked value', count($http), 0);
check('and it is named as a mask', $results['delete_record']->get_error_code(), 'queryra_key_masked');

echo "--- 2xx that is not JSON is not a working connection (P5) ---\n";

$GLOBALS['q_http_reply'] = array(
    'code' => 200,
    'body' => '<!DOCTYPE html><html><body><h1>503 Service Unavailable</h1></body></html>',
);

list($results, $http) = q_exercise(Q_KEY);

check('the request did go out', count($http), 7);
check('test_connection does NOT call that a success', $results['test_connection']['success'], false);
// The refusal now comes one layer earlier, from request() itself, so EVERY
// caller is covered rather than only test_connection() — a truncated search
// response gets the same treatment as a block page.
check('and says what happened',
    strpos($results['test_connection']['message'], 'could not read') !== false, true);
check('the search path gets a real error, not an empty answer',
    is_wp_error($results['search']) ? $results['search']->get_error_code() : 'treated as an answer',
    'queryra_bad_json');

// The other side of the same coin: an empty 2xx body is a legitimate answer to
// DELETE. The check belongs in test_connection(), not in request(), which is
// why delete_record() must stay happy here.
$GLOBALS['q_http_reply'] = array('code' => 204, 'body' => '');
list($results, $http) = q_exercise(Q_KEY);
check('an empty 204 is still a success', is_wp_error($results['delete_record']), false);

echo "--- a bad key cannot be stored as valid by an HTML error page ---\n";

$GLOBALS['q_http_reply'] = array(
    'code' => 200,
    'body' => '<html><head><title>Attention Required</title></head><body>Blocked</body></html>',
);

queryra_reset(array(
    'queryra_api_key'     => Q_KEY,
    'queryra_instance_id' => 'inst-point22',
    'queryra_api_url'     => 'https://queryra.com',
));
$GLOBALS['q_http'] = array();

queryra_call_on('Queryra_Search', 'verify_api_key', array(Q_KEY), Queryra_Search::get_instance());

$validation = get_option('queryra_api_key_validation');
check('the validation result is an error', isset($validation['level']) ? $validation['level'] : null, 'error');
check('the account is not announced as connected',
    isset($validation['level']) && $validation['level'] === 'success', false);
check('the telemetry latch from point 21 stays shut',
    Queryra_Analytics::install_is_connected(), false);
check('and no connected-at stamp was written',
    get_option('queryra_key_connected_at', 'absent'), 'absent');

echo "--- redirects are not followed, and not mistaken for an answer ---\n"

;

$GLOBALS['q_http_reply'] = array('code' => 200, 'body' => '{"status":"ok"}');
list($results, $http) = q_exercise(Q_KEY);

foreach ($http as $i => $req) {
    $label = $req['args']['method'] . ' ' . parse_url($req['url'], PHP_URL_PATH);
    // wp_safe_remote_request() follows up to 5 hops BY DEFAULT and carries
    // custom headers across every one, so a misconfigured 301 would hand the
    // key to whatever host the Location names. The API team confirmed on
    // 2026-11-24 that none of these endpoints answers 3xx.
    check("#{$i} {$label} — follows no redirect",
        isset($req['args']['redirection']) ? $req['args']['redirection'] : 'absent', 0);
}

// A 3xx must be an error, not an empty answer. Without the explicit branch it
// falls past the `$code >= 400` check and comes back as json_decode() of a
// redirect body — null — which no caller reads as a failure: the search path
// resets the consecutive-failure counter (the call looked like a success) and
// then caches "no results" for that term for five minutes. The visitor still
// gets WordPress search, so the degradation is silent and the backoff never
// escalates. That is what makes the status code worth checking.
foreach (array(301, 302, 307, 308) as $code) {
    $GLOBALS['q_http_reply'] = array('code' => $code, 'body' => '<html><body>Moved</body></html>');
    list($results, $http) = q_exercise(Q_KEY);

    check("{$code} on the search path is an error, not an empty result",
        is_wp_error($results['search']) ? $results['search']->get_error_code() : 'treated as an answer',
        'queryra_unexpected_redirect');
    check("{$code} carries the status for the log",
        is_wp_error($results['search']) ? $results['search']->get_error_data()['status'] : null, $code);
    check("{$code} is not a working connection",
        $results['test_connection']['success'], false);
}

$GLOBALS['q_http_reply'] = array('code' => 200, 'body' => '{"status":"ok"}');

queryra_summary();
