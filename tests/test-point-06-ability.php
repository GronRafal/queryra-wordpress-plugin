<?php
/**
 * Point 6 — the Abilities ability: a gate, and a cache.
 *
 * 1.5.6 is what makes this urgent rather than theoretical. The ability never
 * registered on any released version, because its category slug carried a
 * slash core refuses — so this route has been inert. 1.5.6 fixes the slug,
 * which means it switches on: an endpoint that spent the owner's quota on
 * every call, from any caller, with nothing cached and nothing to stop a
 * script.
 */
require_once __DIR__ . '/bootstrap.php';

function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
// wp_strip_all_tags() comes from wp-stubs.php — one definition for every file.
function get_the_title($post) { return 'Title of ' . $post->ID; }
function get_permalink($post) { return 'http://example.test/?p=' . $post->ID; }
function get_the_excerpt($post) { return 'Excerpt of ' . $post->ID; }

$GLOBALS['q_posts'] = array();
function get_post($id = null) {
    return isset($GLOBALS['q_posts'][$id]) ? $GLOBALS['q_posts'][$id] : null;
}

require_once __DIR__ . '/../includes/class-queryra-search.php';
require_once __DIR__ . '/../includes/class-queryra-abilities.php';

/** Counts searches so a test can see whether a paid call was avoided. */
class Ability_Fake_API {
    public $searches = 0;
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        return array('results' => array(
            array('id' => 'wp-11', 'score' => 0.9),
            array('id' => 'wp-12', 'score' => 0.8),
        ));
    }
}

function ability_with_api() {
    $ability = new Queryra_Abilities();
    $prop = new ReflectionProperty('Queryra_Abilities', 'api');
    $prop->setAccessible(true);
    $fake = new Ability_Fake_API();
    $prop->setValue($ability, $fake);
    return array($ability, $fake);
}

function configured($extra = array()) {
    queryra_reset(array_merge(array(
        'queryra_api_key'        => 'sk_live_x',
        'queryra_ai_search'      => '1',
        'queryra_cache_duration' => 3600,
        'queryra_cache_version'  => 1,
    ), $extra));
    $p1 = new WP_Post(); $p1->ID = 11;
    $p2 = new WP_Post(); $p2->ID = 12;
    $GLOBALS['q_posts'] = array(11 => $p1, 12 => $p2);
}

echo "--- the permission gate ---\n";

configured();
list($ability, $api) = ability_with_api();
check('configured, enabled, authenticated reader', $ability->check_permission(), true);

configured(array('queryra_api_key' => ''));
list($ability, $api) = ability_with_api();
$r = $ability->check_permission();
check('no API key is refused', is_wp_error($r), true);

configured(array('queryra_ai_search' => '0'));
list($ability, $api) = ability_with_api();
check('AI search off is refused', is_wp_error($ability->check_permission()), true);

configured();
$GLOBALS['q_can_manage'] = false;   // current_user_can() returns false
list($ability, $api) = ability_with_api();
$r = $ability->check_permission();
check('an anonymous caller is refused', is_wp_error($r), true);
check('and refused for the right reason', $r->get_error_code(), 'queryra_forbidden');

echo "--- the cache: a repeat must not be paid for twice ---\n";

configured();
list($ability, $api) = ability_with_api();

$first = $ability->execute(array('query' => 'waterproof boots', 'limit' => 10));
check('the first call reaches the API', $api->searches, 1);
check('and returns results', count($first['results']), 2);

$second = $ability->execute(array('query' => 'waterproof boots', 'limit' => 10));
check('the second call does not', $api->searches, 1);
check('and returns the same thing', $second, $first);

$ability->execute(array('query' => 'something else', 'limit' => 10));
check('a different query is its own call', $api->searches, 2);

$ability->execute(array('query' => 'waterproof boots', 'limit' => 25));
check('a different limit too', $api->searches, 3);

echo "--- the entry is one Clear-cache can reach ---\n";

configured();
list($ability, $api) = ability_with_api();
$ability->execute(array('query' => 'boots', 'limit' => 10));

$expected = Queryra_Search_Integration::search_cache_key(array('ability', 'boots', 10));
check('stored under the shared key format',
    array_key_exists($expected, $GLOBALS['q_transients']), true);
check('which carries the queryra_search_ prefix the cleanup SQL matches',
    strpos($expected, 'queryra_search_'), 0);

echo "--- bumping the cache version orphans it ---\n";

$GLOBALS['q_options']['queryra_cache_version'] = 2;
$ability->execute(array('query' => 'boots', 'limit' => 10));
check('so the next call pays again', $api->searches, 2);

echo "--- an empty answer is remembered too ---\n";

configured();
list($ability, $api) = ability_with_api();
$prop = new ReflectionProperty('Queryra_Abilities', 'api');
$prop->setAccessible(true);
$empty_api = new class { public $searches = 0;
    public function search($q, $l = 20, $f = array()) { $this->searches++; return array('results' => array()); } };
$prop->setValue($ability, $empty_api);

$ability->execute(array('query' => 'nothing matches this', 'limit' => 10));
$ability->execute(array('query' => 'nothing matches this', 'limit' => 10));
check('a miss is not re-asked immediately', $empty_api->searches, 1);
check('and it is held briefly, not for the full duration',
    $GLOBALS['q_transient_ttls'][Queryra_Search_Integration::search_cache_key(array('ability', 'nothing matches this', 10))],
    5 * MINUTE_IN_SECONDS);

echo "--- cache disabled in settings is honoured ---\n";

configured(array('queryra_cache_duration' => 0));
list($ability, $api) = ability_with_api();
$ability->execute(array('query' => 'boots', 'limit' => 10));
$ability->execute(array('query' => 'boots', 'limit' => 10));
check('both calls reach the API when caching is off', $api->searches, 2);
check('and nothing was stored', $GLOBALS['q_transients'], array());

queryra_summary();
