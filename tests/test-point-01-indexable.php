<?php
/**
 * Point 1 — the index-eligibility rule itself.
 *
 * The case that matters most here is "Search results only": a product carrying
 * exclude-from-catalog must STAY searchable. Reading both visibility terms
 * would drop exactly the products the owner wanted findable.
 */
require_once __DIR__ . '/bootstrap.php';

function post_fixture($id, $type = 'post', $password = '') {
    $post = new WP_Post();
    $post->ID = $id;
    $post->post_type = $type;
    $post->post_password = $password;
    return $post;
}

echo "--- is_indexable(), no WooCommerce ---\n";
queryra_reset();

check('plain published post',            Queryra_Sync::is_indexable(post_fixture(1)), true);
check('password-protected post',         Queryra_Sync::is_indexable(post_fixture(2, 'post', 'secret')), false);
check('not a WP_Post (null)',            Queryra_Sync::is_indexable(null), false);
check('not a WP_Post (array)',           Queryra_Sync::is_indexable(array('ID' => 1)), false);

echo "--- is_indexable(), WooCommerce active ---\n";
queryra_reset();
$GLOBALS['q_taxonomies'] = array('product_visibility');
$GLOBALS['q_terms'] = array(
    10 => array(),                                              // Shop and search results
    11 => array('exclude-from-search'),                          // Shop only
    12 => array('exclude-from-catalog'),                         // Search results only
    13 => array('exclude-from-search', 'exclude-from-catalog'),  // Hidden
    14 => array('outofstock'),                                   // same taxonomy, unrelated term
);

check('"Shop and search results"',       Queryra_Sync::is_indexable(post_fixture(10, 'product')), true);
check('"Shop only" is excluded',         Queryra_Sync::is_indexable(post_fixture(11, 'product')), false);
check('"Search results only" STAYS',     Queryra_Sync::is_indexable(post_fixture(12, 'product')), true);
check('"Hidden" is excluded',            Queryra_Sync::is_indexable(post_fixture(13, 'product')), false);
check('outofstock alone is irrelevant',  Queryra_Sync::is_indexable(post_fixture(14, 'product')), true);
check('visible product with a password', Queryra_Sync::is_indexable(post_fixture(10, 'product', 'x')), false);

echo "--- indexable_query_args() ---\n";
queryra_reset();
$args = queryra_call(null, 'indexable_query_args');
check('no Woo: has_password => false',   $args['has_password'], false);
check('no Woo: no tax_query',            isset($args['tax_query']), false);

$GLOBALS['q_taxonomies'] = array('product_visibility');
$args = queryra_call(null, 'indexable_query_args');
check('Woo: tax_query present',          isset($args['tax_query']), true);
check('Woo: operator NOT IN',            $args['tax_query'][0]['operator'], 'NOT IN');
check('Woo: only exclude-from-search',   $args['tax_query'][0]['terms'], array('exclude-from-search'));
check('Woo: leaves catalog term alone',
    in_array('exclude-from-catalog', $args['tax_query'][0]['terms'], true), false);

queryra_summary();
