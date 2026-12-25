<?php
/**
 * The WooCommerce AI shopping module must not be asked about before `init`.
 *
 * Queryra_UCP::available() goes through WooCommerce's FeaturesUtil, and
 * WooCommerce builds its feature list with translated names. Calling it on
 * `plugins_loaded` therefore loads the `woocommerce` text domain before
 * `init`, which WordPress 6.7 reports through _doing_it_wrong(). On a site
 * that displays notices, that output lands before wp_redirect(), so saving any
 * settings page stops working — which is exactly what 1.5.8 did on a store
 * with debugging switched on.
 *
 * This reads the source rather than booting WordPress: the mistake is a
 * question of WHERE the call sits, and that is visible in the file.
 */

require_once __DIR__ . '/bootstrap.php';

$src = file_get_contents(dirname(__DIR__) . '/queryra-ai-search.php');

// The body of init(), which runs on plugins_loaded.
$start = strpos($src, 'public function init()');
check('init() is where the plugin boots', $start !== false, true);

$next = strpos($src, "\n    public function ", $start + 10);
$init_body = substr($src, $start, $next - $start);

check(
    'init() does not ask WooCommerce about the UCP feature',
    strpos($init_body, 'Queryra_UCP::available') === false,
    true
);
check(
    'init() does not construct the module either',
    strpos($init_body, 'new Queryra_UCP') === false,
    true
);
check(
    'the module is attached on init instead',
    strpos($init_body, "add_action('init', array(\$this, 'init_ucp'))") !== false,
    true
);

// And the callback it names does the asking.
$cb = strpos($src, 'public function init_ucp()');
check('init_ucp() exists', $cb !== false, true);
$cb_body = substr($src, $cb, 500);
check('init_ucp() is what constructs it', strpos($cb_body, 'new Queryra_UCP') !== false, true);

// The gate itself lives in the class, which nothing reaches before `init`.
// What matters here is that the bootstrap file never asks WooCommerce at all:
// everything in it that is not init_ucp() runs on plugins_loaded.
check(
    'the bootstrap file never asks WooCommerce about the feature',
    strpos($src, 'Queryra_UCP::available') === false,
    true
);

// Nothing else in the plugin may ask that early either.
foreach (array('includes/class-queryra-search.php', 'includes/class-queryra-live-search.php') as $file) {
    $path = dirname(__DIR__) . '/' . $file;
    if (!file_exists($path)) { continue; }
    check(
        basename($file) . ' does not ask WooCommerce about the feature',
        strpos(file_get_contents($path), 'FeaturesUtil') === false,
        true
    );
}

queryra_summary();
