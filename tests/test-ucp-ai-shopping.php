<?php
/**
 * Queryra results for WooCommerce AI shopping (UCP).
 *
 * The five things this feature promises, each of which is a way for it to be
 * wrong on somebody's shop:
 *
 *  1. With the switch off, nothing changes and nothing is spent — but the
 *     arriving searches are still counted, because that count is the only way
 *     an owner learns assistants are asking at all.
 *  2. With it on, the assistant's query is answered with Queryra's ranking, in
 *     Queryra's order, and the phrase is cleared so no title/SKU LIKE narrows
 *     it afterwards.
 *  3. Every reason Queryra cannot answer leaves the request exactly as
 *     WooCommerce built it. Never an error, never an empty result forced on it.
 *  4. The two bounds that stop a public, unauthenticated route from spending a
 *     shop's month: the hour, and the fifth of the allowance kept for the
 *     shop's own customers.
 *  5. Browsing with no text is not a search: untouched, uncounted, unpaid.
 */
// The real plugin, not one class in isolation: the fallback paths this file
// exercises read the API's own error codes through Queryra_API's static
// readers, and a stand-in for those would be a copy of the thing under test.
function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function post_type_exists($type) { return true; }
function get_object_taxonomies($post_type, $output = 'names') { return array(); }
function site_url($path = '') { return 'https://example.test' . $path; }
function get_site_url() { return 'https://example.test'; }
function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
function get_bloginfo($show = '') { return '6.9'; }
function wp_count_posts($type = 'post') { $o = new stdClass(); $o->publish = 3; return $o; }
function wp_safe_remote_post($url, $args = array()) { $GLOBALS['q_sent'][] = $url; return array('code' => 200, 'body' => '{}'); }
function wp_safe_remote_request($url, $args = array()) { return array('code' => 200, 'body' => '{}'); }
function wp_remote_retrieve_response_code($r) { return isset($r['code']) ? $r['code'] : 0; }
function wp_remote_retrieve_body($r) { return isset($r['body']) ? $r['body'] : ''; }
function absint($n) { return abs((int) $n); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }

require_once __DIR__ . '/bootstrap-plugin.php';

/** The little of WP_REST_Request this filter reads. */
class Fake_REST_Request {
    private $route, $body, $headers;
    public function __construct($route, $body, $headers = array()) {
        $this->route = $route; $this->body = $body; $this->headers = $headers;
    }
    public function get_route() { return $this->route; }
    public function get_json_params() { return $this->body; }
    public function get_header($name) {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) { return $v; }
        }
        return '';
    }
}
class_alias('Fake_REST_Request', 'WP_REST_Request');

/**
 * The little of WP_Query that WooCommerce's product query exposes to us.
 *
 * is_main_query() and is_search() answer false, because that is the truth on a
 * REST request: the search page's own override_search() is attached to the same
 * hook and has to decline this query, which is exactly what those two answers
 * make it do.
 */
class Fake_Product_Query {
    public $vars = array();
    public function __construct($search) { $this->vars['search'] = $search; }
    public function get($k) { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v) { $this->vars[$k] = $v; }
    public function is_main_query() { return false; }
    public function is_search() { return false; }
}

/** Answers with a fixed ranking, and counts what it was asked. */
class Ucp_Fake_API {
    public $searches = 0;
    public $last = array();
    public $fail = false;
    public $empty = false;
    public function search($query, $limit = 20, $filters = array(), $source = '', $assistant = '') {
        $this->searches++;
        $this->last = compact('query', 'limit', 'filters', 'source', 'assistant');
        if ($this->fail)  { return new WP_Error('api_error', 'down'); }
        if ($this->empty) { return array('results' => array()); }
        return array('results' => array(
            array('id' => 'wp-31', 'score' => 0.9),
            array('id' => 'wp-18', 'score' => 0.8),
            array('id' => 'wp-16', 'score' => 0.7),
        ));
    }
}

/**
 * A shop with AI shopping on in WooCommerce, a key, AI search on, and records.
 *
 * @param array $extra Options to override.
 * @return array The UCP module and the fake API behind the ranker.
 */
