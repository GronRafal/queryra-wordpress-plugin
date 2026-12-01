<?php
/**
 * Point 7 — filter_* parameters: an allowlist and a ceiling.
 *
 * get_request_filters() forwarded every $_GET key beginning with filter_. Each
 * distinct combination is its own cache key and therefore its own paid search,
 * so an invented parameter was a free way to multiply somebody's bill: no
 * allowlist, no limit on how many, nothing.
 *
 * The allowlist is derived from what the site actually indexes rather than
 * kept by hand, so it follows the site and matches what the Search filters
 * card in the admin documents. The API still owns the vocabulary; this only
 * declines to forward dimensions that were never sent to it.
 */
require_once __DIR__ . '/bootstrap.php';

function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
function post_type_exists($type) { return in_array($type, array('post', 'page', 'product'), true); }

$GLOBALS['q_object_taxonomies'] = array();
function get_object_taxonomies($post_type, $output = 'names') {
    return isset($GLOBALS['q_object_taxonomies'][$post_type])
        ? $GLOBALS['q_object_taxonomies'][$post_type]
        : array();
}

require_once __DIR__ . '/../includes/class-queryra-search.php';

function tax_object($public = true) {
    $o = new stdClass();
    $o->public = $public;
    $o->labels = new stdClass();
    $o->labels->name = 'Whatever';
    return $o;
}

function filters_from($query, $options = array(), $taxonomies = array()) {
    queryra_reset(array_merge(array('queryra_post_types' => array('post', 'product')), $options));
    $GLOBALS['q_object_taxonomies'] = $taxonomies;
    $_GET = $query;
    $search = new Queryra_Search_Integration();
    return queryra_call($search, 'get_request_filters');
}

echo "--- the allowlist follows the site ---\n";

queryra_reset(array('queryra_post_types' => array('post')));
$GLOBALS['q_object_taxonomies'] = array();
$allowed = Queryra_Search_Integration::allowed_filter_dimensions();

check('built-in dimensions are always allowed', $allowed,
    array('type', 'category', 'tag', 'brand'));

queryra_reset(array('queryra_post_types' => array('product')));
$GLOBALS['q_object_taxonomies'] = array('product' => array(
    'queryra_course' => tax_object(true),
    'wc_internal'    => tax_object(false),   // not public — never indexed
));
$allowed = Queryra_Search_Integration::allowed_filter_dimensions();

check('an indexed taxonomy gains a tax_ dimension',
    in_array('tax_queryra_course', $allowed, true), true);
check('a non-public taxonomy does not',
    in_array('tax_wc_internal', $allowed, true), false);

echo "--- allowed dimensions still pass through ---\n";

$taxes = array('product' => array('queryra_course' => tax_object(true)));

check('filter_type', filters_from(array('filter_type' => 'product'), array(), $taxes),
    array('type' => 'product'));
check('filter_category', filters_from(array('filter_category' => 'boots'), array(), $taxes),
    array('category' => 'boots'));
check('filter_tag', filters_from(array('filter_tag' => 'winter'), array(), $taxes),
    array('tag' => 'winter'));
check('filter_brand', filters_from(array('filter_brand' => 'Acme'), array(), $taxes),
    array('brand' => 'Acme'));
check('a taxonomy dimension this site indexes',
    filters_from(array('filter_tax_queryra_course' => 'Subclass 820'), array(), $taxes),
    array('tax_queryra_course' => 'Subclass 820'));

echo "--- invented dimensions are dropped ---\n";

check('a dimension nobody indexes',
    filters_from(array('filter_nonsense' => 'x'), array(), $taxes), array());
check('a taxonomy this site does not have',
    filters_from(array('filter_tax_not_here' => 'x'), array(), $taxes), array());
check('cache-busting junk beside a real one',
    filters_from(array('filter_category' => 'boots', 'filter_rnd_19481' => 'x'), array(), $taxes),
    array('category' => 'boots'));
check('non-filter query vars are untouched as before',
    filters_from(array('s' => 'boots', 'orderby' => 'date'), array(), $taxes), array());

echo "--- the ceiling on how many ---\n";

$many = array();
for ($i = 0; $i < 25; $i++) {
    $many['filter_tax_t' . $i] = 'v' . $i;
}
$taxes_many = array('product' => array());
for ($i = 0; $i < 25; $i++) {
    $taxes_many['product']['t' . $i] = tax_object(true);
}

$capped = filters_from($many, array(), $taxes_many);
check('forwards at most MAX_REQUEST_FILTERS',
    count($capped), Queryra_Search_Integration::MAX_REQUEST_FILTERS);
check('and keeps keys, not just values',
    count(array_filter(array_keys($capped), 'is_string')), Queryra_Search_Integration::MAX_REQUEST_FILTERS);

echo "--- shape sanitising is unchanged ---\n";

check('an empty value is skipped',
    filters_from(array('filter_category' => ''), array(), $taxes), array());
check('an array form is still unsupported',
    filters_from(array('filter_category' => array('a', 'b')), array(), $taxes), array());
check('result is key-sorted, for stable cache keys',
    array_keys(filters_from(array('filter_tag' => 'b', 'filter_category' => 'a'), array(), $taxes)),
    array('category', 'tag'));

echo "--- the cache key format, pinned ---\n";

queryra_reset(array('queryra_cache_version' => 1));
check('the format Clear-cache can reach',
    Queryra_Search_Integration::search_cache_key(array('boots')),
    'queryra_search_' . md5('1|boots'));
check('several parts are joined with a pipe',
    Queryra_Search_Integration::search_cache_key(array('ability', 'boots', 10)),
    'queryra_search_' . md5('1|ability|boots|10'));

queryra_reset(array('queryra_cache_version' => 2));
check('bumping the version changes every key',
    Queryra_Search_Integration::search_cache_key(array('boots')),
    'queryra_search_' . md5('2|boots'));

queryra_reset();
check('the prefix the cleanup SQL matches',
    strpos(Queryra_Search_Integration::search_cache_key(array('x')), 'queryra_search_'), 0);

echo "--- the configured lifetime is read, not assumed ---\n";

queryra_reset(array('queryra_cache_duration' => 3600));
check('a set duration', Queryra_Search_Integration::search_cache_ttl(), 3600);
queryra_reset(array('queryra_cache_duration' => 0));
check('disabled', Queryra_Search_Integration::search_cache_ttl(), 0);
queryra_reset(array('queryra_cache_duration' => -1));
check('forever', Queryra_Search_Integration::search_cache_ttl(), -1);
queryra_reset();
check('the default when unset', Queryra_Search_Integration::search_cache_ttl(), DAY_IN_SECONDS);

queryra_summary();
