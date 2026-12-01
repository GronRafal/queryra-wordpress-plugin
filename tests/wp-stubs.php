<?php
/**
 * WordPress stubs shared by every test file.
 *
 * Only what the plugin actually touches, and no more. Two bootstraps build on
 * this: bootstrap.php loads one class in isolation, bootstrap-plugin.php loads
 * the real plugin file. Keeping the stubs in one place means a test cannot
 * pass because its own bootstrap happened to stub something differently.
 */

if (!defined('ABSPATH')) {
    define('ABSPATH', '/tmp/queryra-tests/');
}

foreach (array('MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400) as $name => $seconds) {
    if (!defined($name)) {
        define($name, $seconds);
    }
}

// --- WordPress data types ---------------------------------------------------

class WP_Post {
    public $ID = 1;
    public $post_status = 'publish';
    public $post_password = '';
    public $post_type = 'post';
}

class WP_Error {
    private $code;
    private $message;
    private $data;

    /** Same argument order as WordPress, so tests read like real calls. */
    public function __construct($code = '', $message = '', $data = '') {
        $this->code    = $code;
        $this->message = $message;
        $this->data    = $data;
    }

    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}

function is_wp_error($thing) { return $thing instanceof WP_Error; }

// --- options --------------------------------------------------------------

$GLOBALS['q_options'] = array();

function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['q_options']) ? $GLOBALS['q_options'][$key] : $default;
}
function update_option($key, $value, $autoload = true) {
    $GLOBALS['q_options'][$key] = $value;
    return true;
}
function delete_option($key) {
    unset($GLOBALS['q_options'][$key]);
    return true;
}

// --- taxonomies -----------------------------------------------------------

// q_taxonomies: list of taxonomy names that exist.
// q_terms: post ID => list of product_visibility term slugs on that post.
$GLOBALS['q_taxonomies'] = array();
$GLOBALS['q_terms'] = array();

function taxonomy_exists($taxonomy) {
    return in_array($taxonomy, $GLOBALS['q_taxonomies'], true);
}
function has_term($term, $taxonomy, $post = null) {
    if ($taxonomy !== 'product_visibility' || !$post instanceof WP_Post) {
        return false;
    }
    $on_post = isset($GLOBALS['q_terms'][$post->ID]) ? $GLOBALS['q_terms'][$post->ID] : array();
    return in_array($term, $on_post, true);
}

// --- queries --------------------------------------------------------------

// q_get_posts: callable receiving the query args, returning a list of IDs.
$GLOBALS['q_get_posts'] = null;

function get_posts($args) {
    if (is_callable($GLOBALS['q_get_posts'])) {
        return call_user_func($GLOBALS['q_get_posts'], $args);
    }
    return array();
}

// --- cron -----------------------------------------------------------------

$GLOBALS['q_scheduled'] = array();

function wp_schedule_single_event($timestamp, $hook) {
    $GLOBALS['q_scheduled'][] = $hook;
    return true;
}
function wp_next_scheduled($hook) {
    return in_array($hook, $GLOBALS['q_scheduled'], true) ? time() : false;
}

// --- misc -----------------------------------------------------------------

// q_hooks: hook name => list of callbacks, in the order they were added.
// Recording rather than discarding is what lets a test ask the question that
// matters for a feature which must add NOTHING when it is off: did this code
// attach any callback at all?
$GLOBALS['q_hooks'] = array();

function add_action($hook = '', $callback = null, $priority = 10, $args = 1) {
    $GLOBALS['q_hooks'][$hook][] = $callback;
    return true;
}
function add_filter($hook = '', $callback = null, $priority = 10, $args = 1) {
    $GLOBALS['q_hooks'][$hook][] = $callback;
    return true;
}
function remove_action($hook = '', $callback = null, $priority = 10) { return true; }

/** Call everything attached to one hook, in order, and return the outputs. */
function queryra_fire($hook) {
    $args = array_slice(func_get_args(), 1);
    $out  = array();

    if (empty($GLOBALS['q_hooks'][$hook])) {
        return $out;
    }

    foreach ($GLOBALS['q_hooks'][$hook] as $callback) {
        if (!is_callable($callback)) {
            continue;
        }
        ob_start();
        $returned = call_user_func_array($callback, $args);
        $printed  = ob_get_clean();
        $out[] = array('printed' => $printed, 'returned' => $returned);
    }

    return $out;
}

