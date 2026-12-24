<?php
/**
 * Where an install came from — the three fields, and the one chance to read them.
 *
 * The activate link carries nothing to work with: it is always
 * plugins.php?_wpnonce=...&action=activate&plugin=..., with no tab and no
 * search phrase. The only carrier is the Referer header on that same request,
 * and it is gone one redirect later. So this file pins the mapping from that
 * header to the three fields we keep, using the headers MEASURED on a real
 * WordPress on 2026-12-07 (app/ODPOWIEDZ_WTYCZKA_FRAZA_INSTALACJI_2026-12-07.md,
 * section 2) rather than headers anyone assumed.
 *
 * Four properties are easy to get wrong and are therefore tested by execution:
 *
 *  1. No address and no domain ever reaches the option. The header is a full
 *     URL; what we keep is one word out of a fixed list.
 *  2. A second activation must not overwrite the first. Deactivate, activate
 *     again from the Plugins list, and the real source would otherwise be
 *     replaced by plugins-list — on exactly the installs that reinstall.
 *  3. The phrase is cut to 100 CHARACTERS, not bytes. A Polish phrase cut on
 *     bytes would end in half a letter and break the JSON encoder.
 *  4. The fields ride INSIDE meta, as an object. A field at the top level of
 *     the payload is dropped by the API without a word, and a meta that
 *     arrives as a JSON list becomes None there — so the shape on the wire is
 *     asserted, not the shape of the array we built.
 *
 * The skip branch of the survey deliberately gets none of this: nobody
 * submitted anything there.
 *
 * QUERYRA_DISABLE_ANALYTICS can only be defined once per process, so the
 * opt-out half runs in a second process of this same file (argument
 * "no-analytics") and its results are folded into the summary below.
 */

$mode = isset($argv[1]) ? $argv[1] : 'parent';
if ($mode === 'no-analytics') {
    define('QUERYRA_DISABLE_ANALYTICS', true);
}

// --- the telemetry transport, recorded -------------------------------------
if (!function_exists('wp_safe_remote_post')) {
    function wp_safe_remote_post($url, $args = array()) {
        $GLOBALS['q_sent'][] = json_decode(isset($args['body']) ? $args['body'] : '{}', true);
        $GLOBALS['q_sent_raw'][] = isset($args['body']) ? $args['body'] : '';
        return array('code' => 200, 'body' => '{}');
    }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { return 'aaaaaaaa-bbbb-cccc-dddd-' . substr(md5(uniqid('', true)), 0, 12); }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo($what = '') { return '7.1.5'; }
}
if (!function_exists('wp_count_posts')) {
    function wp_count_posts($type = 'post') { return (object) array('publish' => 0); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}
if (!function_exists('post_type_exists')) {
    function post_type_exists($type) { return true; }
}
if (!function_exists('absint')) {
    function absint($n) { return abs((int) $n); }
}
if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.com' . $path; }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($post_type, $output = 'names') { return array(); }
}

