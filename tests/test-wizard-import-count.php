<?php
/**
 * The wizard's promise and the import's result have to be the same number.
 *
 * Found on a fresh WooCommerce store during the WordPress 7.2 testing round:
 * step 2 of the setup wizard said "11 records will be imported" and step 2
 * then reported "Successfully imported 8 records". Nothing was broken — the
 * three missing ones were Cart, Checkout and My account, which is_indexable()
 * refuses on purpose — but the screen counted with wp_count_posts(), which
 * knows nothing about WooCommerce's working pages, password-protected posts
 * or products hidden from search.
 *
 * Queryra_Sync::indexable_query_args() already existed and already said in
 * its own docblock that counting without it "reports a total it will never
 * reach". The wizard simply was not using it. It is now, through
 * count_indexable().
 */
require_once __DIR__ . '/bootstrap.php';

// Declared conditionally: PHP hoists unconditional top-level class
// declarations, which would make this fixture win over a real definition.
if (!class_exists('WP_Query')) {
    /** Captures the arguments it is built with and answers a scripted total. */
    class WP_Query {
        public $found_posts = 0;
        public function __construct($args) {
            $GLOBALS['q_wp_query_args'][] = $args;
            $types = isset($args['post_type']) ? (array) $args['post_type'] : array();
            $key   = implode(',', $types);
            $this->found_posts = isset($GLOBALS['q_found'][$key]) ? $GLOBALS['q_found'][$key] : 0;
        }
    }
}

$GLOBALS['q_wp_query_args'] = array();
$GLOBALS['q_found'] = array('page' => 2, 'product' => 21, 'post' => 1);

if (!function_exists('wc_get_page_id')) {
    function wc_get_page_id($slug) {
        $ids = array('cart' => 101, 'checkout' => 102, 'myaccount' => 103, 'shop' => 104, 'terms' => 0);
        return isset($ids[$slug]) ? $ids[$slug] : 0;
    }
}

$GLOBALS['q_taxonomies'] = array('product_visibility');

require_once __DIR__ . '/../includes/class-queryra-sync.php';

echo "--- count_indexable() asks the same question the import asks ---\n";

$n = Queryra_Sync::count_indexable('page');
$args = end($GLOBALS['q_wp_query_args']);

check('it returns found_posts, not a row count', $n, 2);
check('published only', $args['post_status'], 'publish');
check('ids only — nothing is hydrated', $args['fields'], 'ids');
check('one row fetched, because only the total is read', $args['posts_per_page'], 1);

echo "--- and it carries every exclusion the import applies ---\n";

check('password-protected posts are out',
    isset($args['has_password']) && $args['has_password'] === false, true);
check("WooCommerce's working pages are out by id",
    isset($args['post__not_in']) && in_array(101, $args['post__not_in'], true)
        && in_array(102, $args['post__not_in'], true)
        && in_array(103, $args['post__not_in'], true), true);
check('products hidden from search are out',
    isset($args['tax_query'][0]['terms']) ? $args['tax_query'][0]['terms'] : null,
    array('exclude-from-search'));
check('and that clause excludes rather than includes',
    isset($args['tax_query'][0]['operator']) ? $args['tax_query'][0]['operator'] : null, 'NOT IN');

echo "--- nothing to count means nothing to ask ---\n";

$before = count($GLOBALS['q_wp_query_args']);
check('an empty type list returns zero', Queryra_Sync::count_indexable(array()), 0);
check('and runs no query at all', count($GLOBALS['q_wp_query_args']), $before);

echo "--- the wizard no longer counts the WordPress way ---\n";

$wizard = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');

// Whole-line comments only: the fix's own comment names wp_count_posts() to
// explain why it is gone, and a blunter strip would also eat code that
// happens to follow a // inside a string.
$wizard_code = preg_replace('/^\s*\/\/.*$/m', '', $wizard);

check('no wp_count_posts() call is left in the wizard',
    strpos($wizard_code, 'wp_count_posts('), false);
check('but the comment explaining its absence is still there',
    strpos($wizard, 'wp_count_posts()') !== false, true);
check('posts go through the shared counter',
    strpos($wizard, "Queryra_Sync::count_indexable('post')") !== false, true);
check('pages too',
    strpos($wizard, "Queryra_Sync::count_indexable('page')") !== false, true);
check('products too',
    strpos($wizard, "Queryra_Sync::count_indexable('product')") !== false, true);
check('and custom post types too',
    strpos($wizard, 'Queryra_Sync::count_indexable($pt_object->name)') !== false, true);

echo "--- the counter and the batch cannot drift apart ---\n";

$sync = file_get_contents(__DIR__ . '/../includes/class-queryra-sync.php');

check('count_indexable() merges the shared arguments',
    preg_match('/public static function count_indexable.*?self::indexable_query_args\(\)/s', $sync), 1);
check('the batch query merges the same ones',
    substr_count($sync, 'self::indexable_query_args()') >= 3, true);
check('and the predicate they mirror still refuses a password',
    preg_match("/public static function is_indexable.*?post_password !== ''/s", $sync), 1);

queryra_summary();