function ucp_scene($extra = array()) {
    queryra_reset(array_merge(array(
        'woocommerce_feature_ucp_enabled' => 'yes',
        'queryra_ucp_search'              => '1',
        'queryra_api_key'                 => 'sk_live_x',
        'queryra_ai_search'               => '1',
        'queryra_cache_duration'          => 3600,
        'queryra_cache_version'           => 1,
        'queryra_post_types'              => array('product'),
        'queryra_first_search_tracked'    => 1,
        'queryra_cached_stats'            => array('synced_records' => 20, 'searches_this_month' => 10, 'searches_limit' => 1000),
    ), $extra));
    $GLOBALS['q_is_admin'] = false;

    $ranker = new Queryra_Search_Integration();
    $prop   = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $api = new Ucp_Fake_API();
    $prop->setValue($ranker, $api);

    return array(new Queryra_UCP(), $api);
}

/** One assistant request on the catalog search route. */
function ucp_request($body, $route = '/wc/ucp/v1/catalog/search', $headers = array()) {
    return new Fake_REST_Request($route, $body, $headers);
}

/**
 * Run the product query WooCommerce would run next, through whatever the
 * module attached to pre_get_posts.
 */
function ucp_run_query($search) {
    $query = new Fake_Product_Query($search);
    queryra_fire('pre_get_posts', $query);
    return $query;
}

echo "--- 2. the assistant gets Queryra's ranking, in Queryra's order ---\n";

list($ucp, $api) = ucp_scene();
$response = $ucp->maybe_rank(null, array(), ucp_request(array('query' => 'something warm to wear')));

check('the response itself is never touched', $response, null);
check('one search was paid for', $api->searches, 1);
check('the whole list was asked for, as the shop page asks', $api->last['limit'], 999);
check('the search is marked as an assistant\'s', $api->last['source'], 'assistant');
check('with no name, because this caller sent no UCP-Agent header', $api->last['assistant'], '');

$query = ucp_run_query('something warm to wear');
check('the ranked IDs reach the product query', $query->vars['post__in'], array(31, 18, 16));
check('in our order, not by date', $query->vars['orderby'], 'post__in');
check('and the phrase is cleared, so no LIKE narrows it', $query->vars['search'], '');

echo "--- a different product query in the same request is not the search ---\n";

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody')));
$other = ucp_run_query('something else entirely');
check('another query is left alone', isset($other->vars['post__in']), false);
check('and its phrase is untouched', $other->vars['search'], 'something else entirely');

echo "--- 5. browsing with no text is not a search ---\n";

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('filters' => array('categories' => array('hoodies')))));
check('nothing is asked of the API', $api->searches, 0);
check('the product query is left alone', isset(ucp_run_query('')->vars['post__in']), false);
check('and it is not counted as an AI shopping search', Queryra_UCP::searches_this_month(), 0);

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('query' => '   ')));
check('whitespace is no text either', $api->searches, 0);

echo "--- only this one route ---\n";

foreach (array('/wc/ucp/v1/catalog/lookup', '/wc/ucp/v1/cart', '/wc/store/v1/products') as $route) {
    list($ucp, $api) = ucp_scene();
    $ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody'), $route));
    check("$route is left alone", $api->searches, 0);
    check("$route is not counted", Queryra_UCP::searches_this_month(), 0);
}

echo "--- 1. the switch is off: nothing changes, nothing is spent, it still counts ---\n";

list($ucp, $api) = ucp_scene(array('queryra_ucp_search' => ''));
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'something warm to wear')));
check('no search is paid for', $api->searches, 0);
check('the product query is left alone',
    isset(ucp_run_query('something warm to wear')->vars['post__in']), false);
check('but the search IS counted', Queryra_UCP::searches_this_month(), 1);

$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'czapka')));
check('and counted again', Queryra_UCP::searches_this_month(), 2);

check('a missing option means off', (function () {
    queryra_reset(array('woocommerce_feature_ucp_enabled' => 'yes'));
    return Queryra_UCP::is_enabled();
})(), false);

echo "--- the count resets with the month, and says nothing else ---\n";

queryra_reset(array('queryra_ucp_searches' => array('month' => '1999-01', 'count' => 412)));
check('last month\'s number is not this month\'s', Queryra_UCP::searches_this_month(), 0);

queryra_reset(array('queryra_ucp_searches' => array('month' => gmdate('Y-m'), 'count' => 14)));
check('this month\'s is', Queryra_UCP::searches_this_month(), 14);
check('and reads as a count of searches, not of assistants',
    Queryra_UCP::count_sentence(), 'AI shopping searches this month: 14');