// --- the pieces this feature itself needs ---------------------------------
/** Faithful to core: add_option never overwrites an option that exists. */
if (!function_exists('add_option')) {
    function add_option($key, $value = '', $deprecated = '', $autoload = true) {
        if (array_key_exists($key, $GLOBALS['q_options'])) {
            return false;
        }
        $GLOBALS['q_options'][$key]  = $value;
        $GLOBALS['q_autoload'][$key] = $autoload;
        return true;
    }
}
/** The ADMIN ACCOUNT's language, which is not the site's. */
if (!function_exists('get_user_locale')) {
    function get_user_locale($user = 0) { return $GLOBALS['q_user_locale']; }
}
if (!function_exists('get_locale')) {
    function get_locale() { return 'en_US'; }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
}
if (!function_exists('wp_parse_str')) {
    function wp_parse_str($string, &$array) { parse_str((string) $string, $array); }
}
if (!function_exists('wp_check_invalid_utf8')) {
    function wp_check_invalid_utf8($string, $strip = false) {
        if (preg_match('/^./us', (string) $string) === 1) { return $string; }
        return $strip && function_exists('iconv') ? iconv('utf-8', 'utf-8//IGNORE', $string) : '';
    }
}
/** The real handlers end with wp_send_json_*, which exits; this stands in. */
class Queryra_Json_Sent extends Exception {}
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $query_arg = false, $stop = true) { return true; }
}
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null) { throw new Queryra_Json_Sent('success'); }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null) { throw new Queryra_Json_Sent('error'); }
}
if (!function_exists('check_admin_referer')) {
    function check_admin_referer($action = -1, $query_arg = '_wpnonce') { return 1; }
}
if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1) { return 'valid-' . $action; }
}
if (!function_exists('wp_nonce_field')) {
    function wp_nonce_field($action = -1, $name = '_wpnonce', $referer = true, $display = true) { return ''; }
}

require_once __DIR__ . '/bootstrap-plugin.php';

$GLOBALS['q_sent']        = array();
$GLOBALS['q_sent_raw']    = array();
$GLOBALS['q_autoload']    = array();
$GLOBALS['q_user_locale'] = 'en_US';

/** A fresh install, nothing recorded, nothing sent. */
function scene($options = array(), $locale = 'en_US') {
    queryra_reset($options);
    $GLOBALS['q_sent']        = array();
    $GLOBALS['q_sent_raw']    = array();
    $GLOBALS['q_autoload']    = array();
    $GLOBALS['q_user_locale'] = $locale;
}

/** Parse one header, the way activate() would. */
function parse($referer, $locale = 'en_US') {
    return Queryra_Analytics::parse_install_source($referer, $locale);
}

/** Just the tab, for the one-line cases. */
function tab_of($referer) {
    $parsed = parse($referer);
    return $parsed['install_tab'];
}

/** Run activate()'s recording step with a given header. */
function activate_from($referer) {
    if ($referer === null) {
        unset($_SERVER['HTTP_REFERER']);
    } else {
        $_SERVER['HTTP_REFERER'] = $referer;
    }
    Queryra_Analytics::record_install_source();
    unset($_SERVER['HTTP_REFERER']);
}

// --- the opt-out half: QUERYRA_DISABLE_ANALYTICS is on in this process -----
if ($mode === 'no-analytics') {
    $admin = 'http://shop.test/wp-admin/';

    echo "--- with QUERYRA_DISABLE_ANALYTICS, nothing is even recorded ---\n";

    // The readme says this switch turns off everything its analytics section
    // describes, and the install-source paragraph sits under that sentence.
    // So the option must never be written, not merely never sent.
    scene();
    activate_from($admin . 'plugin-install.php?s=ai+search&tab=search&type=term');
    check('the option is not written at all',
        get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION), false);
    check('so an event has nothing to carry',
        Queryra_Analytics::install_source_meta(), array());

    // A working key would otherwise open the gate.
    scene(array(
        'queryra_api_key'            => 'sk_live_testkey',
        'queryra_api_key_validation' => array('level' => 'success', 'validated_at' => time()),
    ));
    activate_from($admin . 'plugin-install.php?s=ai+search&tab=search&type=term');
    check('still nothing written, working key or not',
        get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION), false);
    check('the activation event does not go out',
        Queryra_Analytics::track('plugin_activated', Queryra_Analytics::install_source_meta()), false);
    check('nothing at all reached the wire', count($GLOBALS['q_sent']), 0);

    // The harder case: the switch was added to wp-config AFTER this install
    // had already recorded its source. The row is there; it must still not
    // leave.
    scene(array(
        'queryra_install_source'     => array(
            'install_tab'           => 'search',
            'install_search_phrase' => 'ai product search',
            'admin_locale'          => 'pl_PL',
        ),
        'queryra_api_key'            => 'sk_live_testkey',
        'queryra_api_key_validation' => array('level' => 'success', 'validated_at' => time()),
    ));
    check('a source recorded before the switch was added is still on the site',
        get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION)['install_tab'], 'search');
    check('but it is not handed to any event',
        Queryra_Analytics::install_source_meta(), array());

    // And through the real handler, which is the one a person can trigger.
    wizard_site_profile(array(
        'site_profile' => 'store',
        'expectations' => array('sell_more'),
        'source'       => 'wizard',
        'nonce'        => 'x',
    ));
    check('the survey answer does not leave either', count($GLOBALS['q_sent']), 0);
    $all = wp_json_encode($GLOBALS['q_sent']);
    check('and no install_ field appears anywhere on the wire',
        strpos((string) $all, 'install_'), false);

    // The modal must not describe a field that is switched off.
    ob_start();
    queryra_call_on('Queryra_Setup_Wizard', 'render_site_profile_modal', array('wizard'),
        new Queryra_Setup_Wizard());
    $modal = ob_get_clean();
    check('and the form does not mention it',
        strpos($modal, 'Sent with your answer:'), false);

    queryra_summary();
}

