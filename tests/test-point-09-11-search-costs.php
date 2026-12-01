<?php
/**
 * Points 9, 10 and 11 — three ways the search path cost money or lied.
 *
 *  9. Nothing was cached until the answer came back, so two requests inside
 *     one round-trip each paid for the same search. The second one now waits
 *     for the first one's answer — the two are usually a theme's search AJAX
 *     and the form submission behind it, and the request that renders the
 *     results page is often the second, so falling back there showed the
 *     visitor WordPress results while the answer was a second away.
 * 10. The failure counter only ever reset on a success, so it had no sense of
 *     time: four slow calls spread over four weeks reached the same fourth
 *     step as four in a row and switched AI search off site-wide for six hours.
 * 11. Nothing in the sync path touched the result cache, so after an import a
 *     visitor got the old list of IDs — for the configured duration, which on
 *     "Forever" is ten years.
 */
require_once __DIR__ . '/bootstrap.php';

function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function post_type_exists($type) { return true; }
function get_object_taxonomies($post_type, $output = 'names') { return array(); }

/**
 * The search path calls this on a first successful search. Stubbed rather than
 * loaded, so a telemetry change cannot make these tests fail for the wrong
 * reason. (Note for the release report: line 491 of class-queryra-search.php
 * calls it without the class_exists guard line 432 uses. Harmless in
 * production, where the class is always required — but inconsistent.)
 */
class Queryra_Analytics {
    public static $events = array();
    public static function track($event, $data = array()) { self::$events[] = $event; }
    public static function report_error($data = array()) {}
}

require_once __DIR__ . '/../includes/class-queryra-search.php';

/** The little of WP_Query that override_search() touches. */
class Fake_Query {
    public $vars = array();
    private $main, $search;
    public function __construct($term, $main = true, $search = true, $paged = 1) {
        $this->vars['s'] = $term;
        $this->vars['paged'] = $paged;
        $this->main = $main;
        $this->search = $search;
    }
    public function is_main_query() { return $this->main; }
    public function is_search()     { return $this->search; }
    public function get($k)         { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v)     { $this->vars[$k] = $v; }
}

class Search_Fake_API {
    public $searches = 0;
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        return array('results' => array(array('id' => 'wp-11', 'score' => 0.9)));
    }
}

/** Answers with a different ranking each time, as a live engine may. */
class Shifting_Fake_API {
    public $searches = 0;
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        $sets = array(
            array(11, 12, 13, 14),
            array(13, 11, 15, 12),   // reordered, one new, one gone
        );
        $ids = $sets[($this->searches - 1) % 2];
        $rows = array();
        foreach ($ids as $i => $id) {
            $rows[] = array('id' => 'wp-' . $id, 'score' => 1 - ($i / 10));
        }
        return array('results' => $rows);
    }
}

function search_with_shifting_api() {
    $search = new Queryra_Search_Integration();
    $prop = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $fake = new Shifting_Fake_API();
    $prop->setValue($search, $fake);
    return array($search, $fake);
}

function front_end_scene($extra = array()) {
    queryra_reset(array_merge(array(
        'queryra_api_key'        => 'sk_live_x',
        'queryra_ai_search'      => '1',
        'queryra_cache_duration' => 3600,
        'queryra_cache_version'  => 1,
        'queryra_post_types'     => array('post'),
    ), $extra));
    $GLOBALS['q_is_admin'] = false;
}

function search_with_api() {
    $search = new Queryra_Search_Integration();
    $prop = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $fake = new Search_Fake_API();
    $prop->setValue($search, $fake);
    return array($search, $fake);
}

echo "--- point 9: one paid call, and the waiter still gets results ---\n";

front_end_scene();
list($search, $api) = search_with_api();

$key      = Queryra_Search_Integration::search_cache_key(array('winter boots'));
$inflight = $key . '_inflight';

// The case Rafał asked for: another request is mid-call, and by the time this
// one looks, the answer has landed. It must serve those results, not fall back.
set_transient($inflight, 1, Queryra_Search_Integration::INFLIGHT_SECONDS);
set_transient($key, array(11, 12), 3600);
$waiter = new Fake_Query('winter boots');
$search->override_search($waiter);
check('the waiting request makes no API call', $api->searches, 0);
check('and is served the other request\'s results',
    $waiter->vars['post__in'], array(11, 12));

// Nobody holding it: the call goes out, and the marker must not survive it.
front_end_scene();
list($search, $api) = search_with_api();
$served = new Fake_Query('winter boots');
$search->override_search($served);
check('an unheld term does call the API', $api->searches, 1);
check('and that query WAS taken over', $served->vars['post__in'], array(11));
check('and the marker is released afterwards', get_transient($inflight), false);

