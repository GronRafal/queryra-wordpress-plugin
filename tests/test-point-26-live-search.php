<?php
/**
 * Point 26 — live search, the parts a PHP suite can hold.
 *
 * The dropdown itself is JavaScript and there is no JS runner here, so this
 * file guards the three things that would be expensive to get wrong and cheap
 * to break later:
 *
 *  1. OFF means nothing. Not "nothing visible" — no hook, no asset, no markup.
 *     The feature's object is never constructed when the toggle is off, which
 *     is why that holds mechanically rather than by inspection.
 *  2. The last row may only promise AI when a search would really reach
 *     Queryra. Four separate states can make that false and each has its own
 *     source of truth.
 *  3. The script never writes markup from a string. It renders the shopper's
 *     own text, so innerHTML would be reflected XSS from a URL anyone can send
 *     a shop's customers.
 *
 * The B2BKing scenario is LAST on purpose: it needs the class to exist, and a
 * class cannot be undefined again inside one process.
 */

if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.test' . $path; }
}
if (!function_exists('post_type_exists')) {
    function post_type_exists($type) { return true; }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($post_type, $output = 'names') { return array(); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}

/**
 * The transport, captured. wp-stubs.php defines none, so a test that reaches
 * the wire fails loudly; this file opts in, to assert the one thing a fake
 * client cannot show — what the real request URL ends up carrying.
 */
if (!function_exists('wp_safe_remote_request')) {
    function wp_safe_remote_request($url, $args = array()) {
        $GLOBALS['q_http'][] = $url;
        return array('code' => 200, 'body' => '{"results":[]}');
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return isset($r['code']) ? $r['code'] : 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return isset($r['body']) ? $r['body'] : ''; }
}

// WooCommerce is where the suggestions come from, so the feature requires it.
// Declared before the bootstrap and unconditionally, because every scenario
// below except the explicit one wants it present — the opposite of B2BKing at
// the end of this file.
class WooCommerce {}

require_once __DIR__ . '/bootstrap-plugin.php';

// What the plugin itself attached while booting, with the toggle absent.
// queryra_reset() clears the hook log, so the scene that fires these puts the
// snapshot back first.
$boot_hooks = $GLOBALS['q_hooks'];

/** Options for a shop with a working key and AI search on. */
function ls_connected($extra = array()) {
    return array_merge(array(
        'queryra_api_key'       => 'sk_live_livesearchtest0001',
        'queryra_ai_search'     => '1',
        'queryra_cached_stats'  => array('searches_this_month' => 10, 'searches_limit' => 1000),
        'queryra_cached_status' => array('available' => true),
    ), $extra);
}

echo "--- off means not one hook, not one byte ---\n";

queryra_reset(ls_connected(array('queryra_live_search' => '')));

check('the option is off',           Queryra_Live_Search::is_enabled(), false);
check('an explicit 0 is also off',   (function () {
    $GLOBALS['q_options']['queryra_live_search'] = '0';
    return Queryra_Live_Search::is_enabled();
})(), false);
check('a missing option is off',     (function () {
    unset($GLOBALS['q_options']['queryra_live_search']);
    return Queryra_Live_Search::is_enabled();
})(), false);

// The gate sits at the call site, BEFORE the object exists, because the
// constructor is what attaches the hooks.
$plugin_src = file_get_contents(__DIR__ . '/../queryra-ai-search.php');
check('the plugin constructs it only behind the gate',
    preg_match('/if \(Queryra_Live_Search::is_enabled\(\)\) \{\s*new Queryra_Live_Search\(\);/', $plugin_src), 1);
check('and never constructs it unconditionally',
    preg_match_all('/new Queryra_Live_Search\(\)/', $plugin_src), 1);

// Nothing of this feature reached the front end while the suite booted the
// plugin with the toggle off.
queryra_reset(ls_connected(array('queryra_live_search' => '')));
$GLOBALS['q_is_admin'] = false;
$GLOBALS['q_hooks'] = $boot_hooks;

// The plugin attaches wp_enqueue_scripts inside init(), which runs on
// plugins_loaded and has not run here — so the baseline is asserted by calling
// the method that owns it. What matters is the SET of assets a visitor gets
// with the toggle off, not which hook delivered them.
Queryra_Search::get_instance()->enqueue_frontend_assets();

$printed = queryra_fire('wp_footer');
$footer  = '';
foreach ($printed as $one) {
    $footer .= $one['printed'];
}

$handles = array();
foreach ($GLOBALS['q_styles'] as $style) {
    $handles[] = $style['handle'];
}

check('no stylesheet but the fingerprint one', $handles, array('queryra-ai-search'));
check('no script at all',                      count($GLOBALS['q_scripts']), 0);
check('no inline script at all',               count($GLOBALS['q_inline']), 0);
check('nothing of live search in the footer',  strpos($footer, 'queryra-live-search-boot'), false);
check('and no mention of the module',          strpos($footer, 'live-search.js'), false);

echo "--- without WooCommerce there is nothing to ask ---\n";

// Proved by source rather than by absence: WooCommerce is declared at the top
// of this file, and a class cannot be undeclared. The guard and its call site
// are what this asserts.
$live_src = file_get_contents(__DIR__ . '/../includes/class-queryra-live-search.php');
check('WooCommerce is part of the gate',
    preg_match('/if \(!self::woocommerce_active\(\)\) \{\s*return false;/', $live_src), 1);
check('and it is checked by class, not by folder name',
    strpos($live_src, "class_exists('WooCommerce')") !== false, true);
check('the gate runs before the B2BKing check',
    strpos($live_src, 'woocommerce_active()') < strpos($live_src, 'return !self::b2bking_active();'), true);

echo "--- on: exactly two hooks, and the bootstrap it prints ---\n";

queryra_reset(ls_connected(array('queryra_live_search' => '1')));
$GLOBALS['q_is_admin'] = false;

check('the option is on', Queryra_Live_Search::is_enabled(), true);

$live = new Queryra_Live_Search();

check('one footer hook',   isset($GLOBALS['q_hooks']['wp_footer']) ? count($GLOBALS['q_hooks']['wp_footer']) : 0, 1);
check('one shortcode',     array_keys($GLOBALS['q_shortcodes']), array('queryra_search'));
check('and nothing else',  count($GLOBALS['q_hooks']), 1);

ob_start();
$live->print_bootstrap();
$boot = ob_get_clean();

check('the bootstrap is printed',        strpos($boot, 'queryra-live-search-boot') !== false, true);
// The config is JSON, which escapes forward slashes, so the asset paths read
// as js\/live-search.js inside it. Matching on the file name alone keeps the
// assertion about WHAT is fetched rather than about JSON's escaping.
check('it names the module to fetch',    strpos($boot, 'live-search.js') !== false, true);
check('and the stylesheet',              strpos($boot, 'live-search.css') !== false, true);
check('it anchors on name="s"',          strpos($boot, 'input[name="s"]') !== false, true);
check('it carries the version',          strpos($boot, 'ver=' . QUERYRA_VERSION) !== false, true);

echo "--- the config says nothing about the account ---\n";

$config = Queryra_Live_Search::config();
$json   = wp_json_encode($config);

check('no key travels to the browser', strpos($json, 'sk_live_livesearchtest0001'), false);
foreach (array('key', 'plan', 'allowance', 'searches_limit', 'instance') as $word) {
    check("nothing called '$word' in the config", strpos(strtolower($json), $word), false);
}
check('the AI row state is a plain bool', is_bool($config['ai']), true);
// One counting string with a number in it, because a dropdown cannot choose
// between plural forms: English has two, Polish three.
check('the count is one string, not an English plural pair',
    isset($config['i18n']['count']) && !isset($config['i18n']['countOne']), true);
check('the REST root comes from rest_url()',
    $config['rest'], 'https://example.test/wp-json/wc/store/v1/products');

echo "--- the skip list: other people's search boxes ---\n";

check('FiboSearch field',  in_array('.dgwt-wcas-search-input', Queryra_Live_Search::FOREIGN_INPUTS, true), true);
check('Advanced Woo Search field', in_array('.aws-search-field', Queryra_Live_Search::FOREIGN_INPUTS, true), true);
check('FiboSearch wrapper', in_array('.dgwt-wcas-search-wrapp', Queryra_Live_Search::FOREIGN_WRAPPERS, true), true);
check('Advanced Woo Search wrapper', in_array('.aws-container', Queryra_Live_Search::FOREIGN_WRAPPERS, true), true);
check('Ajax Search Lite wrapper', in_array('.asl_w', Queryra_Live_Search::FOREIGN_WRAPPERS, true), true);
// Ajax Search Lite's own input is name="phrase", so it never qualifies for us;
// only its wrapper is listed, for a field it replaced. Its generic class
// ("orig") is deliberately NOT in the list — a theme may use it for anything.
check('nothing as generic as .orig is skipped',
    in_array('.orig', Queryra_Live_Search::FOREIGN_INPUTS, true), false);

echo "--- the last row may promise AI only when AI would answer ---\n";

queryra_reset(ls_connected(array('queryra_live_search' => '1')));
check('key, switch on, nothing wrong', Queryra_Live_Search::ai_row_is_honest(), true);

queryra_reset(ls_connected(array('queryra_live_search' => '1', 'queryra_api_key' => '')));
check('no key',                        Queryra_Live_Search::ai_row_is_honest(), false);
check('but suggestions still run',     Queryra_Live_Search::is_enabled(), true);

queryra_reset(ls_connected(array('queryra_live_search' => '1', 'queryra_ai_search' => '0')));
check('AI search switched off',        Queryra_Live_Search::ai_row_is_honest(), false);

queryra_reset(ls_connected(array('queryra_live_search' => '1')));
set_transient('queryra_api_down', 1, 300);
check('API being backed off',          Queryra_Live_Search::ai_row_is_honest(), false);

queryra_reset(ls_connected(array(
    'queryra_live_search'   => '1',
    'queryra_cached_status' => array('available' => false),
)));
check('plan window shut',              Queryra_Live_Search::ai_row_is_honest(), false);

queryra_reset(ls_connected(array(
    'queryra_live_search'  => '1',
    'queryra_cached_stats' => array('searches_this_month' => 1000, 'searches_limit' => 1000),
)));
check('allowance spent',               Queryra_Live_Search::ai_row_is_honest(), false);

queryra_reset(ls_connected(array(
    'queryra_live_search'  => '1',
    'queryra_cached_stats' => array('searches_this_month' => 999, 'searches_limit' => 1000),
)));
check('one search left is still live', Queryra_Live_Search::ai_row_is_honest(), true);

echo "--- the shortcode: a field for themes that render none ---\n";

queryra_reset(ls_connected(array('queryra_live_search' => '1')));
$live = new Queryra_Live_Search();
$form = $live->shortcode(array());

check('it is a GET form',            strpos($form, 'method="get"') !== false, true);
check('with the one anchor we need', strpos($form, 'name="s"') !== false, true);
check('scoped to products',          strpos($form, 'name="post_type" value="product"') !== false, true);
check('labelled for screen readers', strpos($form, 'screen-reader-text') !== false, true);
check('and it does not autocomplete', strpos($form, 'autocomplete="off"') !== false, true);

queryra_reset(ls_connected(array('queryra_live_search' => '')));
$plain = Queryra_Live_Search::shortcode(array());
// It used to render nothing here, and was not even registered, so a page that
// carried it showed shoppers the bare words [queryra_search].
check('with suggestions off it is still a search box', strpos($plain, 'name="s"') !== false, true);
check('and the plugin registers it without the feature',
    (bool) preg_match('/\} else \{(?:\s*\/\/[^\n]*)*\s*add_shortcode\(\'queryra_search\'/', $plugin_src), true);

echo "--- the script writes nodes, never markup ---\n";

$js = file_get_contents(__DIR__ . '/../js/live-search.js');

// Comments explain the rule, so they must not be mistaken for breaking it.
// Only block comments and WHOLE-LINE // comments are stripped: a trailing
// strip would also delete everything after the first // on a line, so a
// forbidden sink parked after a URL on the same line would vanish from the
// scan and this guard would pass while the file broke the rule.
$code = preg_replace('#/\*.*?\*/#s', '', $js);
$code = preg_replace('#^\s*//.*$#m', '', $code);

foreach (array('innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(') as $forbidden) {
    check("no $forbidden in the code", strpos($code, $forbidden), false);
}
check('it builds text nodes instead', strpos($code, 'createTextNode') !== false, true);
check('and real elements',            strpos($code, 'createElement') !== false, true);
check('the highlight is a <mark> element',
    strpos($code, "createElement('mark')") !== false, true);

echo "--- the request the script makes ---\n";

check('visibility is pinned to search',
    strpos($code, "'catalog_visibility', 'search'") !== false, true);
check('the fields are trimmed',  strpos($code, '_fields') !== false, true);
check('including price_html',    strpos($code, 'price_html') !== false, true);
check('a cache-buster per request', strpos($code, "'_t'") !== false, true);
check('password-protected products are dropped',
    strpos($code, 'is_password_protected') !== false, true);
check('an in-flight request is aborted', strpos($code, 'AbortController') !== false, true);
check('and a stale answer is discarded',
    strpos($code, "self.input.value.trim() !== term") !== false, true);
check('price comes from a detached document',
    strpos($code, 'DOMParser') !== false, true);

echo "--- the dropdown survives an unreachable Store API ---\n";

check('there is a render path for the last row alone',
    strpos($code, 'renderLastRowOnly') !== false, true);
check('an aborted request is told apart from a failure',
    strpos($code, "error.name === 'AbortError'") !== false, true);
check('a dismissal cancels the queued work',
    preg_match_all('/this\.cancel\(\);/', $code), 2);
check('cancel clears the timer and aborts',
    preg_match('/cancel = function \(\) \{\s*if \(this\.timer\)/', $code), 1);
check('the live region lives outside the hidden panel',
    strpos($code, 'document.body.appendChild(status)') !== false, true);
check('every attribute we set is written down once',
    strpos($code, 'var TOUCHED = ') !== false, true);
check('including autocomplete, which a theme may own',
    preg_match("/TOUCHED = \[[^\]]*'autocomplete'/", $code), 1);
check('"unknown" is not read as "the field is gone"',
    strpos($code, 'isConnected === false') !== false, true);
check('a second copy of the module builds nothing',
    preg_match('/queryraLiveSearchReady\) \{\s*return;/', $code), 1);

echo "--- where the last row leads ---\n";

queryra_reset(ls_connected(array('queryra_live_search' => '1')));
$config = Queryra_Live_Search::config();

check('the results address comes from WordPress, not from the origin',
    $config['searchUrl'], 'https://example.test/');
check('and the script prefers it over a guess',
    strpos($code, 'this.cfg.searchUrl') !== false, true);

echo "--- source=live actually reaches the API (decision 11) ---\n";

/** Records what the search path asks the client for. */
class LS_Recording_API {
    public $calls = array();
    public function search($query, $limit = 20, $filters = array(), $source = '') {
        $this->calls[] = array('q' => $query, 'source' => $source);
        return array('results' => array(array('id' => 'wp-11', 'score' => 0.9)));
    }
}

class LS_Query {
    private $vars;
    public function __construct($term) { $this->vars = array('s' => $term, 'paged' => 1); }
    public function is_main_query() { return true; }
    public function is_search()     { return true; }
    public function get($k)         { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v)     { $this->vars[$k] = $v; }
}

function ls_search_with($get) {
    queryra_reset(array(
        'queryra_api_key'        => 'sk_live_livesearchtest0001',
        'queryra_ai_search'      => '1',
        'queryra_cache_duration' => 3600,
        'queryra_cache_version'  => 1,
        'queryra_post_types'     => array('post'),
    ));
    $GLOBALS['q_is_admin'] = false;
    $_GET = $get;

    $search = new Queryra_Search_Integration();
    $prop   = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $fake = new LS_Recording_API();
    $prop->setValue($search, $fake);
    $search->override_search(new LS_Query('buty na zime'));
    $_GET = array();

    return $fake->calls;
}

$from_row = ls_search_with(array('s' => 'buty na zime', 'source' => 'live'));
check('a search from the AI row says so', isset($from_row[0]) ? $from_row[0]['source'] : 'no call', 'live');

$typed = ls_search_with(array('s' => 'buty na zime'));
check('a search from Enter says nothing', isset($typed[0]) ? $typed[0]['source'] : 'no call', '');

// The value comes out of the address bar, so anything that is not the one
// literal must be dropped rather than forwarded to us.
$spoofed = ls_search_with(array('s' => 'buty na zime', 'source' => '<script>alert(1)</script>'));
check('and a stranger\'s text is dropped, not forwarded',
    isset($spoofed[0]) ? $spoofed[0]['source'] : 'no call', '');

// And the last link: what the real client actually puts on the wire. A fake
// client can show what the search path asked for, not what left the site.
function ls_request_url($source) {
    queryra_reset(array(
        'queryra_api_key' => 'sk_live_livesearchtest0001',
        'queryra_api_url' => 'https://queryra.com',
    ));
    $GLOBALS['q_http'] = array();
    (new Queryra_API())->search('buty na zime', 8, array(), $source);

    return isset($GLOBALS['q_http'][0]) ? $GLOBALS['q_http'][0] : '';
}

check('the request from the AI row carries it',
    strpos(ls_request_url('live'), 'source=live') !== false, true);
check('an ordinary search carries nothing',
    strpos(ls_request_url(''), 'source=') !== false, false);
check('and an unexpected value is not forwarded',
    strpos(ls_request_url('<script>'), 'source=') !== false, false);

echo "--- B2BKing: its own suggestions already call our API (last, see head) ---\n";

// Declared conditionally on purpose: an unconditional top-level class is
// hoisted at compile time, which would make B2BKing "active" from the first
// line of this file and quietly invert every scenario above.
if (!class_exists('B2bking')) {
    class B2bking {}
}

queryra_reset(ls_connected(array('queryra_live_search' => '1')));

check('B2BKing is detected',              Queryra_Live_Search::b2bking_active(), true);
check('so live search does not run',      Queryra_Live_Search::is_enabled(), false);
check('even with the toggle explicitly on',
    get_option('queryra_live_search'), '1');

$admin_src = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');

// Found on a live shop: with a page cache in front, visitors kept getting the
// version from before the switch, and the owner could not see it because being
// logged in bypasses the cache. The plugin clears nobody's cache; the warning
// is the whole mitigation, so it must not quietly disappear.
check('the tab warns about page caches',
    strpos($admin_src, 'Clear the whole cache after you turn this on or off') !== false, true);
check('and says who would miss the change',
    strpos($admin_src, 'so visitors see the change too') !== false, true);
check('the warning is translatable',
    preg_match("/esc_html_e\('Using a page cache\?/", $admin_src), 1);

check('and the tab says why',
    strpos($admin_src, 'B2BKing is active on this shop') !== false, true);
check('with the checkbox disabled',
    strpos($admin_src, 'disabled($b2bking_here, true)') !== false, true);

queryra_summary();