check('zero says nothing at all', (function () {
    queryra_reset(array());
    return Queryra_UCP::count_sentence();
})(), '');

echo "--- 3. every reason Queryra cannot answer leaves the request as it was ---\n";

$reasons = array(
    'AI search switched off'   => array('queryra_ai_search' => '0'),
    'no API key'               => array('queryra_api_key' => ''),
    'nothing indexed'          => array('queryra_cached_stats' => array('synced_records' => 0)),
    'AI shopping off in Woo'   => array('woocommerce_feature_ucp_enabled' => 'no'),
    'the API window is shut'   => array('queryra_cached_status' => array('available' => false)),
);

foreach ($reasons as $label => $extra) {
    list($ucp, $api) = ucp_scene($extra);
    $ucp->maybe_rank(null, array(), ucp_request(array('query' => 'something warm to wear')));
    $query = ucp_run_query('something warm to wear');
    check("$label: the phrase survives", $query->vars['search'], 'something warm to wear');
    check("$label: no post__in is forced", isset($query->vars['post__in']), false);
}

list($ucp, $api) = ucp_scene();
$api->fail = true;
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'something warm to wear')));
$query = ucp_run_query('something warm to wear');
check('the API failed: the phrase survives', $query->vars['search'], 'something warm to wear');
check('the API failed: no post__in is forced', isset($query->vars['post__in']), false);

list($ucp, $api) = ucp_scene();
$api->empty = true;
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'woo-hoodie-with-logo')));
$query = ucp_run_query('woo-hoodie-with-logo');
check('nothing matched: the phrase survives, so SKU search still works',
    $query->vars['search'], 'woo-hoodie-with-logo');
check('nothing matched: no post__in is forced', isset($query->vars['post__in']), false);

echo "--- a query WooCommerce will refuse anyway is not paid for ---\n";

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('query' => str_repeat('a', 257))));
check('257 bytes: no search', $api->searches, 0);
check('257 bytes: counted all the same', Queryra_UCP::searches_this_month(), 1);

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('query' => str_repeat('a', 256))));
check('256 bytes is still answered', $api->searches, 1);

echo "--- the site's own queryra_result_ids callback is honoured here too ---\n";

list($ucp, $api) = ucp_scene();
$GLOBALS['q_filters']['queryra_result_ids'] = function ($ids) { return array(); };
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'something warm to wear')));
$query = ucp_run_query('something warm to wear');
check('a callback that hides everything hides it from assistants',
    $query->vars['post__in'], array(0));
$GLOBALS['q_filters'] = array();

echo "--- 4a. the hourly ceiling ---\n";

list($ucp, $api) = ucp_scene();
set_transient(Queryra_UCP::HOUR_TRANSIENT, Queryra_UCP::HOURLY_CEILING, 3600);
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody')));
check('at the ceiling, no search is made', $api->searches, 0);
check('and the request is left to WooCommerce',
    isset(ucp_run_query('hoody')->vars['post__in']), false);

list($ucp, $api) = ucp_scene();
set_transient(Queryra_UCP::HOUR_TRANSIENT, Queryra_UCP::HOURLY_CEILING - 1, 3600);
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody')));
check('one below it, the last one is answered', $api->searches, 1);
check('and the hour is now full', get_transient(Queryra_UCP::HOUR_TRANSIENT), 60);

echo "--- 4b. a fifth of the month belongs to the shop's own customers ---\n";

$allowance = array(
    'nothing spent'  => array(0, 1000, false),
    'half spent'     => array(500, 1000, false),
    'just under 80%' => array(799, 1000, false),
    'exactly 80%'    => array(800, 1000, true),
    'all of it'      => array(1000, 1000, true),
    'over it'        => array(1200, 1000, true),
);

foreach ($allowance as $label => $case) {
    list($used, $limit, $want) = $case;
    check("$label: reserve reached", Queryra_UCP::reserve_reached(
        array('searches_this_month' => $used, 'searches_limit' => $limit)
    ), $want);
}

check('figures we do not have are not a reason to stop',
    Queryra_UCP::reserve_reached(false), false);
check('nor is a plan with no stated search limit',
    Queryra_UCP::reserve_reached(array('searches_this_month' => 99999, 'searches_limit' => 0)), false);
check('nor a payload with no usage figure at all',
    Queryra_UCP::reserve_reached(array('searches_limit' => 1000)), false);

