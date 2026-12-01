<?php
/**
 * Points 13–19, the small ones.
 *
 * 13 panel stops inviting people to a programme that is shut
 * 14 an apostrophe in a search reached the API as an escaped one
 * 16 brand-exclusion promise, and header/JSON-LD that claimed Queryra answered
 * 17 post__not_in, which WP_Query drops once post__in is set
 * 18 WooCommerce's working pages winning searches they should not
 * 19 two surveys that never said what they were for
 */
require_once __DIR__ . '/bootstrap.php';

function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function post_type_exists($t) { return true; }
function get_object_taxonomies($t, $o = 'names') { return array(); }
function is_search() { return true; }

$GLOBALS['q_wc_pages'] = array();
function wc_get_page_id($slug) {
    return isset($GLOBALS['q_wc_pages'][$slug]) ? $GLOBALS['q_wc_pages'][$slug] : -1;
}

require_once __DIR__ . '/../includes/class-queryra-search.php';
require_once __DIR__ . '/../includes/class-queryra-sync.php';

class Paged_Query {
    public $vars = array();
    public function __construct($vars = array()) { $this->vars = $vars; }
    public function is_main_query() { return true; }
    public function is_search() { return true; }
    public function get($k) { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v) { $this->vars[$k] = $v; }
}

echo "--- point 17: post__not_in is honoured again ---\n";

$search = new Queryra_Search_Integration();

$q = new Paged_Query(array(
    'queryra_ai_used' => true,
    'post__in'        => array(11, 12, 13, 14),
    'post__not_in'    => array(12, 14),
));
$search->subtract_post_not_in($q);
check('the excluded IDs are taken out', $q->vars['post__in'], array(11, 13));

$q = new Paged_Query(array(
    'queryra_ai_used' => true,
    'post__in'        => array(11, 12),
    'post__not_in'    => array(11, 12),
));
$search->subtract_post_not_in($q);
check('excluding everything fails CLOSED, not open', $q->vars['post__in'], array(0));

$q = new Paged_Query(array(
    'queryra_ai_used' => true,
    'post__in'        => array(11, 12),
    'post__not_in'    => array(99),
));
$search->subtract_post_not_in($q);
check('an unrelated exclusion changes nothing', $q->vars['post__in'], array(11, 12));

$q = new Paged_Query(array('post__in' => array(11, 12), 'post__not_in' => array(11)));
$search->subtract_post_not_in($q);
check('a query Queryra did not answer is left alone', $q->vars['post__in'], array(11, 12));

$q = new Paged_Query(array('queryra_ai_used' => true, 'post__in' => array(11, 12)));
$search->subtract_post_not_in($q);
check('no exclusion list, no change', $q->vars['post__in'], array(11, 12));

$q = new Paged_Query(array(
    'queryra_ai_used' => true,
    'post__in'        => array(13, 11, 15, 12),
    'post__not_in'    => array(15),
));
$search->subtract_post_not_in($q);
check('ranking order survives the subtraction', $q->vars['post__in'], array(13, 11, 12));

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');
check('and it runs last, after other plugins have had their say',
    strpos($src, "add_action('pre_get_posts', array(\$this, 'subtract_post_not_in'), PHP_INT_MAX)") !== false, true);

echo "--- point 18: WooCommerce's working pages stay out ---\n";

$page = new WP_Post(); $page->ID = 50; $page->post_type = 'page';
$GLOBALS['q_wc_pages'] = array('cart' => 50, 'checkout' => 51, 'myaccount' => 52, 'terms' => 53, 'shop' => 54);

check('cart',      Queryra_Sync::is_indexable($page), false);
$page->ID = 51; check('checkout',  Queryra_Sync::is_indexable($page), false);
$page->ID = 52; check('my account', Queryra_Sync::is_indexable($page), false);
$page->ID = 53; check('terms',     Queryra_Sync::is_indexable($page), false);
$page->ID = 54; check('the shop page STAYS — a store may have written on it',
    Queryra_Sync::is_indexable($page), true);
