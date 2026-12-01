<?php
/**
 * Point 35 — tab text from Custom Product Tabs for WooCommerce (YIKES).
 *
 * The plugin keeps extra product tabs (specification, sizing, care) in one
 * postmeta key. Neither WooCommerce search nor Queryra up to 1.5.6 saw that
 * text, so a shopper searching for a washing instruction found nothing.
 *
 * Two findings from reading the plugin's own code shape this, and both are
 * asserted below rather than assumed:
 *
 * 1. The front end skips a tab whose title is empty — the content with it. So
 *    an untitled tab must not be indexed either, or the record would carry
 *    text no visitor can reach on the page.
 *
 * 2. A "reusable" tab is COPIED into the product's own key when applied, and
 *    rewritten there when the shared template changes. One key is therefore
 *    the whole picture; there is no sitewide option to read as well.
 */
require_once __DIR__ . '/bootstrap.php';

// wp_strip_all_tags() comes from wp-stubs.php — one definition for every file.

$GLOBALS['q_post_meta'] = array();

function get_post_meta($post_id, $key = '', $single = false) {
    if (!isset($GLOBALS['q_post_meta'][$key])) {
        return $single ? '' : array();
    }
    return $GLOBALS['q_post_meta'][$key];
}

// Real WP ships this; the stub mirrors the format check core does.
function is_serialized($data, $strict = true) {
    if (!is_string($data)) { return false; }
    $data = trim($data);
    return (bool) preg_match('/^[aOsbdi]:/', $data) && substr($data, -1) === ';'
        || (bool) preg_match('/^a:\d+:\{/', $data);
}

// Only these shortcodes exist on this site; anything else in brackets is prose.
$GLOBALS['shortcode_tags'] = array(
    'gallery'  => '__return_empty_string',
    'size_chart' => '__return_empty_string',
);

require_once __DIR__ . '/../includes/class-queryra-postmeta.php';

function tabs_text($value) {
    $GLOBALS['q_post_meta'] = array('yikes_woo_products_tabs' => $value);
    $ref = new ReflectionMethod('Queryra_Postmeta', 'extract_product_tabs');
    $ref->setAccessible(true);
    return $ref->invoke(null, 123);
}

/* ── the plugin is NOT active yet, so this must come first ───────────────── */

echo "--- plugin inactive: the tabs are not on the page, so not in the index ---\n";

check('tab text is left out entirely',
    tabs_text(array(array('id' => 't1', 'title' => 'Care', 'content' => '<p>Wash cold</p>'))),
    '');

// Make class_exists('YIKES_Custom_Product_Tabs') true from here on, the way an
// active plugin would. An alias needs no eval and cannot be undone, which is
// why the inactive case is asserted above and never after this line.
class_alias('stdClass', 'YIKES_Custom_Product_Tabs');

echo "\n--- the ordinary case ---\n";

check('title and content both reach the index',
    tabs_text(array(array('id' => 'care', 'title' => 'Care guide',
                          'content' => '<p>Machine washable at 30 degrees.</p>'))),
    "Care guide\nMachine washable at 30 degrees.");

check('several tabs, in the order the page shows them',
    tabs_text(array(
        array('id' => 'a', 'title' => 'Sizing',  'content' => '<p>Runs small</p>'),
        array('id' => 'b', 'title' => 'Fabric',  'content' => '<p>Merino wool</p>'),
    )),
    "Sizing\nRuns small\nFabric\nMerino wool");

check('a tab with a title but no content still gives its title',
    tabs_text(array(array('id' => 'a', 'title' => 'Downloads', 'content' => ''))),
    'Downloads');

echo "\n--- finding 1: an untitled tab is invisible on the page ---\n";

check('empty title drops the tab, content included',
    tabs_text(array(array('id' => 'a', 'title' => '', 'content' => '<p>Hidden note</p>'))),
    '');

check('a whitespace-only title counts as empty',
    tabs_text(array(array('id' => 'a', 'title' => "  \n ", 'content' => '<p>Hidden note</p>'))),
    '');

check('a title that is only markup counts as empty',
    tabs_text(array(array('id' => 'a', 'title' => '<span></span>', 'content' => '<p>Hidden note</p>'))),
    '');

check('a missing title key drops the tab',
    tabs_text(array(array('id' => 'a', 'content' => '<p>Hidden note</p>'))),
    '');

