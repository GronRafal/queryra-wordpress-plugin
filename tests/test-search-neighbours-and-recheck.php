<?php
/**
 * Four search fixes of 25 Dec 2026.
 *
 *   - an index last seen empty is asked about again, in the background, rarely,
 *   - an assistant's price limit reaches the ranking as words,
 *   - ACF: Better Search and Relevanssi stand aside for queries Queryra
 *     answered, and only for those,
 *   - nothing about an ordinary search changes.
 */
require_once __DIR__ . '/bootstrap-plugin.php';
require_once __DIR__ . '/../includes/class-queryra-ucp.php';

if (!function_exists('wc_get_price_decimals')) {
    function wc_get_price_decimals() { return $GLOBALS['q_decimals']; }
}
if (!class_exists('WP_Query')) {
    class WP_Query {
        public $query_vars = array();
        public function get($k, $d = '') { return isset($this->query_vars[$k]) ? $this->query_vars[$k] : $d; }
        public function set($k, $v) { $this->query_vars[$k] = $v; }
    }
}
$GLOBALS['q_decimals'] = 2;

echo "--- the price, in words ---\n";
$say = function ($q, $price) { return Queryra_UCP::phrase_with_price($q, array('query' => $q, 'filters' => array('price' => $price))); };
check('an upper limit',            $say('gift for mom', array('max' => 5000)), 'gift for mom price up to 50');
check('a range',                   $say('gift for mom', array('min' => 2000, 'max' => 4550)), 'gift for mom price between 20 and 45.5');
check('a lower limit alone',       $say('gift for mom', array('min' => 2000)), 'gift for mom price from 20');
check('no filter, no change',      Queryra_UCP::phrase_with_price('gift', array('query' => 'gift')), 'gift');
check('an age in the phrase is not the price', $say('clothes for women over 45', array('max' => 4500)), 'clothes for women over 45 price up to 45');
check('nonsense is ignored',       $say('gift', array('max' => 'cheap')), 'gift');
check('an array is ignored',       $say('gift', array('max' => array(1))), 'gift');
check('zero is ignored',           $say('gift', array('max' => 0)), 'gift');
$GLOBALS['q_decimals'] = 0;
check('a currency without decimals', $say('gift', array('max' => 5000)), 'gift price up to 5000');
$GLOBALS['q_decimals'] = 2;
$long = str_repeat('a', Queryra_UCP::MAX_QUERY_BYTES - 2);
check('never past the length limit', $say($long, array('max' => 5000)), $long);

echo "--- who stands aside, and when ---\n";
$src = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');
foreach (array('acfbs_search_is_available', 'relevanssi_search_ok', 'relevanssi_prevent_default_request') as $hook) {
    check("$hook is answered", strpos($src, "add_filter('$hook', array(\$this, 'stand_aside'), 99, 2)") !== false, true);
}

queryra_reset(array('queryra_api_key' => 'k', 'queryra_ai_search' => '1',
    'queryra_api_key_validation' => array('level' => 'success'), 'queryra_cached_stats' => array('synced_records' => 0)));
$GLOBALS['q_scheduled'] = array();
$search = Queryra_Search_Integration::instance();
if (!$search) { $search = new Queryra_Search_Integration(); }

$mine = new WP_Query(); $mine->set('queryra_ai_used', true); $theirs = new WP_Query();
check('for a query Queryra answered',  $search->stand_aside(true, $mine), false);
check('not for one it did not',        $search->stand_aside(true, $theirs), true);
check('their own no stays a no',       $search->stand_aside(false, $theirs), false);
check('and no query is no reason',     $search->stand_aside(true), true);

echo "--- an index last seen empty ---\n";
check('this visitor gets WordPress search', $search->ranked_ids('red shoes'), null);
check('and one check is scheduled',         $GLOBALS['q_scheduled'], array('queryra_recheck_index'));
$search->ranked_ids('blue shoes');
check('the next visitor adds none',         count($GLOBALS['q_scheduled']), 1);
$fn = substr($src, strpos($src, 'private static function schedule_recheck'), 700);
check('the wait is capped at half an hour', strpos($fn, 'min(1800, 300 * (2 ** min($tries, 3)))') !== false, true);
$re = substr($src, strpos($src, 'public function recheck_index'), 700);
check('an unreadable answer changes nothing',
    strpos($re, "!is_array(\$stats) || !isset(\$stats['synced_records'])") < strpos($re, 'update_option('), true);
check('it stops once the switch is off',    strpos($re, 'ai_search_is_live()') < strpos($re, 'get_stats('), true);

queryra_summary();
