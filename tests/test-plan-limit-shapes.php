<?php
/**
 * The API's "your plan will not serve this" refusal, in both shapes.
 *
 * A plan limit is a business state, not a malfunction, and the plugin has to
 * tell them apart: an outage gets an error report and a widening retry backoff,
 * a plan limit must get neither. The decision used to read ONE field at ONE
 * nesting depth — `errors.api_error[0].error` — which was the shape the free
 * plan's window refusal used.
 *
 * The API team confirmed on 2026-11-24 that an exhausted monthly allowance
 * answers HTTP 429 with the same `detail` string as today plus a TOP-LEVEL
 * `error: SEARCH_LIMIT_EXCEEDED`. A top-level field is invisible to a
 * nested-only read, so without this change the plugin would file every
 * exhausted allowance as an outage: an error event per failing search and up to
 * six hours of no AI search after four of them. That is what 1.5.5 does today,
 * and it is why the code list carried an "INCOMPLETE" note.
 *
 * Both readers — the search path and the setup wizard — now go through one
 * pair of methods on Queryra_API, so a third shape means one edit, not two.
 */

define('Q_TOP_LEVEL', 'SEARCH_LIMIT_EXCEEDED');
define('Q_NESTED',    'FREE_PLAN_WINDOW_CLOSED');

// --- stubs the frontend search path and the wizard need --------------------
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}
if (!function_exists('post_type_exists')) {
    function post_type_exists($type) { return true; }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($post_type, $output = 'names') { return array(); }
}
if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.test' . $path; }
}
if (!function_exists('get_site_url')) {
    function get_site_url() { return 'https://example.test'; }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '') { return '6.9'; }
}
if (!function_exists('wp_count_posts')) {
    function wp_count_posts($type = 'post') { $o = new stdClass(); $o->publish = 3; return $o; }
}
/**
 * The API client's transport. The wizard builds its own Queryra_API, so the
 * only way to make it meet a 429 is to answer one here — which also means the
 * wizard scene runs through the REAL request() parsing, not a stand-in.
 */
if (!function_exists('wp_safe_remote_request')) {
    function wp_safe_remote_request($url, $args = array()) {
        $GLOBALS['q_http'][] = $url;
        return $GLOBALS['q_http_reply'];
    }
}

/** Telemetry's transport, counted. Nothing else in this file reaches the wire. */
if (!function_exists('wp_safe_remote_post')) {
    function wp_safe_remote_post($url, $args = array()) {
        $GLOBALS['q_sent'][] = $url;
        return array('code' => 200, 'body' => '{}');
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return isset($r['code']) ? $r['code'] : 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return isset($r['body']) ? $r['body'] : ''; }
}
/** The wizard's handlers end in wp_send_json_*, which exits. */
class Q_Json_Sent extends Exception {}
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $arg = false, $stop = true) { return true; }
}
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null) { $GLOBALS['q_json_ok'] = $data; throw new Q_Json_Sent('ok'); }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null) { $GLOBALS['q_json_err'] = $data; throw new Q_Json_Sent('err'); }
}
if (!function_exists('absint')) {
    function absint($n) { return abs((int) $n); }
}

require_once __DIR__ . '/bootstrap-plugin.php';

$GLOBALS['q_sent'] = array();
$GLOBALS['q_http'] = array();
$GLOBALS['q_http_reply'] = array('code' => 200, 'body' => '{}');

/** Response bodies exactly as the API sends them. */
function q_body_top_level() {
    return array(
        'detail' => 'Monthly search limit exceeded. Your allowance resets soon.',
        'error'  => Q_TOP_LEVEL,
    );
}
function q_body_nested($extra = array()) {
    return array(
        'errors' => array('api_error' => array(array_merge(array(
            'error'   => Q_NESTED,
            'message' => 'Search window closed. The next window opens shortly.',
        ), $extra))),
    );
}
function q_body_outage() {
    return array('detail' => 'Internal Server Error');
}

echo "--- error_code(): both shapes, one reader ---\n";

check('top-level error field',   Queryra_API::error_code(q_body_top_level()), Q_TOP_LEVEL);
check('nested error field',      Queryra_API::error_code(q_body_nested()), Q_NESTED);
check('top level wins when both are present',
    Queryra_API::error_code(array_merge(q_body_nested(), array('error' => Q_TOP_LEVEL))), Q_TOP_LEVEL);
check('an outage body carries no code', Queryra_API::error_code(q_body_outage()), '');
check('null body',    Queryra_API::error_code(null), '');
check('string body',  Queryra_API::error_code('<html>503</html>'), '');
check('empty array',  Queryra_API::error_code(array()), '');
check('a non-string error field is not a code',
    Queryra_API::error_code(array('error' => array('nested' => 'thing'))), '');
check('a nested non-string error field is not a code',
    Queryra_API::error_code(array('errors' => array('api_error' => array(array('error' => 42))))), '');

echo "--- is_plan_limit(): what counts as a business state ---\n";

check('the monthly allowance, top level', Queryra_API::is_plan_limit(q_body_top_level()), true);
check('the free window, nested',          Queryra_API::is_plan_limit(q_body_nested()), true);
check('an outage is not a plan limit',    Queryra_API::is_plan_limit(q_body_outage()), false);
check('an unknown code is not a plan limit',
    Queryra_API::is_plan_limit(array('error' => 'ACCOUNT_SUSPENDED')), false);
check('neither is a missing body', Queryra_API::is_plan_limit(null), false);
check('both codes are in the list', count(Queryra_API::PLAN_LIMIT_ERROR_CODES), 2);

echo "--- the search path: what actually happens after each refusal ---\n";