// A third request after the first finished reads the cache, not the API.
$cached = new Fake_Query('winter boots');
$search->override_search($cached);
check('the next request is served from cache', $api->searches, 1);
check('and still gets the results', $cached->vars['post__in'], array(11));

echo "--- point 9: the four ways the wait ends ---\n";

$wait = new ReflectionMethod('Queryra_Search_Integration', 'wait_for_inflight_result');
$wait->setAccessible(true);
$instance = new Queryra_Search_Integration();

front_end_scene();
set_transient($inflight, 1, 15);
set_transient($key, array(7, 8), 3600);
$t0 = microtime(true);
check('an answer is returned', $wait->invoke($instance, $key), array(7, 8));
check('and it did not sit out the window',
    (microtime(true) - $t0) < 1.0, true);

front_end_scene();
set_transient($inflight, 1, 15);
set_transient($key, array(), 300);
check('the other request\'s "nothing matched" ends the wait', $wait->invoke($instance, $key), null);

front_end_scene();
set_transient($inflight, 1, 15);
set_transient('queryra_api_down', 1, 60);
$t0 = microtime(true);
check('a backed-off API ends the wait', $wait->invoke($instance, $key), null);
check('immediately, not after three seconds',
    (microtime(true) - $t0) < 1.0, true);

front_end_scene();
// Marker present, nothing ever arrives: the full window, then fall back.
set_transient($inflight, 1, 15);
$t0 = microtime(true);
check('no answer at all gives up', $wait->invoke($instance, $key), null);
$elapsed_ms = (microtime(true) - $t0) * 1000;
check('after about the configured window',
    $elapsed_ms >= Queryra_Search_Integration::INFLIGHT_WAIT_MS * 0.8
        && $elapsed_ms < Queryra_Search_Integration::INFLIGHT_WAIT_MS * 2, true);

echo "--- point 9: the waiter must forget what it already missed ---\n";

// Found on a live install, not here: the wait never saw the other request's
// answer, ran its full three seconds every time and fell back anyway — worse
// than not waiting. WordPress had recorded the key as absent on the first poll
// and kept answering from that memory.

front_end_scene();
set_transient($inflight, 1, 15);
queryra_mark_missed($key);          // this request already missed it once
set_transient($key, array(31, 32), 3600);   // another process answers

$GLOBALS['q_cache_deletes'] = array();
$waited = $wait->invoke($instance, $key);

check('the answer is found despite the earlier miss', $waited, array(31, 32));
check('because the poll clears the option cache first',
    in_array('options:_transient_' . $key, $GLOBALS['q_cache_deletes'], true), true);
// The notoptions list is no longer DROPPED — only this key's own names are
// taken out of it. With a persistent object cache that list belongs to the
// whole site, and dropping it twice per poll made every other request
// re-query MySQL for the options it looks up and does not find.
check('this key is no longer remembered as missing',
    isset($GLOBALS['q_notoptions']['_transient_' . $key]), false);
check('and the shared list itself was not dropped',
    in_array('options:notoptions', $GLOBALS['q_cache_deletes'], true), false);
check('and the transient group, for hosts with an object cache',
    in_array('transient:' . $key, $GLOBALS['q_cache_deletes'], true), true);
check('the in-flight marker is refreshed as well, so its disappearance is seen',
    in_array('options:_transient_' . $inflight, $GLOBALS['q_cache_deletes'], true), true);

echo "--- point 9: the marker is reachable by Clear cache ---\n";

check('it keeps the queryra_search_ prefix', strpos($inflight, 'queryra_search_'), 0);
check('and it is per term, not global',
    $inflight === Queryra_Search_Integration::search_cache_key(array('other term')) . '_inflight', false);
check('the stand-in window outlives the search timeout',
    Queryra_Search_Integration::INFLIGHT_SECONDS > 8, true);
check('the wait is shorter than the marker it watches',
    Queryra_Search_Integration::INFLIGHT_WAIT_MS / 1000 < Queryra_Search_Integration::INFLIGHT_SECONDS, true);

echo "--- point 31: every page of one search comes from one ranking ---\n";

// WordPress paginates the list of IDs it is handed, so page two must be a slice
// of the SAME list. With caching off each page asked the API again, and a
// ranking that came back even slightly different gave the visitor repeats,
// gaps, or a 404 past the end.

front_end_scene(array('queryra_cache_duration' => 0));   // caching OFF
list($search, $api) = search_with_shifting_api();

$p1 = new Fake_Query('paging test', true, true, 1);
$search->override_search($p1);
check('page one asks the API', $api->searches, 1);
check('and gets the first ranking', $p1->vars['post__in'], array(11, 12, 13, 14));

