<?php
/**
 * Point 1 — the set to clean up is a union of two queries.
 *
 * WP_Query ANDs has_password with tax_query, so "password OR hidden" cannot be
 * a single query. The union must dedupe: a password-protected hidden product
 * appears in both halves, and deleting it twice would be exactly the kind of
 * redundant traffic this whole design is trying to avoid.
 */
require_once __DIR__ . '/bootstrap.php';

queryra_reset(array('queryra_api_key' => 'k'));
$GLOBALS['q_taxonomies'] = array('product_visibility');

// Password query returns 5 and 7; hidden-product query returns 7 and 9.
// 7 is in both halves, and the IDs arrive as mixed int/string on purpose —
// WP_Query returns strings on some setups.
$GLOBALS['q_get_posts'] = function ($args) {
    if (!empty($args['has_password'])) { return array(5, '7'); }
    if (!empty($args['tax_query']))    { return array('7', 9); }
    return array();
};

list($sync, $api) = queryra_sync_with_fake_api();

echo "--- collect_non_indexable_ids() ---\n";
$ids = queryra_call($sync, 'collect_non_indexable_ids');
check('union, deduped, in order', $ids, array(5, 7, 9));
check('every ID is an int', array_filter($ids, 'is_int') === $ids, true);

echo "--- the run that follows ---\n";
$sync->run_index_cleanup();
check('one delete per ID, no repeats', $api->calls, array('wp-5', 'wp-7', 'wp-9'));
check('removed count matches', (int) get_option('queryra_index_cleanup_removed'), 3);
check('finished in one pass', (int) get_option('queryra_index_cleanup_done'), 1);

queryra_summary();