check('an untitled tab does not take a titled one down with it',
    tabs_text(array(
        array('id' => 'a', 'title' => '',       'content' => '<p>Hidden</p>'),
        array('id' => 'b', 'title' => 'Sizing', 'content' => '<p>Runs small</p>'),
    )),
    "Sizing\nRuns small");

echo "\n--- finding 2: a reusable tab needs no second lookup ---\n";

// This is the shape the plugin writes when a shared template is applied: the
// content is in the product's own key, next to the extra 'name' it adds.
check('applied template content is indexed from the product key',
    tabs_text(array(array('id' => 'shipping', 'name' => 'shipping-tpl',
                          'title' => 'Shipping', 'content' => '<p>Ships in 48h</p>'))),
    "Shipping\nShips in 48h");

check('the extra name key is not indexed as prose',
    strpos(tabs_text(array(array('id' => 's', 'name' => 'shipping-tpl',
                                 'title' => 'Shipping', 'content' => '<p>Ships in 48h</p>'))),
           'shipping-tpl'),
    false);

echo "\n--- content goes through the same flattening as post content ---\n";

check('paragraphs do not weld words together',
    tabs_text(array(array('id' => 'a', 'title' => 'Spec',
                          'content' => '<p>One</p><p>Two</p>'))),
    "Spec\nOne Two");

check('a registered shortcode leaves no marker behind',
    tabs_text(array(array('id' => 'a', 'title' => 'Sizing',
                          'content' => '<p>See chart [size_chart id="4"] below</p>'))),
    "Sizing\nSee chart below");

check('brackets that are not a registered shortcode stay as prose',
    tabs_text(array(array('id' => 'a', 'title' => 'Spec',
                          'content' => '<p>Weight [approx] 480g</p>'))),
    "Spec\nWeight [approx] 480g");

check('entities are decoded',
    tabs_text(array(array('id' => 'a', 'title' => 'Care',
                          'content' => '<p>30&nbsp;degrees &amp; no bleach</p>'))),
    "Care\n30 degrees & no bleach");

check('slashes added on save do not reach the index',
    tabs_text(array(array('id' => 'a', 'title' => 'Care',
                          'content' => '<p>Use a \"cool\" wash</p>'))),
    "Care\nUse a \"cool\" wash");

echo "\n--- values that are not the expected array ---\n";

check('no meta at all',            tabs_text(''), '');
check('an empty array',            tabs_text(array()), '');
check('a plain string',            tabs_text('not tabs'), '');
check('a tab entry that is not an array is skipped',
    tabs_text(array('junk', array('id' => 'a', 'title' => 'Spec', 'content' => '<p>Keep</p>'))),
    "Spec\nKeep");

echo "\n--- the array stored as a serialized string ---\n";

// The owning plugin guards against this, so the value can come back from
// get_post_meta() still serialized.
$serialized = serialize(array(array('id' => 'a', 'title' => 'Care', 'content' => '<p>Wash cold</p>')));
check('a serialized payload is read',
    tabs_text($serialized),
    "Care\nWash cold");

$with_object = serialize(array(array('id' => 'a', 'title' => 'Care', 'content' => new WP_Error('x', 'y'))));
$got = tabs_text($with_object);
check('an object in the payload is never built into one',
    is_string($got) && strpos($got, 'WP_Error') === false && strpos($got, 'y') === false,
    true);

echo "\n--- one product cannot dominate its own record ---\n";

$long = tabs_text(array(array('id' => 'a', 'title' => 'Spec',
                              'content' => '<p>' . str_repeat('word ', 20000) . '</p>')));
check('tab text is capped',
    mb_strlen($long) <= Queryra_Postmeta::PRODUCT_TABS_MAX, true);
check('the cap is not so tight that an ordinary tab is cut',
    tabs_text(array(array('id' => 'a', 'title' => 'Spec',
                          'content' => '<p>' . str_repeat('word ', 200) . '</p>'))) !== '', true);

echo "\n--- and it arrives through the public entry point ---\n";

$GLOBALS['q_post_meta'] = array('yikes_woo_products_tabs' => array(
    array('id' => 'care', 'title' => 'Care guide', 'content' => '<p>Machine washable</p>'),
));
$all = Queryra_Postmeta::get_content_for(123);
check('get_content_for() includes the tab text',
    strpos($all, 'Machine washable') !== false, true);
check('get_content_for() includes the tab title',
    strpos($all, 'Care guide') !== false, true);

queryra_summary();