$page->ID = 60; check('an ordinary page is untouched', Queryra_Sync::is_indexable($page), true);

$product = new WP_Post(); $product->ID = 50; $product->post_type = 'product';
check('a product sharing an ID with a page is not caught',
    Queryra_Sync::is_indexable($product), true);

$GLOBALS['q_wc_pages'] = array();
$page->ID = 50;
check('without WooCommerce configured, nothing is excluded',
    Queryra_Sync::is_indexable($page), true);

// The chokepoint alone is not enough: a counting query that still includes
// these pages reports a total the import will never reach, and a batch query
// spends slots on rows that are then dropped.
$GLOBALS['q_wc_pages'] = array('cart' => 50, 'checkout' => 51, 'myaccount' => 52, 'terms' => -1);
$args = queryra_call(null, 'indexable_query_args');
check('the query excludes them too', $args['post__not_in'], array(50, 51, 52));
check('a page WooCommerce has not set up is not excluded by id -1',
    in_array(-1, $args['post__not_in'], true), false);

$GLOBALS['q_wc_pages'] = array();
$args = queryra_call(null, 'indexable_query_args');
check('and without WooCommerce there is no exclusion list at all',
    isset($args['post__not_in']), false);

echo "--- point 14: the apostrophe ---\n";

check('the search term is unslashed before it goes anywhere',
    strpos($src, "\$search_term = wp_unslash(\$query->get('s'));") !== false, true);
check('and the old slashed read is gone',
    strpos($src, "\$search_term = \$query->get('s');"), false);

echo "--- point 16: nothing claims Queryra answered unless it did ---\n";

check('one predicate decides',
    preg_match_all('/self::ai_answered_this_query\(\)/', $src), 2);
check('it reads the mark override_search leaves',
    strpos($src, "\$wp_query->get('queryra_ai_used')") !== false, true);
check('the header moved off send_headers',
    strpos($src, "add_action('send_headers', array(\$this, 'output_search_header'))"), false);
check('onto template_redirect, which runs after the query',
    strpos($src, "add_action('template_redirect', array(\$this, 'output_search_header'))") !== false, true);

echo "--- point 16: the brand promise is gone from customers' pages ---\n";

$llms = file_get_contents(__DIR__ . '/../includes/class-queryra-llms.php');
// Only what is emitted counts — a comment may legitimately quote the line it
// replaced, and asserting on the whole file would catch that instead.
$emitted = implode("\n", array_filter(
    explode("\n", $llms),
    function ($line) { return strpos($line, '$out .=') !== false; }
));

check('not in the Service schema', strpos($src, 'and brand exclusions'), false);
check('not in what /llms.txt emits', strpos($emitted, 'brand exclusions'), false);
check('and the /llms-full.txt bullet no longer emits',
    strpos($emitted, 'excluded brands are filtered out'), false);
check('the emitted text was actually found, so this is not a vacuous check',
    strlen($emitted) > 500, true);

echo "--- points 13 and 19: what the panel says ---\n";

$admin  = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');
$wizard = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');
$survey = file_get_contents(__DIR__ . '/../includes/class-queryra-deactivation-survey.php');

check('no invitation to a club that is shut', strpos($admin, 'Join a Club'), false);
check('no commissions offer',                 strpos($admin, 'earn commissions'), false);
check('no Sandbox backlink request',          strpos($admin, 'a link to queryra.com from your site'), false);
check('no "unrelated to the Partner Program" aside',
    strpos($admin, 'unrelated to the Partner Program'), false);

check('the wizard survey says it configures nothing',
    strpos($wizard, 'Nothing here configures the plugin') !== false, true);
check('and that is translatable',
    preg_match("/esc_html_e\('Nothing here configures the plugin[^']*', 'queryra-ai-search'\)/", $wizard), 1);
check('the leaving survey says it changes nothing',
    strpos($survey, 'This does not affect the deactivation') !== false, true);
check('and the Guideline 7 disclosure is still there, separately',
    strpos($survey, 'queryra-deactivation-disclosure') !== false, true);

queryra_summary();
