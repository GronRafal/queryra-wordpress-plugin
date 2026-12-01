<?php
/**
 * Point 8 — the B2BKing path had no cache at all.
 *
 * The main search path has kept results in a transient since 1.1. This one
 * never did, so every submission of the bulk order form was a paid search even
 * when it repeated the one before it.
 *
 * The part that matters more than the saving: what is cached is the ranking as
 * the API returned it, BEFORE the per-buyer visibility filter. Caching the
 * filtered output would serve one B2B group's products to another, which is
 * worse than the cost it would save. The last block below is that test.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-search.php';
require_once __DIR__ . '/../includes/integrations/class-queryra-b2bking.php';

class B2B_Fake_API {
    public $searches = 0;
    public $results;
    public function __construct($ids = array(11, 12, 13)) {
        $this->results = array();
        foreach ($ids as $i => $id) {
            $this->results[] = array('id' => 'wp-' . $id, 'score' => 1 - ($i / 10));
        }
    }
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        return array('results' => $this->results);
    }
}

function b2b_with_api($ids = array(11, 12, 13)) {
    $integration = new Queryra_B2BKing();
    $prop = new ReflectionProperty('Queryra_B2BKing', 'api');
    $prop->setAccessible(true);
    $fake = new B2B_Fake_API($ids);
    $prop->setValue($integration, $fake);
    return array($integration, $fake);
}

/** Restricted visibility mode, with an explicit allow-list for user 1. */
function b2b_scene($visible, $term = 'steel bolts', $extra = array()) {
    queryra_reset(array_merge(array(
        'queryra_api_key'        => 'sk_live_x',
        'queryra_ai_search'      => '1',
        'queryra_cache_duration' => 3600,
        'queryra_cache_version'  => 1,
        'b2bking_all_products_visible_all_users_setting' => 0,
    ), $extra));
    $_POST['searchValue'] = $term;
    set_transient('b2bking_user_1_ajax_visibility', $visible);
}

echo "--- the cache spares the repeat ---\n";

b2b_scene(array(11, 12, 13));
list($b2b, $api) = b2b_with_api();

$first = $b2b->semantic_search(array(1, 2, 3));
check('the first form submission reaches the API', $api->searches, 1);
check('and returns the Queryra ranking', $first, array(11, 12, 13));

$second = $b2b->semantic_search(array(1, 2, 3));
check('the same term again does not', $api->searches, 1);
check('and gives the same answer', $second, array(11, 12, 13));

$_POST['searchValue'] = 'brass fittings';
$b2b->semantic_search(array(1, 2, 3));
check('a different term is its own call', $api->searches, 2);

echo "--- stored under the shared key format ---\n";

b2b_scene(array(11, 12, 13));
list($b2b, $api) = b2b_with_api();
$b2b->semantic_search(array(1, 2, 3));

$expected = Queryra_Search_Integration::search_cache_key(
    array('b2bking', 'steel bolts', Queryra_B2BKing::SEARCH_LIMIT)
);
check('the entry exists where Clear-cache looks',
    array_key_exists($expected, $GLOBALS['q_transients']), true);
check('its own key, not the search page\'s',
    $expected === Queryra_Search_Integration::search_cache_key(array('steel bolts')), false);

echo "--- WHAT is cached: the ranking, before visibility ---\n";

check('the cached value is the unfiltered ranking',
    $GLOBALS['q_transients'][$expected], array(11, 12, 13));

echo "--- so a second buyer cannot be served the first one's products ---\n";

// Same term, cache warm, but this buyer may only see product 12.
set_transient('b2bking_user_1_ajax_visibility', array(12));
$for_second_buyer = $b2b->semantic_search(array(1, 2, 3));

check('no API call: the ranking came from cache', $api->searches, 1);
check('but visibility was re-applied, not cached', $for_second_buyer, array(12));
check('and the cached ranking is still the full one',
    $GLOBALS['q_transients'][$expected], array(11, 12, 13));

// And a buyer allowed nothing gets nothing, from the same cached ranking.
set_transient('b2bking_user_1_ajax_visibility', array(999));
check('a buyer allowed none of them sees none',
    $b2b->semantic_search(array(1, 2, 3)), array());
check('still no further API call', $api->searches, 1);

echo "--- the kill switches still come first ---\n";

b2b_scene(array(11), 'bolts', array('queryra_ai_search' => '0'));
list($b2b, $api) = b2b_with_api();
check('AI off: B2BKing native list, untouched',
    $b2b->semantic_search(array(7, 8)), array(7, 8));
check('and no API call', $api->searches, 0);

b2b_scene(array(11), 'bolts', array('queryra_api_key' => ''));
list($b2b, $api) = b2b_with_api();
check('no key: native list', $b2b->semantic_search(array(7, 8)), array(7, 8));

b2b_scene(array(11), '');
list($b2b, $api) = b2b_with_api();
check('empty term: native list', $b2b->semantic_search(array(7, 8)), array(7, 8));
check('and no API call', $api->searches, 0);

echo "--- caching disabled in settings is honoured ---\n";

b2b_scene(array(11, 12, 13), 'steel bolts', array('queryra_cache_duration' => 0));
list($b2b, $api) = b2b_with_api();
$b2b->semantic_search(array(1, 2, 3));
$b2b->semantic_search(array(1, 2, 3));
check('both submissions reach the API', $api->searches, 2);

echo "--- all-visible mode skips the filter, as before ---\n";

b2b_scene(array(), 'steel bolts', array('b2bking_all_products_visible_all_users_setting' => 1));
list($b2b, $api) = b2b_with_api();
check('no group restriction means the full ranking',
    $b2b->semantic_search(array(1, 2, 3)), array(11, 12, 13));

queryra_summary();
