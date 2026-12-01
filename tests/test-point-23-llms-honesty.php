<?php
/**
 * Point 23 — /llms.txt must not boast about AI search on a site that has none.
 *
 * Both llms options ship ON (queryra_generate_llms_txt,
 * queryra_generate_llms_full_txt default to '1'), while the AI search switch
 * ships OFF and a fresh install has no key. So the moment the plugin was
 * activated, every AI crawler asking for /llms.txt was told, from the owner's
 * OWN domain, that the site "offers AI-powered semantic search", with intent
 * detection, price-filter parsing and a search URL to use — while ?s= was
 * answered by plain WordPress keyword search.
 *
 * The fix is one predicate for two questions. "May the file claim semantic
 * search?" and "will a visitor's search actually reach Queryra?" have exactly
 * the same answer, so they are the same function:
 * Queryra_Search_Integration::ai_search_is_live(). This file tests the claim
 * and the behaviour TOGETHER over all four configurations — that is the part
 * that cannot rot, because a change to either side breaks the pair.
 */

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($what = 'name') {
        return $what === 'description' ? 'Running shoes and nothing else' : 'Example Shop';
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}
if (!function_exists('post_type_exists')) {
    function post_type_exists($type) { return true; }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($post_type, $output = 'names') { return array(); }
}
if (!function_exists('wp_strip_all_tags')) {
    // wp_strip_all_tags() comes from wp-stubs.php — one definition for every file.
}

require_once __DIR__ . '/bootstrap.php';

// This file asserts what the plugin prints ABOUT this site, so it picks the
// site's address; home_url() itself lives in wp-stubs.php.
$GLOBALS['q_home_url'] = 'https://shop.example.com';
require_once __DIR__ . '/../includes/class-queryra-search.php';
require_once __DIR__ . '/../includes/class-queryra-llms.php';

/** Stands in for Queryra_Analytics, which the search path calls on failure. */
class Queryra_Analytics {
    public static function track($event, $meta = array(), $user_initiated = false) { return false; }
    public static function report_error($meta = array()) {}
}

/** Counts whether a visitor's search actually reached the API. */
class Llms_API {
    public $searches = 0;
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        return array('results' => array(array('id' => 'wp-11', 'score' => 0.9)));
    }
}

/** The little of WP_Query that override_search() touches. */
class Llms_Query {
    private $vars;
    public function __construct($term) { $this->vars = array('s' => $term, 'paged' => 1); }
    public function is_main_query() { return true; }
    public function is_search()     { return true; }
    public function get($k)         { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v)     { $this->vars[$k] = $v; }
}

/**
 * One configuration: what the files say, and whether a search reaches us.
 *
 * @param string|false $key      Stored API key, or false for none.
 * @param string       $switch   Value of the AI search switch.
 * @return array {short, full, searches, live}
 */
function configuration($key, $switch) {
    $options = array(
        'queryra_ai_search'      => $switch,
        'queryra_cache_duration' => 3600,
        'queryra_cache_version'  => 1,
        'queryra_post_types'     => array('post'),
    );
    if ($key !== false) {
        $options['queryra_api_key'] = $key;
    }
    queryra_reset($options);
    $GLOBALS['q_is_admin'] = false;

    $llms = new Queryra_LLMS();

    $frontend = new Queryra_Search_Integration();
    $prop     = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $api = new Llms_API();
    $prop->setValue($frontend, $api);
    $frontend->override_search(new Llms_Query('something warm for winter'));

    return array(
        'short'    => $llms->get_llms_txt(),
        'full'     => $llms->get_llms_full_txt(),
        'searches' => $api->searches,
        'live'     => Queryra_Search_Integration::ai_search_is_live(),
    );
}

/** Does this file body make the AI-search claim? */
function claims_ai_search($body) {
    return strpos($body, 'AI-powered semantic search') !== false
        || strpos($body, '## AI Search') !== false
        || strpos($body, Queryra_LLMS::SECTION_FINGERPRINT) !== false;
}

echo "--- a fresh install: both files on, no key, switch off ---\n";

$fresh = configuration(false, '0');
check('/llms.txt makes no claim',      claims_ai_search($fresh['short']), false);
check('/llms-full.txt makes no claim', claims_ai_search($fresh['full']), false);
check('and neither invites a crawler to search',
    strpos($fresh['short'] . $fresh['full'], '?s={query}'), false);
check('none of the capability lines survive',
    (bool) preg_match('/Intent detection|Price filter parsing|Natural language queries/',
        $fresh['short'] . $fresh['full']), false);

// The file is still served, and is still a valid llms.txt — the owner left the
// option on, so they get the site identity they asked for.
check('the site identity is still there', strpos($fresh['short'], '# Example Shop') === 0, true);
check('with the description',
    strpos($fresh['short'], '> Running shoes and nothing else') !== false, true);
check('and the site URL',
    strpos($fresh['short'], 'Site URL: https://shop.example.com/') !== false, true);
check('/llms-full.txt is the same header', $fresh['full'], $fresh['short']);

echo "\n--- the claim and the behaviour, over all four configurations ---\n";

$cases = array(
    'no key, switch off' => array(false, '0'),
    'no key, switch on'  => array(false, '1'),
    'key, switch off'    => array('sk_live_realkey', '0'),
    'key, switch on'     => array('sk_live_realkey', '1'),
);

foreach ($cases as $label => $case) {
    $r        = configuration($case[0], $case[1]);
    $expected = ($case[0] !== false && $case[1] === '1');

    check($label . ': AI search live?', $r['live'], $expected);
    check($label . ': a visitor search reaches us?', $r['searches'] === 1, $expected);
    check($label . ': /llms.txt claims it?', claims_ai_search($r['short']), $expected);
    check($label . ': /llms-full.txt claims it?', claims_ai_search($r['full']), $expected);
}

echo "\n--- and when it is true, the section is whole ---\n";

$live = configuration('sk_live_realkey', '1');
check('the short section names the provider',
    strpos($live['short'], Queryra_LLMS::SECTION_FINGERPRINT) !== false, true);
check('and gives the search URL',
    strpos($live['short'], 'Search URL: https://shop.example.com/?s={query}') !== false, true);
check('the full section keeps its capability list',
    (bool) preg_match('/Natural language queries.*Intent detection.*Price filter parsing/s',
        $live['full']), true);
check('the full section still has the site identity',
    strpos($live['full'], '# Example Shop') === 0, true);
check('and the two files differ, as they did before',
    $live['short'] === $live['full'], false);

echo "\n--- one predicate, not two copies of it ---\n";

$llms_src   = file_get_contents(__DIR__ . '/../includes/class-queryra-llms.php');
$search_src = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');

check('the llms class does not re-derive the condition',
    (bool) preg_match("/get_option\(\s*'queryra_(ai_search|api_key)'/", $llms_src), false);
check('it delegates to the search path instead',
    (bool) preg_match('/Queryra_Search_Integration::ai_search_is_live\(\)/', $llms_src), true);
check('and the search path obeys the same function',
    (bool) preg_match('/if \(!self::ai_search_is_live\(\)\) \{/', $search_src), true);
check('which is defined exactly once',
    preg_match_all('/function ai_search_is_live\(/', $search_src), 1);

// The snippet generators are a copy-paste aid for a site that already has a
// static file; they are deliberately NOT gated, because the owner pastes them
// by hand and the section becomes true when they connect. The two files above
// are what the plugin itself publishes, and those are gated.
$helper = new Queryra_LLMS();
queryra_reset();
check('the copy-paste snippet is still offered when unconnected',
    claims_ai_search($helper->get_snippet_short()), true);

queryra_summary();