// q_shortcodes: tag => callback.
$GLOBALS['q_shortcodes'] = array();

function add_shortcode($tag, $callback) { $GLOBALS['q_shortcodes'][$tag] = $callback; }
function shortcode_atts($pairs, $atts, $shortcode = '') {
    $atts = (array) $atts;
    $out  = array();
    foreach ($pairs as $name => $default) {
        $out[$name] = array_key_exists($name, $atts) ? $atts[$name] : $default;
    }
    return $out;
}

// --- assets, recorded ------------------------------------------------------
//
// wp-stubs.php deliberately had no wp_enqueue_* at all, so "nothing was
// enqueued" could not be asserted. These record; nothing here renders.

$GLOBALS['q_styles'] = array();
$GLOBALS['q_scripts'] = array();
$GLOBALS['q_inline'] = array();

function wp_enqueue_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all') {
    $GLOBALS['q_styles'][] = array('handle' => $handle, 'src' => $src);
}
function wp_enqueue_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false) {
    $GLOBALS['q_scripts'][] = array('handle' => $handle, 'src' => $src);
}
function wp_register_style($handle, $src = '', $deps = array(), $ver = false, $media = 'all') { return true; }
function wp_register_script($handle, $src = '', $deps = array(), $ver = false, $in_footer = false) { return true; }
function wp_add_inline_script($handle, $data, $position = 'after') {
    $GLOBALS['q_inline'][] = array('handle' => $handle, 'data' => $data);
    return true;
}
function wp_localize_script($handle, $name, $data) {
    $GLOBALS['q_inline'][] = array('handle' => $handle, 'data' => $name . '=' . wp_json_encode($data));
    return true;
}
/** The real one PRINTS; so does this, and it records what went out. */
function wp_print_inline_script_tag($javascript, $attributes = array()) {
    $GLOBALS['q_inline'][] = array('handle' => isset($attributes['id']) ? $attributes['id'] : '', 'data' => $javascript);

    $rendered = '';
    foreach ((array) $attributes as $name => $value) {
        $rendered .= ' ' . $name . '="' . $value . '"';
    }

    echo '<script' . $rendered . '>' . $javascript . '</script>';
}

// --- the rest of what the front end touches -------------------------------

// q_home_url: the site's own address. A knob rather than a constant, because
// one definition shared by the suite is the point, but a test about what the
// plugin PRINTS about this site needs to choose that site's URL. Deliberately
// NOT cleared by queryra_reset(): site identity is stable for a test file.
$GLOBALS['q_home_url'] = 'https://example.test';

function home_url($path = '') { return $GLOBALS['q_home_url'] . $path; }
function rest_url($path = '') { return 'https://example.test/wp-json/' . ltrim((string) $path, '/'); }
function get_search_query($escaped = true) { return isset($_GET['s']) ? (string) $_GET['s'] : ''; }
function wp_unique_id($prefix = '') {
    static $n = 0;
    return $prefix . (++$n);
}
function checked($checked, $current = true, $echo = true) {
    $out = ((string) $checked === (string) $current || ($checked && $current)) ? " checked='checked'" : '';
    if ($echo) { echo $out; }
    return $out;
}
function disabled($disabled, $current = true, $echo = true) {
    $out = ($disabled && $current) ? " disabled='disabled'" : '';
    if ($echo) { echo $out; }
    return $out;
}
function submit_button($text = null) { echo '<input type="submit" />'; }
function settings_fields($group) { echo '<input type="hidden" name="option_page" value="' . $group . '" />'; }
function number_format_i18n($number, $decimals = 0) { return number_format((float) $number, $decimals); }

// q_filters: hook name => callable receiving ($value, ...$args). A test that
// needs a hook to answer registers one; everything else passes the value
// through, which is what an unhooked filter does in WordPress.
$GLOBALS['q_filters'] = array();

function apply_filters($hook, $value = null) {
    if (isset($GLOBALS['q_filters'][$hook]) && is_callable($GLOBALS['q_filters'][$hook])) {
        return call_user_func_array($GLOBALS['q_filters'][$hook], array_slice(func_get_args(), 1));
    }
    return $value;
}

// --- screens ---------------------------------------------------------------