list($ucp, $api) = ucp_scene(array(
    'queryra_cached_stats' => array('synced_records' => 20, 'searches_this_month' => 900, 'searches_limit' => 1000),
));
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody')));
check('with the reserve reached, an assistant is not answered', $api->searches, 0);
check('and the shop keeps what is left', Queryra_UCP::within_quota(), false);

echo "--- who asked: the UCP-Agent header, unverified, and only as a hostname ---\n";

// The shape UCP asks an agent to send, and the one WooCommerce reads for its
// own order attribution.
$header = 'profile="https://agent.example/.well-known/ucp-agent"; version="2026-04-08"';

list($ucp, $api) = ucp_scene();
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody'), '/wc/ucp/v1/catalog/search',
    array('UCP-Agent' => $header)));
check('the host out of the profile parameter travels', $api->last['assistant'], 'agent.example');
check('and the search is still marked as an assistant\'s', $api->last['source'], 'assistant');

$headers = array(
    'no header at all'            => array(array(), ''),
    'no profile parameter'        => array(array('UCP-Agent' => 'version="2026-04-08"'), ''),
    'profile is not a URL'        => array(array('UCP-Agent' => 'profile="not a url"'), ''),
    'a bare host is read too'     => array(array('UCP-Agent' => 'profile="https://shop.agent.example/x"'), 'shop.agent.example'),
    'upper case comes back lower' => array(array('UCP-Agent' => 'profile="https://Agent.EXAMPLE/p"'), 'agent.example'),
    'an address is not a name'    => array(array('UCP-Agent' => 'profile="https://127.0.0.1/p"'), ''),
    'a word is not a hostname'    => array(array('UCP-Agent' => 'profile="https://localhost/p"'), ''),
    'profile inside another value' => array(array('UCP-Agent' => 'note="profile=\"https://sneaky.example/p\""'), ''),
);

foreach ($headers as $label => $case) {
    list($sent, $want) = $case;
    list($ucp, $api) = ucp_scene();
    $ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody'), '/wc/ucp/v1/catalog/search', $sent));
    check("$label", $api->last['assistant'], $want);
}

// The same reader, on its own, for the shapes a header cannot produce.
$hosts = array(
    'https://agent.example/p'       => 'agent.example',
    'agent.example'                 => 'agent.example',
    'AGENT.example.'                => 'agent.example',
    'agent example'                 => '',
    'ftp://agent.example'           => 'agent.example',
    ''                              => '',
    'single-label'                  => '',
    // The field carries a bare hostname: no scheme, no port, no path,
    // whichever of the four shapes the caller stated it in.
    'https://agent.example:8443/p'  => 'agent.example',
    'agent.example:8443'            => 'agent.example',
    'agent.example/some/path'       => 'agent.example',
    '//agent.example'               => 'agent.example',
    'https://user:pw@agent.example' => 'agent.example',
    'https://127.0.0.1:8443/p'      => '',
);
foreach ($hosts as $raw => $want) {
    check("host '" . $raw . "'", Queryra_API::assistant_host($raw), $want);
}
check('253 characters is the limit', Queryra_API::assistant_host(str_repeat('a', 250) . '.com'), '');

echo "--- the cursor: page two is a slice of page one's list ---\n";

check('no cursor is the first page', Queryra_UCP::cursor_offset(array()), 0);
check('offset:2 decodes', Queryra_UCP::cursor_offset(
    array('pagination' => array('cursor' => base64_encode('offset:2')))), 2);
check('a cursor we cannot read is the beginning', Queryra_UCP::cursor_offset(
    array('pagination' => array('cursor' => 'not-base64-at-all'))), 0);
check('and so is something base64 but not ours', Queryra_UCP::cursor_offset(
    array('pagination' => array('cursor' => base64_encode('rows:7')))), 0);

// Caching off is the case that used to break pagination on the search page:
// page two asked again and a slightly different ranking repeated or dropped
// entries. The stored set is read for anything past the first page, so the
// cursor request must reuse it rather than pay for a second ranking.
list($ucp, $api) = ucp_scene(array('queryra_cache_duration' => 0));
$ucp->maybe_rank(null, array(), ucp_request(array('query' => 'hoody')));
check('the first page pays once', $api->searches, 1);
$ucp->maybe_rank(null, array(), ucp_request(array(
    'query'      => 'hoody',
    'pagination' => array('cursor' => base64_encode('offset:2')),
)));
check('the cursor page reuses that same list, free', $api->searches, 1);