$admin = 'http://shop.test/wp-admin/';

echo "--- the install paths, as measured on WordPress 7.1.5 ---\n";

// a) search results -> Install Now -> Activate. The only path that carries
//    the words the owner typed.
$a = parse($admin . 'plugin-install.php?s=classic+widgets&tab=search&type=term');
check('a) search results: tab',    $a['install_tab'], 'search');
check('a) search results: phrase', $a['install_search_phrase'], 'classic widgets');

// b) the "Details" window loses the phrase but leaves its own trace.
$b = parse($admin . 'plugin-install.php?tab=plugin-information&plugin=classic-widgets');
check('b) details window: tab',       $b['install_tab'], 'plugin-information');
check('b) details window: no phrase', $b['install_search_phrase'], '');

// c) installed today, activated tomorrow from the list.
check('c) activated from the list', tab_of($admin . 'plugins.php'), 'plugins-list');

// d) a ZIP the owner uploaded.
check('d) ZIP upload', tab_of($admin . 'update.php?action=upload-plugin'), 'upload');

// e) a browse tab.
check('e) Popular tab', tab_of($admin . 'plugin-install.php?tab=popular'), 'popular');
check('   Featured tab', tab_of($admin . 'plugin-install.php?tab=featured'), 'featured');
check('   Recommended tab', tab_of($admin . 'plugin-install.php?tab=recommended'), 'recommended');
check('   Favorites tab', tab_of($admin . 'plugin-install.php?tab=favorites'), 'favorites');

// f) Polish characters, percent-encoded by the browser.
$f = parse($admin . 'plugin-install.php?s=wyszukiwarka+produkt%C3%B3w+dla+sklepu&tab=search');
check('f) Polish characters arrive decoded',
    $f['install_search_phrase'], 'wyszukiwarka produktów dla sklepu');

// g) WP-CLI and anything else that is not a browser following a link.
check('g) no header at all', tab_of(''), 'none');
check('   a header of nothing but spaces', tab_of("  \n "), 'none');

echo "\n--- multisite and the screens nobody measured ---\n";

check('network/plugins.php is the same list',
    tab_of('http://shop.test/wp-admin/network/plugins.php'), 'plugins-list');
// From the directory, but which tab is unknowable: core picks one when the
// parameter is absent. Its own value, because 'other' has to keep meaning "no
// idea where from" — the 30-day "tab known for >= 50%" count would otherwise
// mix catalogue visits with bare domains.
check('plugin-install.php with no tab: known origin, unknown tab',
    tab_of($admin . 'plugin-install.php'), 'plugin-install');
check('a trailing ? and nothing in it',
    tab_of($admin . 'plugin-install.php?'), 'plugin-install');