// q_screen_id: current screen id, or null for "no screen".
// q_network_admin: whether this is a Network Admin request.
$GLOBALS['q_screen_id'] = null;
$GLOBALS['q_network_admin'] = false;

function get_current_screen() {
    if ($GLOBALS['q_screen_id'] === null) {
        return null;
    }
    $screen = new stdClass();
    $screen->id = $GLOBALS['q_screen_id'];
    return $screen;
}
function is_network_admin() { return (bool) $GLOBALS['q_network_admin']; }

// --- capabilities, nonces, escaping ---------------------------------------

$GLOBALS['q_can_manage'] = true;
$GLOBALS['q_user_id'] = 1;

function current_user_can($cap) { return (bool) $GLOBALS['q_can_manage']; }

/** Accepts only the literal "valid-<action>", so tests state intent plainly. */
function wp_verify_nonce($nonce, $action) { return $nonce === 'valid-' . $action ? 1 : false; }

function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
/**
 * The real one strips slashes; a no-op here once hid a missing wp_unslash()
 * from the test that was meant to catch it.
 */
function wp_unslash($value) { return stripslashes_deep($value); }
function stripslashes_deep($value) {
    if (is_array($value))  { return array_map('stripslashes_deep', $value); }
    if (is_object($value)) { return $value; }
    return is_string($value) ? stripslashes($value) : $value;
}
/** Faithful enough: WordPress sweeps script/style, then strips tags. */
function wp_strip_all_tags($text, $remove_breaks = false) {
    $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text);
    $text = strip_tags($text);
    return $remove_breaks ? trim(preg_replace('/[\r\n\t ]+/', ' ', $text)) : $text;
}
/** The site timezone is not modelled; tests that care pass a known stamp. */
function wp_date($format, $timestamp = null, $timezone = null) {
    if ($timestamp === null) {
        return false;
    }
    return gmdate((string) $format, (int) $timestamp);
}
function esc_attr($value) { return $value; }
function esc_html($value) { return $value; }
function esc_url($value) { return $value; }
function esc_url_raw($value) { return $value; }
function esc_html__($text, $domain = null) { return $text; }
function esc_html_e($text, $domain = null) { echo $text; }
function __($text, $domain = null) { return $text; }
function _n($single, $plural, $number, $domain = null) { return $number == 1 ? $single : $plural; }
function admin_url($path = '') { return 'http://example.test/wp-admin/' . $path; }
function wp_nonce_url($url, $action) { return $url . '&_wpnonce=valid-' . $action; }
/**
 * Both shapes WordPress accepts: (key, value[, url]) and (args[, url]).
 *
 * The old stub ignored the third argument and always answered with a wp-admin
 * address, which is fine for a notice link and wrong for anything that builds
 * an asset URL.
 */
function add_query_arg($key, $value = null, $url = null) {
    if (is_array($key)) {
        $args = $key;
        $base = is_string($value) ? $value : 'http://example.test/wp-admin/';
    } else {
        $args = array($key => $value);
        $base = is_string($url) ? $url : 'http://example.test/wp-admin/';
    }

    $glue = strpos($base, '?') === false ? '?' : '&';

    return $base . $glue . http_build_query($args);
}

// --- plugin environment ---------------------------------------------------

function plugin_dir_path($file) { return dirname($file) . '/'; }
function plugin_dir_url($file) { return 'http://example.test/plugins/'; }
function plugin_basename($file) { return 'queryra-ai-search/queryra-ai-search.php'; }
function register_activation_hook() {}
function register_deactivation_hook() {}
// Defaults to true so the plugin boots as it does in wp-admin; a front-end
// test sets $GLOBALS['q_is_admin'] = false.
$GLOBALS['q_is_admin'] = true;
function is_admin() { return (bool) $GLOBALS['q_is_admin']; }
function wp_json_encode($data) { return json_encode($data); }
function wp_doing_ajax() { return false; }
function wp_doing_cron() { return false; }
function get_post_types($args = array()) { return array('post', 'page'); }
// --- transients ------------------------------------------------------------
//
// A real in-memory store, not a no-op: whether a paid call was avoided is the
// whole assertion in several of these tests, and a stub that always misses
// would make a broken cache look like a working one. TTLs are recorded but not
// enforced — nothing here needs to watch one expire.