echo "--- the suggestion only appears where it is true ---\n";

$state = array(
    'screen'        => 'dashboard',
    'network_admin' => false,
    'ucp_on'        => true,
    'queryra_on'    => false,
    'ai_live'       => true,
    'dismissed'     => false,
    'server_notice' => false,
);

check('their switch on, ours off, AI search live', Queryra_UCP::notice_state_applies($state), true);

$cases = array(
    'no screen'                   => array('screen' => ''),
    'network admin'               => array('network_admin' => true),
    'AI shopping off in Woo'      => array('ucp_on' => false),
    'already on'                  => array('queryra_on' => true),
    'AI search not live'          => array('ai_live' => false),
    'put away for good'           => array('dismissed' => true),
    'our own API is talking'      => array('server_notice' => true),
);

foreach ($cases as $label => $override) {
    check("silent: $label",
        Queryra_UCP::notice_state_applies(array_merge($state, $override)), false);
}

echo "--- the WooCommerce feature flag, as WooCommerce writes it ---\n";

foreach (array('yes' => true, '1' => true, 'no' => false, '' => false) as $stored => $want) {
    queryra_reset(array('woocommerce_feature_ucp_enabled' => $stored));
    check("flag '$stored'", Queryra_UCP::available(), $want);
}

queryra_reset(array());
check('no flag at all: WooCommerce below 11.3, or AI shopping never touched',
    Queryra_UCP::available(), false);

echo "--- nothing is attached on a store that cannot use it ---\n";

queryra_reset(array('woocommerce_feature_ucp_enabled' => 'no'));
check('available() is what the plugin gates construction on, and it says no',
    Queryra_UCP::available(), false);
check('so no hook of ours exists on that store', $GLOBALS['q_hooks'], array());

// --- The box on WooCommerce's own screen: which of the four things it says ---
//
// box_state() is pure, so the order of precedence is held still here rather
// than being re-derived from whatever the admin happens to render.

check('no key: that comes first, even with everything else off',
    Queryra_UCP::box_state(false, false, false), 'connect');
check('no key, and AI shopping already on: still the key first',
    Queryra_UCP::box_state(true, false, false), 'connect');
check('no key, and our switch already on: still the key first',
    Queryra_UCP::box_state(true, false, true), 'connect');

check('connected, AI shopping off: tell them where WooCommerce switch is',
    Queryra_UCP::box_state(false, true, false), 'wc_off');
check('connected, AI shopping off, ours already on: the WooCommerce switch is still what is missing',
    Queryra_UCP::box_state(false, true, true), 'wc_off');

check('both sides ready, ours off: ask for ours',
    Queryra_UCP::box_state(true, true, false), 'queryra_off');
check('everything on: say so',
    Queryra_UCP::box_state(true, true, true), 'on');

// Four states, and every combination lands in one of them.
$seen = array();
foreach (array(false, true) as $wc) {
    foreach (array(false, true) as $live) {
        foreach (array(false, true) as $on) {
            $seen[Queryra_UCP::box_state($wc, $live, $on)] = true;
        }
    }
}
ksort($seen);
check('all eight combinations land in the four documented states',
    array_keys($seen), array('connect', 'on', 'queryra_off', 'wc_off'));

// The box renders where WooCommerce leaves room, on the two screens asked for,
// and the hook does not depend on AI shopping being on.
queryra_reset(array('woocommerce_feature_ucp_enabled' => 'no'));
check('available() says no on a store that has not switched AI shopping on',
    Queryra_UCP::available(), false);
check('and the box still has something to say there',
    Queryra_UCP::box_state(false, true, false), 'wc_off');

// The list under Queryra -> WooCommerce: an optional step never holds it back.
require_once __DIR__ . '/../includes/class-queryra-ucp-checklist.php';
$need = array('id' => 'a', 'done' => true);
$opt  = array('id' => 'b', 'done' => false, 'optional' => true);
check('ready with only an optional step open', Queryra_UCP_Checklist::all_done(array($need, $opt)), true);
check('not ready with a needed step open',
    Queryra_UCP_Checklist::all_done(array(array('id' => 'a', 'done' => false), $opt)), false);
check('nor with one that was never asked',
    Queryra_UCP_Checklist::all_done(array(array('id' => 'a', 'done' => null), $opt)), false);

queryra_summary();