check('other parameters but no tab',
    tab_of($admin . 'plugin-install.php?paged=2'), 'plugin-install');
check('an empty tab parameter',
    tab_of($admin . 'plugin-install.php?tab='), 'plugin-install');
check('and it is NOT lumped in with the unplaceable',
    tab_of($admin . 'plugin-install.php') === tab_of($admin . 'index.php'), false);

echo "\n--- 'other' means exactly one thing: no idea where from ---\n";

check('another wp-admin screen', tab_of($admin . 'index.php'), 'other');
check('update.php doing something else',
    tab_of($admin . 'update.php?action=do-plugin-upgrade'), 'other');
check('a link from outside the site', tab_of('https://wordpress.org/plugins/queryra-ai-search/'), 'other');
check('a bare domain, which is what a strict Referrer-Policy leaves',
    tab_of('http://shop.test/'), 'other');

echo "\n--- the phrase: only from the search tab, and only 100 characters ---\n";

check('tab=search with no s at all',
    parse($admin . 'plugin-install.php?tab=search')['install_search_phrase'], '');
check('an s on a browse tab is not a search phrase',
    parse($admin . 'plugin-install.php?tab=popular&s=ai+search')['install_search_phrase'], '');
check('an s on the details window is not one either',
    parse($admin . 'plugin-install.php?tab=plugin-information&s=ai+search')['install_search_phrase'], '');

$long   = str_repeat('woocommerce ai search ', 20); // 440 characters
$cut    = parse($admin . 'plugin-install.php?tab=search&s=' . rawurlencode($long));
check('a 440-character phrase is cut to 100',
    mb_strlen($cut['install_search_phrase'], 'UTF-8'), 100);
check('and the cut keeps the beginning',
    strpos($long, $cut['install_search_phrase']), 0);

// Cut on bytes, this phrase would end mid-letter: every "ó" is two bytes, so
// 100 characters are 120 bytes.
$polish = parse($admin . 'plugin-install.php?tab=search&s=' . rawurlencode(str_repeat('ó', 150)));
check('100 characters of a two-byte letter are 100 characters',
    mb_strlen($polish['install_search_phrase'], 'UTF-8'), 100);
check('and still valid UTF-8, not a letter cut in half',
    (bool) preg_match('/^.+$/us', $polish['install_search_phrase']), true);

echo "\n--- no address, no domain, nothing to sanitise away ---\n";

$dirty = parse('http://shop.test/wp-admin/plugin-install.php?tab=%3Cscript%3Ealert(1)%3C%2Fscript%3E');
check('a junk tab comes out as a plain word',
    (bool) preg_match('/^[a-z0-9_\-]*$/', $dirty['install_tab']), true);

$everything = parse('https://shop.test:8443/wp/wp-admin/plugin-install.php?s=shoes&tab=search');
check('a port and a subdirectory do not confuse the screen',
    $everything['install_tab'], 'search');
foreach ($everything as $field => $value) {
    check('no host in ' . $field, strpos((string) $value, 'shop.test'), false);
    check('no scheme in ' . $field, strpos((string) $value, 'http'), false);
}

echo "\n--- the admin account's language, not the site's ---\n";

$pl = parse($admin . 'plugins.php', 'pl_PL');
check('the locale is whatever get_user_locale said', $pl['admin_locale'], 'pl_PL');
check('and it is recorded even when there is no tab and no phrase',
    tab_of('') === 'none' && parse('', 'de_DE')['admin_locale'] === 'de_DE', true);

echo "\n--- written once, at the first activation ---\n";

scene(array(), 'pl_PL');
activate_from($admin . 'plugin-install.php?s=ai+product+search&tab=search&type=term');
$stored = get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION);
check('the activation records the source', is_array($stored), true);
check('with the phrase', $stored['install_search_phrase'], 'ai product search');
check('and the admin language', $stored['admin_locale'], 'pl_PL');
check('and it is not autoloaded on every page view',
    $GLOBALS['q_autoload'][Queryra_Analytics::INSTALL_SOURCE_OPTION], false);