$GLOBALS['q_transients'] = array();
$GLOBALS['q_transient_ttls'] = array();

function set_transient($key, $value, $ttl = 0) {
    $GLOBALS['q_transients'][$key] = $value;
    $GLOBALS['q_transient_ttls'][$key] = $ttl;
    return true;
}
function get_transient($key) {
    // A key this request already missed stays missed until the cache is cleared.
    if (isset($GLOBALS['q_notoptions'][$key])) {
        return false;
    }
    return array_key_exists($key, $GLOBALS['q_transients']) ? $GLOBALS['q_transients'][$key] : false;
}
function delete_transient($key) {
    unset($GLOBALS['q_transients'][$key], $GLOBALS['q_transient_ttls'][$key]);
    return true;
}

// --- the per-request option cache -----------------------------------------
//
// WordPress remembers, for the rest of a request, which option names came back
// empty. A poll loop that does not clear that memory reads the same absence
// every time and never sees what another process has since written. These two
// model it: q_notoptions holds keys this request has already missed, and
// wp_cache_delete() is what forgets them.

$GLOBALS['q_notoptions'] = array();
$GLOBALS['q_cache_deletes'] = array();

/**
 * The two reads/writes the notoptions handling needs.
 *
 * Modelled on the same q_notoptions array wp_cache_delete() below clears, so a
 * test cannot pass because one half of the pair used a different store.
 */
function wp_cache_get($key, $group = '', $force = false, &$found = null) {
    if ($key === 'notoptions') {
        $found = true;
        return $GLOBALS['q_notoptions'];
    }

    $found = false;
    return false;
}
function wp_cache_set($key, $value, $group = '', $expire = 0) {
    if ($key === 'notoptions') {
        $GLOBALS['q_notoptions'] = is_array($value) ? $value : array();
    }
    return true;
}

function wp_cache_delete($key, $group = '') {
    $GLOBALS['q_cache_deletes'][] = $group . ':' . $key;

    if ($key === 'notoptions') {
        $GLOBALS['q_notoptions'] = array();
        return true;
    }

    $bare = preg_replace('/^_transient_(timeout_)?/', '', (string) $key);
    unset($GLOBALS['q_notoptions'][$bare]);
    return true;
}

/** Make a key behave as "this request already saw it missing". */
function queryra_mark_missed($key) {
    $GLOBALS['q_notoptions'][$key] = true;
}
function get_current_user_id() { return (int) $GLOBALS['q_user_id']; }

// --- assertions -----------------------------------------------------------

$GLOBALS['q_pass'] = 0;
$GLOBALS['q_fail'] = 0;

function check($label, $got, $want) {
    $ok = ($got === $want);
    $GLOBALS[$ok ? 'q_pass' : 'q_fail']++;
    printf("%s  %-62s got=%s want=%s\n", $ok ? 'PASS' : 'FAIL', $label,
        json_encode($got), json_encode($want));
}

function queryra_summary() {
    printf("\n%d passed, %d failed\n", $GLOBALS['q_pass'], $GLOBALS['q_fail']);
    exit($GLOBALS['q_fail'] > 0 ? 1 : 0);
}

/** Reset all stubbed state between scenarios inside one file. */
function queryra_reset($options = array()) {
    $GLOBALS['q_options']       = $options;
    $GLOBALS['q_taxonomies']    = array();
    $GLOBALS['q_terms']         = array();
    $GLOBALS['q_scheduled']     = array();
    $GLOBALS['q_get_posts']     = null;
    $GLOBALS['q_screen_id']     = null;
    $GLOBALS['q_network_admin'] = false;
    $GLOBALS['q_can_manage']    = true;
    $GLOBALS['q_transients']    = array();
    $GLOBALS['q_transient_ttls'] = array();
    $GLOBALS['q_notoptions']     = array();
    $GLOBALS['q_cache_deletes']  = array();
    $GLOBALS['q_user_id']       = 1;
    $GLOBALS['q_is_admin']      = true;
    $GLOBALS['q_filters']       = array();
    $GLOBALS['q_hooks']         = array();
    $GLOBALS['q_shortcodes']    = array();
    $GLOBALS['q_styles']        = array();
    $GLOBALS['q_scripts']       = array();
    $GLOBALS['q_inline']        = array();
    $_POST = array();
    $_GET  = array();
}