$p2 = new Fake_Query('paging test', true, true, 2);
$search->override_search($p2);
check('page two does NOT ask again', $api->searches, 1);
check('and is the same ranking, so no repeats or gaps',
    $p2->vars['post__in'], array(11, 12, 13, 14));

$p3 = new Fake_Query('paging test', true, true, 3);
$search->override_search($p3);
check('nor does page three', $api->searches, 1);

echo "--- point 31: caching off still means a fresh search on page one ---\n";

$again = new Fake_Query('paging test', true, true, 1);
$search->override_search($again);
check('a new search does go back to the API', $api->searches, 2);
check('and may legitimately differ', $again->vars['post__in'], array(13, 11, 15, 12));

$after = new Fake_Query('paging test', true, true, 2);
$search->override_search($after);
check('its page two follows THAT ranking', $after->vars['post__in'], array(13, 11, 15, 12));
check('without another call', $api->searches, 2);

echo "--- point 31: the set is kept only briefly when caching is off ---\n";

front_end_scene(array('queryra_cache_duration' => 0));
list($search, $api) = search_with_shifting_api();
$search->override_search(new Fake_Query('ttl check', true, true, 1));
$k = Queryra_Search_Integration::search_cache_key(array('ttl check'));
check('stored for the pagination window, not forever',
    $GLOBALS['q_transient_ttls'][$k], Queryra_Search_Integration::PAGINATION_TTL);
check('which is ten minutes', Queryra_Search_Integration::PAGINATION_TTL, 600);

echo "--- point 31: with caching ON nothing changes ---\n";

front_end_scene(array('queryra_cache_duration' => 3600));
list($search, $api) = search_with_shifting_api();
$search->override_search(new Fake_Query('cached paging', true, true, 1));
$search->override_search(new Fake_Query('cached paging', true, true, 2));
$search->override_search(new Fake_Query('cached paging', true, true, 1));
check('one call for every page and repeat', $api->searches, 1);
$k2 = Queryra_Search_Integration::search_cache_key(array('cached paging'));
check('and the configured duration is used',
    $GLOBALS['q_transient_ttls'][$k2], 3600);

echo "--- point 10: a failure counter that forgets ---\n";

$count = function () {
    return queryra_call(null, 'next_failure_count');
};
$ref = new ReflectionMethod('Queryra_Search_Integration', 'next_failure_count');
$ref->setAccessible(true);
$next = function () use ($ref) { return $ref->invoke(null); };

queryra_reset();
check('no history at all counts as the first', $next(), 1);

queryra_reset(array(
    'queryra_api_failures'    => 3,
    'queryra_api_failures_at' => time() - 60,
));
check('a recent failure escalates', $next(), 4);

queryra_reset(array(
    'queryra_api_failures'    => 3,
    'queryra_api_failures_at' => time() - (Queryra_Search_Integration::FAILURE_MEMORY + 60),
));
check('a stale one starts over', $next(), 1);

queryra_reset(array(
    'queryra_api_failures'    => 3,
    'queryra_api_failures_at' => time() - (Queryra_Search_Integration::FAILURE_MEMORY - 60),
));
check('just inside the window still escalates', $next(), 4);

queryra_reset(array('queryra_api_failures' => 3));
check('a count with no timestamp (upgraded install) escalates', $next(), 4);

echo "--- point 10: the scenario from the report ---\n";

// Four slow calls, four weeks apart, used to reach the six-hour step.
$failures = 0;
for ($week = 0; $week < 4; $week++) {
    queryra_reset(array(
        'queryra_api_failures'    => $failures,
        'queryra_api_failures_at' => time() - (7 * DAY_IN_SECONDS),
    ));
    $failures = $next();
}
check('four failures a week apart never escalate', $failures, 1);

$backoff = new ReflectionMethod('Queryra_Search_Integration', 'api_backoff_seconds');
$backoff->setAccessible(true);
$instance = new Queryra_Search_Integration();
check('so the window stays at one minute, not six hours',
    $backoff->invoke($instance, $failures), MINUTE_IN_SECONDS);
check('while four in a row still reach six hours',
    $backoff->invoke($instance, 4), 6 * HOUR_IN_SECONDS);

echo "--- point 11: sync invalidates the result cache ---\n";

require_once __DIR__ . '/../includes/class-queryra-sync.php';

$invalidate = new ReflectionMethod('Queryra_Sync', 'invalidate_search_cache');
$invalidate->setAccessible(true);

queryra_reset(array('queryra_cache_version' => 1));
$before = Queryra_Search_Integration::search_cache_key(array('boots'));
$invalidate->invoke(null);
check('the version moves on', (int) get_option('queryra_cache_version'), 2);
check('so every previous key is orphaned',
    Queryra_Search_Integration::search_cache_key(array('boots')) === $before, false);