// Deactivate, then activate again from the list: the real source must survive.
$GLOBALS['q_user_locale'] = 'de_DE';
activate_from($admin . 'plugins.php');
$after = get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION);
check('a second activation does not overwrite the tab', $after['install_tab'], 'search');
check('nor the phrase', $after['install_search_phrase'], 'ai product search');
check('nor the language it was first recorded with', $after['admin_locale'], 'pl_PL');

// A WP-CLI activation records a measured absence, and that counts as recorded.
scene();
activate_from(null);
check('WP-CLI records the absence of a header',
    get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION)['install_tab'], 'none');
activate_from($admin . 'plugin-install.php?tab=popular');
check('and that is a record too, so it is not overwritten either',
    get_option(Queryra_Analytics::INSTALL_SOURCE_OPTION)['install_tab'], 'none');

echo "\n--- the three keys, exactly as the backend reads them ---\n";

scene();
activate_from($admin . 'plugin-install.php?s=ai+search&tab=search&type=term');
$meta = Queryra_Analytics::install_source_meta();
check('the key names, in order',
    array_keys($meta), array('install_tab', 'install_search_phrase', 'admin_locale'));
check('and nothing else rides along', count($meta), 3);

scene();
check('an install upgraded from an earlier version sends no such keys',
    Queryra_Analytics::install_source_meta(), array());
scene(array('queryra_install_source' => 'not-an-array'));
check('and a junk option value sends none either',
    Queryra_Analytics::install_source_meta(), array());

echo "\n--- the shape on the wire ---\n";

// The key is in and working, which is what plugin_activated waits for.
scene(array(
    'queryra_api_key'            => 'sk_live_testkey',
    'queryra_api_key_validation' => array('level' => 'success', 'validated_at' => time()),
));
activate_from($admin . 'plugin-install.php?s=semantic+search&tab=search&type=term');
check('the activation event goes out',
    Queryra_Analytics::track('plugin_activated', Queryra_Analytics::install_source_meta()), true);

$payload = $GLOBALS['q_sent'][0];
check('the event name is unchanged', $payload['event'], 'plugin_activated');
check('the fields are inside meta', isset($payload['meta']['install_tab']), true);
check('the tab', $payload['meta']['install_tab'], 'search');
check('the phrase', $payload['meta']['install_search_phrase'], 'semantic search');
check('the locale', $payload['meta']['admin_locale'], 'en_US');
check('and NOT at the top level of the payload, where the API drops them',
    isset($payload['install_tab']), false);
check('meta is a JSON object, not a list',
    (bool) preg_match('/"meta":\s*\{/', $GLOBALS['q_sent_raw'][0]), true);

echo "\n--- the survey answer carries them; declining to answer does not ---\n";

/** Runs the real AJAX handler to completion. */
function wizard_site_profile($post) {
    $_POST  = $post;
    $wizard = new Queryra_Setup_Wizard();
    try {
        $wizard->ajax_save_site_profile();
    } catch (Queryra_Json_Sent $e) {
        // The handler finished; wp_send_json_* exits in production.
    }
    $_POST = array();
}

// No key anywhere: the survey answer is the one carrier that still reaches us,
// which is the whole reason it was added to it.
scene();
activate_from($admin . 'plugin-install.php?s=wyszukiwarka+produkt%C3%B3w&tab=search&type=term');
wizard_site_profile(array(
    'site_profile' => 'store',
    'expectations' => array('sell_more'),
    'source'       => 'wizard',
    'nonce'        => 'x',
));
check('the answer left the keyless install', count($GLOBALS['q_sent']), 1);
$survey = $GLOBALS['q_sent'][0];
check('as a site_profile event', $survey['event'], 'site_profile');
check('with the answer intact', $survey['meta']['qualification_status'], 'submitted');
check('and the tab', $survey['meta']['install_tab'], 'search');
check('and the phrase, Polish characters and all',
    $survey['meta']['install_search_phrase'], 'wyszukiwarka produktów');