/** The little of WP_Query that override_search() touches. */
class Q_Query {
    private $vars;
    public function __construct($term) { $this->vars = array('s' => $term, 'paged' => 1); }
    public function is_main_query() { return true; }
    public function is_search()     { return true; }
    public function get($k)         { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v)     { $this->vars[$k] = $v; }
}

/** Answers every search with one prepared WP_Error, and counts the calls. */
class Q_Refusing_API {
    public $searches = 0;
    private $status;
    private $body;
    public function __construct($status, $body) { $this->status = $status; $this->body = $body; }
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        $message = isset($this->body['detail'])
            ? $this->body['detail']
            : (isset($this->body['errors']['api_error'][0]['message'])
                ? $this->body['errors']['api_error'][0]['message']
                : 'API request failed');
        return new WP_Error('api_error', $message, array('status' => $this->status, 'data' => $this->body));
    }
}

/**
 * One visitor search against an API that refuses.
 *
 * The install is connected (point 21's latch) so error telemetry is allowed
 * out — otherwise "no error was reported" would pass for the wrong reason.
 */
function q_one_search($status, $body, $term = 'buty na zime') {
    queryra_reset(array(
        'queryra_api_key'          => 'sk_live_planlimittest0001',
        'queryra_ai_search'        => '1',
        'queryra_key_connected_at' => 1700000000,
        'queryra_instance_id'      => 'inst-plan-limit',
        'queryra_cache_duration'   => 3600,
        'queryra_cache_version'    => 1,
        'queryra_post_types'       => array('post'),
    ));
    // A visitor's request, not wp-admin: override_search() returns immediately
    // under is_admin(), and the stubs default to the admin side.
    $GLOBALS['q_is_admin'] = false;
    $GLOBALS['q_sent'] = array();

    $search = new Queryra_Search_Integration();
    $prop   = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $fake = new Q_Refusing_API($status, $body);
    $prop->setValue($search, $fake);

    $search->override_search(new Q_Query($term));

    return array(
        'api_calls'  => $fake->searches,
        'events'     => count($GLOBALS['q_sent']),
        'backoff'    => (bool) get_transient('queryra_api_down'),
        'failures'   => (int) get_option('queryra_api_failures', 0),
        'status'     => get_option('queryra_cached_status'),
    );
}

$top = q_one_search(429, q_body_top_level());
check('the 429 did reach the API',            $top['api_calls'], 1);
check('no error event for an allowance refusal', $top['events'], 0);
check('and no outage backoff was armed',      $top['backoff'], false);
check('and no failure was counted',           $top['failures'], 0);

$nested = q_one_search(403, q_body_nested(array('minutes_until_open' => 45)));
check('the nested refusal is recognised too — no error event', $nested['events'], 0);
check('no outage backoff',                                     $nested['backoff'], false);
check('the window state is stored',  isset($nested['status']['available']) ? $nested['status']['available'] : 'absent', false);
check('with the reopen hint the API gave',
    isset($nested['status']['minutes_until_open']) ? $nested['status']['minutes_until_open'] : null, 45);
check('and AI is paused for the next search',
    Queryra_Search_Integration::window_closed($nested['status']), true);

// The top-level shape carries no reopen hint, so nothing is stored — and that
// is deliberate: a stored available=false has no expiry and only an admin page
// visit rewrites it, so storing it on a hintless refusal would switch AI off
// until the owner next opened wp-admin.
check('the hintless refusal stores no window state',
    $top['status'] === false || $top['status'] === null, true);
check('so AI is NOT paused for the next search',
    Queryra_Search_Integration::window_closed($top['status']), false);

$outage = q_one_search(500, q_body_outage());
check('a real outage still reports an error',  $outage['events'], 1);
check('and still arms the backoff',            $outage['backoff'], true);
check('and counts the failure',                $outage['failures'], 1);

echo "--- one reader, so the two call sites cannot drift ---\n";

$search_src = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');
$wizard_src = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');
$api_src    = file_get_contents(__DIR__ . '/../includes/class-queryra-api.php');

check('the search path decides through the helper',
    strpos($search_src, 'Queryra_API::is_plan_limit(') !== false, true);
check('and no longer compares the list itself',
    strpos($search_src, 'in_array($api_error_code, Queryra_API::PLAN_LIMIT_ERROR_CODES') === false, true);
check('the wizard decides through the helper',
    strpos($wizard_src, 'Queryra_API::is_plan_limit(') !== false, true);
check('the list is read in exactly one place',
    preg_match_all('/self::PLAN_LIMIT_ERROR_CODES|Queryra_API::PLAN_LIMIT_ERROR_CODES/', $api_src . $search_src . $wizard_src), 2);
check('the stale INCOMPLETE admission is gone',
    strpos($api_src, 'INCOMPLETE') === false, true);

echo "--- the wizard's test search tells the owner why ---\n";

queryra_reset(array(
    'queryra_api_key'     => 'sk_live_planlimittest0001',
    'queryra_instance_id' => 'inst-plan-limit',
));
$GLOBALS['q_json_err'] = null;

$GLOBALS['q_http_reply'] = array('code' => 429, 'body' => json_encode(q_body_top_level()));
$GLOBALS['q_http'] = array();

$wizard = new Queryra_Setup_Wizard();
$_POST = array('nonce' => 'valid-queryra_wizard', 'query' => 'buty');

try {
    $wizard->ajax_test_search();
} catch (Q_Json_Sent $e) {
    // expected
}

$msg = isset($GLOBALS['q_json_err']['message']) ? $GLOBALS['q_json_err']['message'] : '';
check('the owner gets the API\'s own wording',
    strpos($msg, 'Monthly search limit exceeded') !== false, true);
check('and a route to the plans page',
    strpos($msg, 'queryra.com/pricing') !== false, true);
check('not the generic "did not answer as expected" line',
    strpos($msg, 'did not answer as expected') === false, true);

queryra_summary();
