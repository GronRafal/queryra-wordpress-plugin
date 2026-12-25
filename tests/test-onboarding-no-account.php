<?php
/**
 * What an owner sees before connecting an account, and how the issue log reads.
 *
 * Locks in the promises around those screens:
 *   - live search is offered only where it can run, and only a click turns it on,
 *   - an update switches nothing on,
 *   - no screen here sends anything to Queryra,
 *   - an owner with a key keeps every tab in the old order,
 *   - the dashboard card, once dismissed, stays away,
 *   - each kind of logged problem gets its own true sentence.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

if (!function_exists('wp_count_posts')) {
    function wp_count_posts($type = 'post') { return (object) array('publish' => $GLOBALS['q_products']); }
}
$GLOBALS['q_products'] = 3;

$root = __DIR__ . '/../';
$src  = file_get_contents($root . 'includes/class-queryra-onboarding.php');
$code = preg_replace(array('/\/\*.*?\*\//s', '/^\s*\/\/.*$/m'), '', $src);
$js   = file_get_contents($root . 'js/onboarding.js');

echo "--- who is asked to create an account ---\n";
queryra_reset(array());
check('no key yet',            Queryra_Onboarding::needs_account(), true);
queryra_reset(array('queryra_api_key' => '  '));
check('a blank key',           Queryra_Onboarding::needs_account(), true);
queryra_reset(array('queryra_api_key' => 'sk_live_x', 'queryra_api_key_validation' => array('level' => 'error')));
check('never an owner whose key stopped working', Queryra_Onboarding::needs_account(), false);

echo "--- tabs ---\n";
queryra_reset(array());
foreach (array('records', 'sync', 'search-history', 'cache') as $tab) {
    check("without a key $tab opens Settings", Queryra_Onboarding::visible_tab($tab), 'settings');
}
check('live search stays reachable', Queryra_Onboarding::visible_tab('live-search'), 'live-search');
queryra_reset(array('queryra_api_key' => 'sk_live_x'));
check('with a key nothing is redirected', Queryra_Onboarding::visible_tab('records'), 'records');

echo "--- nothing leaves the site, nothing switches itself on ---\n";
check('no telemetry in the cards',      strpos($code, 'Queryra_Analytics'), false);
check('no API client either',           strpos($code, 'Queryra_API'), false);
check('no remote request from PHP',     (bool) preg_match('/wp_(safe_)?remote_/', $code), false);
check('the script calls two addresses', preg_match_all('/fetch\((\w+\.\w+)/', $js, $m) ? $m[1] : array(), array('cfg.shopUrl', 'cfg.ajaxUrl'));
check('one place writes the switch',    substr_count($code, 'update_option('), 1);
$ajax = substr($code, strpos($code, 'function ajax_set_live_search'));
$ajax = substr($ajax, 0, strpos($ajax, 'function render_live_search_card'));
check('behind a nonce',      strpos($ajax, "check_ajax_referer('queryra_wizard', 'nonce')") < strpos($ajax, 'update_option('), true);
check('and a capability',    strpos($ajax, "current_user_can('manage_options')") < strpos($ajax, 'update_option('), true);
$main = file_get_contents($root . 'queryra-ai-search.php');
check('activation does not turn it on', strpos($main, "'queryra_live_search'"), false);

echo "--- the account card ---\n";
ob_start(); Queryra_Onboarding::render_account_card('x'); $card = ob_get_clean();
check('leads to signup',        strpos($card, 'https://queryra.com/signup') !== false, true);
check('says free',              strpos($card, 'Free forever. No credit card.') !== false, true);
check('names no price',         (bool) preg_match('/[$€£]\s?\d/u', $card), false);

echo "--- the dashboard card ---\n";
$widget = new Queryra_Dashboard_Widget();
queryra_reset(array());
ob_start(); $widget->render_no_account(); $off = ob_get_clean();
check('says it is not working yet', strpos($off, 'installed but not working yet') !== false, true);
check('offers to finish setup',     strpos($off, 'page=queryra-setup-wizard') !== false, true);
check('one click to signup',        strpos($off, 'href="https://queryra.com/signup"') !== false, true);
check('without a tracking tag',     strpos($off, 'utm_'), false);
check('and a way to put it away',   strpos($off, 'queryra_widget_dismiss=no_account') !== false, true);

echo "--- one sentence per kind of problem ---\n";
$say = function ($c, $m = '') { return Queryra_Admin::issue_sentence(array('category' => $c, 'message' => $m)); };
check('a timeout says so',             strpos($say('search', 'cURL error 28: Operation timed out'), 'answer in time') !== false, true);
check('another failure does not claim a timeout', strpos($say('search', 'HTTP 500'), 'answer in time'), false);
check('a sync problem is not about searches',     strpos($say('sync', 'cURL error 28: timed out'), 'WordPress search'), false);
$all = array_map($say, array('search', 'sync', 'key_validation', 'integration', 'abilities'));
check('five kinds, five sentences',    count(array_unique($all)), 5);

echo "--- which problem goes where ---\n";
$now = 1766660000; $day = 86400;
$log = array(
    array('category' => 'search',         'time' => $now - $day),
    array('category' => 'key_validation', 'time' => $now - 2 * $day),
    array('category' => 'sync',           'time' => $now - 40 * $day),
    'not an entry',
);
$cats = function ($where, $ok) use ($log, $now) {
    return array_column(Queryra_Admin::issues_for($log, $where, $ok, $now), 'category');
};
check('a failing key stands on top',      $cats('top', false), array('key_validation'));
check('a key that works again does not',  $cats('top', true), array());
check('the rest of this week below',      $cats('recent', false), array('search'));
check('Support keeps everything',         $cats('all', true), array('search', 'key_validation', 'sync'));
check('an empty log is quiet',            Queryra_Admin::issues_for(false, 'all', true, $now), array());

echo "--- the example fits the site ---\n";
$card = function () { ob_start(); Queryra_Onboarding::render_account_card('x'); return ob_get_clean(); };
check('no shop in this run yet',       class_exists('WooCommerce'), false);
$blog = $card();
check('without a shop: a post',        strpos($blog, 'my tap keeps dripping') !== false, true);
check('and no products',               strpos($blog, 'lip balms'), false);
if (true) { class WooCommerce {} }
$shop = $card();
check('with a shop: a product',        strpos($shop, 'something for dry lips') !== false, true);
check('and not the post',              strpos($shop, 'my tap keeps dripping'), false);

queryra_summary();