check('and the admin language', $survey['meta']['admin_locale'], 'en_US');

// A skip is not a submission. It is also automatic, so on a keyless install it
// sends nothing at all — the key is open here so the absence is about the
// fields, not about the gate.
scene(array(
    'queryra_api_key'            => 'sk_live_testkey',
    'queryra_api_key_validation' => array('level' => 'success', 'validated_at' => time()),
));
activate_from($admin . 'plugin-install.php?s=ai+search&tab=search&type=term');
wizard_site_profile(array('skipped' => '1', 'source' => 'wizard', 'nonce' => 'x'));
check('the skip is still reported', count($GLOBALS['q_sent']), 1);
check('but it carries no tab',
    isset($GLOBALS['q_sent'][0]['meta']['install_tab']), false);
check('no phrase',
    isset($GLOBALS['q_sent'][0]['meta']['install_search_phrase']), false);
check('and no language',
    isset($GLOBALS['q_sent'][0]['meta']['admin_locale']), false);

echo "\n--- the same answer, given later from Settings ---\n";

scene();
activate_from($admin . 'plugin-install.php?tab=popular');
$_POST = array(
    'queryra_save_site_profile_setting' => '1',
    'queryra_site_profile_value'        => 'content',
);
$admin_page = new Queryra_Admin();
// The whole settings page renders here, because the handler lives at the top
// of it. Its markup needs far more of WordPress than this file stubs, so the
// output and the complaints about the stubs are both dropped — the branch
// under test has already run by the time either appears.
$reporting = error_reporting(0);
ob_start();
try {
    $admin_page->render_settings_page();
} catch (Throwable $e) {
    // Rendering gave up somewhere below the branch under test.
}
ob_end_clean();
error_reporting($reporting);
$_POST = array();
check('answering from Settings sends the same fields',
    isset($GLOBALS['q_sent'][0]['meta']['install_tab'])
        ? $GLOBALS['q_sent'][0]['meta']['install_tab'] : null,
    'popular');

echo "\n--- the line under the survey form ---\n";

scene();
activate_from($admin . 'plugin-install.php?s=ai+search&tab=search&type=term');
ob_start();
queryra_call_on('Queryra_Setup_Wizard', 'render_site_profile_modal', array('wizard'),
    new Queryra_Setup_Wizard());
$modal = ob_get_clean();
check('with something to send, the modal says so',
    strpos($modal, 'Sent with your answer:') !== false, true);
check('and it is the only new text in there',
    substr_count($modal, 'Sent with your answer:'), 1);

echo "\n--- deleting the plugin deletes it ---\n";

$uninstall = file_get_contents(__DIR__ . '/../uninstall.php');
check('uninstall.php clears queryra_install_source',
    (bool) preg_match("/'queryra_install_source'/", $uninstall), true);

// The opt-out half cannot run here: the constant is already undefined in this
// process and cannot be taken back once set. Run it as a child and fold its
// results in, so one file still reports one total.
$child = array();
$code  = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' no-analytics 2>&1', $child, $code);
$child_out = implode("\n", $child);
echo "\n" . $child_out . "\n";
$GLOBALS['q_pass'] += preg_match_all('/^PASS/m', $child_out);
$child_failed       = preg_match_all('/^FAIL/m', $child_out);
$GLOBALS['q_fail'] += $child_failed;
if ($code !== 0 && $child_failed === 0) {
    // Non-zero exit with no FAIL line: the child died rather than failed.
    echo "FAIL  the opt-out run did not finish                                  got=" . $code . " want=0\n";
    $GLOBALS['q_fail']++;
}

queryra_summary();