queryra_reset();
$invalidate->invoke(null);
check('it works from the default when unset', (int) get_option('queryra_cache_version'), 2);

echo "--- point 11: throttled, so an editing shop keeps its cache ---\n";

queryra_reset(array('queryra_cache_version' => 1));
$invalidate->invoke(null);
check('the first clearing happens', (int) get_option('queryra_cache_version'), 2);
check('and is stamped', (int) get_option('queryra_cache_invalidated_at') > 0, true);

$invalidate->invoke(null);
$invalidate->invoke(null);
$invalidate->invoke(null);
check('three more inside the window change nothing',
    (int) get_option('queryra_cache_version'), 2);

$GLOBALS['q_options']['queryra_cache_invalidated_at'] =
    time() - (Queryra_Sync::CACHE_INVALIDATION_WINDOW + 1);
$invalidate->invoke(null);
check('once the window closes it clears again',
    (int) get_option('queryra_cache_version'), 3);

$GLOBALS['q_options']['queryra_cache_invalidated_at'] =
    time() - (Queryra_Sync::CACHE_INVALIDATION_WINDOW - 1);
$invalidate->invoke(null);
check('just inside the window is still throttled',
    (int) get_option('queryra_cache_version'), 3);

echo "--- point 11: a batch import clears once, not once per batch ---\n";

queryra_reset(array('queryra_cache_version' => 1));
for ($batch = 0; $batch < 20; $batch++) {
    $invalidate->invoke(null);
}
check('twenty batches, one clearing', (int) get_option('queryra_cache_version'), 2);

check('the window is ten minutes', Queryra_Sync::CACHE_INVALIDATION_WINDOW, 600);

echo "--- point 1: a privacy removal does not wait for the window ---\n";

// The throttle trades freshness for cost. That is a fair trade for a changed
// price and not a fair trade for a page the owner has just made non-public:
// a cached result naming it would keep it in search for up to ten more
// minutes. So these two paths skip it.

queryra_reset(array('queryra_cache_version' => 1));
$invalidate->invoke(null);                     // ordinary change, starts the window
check('an ordinary change clears once', (int) get_option('queryra_cache_version'), 2);

$invalidate->invoke(null, false);
check('and the next ordinary one is throttled', (int) get_option('queryra_cache_version'), 2);

$invalidate->invoke(null, true);
check('but a privacy removal clears anyway', (int) get_option('queryra_cache_version'), 3);

$invalidate->invoke(null, true);
$invalidate->invoke(null, true);
check('and again, as often as it has to', (int) get_option('queryra_cache_version'), 5);

check('an immediate clearing still stamps the window',
    (int) get_option('queryra_cache_invalidated_at') > 0, true);

echo "--- point 1: which call sites are immediate ---\n";

$src_sync = file_get_contents(__DIR__ . '/../includes/class-queryra-sync.php');

check('a post given a password or hidden clears at once',
    strpos($src_sync, "self::invalidate_search_cache(\$context === 'excluded')") !== false, true);
check('the one-off cleanup clears at once',
    preg_match('/cleanup_removed., 0\) > 0\) \{\s*\n\s*self::invalidate_search_cache\(true\)/', $src_sync), 1);
check('an ordinary send is still throttled',
    preg_match('/invalidate_search_cache\(\);\s*\n\s*return array\(\s*\n\s*.success. => true/', $src_sync), 1);
check('the parameter defaults to throttled, so a new caller is safe by default',
    strpos($src_sync, 'invalidate_search_cache($immediate = false)') !== false, true);

echo "--- point 11: the call sites ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-sync.php');
check('a successful send invalidates',
    preg_match('/invalidate_search_cache\(\);\s*\n\s*return array\(\s*\n\s*.success. => true/', $src), 1);
check('a removed record invalidates',
    strpos($src, "// Removed from the index, so cached results must stop naming it.") !== false, true);
check('the one-off cleanup invalidates when it removed anything',
    preg_match('/cleanup_removed., 0\) > 0\) \{\s*\n\s*self::invalidate_search_cache/', $src), 1);
check('called from three places, whatever each one passes',
    preg_match_all('/self::invalidate_search_cache\(/', $src), 3);
check('and declared exactly once',
    preg_match_all('/function invalidate_search_cache\(/', $src), 1);

echo "--- point 11: no autoload argument, matching the admin's own call ---\n";

check('the option keeps the autoload it was created with',
    preg_match("/update_option\('queryra_cache_version', \\\$version \+ 1\);/", $src), 1);

queryra_summary();
