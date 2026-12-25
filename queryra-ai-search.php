<?php
/**
 * Plugin Name: Queryra AI Search for WooCommerce – Semantic Search
 * Plugin URI: https://queryra.com
 * Description: Shoppers find products by describing what they need. Live suggestions plus AI search. Free to start.
 * Version: 1.5.9
 * Author: Queryra
 * Author URI: https://queryra.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: queryra-ai-search
 * Requires at least: 5.8
 * Requires PHP: 7.4
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Plugin constants
define('QUERYRA_VERSION', '1.5.9');
define('QUERYRA_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('QUERYRA_PLUGIN_URL', plugin_dir_url(__FILE__));
define('QUERYRA_PLUGIN_FILE', __FILE__);
define('QUERYRA_PLUGIN_BASENAME', plugin_basename(__FILE__));

// Include required files
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-api.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-ucp-checklist.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-onboarding.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-sync.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-admin.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-search.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-setup-wizard.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-deactivation-survey.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-analytics.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-llms.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-postmeta.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-dashboard-widget.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-notices.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-live-search.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-ucp.php';
require_once QUERYRA_PLUGIN_DIR . 'includes/integrations/class-queryra-integration-loader.php';

// WordPress 7.0+ optional integrations.
// Feature detection (not version check) — works even if WP backports
// these APIs to older releases or removes them in future versions.
if (function_exists('wp_register_ability')) {
    require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-abilities.php';
}
if (function_exists('wp_get_connector') || function_exists('wp_is_connector_registered')) {
    require_once QUERYRA_PLUGIN_DIR . 'includes/class-queryra-connector.php';
}

/**
 * Main Plugin Class
 */
class Queryra_Search {

    /**
     * Single instance
     */
    private static $instance = null;

    /**
     * Get instance
     */
    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Constructor
     */
    private function __construct() {
        // Initialize plugin
        add_action('plugins_loaded', array($this, 'init'));

        // Deferred activation ping — on wp_loaded, NOT plugins_loaded. Post
        // types (core `post`/`page` via create_initial_post_types, and
        // WooCommerce `product`) are registered on `init`, so anything
        // counting content earlier gets zeros: wp_count_posts() returns an
        // empty object for a post type that is not registered yet.
        add_action('wp_loaded', array($this, 'maybe_send_activation_event'));

        // Activation/deactivation hooks
        register_activation_hook(__FILE__, array($this, 'activate'));
        register_deactivation_hook(__FILE__, array($this, 'deactivate'));

        // Defensive guard: prevent destructive empty overwrites of a
        // working API key. The WordPress 7.0 AI plugin's Connectors UI
        // overwrites with an empty string when its credential validation
        // round-trip fails — silently wiping the user's working setup.
        // We block the empty write while keeping the previous value.
        // To intentionally clear the key, use the Settings tab (which
        // re-submits the field with its current value, not empty) or
        // WP-CLI: `wp option delete queryra_api_key`.
        add_filter('pre_update_option_queryra_api_key', array($this, 'guard_api_key_overwrite'), 10, 2);

        // Public validation hook. External code (third-party plugins,
        // AI agents, integration tests) can ask "is this API key valid?"
        // without touching plugin internals:
        //
        //     $result = apply_filters('queryra_validate_api_key', false, $candidate);
        //     // true on success, WP_Error on failure
        //
        // Reuses the existing Queryra_API::test_connection() flow so
        // validation behavior is identical everywhere.
        add_filter('queryra_validate_api_key', array($this, 'validate_api_key_filter'), 10, 2);

        // Self-validate the API key whenever the option changes (no matter
        // who wrote it: our Settings tab, WP-CLI, or a third-party UI like
        // the WP 7.0 Connectors screen — which shows a misleading error
        // because its validation flow does not know how to talk to Queryra).
        // We run our own check via Queryra_API::validate_key() and surface
        // a clear admin notice so the user always knows the real state.
        add_action('update_option_queryra_api_key', array($this, 'verify_api_key_after_save'), 10, 2);
        add_action('add_option_queryra_api_key',    array($this, 'verify_api_key_after_add'), 10, 2);
        add_action('admin_notices',                 array($this, 'maybe_render_api_key_notice'));

        // Result of the one-off index cleanup, reported once on Queryra's own
        // screens. One screen check, not two — a second, differently-worded
        // check of the same screen is how the deactivation survey ended up
        // loading its script where its modal never rendered.
        add_action('admin_notices', array($this, 'maybe_render_index_cleanup_notice'));
        add_action('admin_init',    array($this, 'maybe_dismiss_index_cleanup_notice'));

        // Standing state after the owner clears the key: AI search is off
        // until a new one is entered, and that is worth saying out loud.
        add_action('admin_notices', array($this, 'maybe_render_key_cleared_notice'));
        add_action('admin_init',    array($this, 'maybe_dismiss_key_cleared_notice'));

        // Server-sent notices (point 36). The channel exists for conditions the plugin
        // cannot work out locally — an account suspended, a key revoked on our side, an
        // index wedged in our own pipeline — because those reach the owner nowhere today.
        // Hooked here rather than in init(), since init() itself hangs off plugins_loaded.
        add_action('admin_notices', array('Queryra_Notices', 'render_server_notices'));
        add_action('admin_init',    array('Queryra_Notices', 'handle_notice_action'));

        // "Indexed, and switched off." Promoted out of the dashboard widget on
        // Rafał's decision of 30 Nov: it is the one state in the set where the shop
        // is fully set up and still not searching, so it must reach an owner who
        // never opens Queryra's own screen and never scrolls to the widget.
        // Registered AFTER the three above, which is also the order they print in,
        // and it stands down for every one of them — see ai_off_notice_applies().
        add_action('admin_notices', array($this, 'maybe_render_ai_off_notice'));
        add_action('admin_init',    array($this, 'maybe_handle_ai_off_action'));

        // LAZY validation safety net. The WP 7.0 Connectors UI writes the
        // API key directly to wp_options via $wpdb (bypassing update_option),
        // so our pre_update_option / update_option_* hooks never fire for
        // that save path. We catch it on the next admin page load by
        // comparing a hash of the current key against the last-validated
        // hash; if they differ, we run validate_key() and refresh the
        // transient. Net effect: works for ANY write path (Connectors UI,
        // WP-CLI, direct DB, future third parties).
        add_action('admin_init', array($this, 'maybe_lazy_validate_key'));

        // Floating notice on the WP 7.0 Connectors screen ONLY. The
        // Connectors React app covers the standard admin_notices area and
        // unconditionally shows a misleading "connected successfully" toast
        // even when our background validation says the key is invalid. We
        // overlay our own authoritative green/red notice on that screen so
        // the user always sees the truth. Status is read server-side from the
        // persisted queryra_api_key_validation option — no REST endpoint and
        // no polling (a global polling loop here previously caused a 429
        // cascade that broke admin assets on rate-limited hosts).
        add_action('admin_notices',         array($this, 'render_connectors_floating_notice'));
    }

    /**
     * Debug logger — fires only when WP_DEBUG is on.
     * Single helper so we can grep one prefix to follow the whole flow.
     */
    public static function log($msg) {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic output gated by WP_DEBUG; silent in production.
            error_log('[Queryra v' . QUERYRA_VERSION . '] ' . $msg);
        }
    }

    /**
     * Append plugin-tracked UTM parameters to queryra.com URLs.
     *
     * Used for any clickable link to queryra.com surfaced from the plugin
     * admin UI — settings buttons, setup wizard, Connectors metadata,
     * plugin row links, etc. Lets us identify which installs send traffic
     * to queryra.com via nginx-log UTM parsing.
     *
     * Behaviour:
     *  - Non-queryra.com URLs are returned unchanged (defensive guard so
     *    partner / external URLs are never modified accidentally).
     *  - URLs containing '/api/' are returned unchanged — those are
     *    backend HTTP API calls, not user-facing links.
     *  - utm_content carries the per-install UUID4 from
     *    queryra_instance_id (lazily generated by Queryra_Analytics on
     *    first event). When that option is missing, we emit the sentinel
     *    'pre-init' so the gap is visible in logs rather than silently
     *    dropping utm_content.
     *  - Sentinel discriminates legitimate "fresh install before first
     *    event" from genuine bugs (option lost, race condition, etc.).
     *
     * Output should still be passed through esc_url() at the echo point.
     *
     * @param string $url Absolute URL (typically https://queryra.com/...).
     * @return string Same URL with UTM appended, or unchanged if not eligible.
     */
    public static function tracked_url($url) {
        if (!is_string($url) || $url === '') {
            return $url;
        }
        if (strpos($url, 'queryra.com') === false) {
            return $url;
        }
        if (strpos($url, '/api/') !== false) {
            return $url;
        }

        $iid = get_option('queryra_instance_id', '');
        if (empty($iid)) {
            $iid = 'pre-init';
        }

        $sep = (strpos($url, '?') === false) ? '?' : '&';
        return $url . $sep . 'utm_source=b5361c6f&utm_content=' . rawurlencode($iid);
    }

    /**
     * How long to wait before re-validating a key whose last check failed.
     *
     * The retry used to be a flat 15 minutes with no end to it, on a filter
     * attached to global admin_init — so a key the API kept refusing bought
     * the owner a blocking request on every wp-admin screen, four times an
     * hour, indefinitely. An API that is refusing a key now will still refuse
     * it in six hours, so the interval grows and then stops growing.
     */
    const KEY_VALIDATION_BACKOFF = array(900, 3600, 21600, 86400);

    /**
     * Seconds allowed for a validation that nobody asked for.
     *
     * A save is a deliberate act and can afford the default 30; a background
     * re-check riding along on someone's page load cannot. Same budget the
     * search path uses.
     */
    const LAZY_VALIDATION_TIMEOUT = 8;

    /* ─────────────────────────────────────────────────────────────────
     * "Your records are indexed and AI search is switched off."
     * ───────────────────────────────────────────────────────────────── */

    /**
     * The three screens that notice may appear on, and no others.
     *
     * Wider than Queryra_Notices::SCREENS by exactly one, the plugins list, and
     * deliberately so: an owner who set the plugin up by hand and never came back
     * passes through plugins.php and nowhere else. It is NOT the wizard — a warning
     * box above step 1 of onboarding is the worst place for it, and a WordPress.org
     * reviewer is redirected onto that screen within the first ninety seconds.
     */
    const AI_OFF_SCREENS = array('dashboard', 'plugins', 'toplevel_page_queryra-search');

    /** How long a dismissal holds before the same state may speak again. */
    const AI_OFF_SNOOZE = 2592000;          // 30 days

    /** When the owner last put it away. Absent means never. */
    const AI_OFF_SNOOZE_OPTION = 'queryra_ai_off_snoozed';

    /** One-shot confirmation after the button is used. */
    const AI_OFF_DONE_TRANSIENT = 'queryra_ai_turned_on';

    /**
     * Reject empty overwrites of a previously-set API key — except a real one.
     *
     * The protection exists because masked displays get written back to
     * storage as credentials, and because a shared settings group used to make
     * options.php null out fields that merely lived on another tab. Neither of
     * those arrives as a submission of the Settings tab's own form with the
     * key field present and empty, so that one shape is let through. Without
     * it there is no way to disconnect a site: emptying the field silently
     * restored the old key.
     */
    public function guard_api_key_overwrite($new_value, $old_value) {
        self::log('pre_update_option_queryra_api_key — old_len=' . strlen((string)$old_value) . ' new_len=' . strlen((string)$new_value));

        if (trim((string) $new_value) !== '' || empty($old_value)) {
            return $new_value;
        }

        if (class_exists('Queryra_Admin') && Queryra_Admin::is_deliberate_key_clear()) {
            self::log('pre_update_option — ALLOWED deliberate clear from the Settings tab');
            return '';
        }

        self::log('pre_update_option — BLOCKED empty overwrite (preserving old key)');
        return $old_value;
    }

    /**
     * Default handler for the `queryra_validate_api_key` filter.
     * Returns true on success, WP_Error on failure.
     *
     * @param mixed  $result Previous filter value (unused — we always re-check).
     * @param string $key    Candidate API key.
     * @return true|WP_Error
     */
    public function validate_api_key_filter($result, $key) {
        $api = new Queryra_API();
        return $api->validate_key($key);
    }

    /**
     * Hook for update_option_queryra_api_key — only fires when value changed.
     */
    public function verify_api_key_after_save($old_value, $new_value) {
        self::log('HOOK update_option_queryra_api_key — old_len=' . strlen((string)$old_value) . ' new_len=' . strlen((string)$new_value));

        // An empty value can only get here through a deliberate clear — the
        // guard on pre_update_option turns every other empty write back. Flag
        // it so the owner is told plainly that AI search is now off, rather
        // than finding out from the search results.
        if (trim((string) $new_value) === '' && trim((string) $old_value) !== '') {
            update_option('queryra_api_key_cleared', 1, false);
            self::log('HOOK update_option_queryra_api_key — key cleared, notice flagged');
        } elseif (trim((string) $new_value) !== '') {
            delete_option('queryra_api_key_cleared');
        }

        $this->verify_api_key($new_value);
    }

    /**
     * Hook for add_option_queryra_api_key — fires when the option is first set.
     */
    public function verify_api_key_after_add($option_name, $value) {
        self::log('HOOK add_option_queryra_api_key — value_len=' . strlen((string)$value));
        $this->verify_api_key($value);
    }

    /**
     * Run our own validation on a freshly-saved key and store the result
     * in a short transient. The admin_notices hook picks it up and shows
     * a clear pass/fail message — giving the user authoritative feedback
     * regardless of what third-party UIs displayed at the moment of save.
     */
    /**
     * Identity of a validation RESULT: the key together with its outcome.
     *
     * This used to be md5($key) alone, computed once before the success/failure branch
     * and written identically by both. The notice renderer skips a result whose hash it
     * has already shown, so once a success had been shown for a key, the SAME key going
     * bad produced the same hash, matched the already-notified value, and the owner was
     * NEVER told their key had stopped working — the one notice that most needs to
     * arrive. Two comments in this file asserted the opposite.
     *
     * Named rather than inlined so the test suite exercises the real derivation instead
     * of a copy of it.
     *
     * @param string $key   The API key.
     * @param bool   $is_ok Whether validation succeeded.
     * @return string
     */
    public static function key_validation_hash($key, $is_ok) {
        return md5((string) $key . '|' . ($is_ok ? 'ok' : 'fail'));
    }

    private function verify_api_key($key, $timeout = 30) {
        self::log('verify_api_key() ENTER — key_len=' . strlen((string)$key) . ' timeout=' . (int) $timeout);

        if (empty($key)) {
            self::log('verify_api_key — empty key, clearing validation state');
            delete_option('queryra_api_key_validation');
            delete_option('queryra_api_key_validated_hash');
            delete_option('queryra_api_key_notified_hash');
            delete_option('queryra_api_key_validation_failures');
            // legacy transient cleanup (pre-1.4 path)
            delete_transient('queryra_api_key_status');
            return;
        }

        self::log('verify_api_key — instantiating Queryra_API');
        $api    = new Queryra_API();
        self::log('verify_api_key — calling validate_key()');
        $result = $api->validate_key($key, $timeout);
        self::log('verify_api_key — validate_key() returned: ' . (is_wp_error($result) ? 'WP_Error("' . $result->get_error_message() . '")' : ($result === true ? 'TRUE' : 'unexpected')));

        $hash = self::key_validation_hash($key, $result === true);

        if ($result === true) {
            $validation = array(
                'level'        => 'success',
                'message'      => __('API key verified successfully — Queryra is connected.', 'queryra-ai-search'),
                'validated_at' => time(),
                'key_hash'     => $hash,
            );
            delete_option('queryra_api_key_validation_failures');

            // This install now has a working key, and from here on it keeps
            // that status even if the key later expires or is cleared. It is
            // what opens automatic telemetry: nothing automatic leaves an
            // install that has never connected. Written here, in the branch
            // that proves it, rather than inferred from the validation option
            // later — that option is overwritten by the next failure.
            if (class_exists('Queryra_Analytics')) {
                Queryra_Analytics::mark_connected();
            }

            self::log('verify_api_key — SUCCESS, storing validation option');
        } else {
            $message = is_wp_error($result) ? $result->get_error_message() : __('Validation failed', 'queryra-ai-search');
            $validation = array(
                'level'        => 'error',
                'message'      => $message,
                'validated_at' => time(),
                'key_hash'     => $hash,
            );
            $failures = (int) get_option('queryra_api_key_validation_failures', 0) + 1;
            update_option('queryra_api_key_validation_failures', $failures, false);
            self::log('verify_api_key — ERROR (' . $failures . ' in a row), storing validation option message="' . $message . '"');

            // Emit telemetry — key validation failed. Tells us how many
            // customers paste wrong keys, how many keys expire, and the
            // distribution of error reasons. Helps tune the onboarding /
            // dashboard "Get API key" flow.
            if (class_exists('Queryra_Analytics')) {
                Queryra_Analytics::report_error(array(
                    'category' => 'key_validation',
                    'source'   => 'server',
                    'code'     => is_wp_error($result) ? $result->get_error_code() : 'unknown',
                    'error'    => mb_substr((string) $message, 0, 200),
                ));
            }
        }

        // PERSISTENT storage (not transient) so the status survives the
        // single-shot render in admin_notices. Lazy-validation hash uses
        // a separate option so we can detect key changes regardless of
        // whether the previous notice was already shown.
        update_option('queryra_api_key_validation', $validation, false);
        update_option('queryra_api_key_validated_hash', $hash, false);
        self::log('verify_api_key — stored validation + validated_hash');
        self::log('verify_api_key() EXIT');
    }

    /**
     * Lazy validation safety net. Compares md5(current key) against the
     * hash of the last key we validated. If they differ, the key was
     * changed via a write path that bypassed our update_option hooks
     * (most notably the WP 7.0 Connectors UI which uses direct $wpdb
     * writes). We catch up by running validate_key() now so the user
     * sees a correct status notice on this page load.
     *
     * Runs at most ONCE per request (static guard) and only on admin
     * (not on REST/AJAX/cron) to avoid HTTP storms.
     */
    /**
     * How long to wait before the next unsolicited re-validation.
     *
     * Walks KEY_VALIDATION_BACKOFF by the number of consecutive failures and
     * stays on the last step. The counter is reset by a success and by a key
     * change, so fixing the key is felt immediately.
     *
     * @return int Seconds
     */
    private static function key_validation_backoff() {
        $failures = (int) get_option('queryra_api_key_validation_failures', 0);
        $steps    = self::KEY_VALIDATION_BACKOFF;
        $index    = max(0, min($failures - 1, count($steps) - 1));

        return (int) $steps[$index];
    }

    public function maybe_lazy_validate_key() {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        // Only on real admin page loads — skip REST/AJAX/cron which can
        // each fire admin_init in some paths.
        if (wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }

        $key = get_option('queryra_api_key');
        if (empty($key)) {
            return;
        }

        $last_hash = (string) get_option('queryra_api_key_validated_hash', '');

        // Is this the SAME KEY as the one last validated?
        //
        // The stored hash does not answer that question directly: it is a
        // validation RESULT identity, key + outcome (see key_validation_hash),
        // because the notice renderer has to tell "this key went bad" apart
        // from "this key is still fine". Asking it "is it the same key" means
        // accepting either outcome for that key.
        //
        // This read used to compute md5($key) alone, which the writer stopped
        // producing when the outcome was folded into the hash. The two could
        // then never be equal, so everything below — the 15-minute retry, the
        // whole KEY_VALIDATION_BACKOFF schedule — was unreachable, and every
        // qualifying wp-admin page load paid for a blocking validation round
        // trip instead. Derived through the same function both times so the
        // two sides cannot drift apart again.
        $unchanged = $last_hash !== '' && (
            $last_hash === self::key_validation_hash($key, true)
            || $last_hash === self::key_validation_hash($key, false)
        );

        if ($unchanged) {
            // Key unchanged since last validation. A validation that
            // SUCCEEDED is not repeated at all — that is the common case, and
            // it is what makes a wp-admin page load free. A validation that
            // FAILED is retried on the KEY_VALIDATION_BACKOFF schedule
            // (15 min, 1 h, 6 h, then daily) — otherwise a transient network
            // blip during validation would brand a perfectly good key
            // "invalid" forever, since nothing re-checks until the key itself
            // changes.
            $validation = get_option('queryra_api_key_validation');
            if (!is_array($validation)
                || !isset($validation['level'])
                || $validation['level'] !== 'error'
            ) {
                return;
            }

            $since = time() - (isset($validation['validated_at']) ? (int) $validation['validated_at'] : 0);
            $wait  = self::key_validation_backoff();

            if ($since <= $wait) {
                return;
            }

            self::log('LAZY validate — previous validation errored ' . $since . 's ago, wait=' . $wait . 's, retrying');
            $this->verify_api_key($key, self::LAZY_VALIDATION_TIMEOUT);
            return;
        }

        self::log('LAZY validate — key changed (last_hash=' . substr($last_hash, 0, 8) . '), running verify_api_key()');

        // A different key is a fresh start: the old key's failures say nothing
        // about this one, and the owner who just changed it should not have to
        // wait out a backoff earned by the previous value.
        delete_option('queryra_api_key_validation_failures');

        $this->verify_api_key($key, self::LAZY_VALIDATION_TIMEOUT);
    }

    /**
     * Render a dismissible admin notice describing the current API key
     * validation status, if any was recorded by verify_api_key().
     */
    public function maybe_render_api_key_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }

        // Exact screen whitelist: Queryra's own page and the dashboard.
        //
        // This used to print on every wp-admin screen except Connectors — the post
        // editor, the plugins list, Settings, everywhere. Two of this plugin's notice
        // hooks were global like that, and a reviewer weighs the plugin's TOTAL admin
        // footprint, so adding a server-driven channel beside them is exactly what would
        // make him look. The whitelist also covers the Connectors screen for free, which
        // is what the removed special case was for: the floating overlay owns that page.
        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? $screen->id : '';

        if (!Queryra_Notices::is_notice_screen($screen_id)) {
            return;
        }

        $validation = get_option('queryra_api_key_validation');
        if (empty($validation) || empty($validation['level']) || empty($validation['message'])) {
            return;
        }
        if ($validation['level'] === 'unknown' || $validation['level'] === 'missing') {
            return;
        }

        // Single-shot per validation result: only render until the user has
        // seen this specific result once. The validation OPTION stays (so
        // REST and the floating overlay can still report status), but we
        // mark this hash as "notified" so we don't spam every page load.
        $notified_hash = (string) get_option('queryra_api_key_notified_hash', '');
        $current_hash  = isset($validation['key_hash']) ? $validation['key_hash'] : '';
        if ($notified_hash !== '' && $current_hash !== '' && $notified_hash === $current_hash) {
            // Already shown to the user for this exact key + result. Skip.
            return;
        }

        self::log('maybe_render_api_key_notice — rendering level=' . $validation['level'] . ' on screen=' . ($screen ? $screen->id : '?'));

        $is_success   = $validation['level'] === 'success';
        $level_class  = $is_success ? 'notice-success' : 'notice-error';

        // Same gauntlet as the notices channel: byte limit, UTF-8, bidi, tags, 300 chars.
        // This line printed the server's words with no limit and no tag stripping, and it
        // is the wider of the two doors, so closing only the new one would have been a
        // gesture rather than a threat model.
        $safe_message = class_exists('Queryra_Notices')
            ? Queryra_Notices::sanitize_message($validation['message'])
            : '';
        if ($safe_message === '') {
            $safe_message = $is_success
                ? __('the key was accepted.', 'queryra-ai-search')
                : __('the reason was not readable.', 'queryra-ai-search');
        }
        $settings_url = admin_url('admin.php?page=queryra-search&tab=settings');
        ?>
        <div class="notice <?php echo esc_attr($level_class); ?> is-dismissible">
            <p>
                <strong>Queryra:</strong>
                <?php if ($is_success): ?>
                    <?php echo esc_html($safe_message); ?>
                    <a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Open Queryra Settings →', 'queryra-ai-search'); ?></a>
                <?php else: ?>
                    <?php
                    printf(
                        /* translators: %s: error message returned by Queryra API */
                        esc_html__('The saved API key could not be verified — %s.', 'queryra-ai-search'),
                        esc_html($safe_message)
                    );
                    ?>
                    <a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Open Queryra Settings →', 'queryra-ai-search'); ?></a>
                <?php endif; ?>
            </p>
        </div>
        <?php

        // Mark this validation result as "shown" — the next render of the
        // same key+result will be skipped. The hash covers the key AND the
        // outcome, so a key that changes or a result that flips both produce
        // a different key_hash and a fresh notice. (It used to cover the key
        // only, which made the second half of that sentence untrue.)
        if ($current_hash !== '') {
            update_option('queryra_api_key_notified_hash', $current_hash, false);
            self::log('maybe_render_api_key_notice — marked notified_hash=' . substr($current_hash, 0, 8));
        }
    }

    /**
     * Initialize plugin
     */
    public function init() {
        // Initialize admin
        if (is_admin()) {
            new Queryra_Admin();
            new Queryra_Setup_Wizard();
            Queryra_Onboarding::init();
            new Queryra_Deactivation_Survey();

            // What visitors searched for, on the screen an owner actually opens.
            // Read-only and never runs a search, so it costs nothing from the plan.
            new Queryra_Dashboard_Widget();
        }

        // Run upgrade routine if version changed
        $this->maybe_upgrade();


        // Initialize sync
        new Queryra_Sync();

        // Initialize search integration (AI-powered search)
        new Queryra_Search_Integration();

        // Serve /llms.txt and /llms-full.txt for AI crawlers
        new Queryra_LLMS();

        // WordPress 7.0+ Abilities API — register Queryra semantic search
        // as a discoverable ability for AI agents.
        if (class_exists('Queryra_Abilities')) {
            new Queryra_Abilities();
        }

        // WordPress 7.0+ Connectors API — register Queryra in
        // Settings → Connectors alongside OpenAI/Anthropic/Google.
        if (class_exists('Queryra_Connector')) {
            new Queryra_Connector();
        }

        // Live search — instant product suggestions, matched in the shop.
        //
        // Constructed only when the owner switched it on, because the
        // constructor is what attaches the hooks: with the toggle off there is
        // no callback that could reach the front end, which is what makes
        // "off means not one new byte on the shop's pages" mechanical rather
        // than a promise. No key is needed; the suggestions are the shop's own
        // data (see Queryra_Live_Search for why only the AI row needs one).
        if (Queryra_Live_Search::is_enabled()) {
            new Queryra_Live_Search();
        } else {
            // The shortcode outlives the switch. An owner who placed
            // [queryra_search] and later turned suggestions off was left with
            // those words printed on the page; now it stays a plain search box.
            // Still nothing on any page that does not carry the shortcode.
            add_shortcode('queryra_search', array('Queryra_Live_Search', 'shortcode'));
        }

        // Queryra results for WooCommerce AI shopping (UCP), attached on
        // `init` rather than here.
        //
        // Asking whether the feature is on goes through WooCommerce's
        // FeaturesUtil, and WooCommerce builds its feature list with
        // translated names. Asking during `plugins_loaded` therefore loads the
        // `woocommerce` text domain before `init`, which WordPress 6.7 reports
        // as a mistake — and on a site that displays notices that output
        // arrives before `wp_redirect()`, so saving a settings page looks like
        // it did nothing at all. Nothing is lost by waiting: every hook the
        // class attaches (the REST callback, `admin_init`, the notices, the
        // line on WooCommerce's own screen) fires after `init`.
        add_action('init', array($this, 'init_ucp'));

        // Third-party plugin integrations (B2BKing, etc.). The loader only
        // pulls in an integration when its target plugin is active, so sites
        // without those plugins parse zero integration code. We run on
        // plugins_loaded (this init) so all other plugins are already loaded.
        $integration_loader = new Queryra_Integration_Loader();
        $integration_loader->load();

        // Frontend fingerprint: enqueue stylesheet + generator meta tag
        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_assets'));
        add_action('wp_head', array($this, 'output_generator_meta'), 1);
    }

    /**
     * Attach the WooCommerce AI shopping module, on `init`.
     *
     * Every store that has WooCommerce, not only those already serving the
     * routes: the setup steps have to be reachable before AI shopping is on,
     * and the class decides per hook what a store can use. A blog parses the
     * file and attaches nothing. The owner's own switch is checked inside, not
     * here: the class counts AI shopping searches even while it is off, which
     * is the only way an owner can find out that anything is asking.
     *
     * @return void
     */
    public function init_ucp() {
        if (class_exists('WooCommerce')) {
            new Queryra_UCP();
        }
    }

    /**
     * Enqueue a minimal frontend stylesheet so the plugin is discoverable
     * by WordPress ecosystem crawlers (themesinfo, WPHive, Wappalyzer).
     */
    public function enqueue_frontend_assets() {
        wp_enqueue_style(
            'queryra-ai-search',
            QUERYRA_PLUGIN_URL . 'css/queryra.css',
            array(),
            QUERYRA_VERSION
        );
    }

    /**
     * Output generator meta tag so detection tools (BuiltWith, Wappalyzer)
     * can fingerprint the plugin and its version.
     */
    public function output_generator_meta() {
        echo '<meta name="generator" content="Queryra AI Search ' . esc_attr(QUERYRA_VERSION) . '" />' . "\n";
    }

    /**
     * Send the deferred activation event.
     *
     * Two timing problems are solved here:
     *  1. The activation request redirects and exits right after the
     *     activation hook, which on some hosts kills the non-blocking
     *     analytics request before it leaves the box — so activate() only
     *     raises a flag and the event is sent on a later request.
     *  2. This must run on `wp_loaded`, i.e. AFTER `init`, because post
     *     types are registered on `init` (core post/page at priority 0,
     *     WooCommerce `product` at 5). Firing earlier reports zero posts,
     *     pages and products for every activation.
     *
     * Delete-before-send keeps a concurrent request from double-firing.
     */
    public function maybe_send_activation_event() {
        if (!get_option('queryra_pending_activation_event')) {
            return;
        }

        // Nothing automatic leaves an install that has never had a working
        // key — so HOLD the flag instead of spending it. The activation is
        // then reported on the first request after the key starts working,
        // which is also what makes a reinstall visible: the kept key is
        // re-validated on the next admin page load, and the activation this
        // flag stands for goes out right after. Deleting it here, as this
        // method used to unconditionally, would have dropped the event for
        // good on exactly the installs that later became customers.
        if (!Queryra_Analytics::install_is_connected()) {
            return;
        }

        // Delete BEFORE sending: two concurrent requests must not both fire.
        delete_option('queryra_pending_activation_event');

        // The install-source fields ride INSIDE meta: a field at the top level
        // of the payload is dropped by the API without a word, and a new event
        // name would be refused outright. An install activated before 1.5.7
        // has nothing recorded and sends none of the three keys, rather than
        // reporting an absence it never measured.
        Queryra_Analytics::track('plugin_activated', Queryra_Analytics::install_source_meta());
    }

    /**
     * Run one-time upgrade tasks when plugin version changes.
     */
    /**
     * Say that AI search is off because the key was removed.
     *
     * Not a one-shot: this describes a standing state, so it holds until a key
     * is entered or the owner acknowledges it. Clearing the key is sometimes
     * exactly what someone meant to do, which is why it can be dismissed
     * without entering anything.
     */
    public function maybe_render_key_cleared_notice() {
        if (!get_option('queryra_api_key_cleared') || !current_user_can('manage_options')) {
            return;
        }

        // Same whitelist. This renderer had no screen check whatsoever.
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!Queryra_Notices::is_notice_screen($screen ? $screen->id : '')) {
            return;
        }

        // A key is back — the state this notice describes is over.
        if (get_option('queryra_api_key')) {
            delete_option('queryra_api_key_cleared');
            return;
        }

        $settings_url = admin_url('admin.php?page=queryra-search&tab=settings');
        $dismiss      = wp_nonce_url(
            add_query_arg('queryra_dismiss_key_cleared', '1'),
            'queryra_dismiss_key_cleared'
        );
        ?>
        <div class="notice notice-warning">
            <p>
                <strong>Queryra:</strong>
                <?php esc_html_e('The API key has been removed, so AI search is switched off and WordPress is handling search on its own. Enter a key to turn it back on.', 'queryra-ai-search'); ?>
                <a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Open Queryra Settings →', 'queryra-ai-search'); ?></a>
            </p>
            <p><a href="<?php echo esc_url($dismiss); ?>"><?php esc_html_e('Dismiss', 'queryra-ai-search'); ?></a></p>
        </div>
        <?php
    }

    /**
     * Acknowledge the cleared-key notice without entering a key.
     */
    public function maybe_dismiss_key_cleared_notice() {
        if (empty($_GET['queryra_dismiss_key_cleared'])) {
            return;
        }

        if (!current_user_can('manage_options')
            || !check_admin_referer('queryra_dismiss_key_cleared')
        ) {
            return;
        }

        delete_option('queryra_api_key_cleared');

        wp_safe_redirect(remove_query_arg(array('queryra_dismiss_key_cleared', '_wpnonce')));
        exit;
    }

    /**
     * Would the API-key verdict notice print on this page view?
     *
     * Asked rather than guessed, because the two notices answer the same question
     * — "is search working?" — and a broken key is the better answer whenever both
     * are true. The conditions below mirror maybe_render_api_key_notice() exactly;
     * if that method's gate changes, this one has to change with it.
     *
     * @return bool
     */
    private function api_key_notice_pending() {
        $validation = get_option('queryra_api_key_validation');

        if (empty($validation) || empty($validation['level']) || empty($validation['message'])) {
            return false;
        }
        if ($validation['level'] === 'unknown' || $validation['level'] === 'missing') {
            return false;
        }

        $notified = (string) get_option('queryra_api_key_notified_hash', '');
        $current  = isset($validation['key_hash']) ? $validation['key_hash'] : '';

        // Already shown once for this exact key and verdict.
        if ($notified !== '' && $current !== '' && $notified === $current) {
            return false;
        }

        return true;
    }

    /**
     * Should the "indexed, and switched off" notice print?
     *
     * Pure: no WordPress call, so the whole condition table is testable without a
     * stub, the same shape and the same reason as
     * Queryra_Dashboard_Widget::boxes(). The caller below gathers the facts.
     *
     * @param array $s screen, network_admin, has_key, ai_on, synced, snoozed_at,
     *                 now, key_cleared, key_notice_pending, server_notice,
     *                 cleanup_report
     * @return bool
     */
    public static function ai_off_state_applies(array $s) {
        // Screens. Three, exactly, and the membership test is here rather than at
        // the call site so the list cannot be widened by accident somewhere else.
        if (!isset($s['screen']) || !in_array($s['screen'], self::AI_OFF_SCREENS, true)) {
            return false;
        }
        if (!empty($s['network_admin'])) {
            return false;
        }

        // The state itself: connected, something indexed, switch off.
        if (empty($s['has_key'])) {
            return false;
        }
        if (!empty($s['ai_on'])) {
            return false;
        }
        if (!isset($s['synced']) || $s['synced'] === null) {
            return false;   // nothing known; silence beats a guess
        }
        if ((int) $s['synced'] < 1) {
            return false;   // the index is the first problem, and the widget says so
        }

        // Put away by hand, and not yet back.
        $snoozed = isset($s['snoozed_at']) ? (int) $s['snoozed_at'] : 0;
        $now     = isset($s['now']) ? (int) $s['now'] : 0;
        if ($snoozed > 0 && ($now - $snoozed) < self::AI_OFF_SNOOZE) {
            return false;
        }

        // At most one Queryra notice on a screen, and this one is the lowest
        // priority of the four. A key that will not validate, a key the owner
        // cleared, the one-off index cleanup report and an error sent from our own
        // API all describe something more urgent than a switch, and three of them
        // describe a reason the switch would not help anyway.
        if (!empty($s['key_cleared']) || !empty($s['key_notice_pending']) || !empty($s['server_notice'])) {
            return false;
        }
        // The cleanup report is scoped to Queryra's own screens by a substring test
        // on the screen id, so it can only collide there.
        if (!empty($s['cleanup_report']) && strpos($s['screen'], 'queryra') !== false) {
            return false;
        }

        return true;
    }

    /**
     * The same question, asked of this WordPress install.
     *
     * Every read is local. No HTTP, and deliberately so: this runs on
     * admin_notices, which fires on page views the owner did not ask us anything on.
     *
     * @param string $screen_id
     * @return bool
     */
    private function ai_off_notice_applies($screen_id) {
        if (!current_user_can('manage_options')) {
            return false;
        }

        // The same no-network cascade the dashboard widget uses, so the notice and
        // the widget on one screen can never read two different sets of figures.
        // Falls back to the stored option where that class is not loaded.
        $stats = class_exists('Queryra_Dashboard_Widget')
            ? Queryra_Dashboard_Widget::cached_account()
            : get_option('queryra_cached_stats');

        return self::ai_off_state_applies(array(
            'screen'             => $screen_id,
            'network_admin'      => function_exists('is_network_admin') && is_network_admin(),
            'has_key'            => (bool) get_option('queryra_api_key'),
            'ai_on'              => get_option('queryra_ai_search', '0') === '1',
            'synced'             => (is_array($stats) && isset($stats['synced_records']))
                ? (int) $stats['synced_records'] : null,
            'snoozed_at'         => (int) get_option(self::AI_OFF_SNOOZE_OPTION, 0),
            'now'                => time(),
            'key_cleared'        => (bool) get_option('queryra_api_key_cleared'),
            'key_notice_pending' => $this->api_key_notice_pending(),
            'server_notice'      => class_exists('Queryra_Notices')
                && Queryra_Notices::items_for($screen_id) !== array(),
            'cleanup_report'     => (int) get_option('queryra_index_cleanup_removed', 0) > 0
                || (int) get_option('queryra_index_cleanup_failed', 0) > 0,
        ));
    }

    /**
     * The notice, and the one-line confirmation that replaces it once it is used.
     */
    public function maybe_render_ai_off_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? $screen->id : '';

        if (!in_array($screen_id, self::AI_OFF_SCREENS, true)) {
            return;
        }

        // One sentence, once, on the screen the owner pressed the button from.
        if (get_transient(self::AI_OFF_DONE_TRANSIENT)) {
            delete_transient(self::AI_OFF_DONE_TRANSIENT);
            ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <strong>Queryra:</strong>
                    <?php esc_html_e('AI search is on for your visitors.', 'queryra-ai-search'); ?>
                </p>
            </div>
            <?php
            return;
        }

        if (!$this->ai_off_notice_applies($screen_id)) {
            return;
        }

        $stats  = class_exists('Queryra_Dashboard_Widget')
            ? Queryra_Dashboard_Widget::cached_account()
            : get_option('queryra_cached_stats');
        $synced = (int) $stats['synced_records'];

        $on = wp_nonce_url(
            add_query_arg('queryra_ai_on', '1', $this->ai_off_return_url($screen_id)),
            'queryra_ai_on'
        );
        $put_away = wp_nonce_url(
            add_query_arg('queryra_ai_off_dismiss', '1', $this->ai_off_return_url($screen_id)),
            'queryra_ai_off_dismiss'
        );
        $settings = admin_url('admin.php?page=queryra-search&tab=settings');
        ?>
        <div class="notice notice-warning">
            <p>
                <?php echo esc_html(sprintf(
                    /* translators: %s: how many records are indexed. */
                    __('Queryra: your %s records are imported and indexed, but AI search is switched off, so visitors still get standard WordPress search.', 'queryra-ai-search'),
                    number_format_i18n($synced)
                )); ?>
            </p>
            <p>
                <a href="<?php echo esc_url($on); ?>" class="button button-primary"><?php esc_html_e('Turn on AI search', 'queryra-ai-search'); ?></a>
                <a href="<?php echo esc_url($settings); ?>" style="margin-left: 10px;"><?php esc_html_e('Settings', 'queryra-ai-search'); ?></a>
                <a href="<?php echo esc_url($put_away); ?>" style="margin-left: 10px; color: #646970;"><?php esc_html_e('Dismiss', 'queryra-ai-search'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Where the two links come back to.
     *
     * Built from the screen id rather than from REQUEST_URI, for the reason
     * Queryra_Notices::dismiss_url() gives: a bare add_query_arg() would carry
     * settings-updated=true along, and the settings screen treats that as a reason
     * to bypass its snapshot and make two fresh ten-second API calls.
     *
     * @param string $screen_id
     * @return string
     */
    private function ai_off_return_url($screen_id) {
        if ($screen_id === 'plugins') {
            return admin_url('plugins.php');
        }
        if ($screen_id === 'dashboard') {
            return admin_url('index.php');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads which tab is being displayed, while rendering, to build a link back to it. There is no submission here to verify; sanitize_key() reduces the value to [a-z0-9_-] before it reaches a URL.
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key($_GET['tab']) : '';

        return admin_url('admin.php?page=queryra-search' . ($tab !== '' ? '&tab=' . $tab : ''));
    }

    /**
     * Turn AI search on. The one place in the plugin that does.
     *
     * Two buttons reach it: the one at the end of the Setup Wizard and the one in
     * the dashboard notice. Both are a click by somebody holding manage_options,
     * and neither is anything else — nothing in the plugin flips this switch on
     * its own, at activation, during the wizard's own steps, or on upgrade. That
     * is the whole reason this is a function rather than two copies of the same
     * three lines: the rule "only an owner's click turns AI search on" is only
     * checkable if there is one place to check.
     *
     * The nonce stays at each door rather than moving in here, for two reasons.
     * The notice's link needs check_admin_referer(), which verifies the referer
     * as well as the token, while the wizard's AJAX call needs
     * check_ajax_referer() and a JSON answer instead of a die(-1). And PHPCS's
     * NonceVerification sniff — which is what Plugin Check runs — looks for the
     * check in the same function body that reads $_GET or $_POST, so hiding it
     * behind a helper would turn a correct guard into a warning.
     *
     * @return bool true when the switch is on after this call.
     */
    public static function turn_ai_search_on() {
        if (!current_user_can('manage_options')) {
            return false;
        }

        update_option('queryra_ai_search', '1');

        // A dismissal is a statement about a state the owner has now left, so it
        // must not outlive it: without this, turning AI search on and off again
        // inside the month would leave the notice silent about the second time.
        delete_option(self::AI_OFF_SNOOZE_OPTION);

        self::log('ai search turned on by the owner');

        return self::ai_search_is_on(get_option('queryra_ai_search', '0'));
    }

    /**
     * Is this stored value the switch in its "on" position?
     *
     * Two shapes mean on, and the reason is worth writing down, because the
     * obvious === '1' is wrong in exactly one place: here.
     *
     * queryra_ai_search is registered with rest_sanitize_boolean() as its
     * sanitiser, so update_option() stores boolean true in the option cache for
     * the remainder of the request that wrote it, while the row itself holds
     * '1' and every later request reads back the string. Checking === '1'
     * immediately after the write therefore says the write failed when it
     * succeeded — which is what the wizard's button did on a live install on
     * 1 December 2026: it turned AI search on and then told the owner it could
     * not. The unit suite could not see it, because its stubs have no
     * sanitize_option filter.
     *
     * Everywhere else in the plugin reads the switch on a later request, where
     * it is the string, so === '1' stays correct there and is left alone.
     *
     * @param mixed $value Whatever get_option() handed back.
     * @return bool
     */
    public static function ai_search_is_on($value) {
        return $value === '1' || $value === true || $value === 1;
    }

    /**
     * The button and the dismissal.
     *
     * Deliberately not screen-gated: the redirect may land anywhere. Gated by
     * capability and by an action-scoped nonce, which is the whole of what either
     * of these two writes needs.
     */
    public function maybe_handle_ai_off_action() {
        if (!current_user_can('manage_options')) {
            return;
        }

        if (!empty($_GET['queryra_ai_on'])) {
            check_admin_referer('queryra_ai_on');

            self::turn_ai_search_on();

            // Short, because it only has to survive the redirect that follows.
            set_transient(self::AI_OFF_DONE_TRANSIENT, 1, MINUTE_IN_SECONDS);

            wp_safe_redirect(remove_query_arg(array('queryra_ai_on', '_wpnonce')));
            exit;
        }

        if (!empty($_GET['queryra_ai_off_dismiss'])) {
            check_admin_referer('queryra_ai_off_dismiss');

            update_option(self::AI_OFF_SNOOZE_OPTION, time(), false);

            wp_safe_redirect(remove_query_arg(array('queryra_ai_off_dismiss', '_wpnonce')));
            exit;
        }
    }

    /**
     * Report the one-off index cleanup, until the owner dismisses it.
     *
     * Persisted rather than transient: this says content was taken out of
     * search, which is worth seeing even if nobody was in the admin the minute
     * it ran.
     */
    public function maybe_render_index_cleanup_notice() {
        $removed = (int) get_option('queryra_index_cleanup_removed', 0);
        $failed  = (int) get_option('queryra_index_cleanup_failed', 0);
        $capped  = (int) get_option('queryra_index_cleanup_capped', 0);

        if ($removed < 1 && $failed < 1) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || strpos($screen->id, 'queryra') === false) {
            return;
        }

        $lines = array();

        if ($removed > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of records removed from the search index. */
                _n(
                    'Removed %d record that should not have been searchable: content behind a password, or a product you excluded from search results.',
                    'Removed %d records that should not have been searchable: content behind a password, or products you excluded from search results.',
                    $removed,
                    'queryra-ai-search'
                ),
                $removed
            );
        }

        if ($failed > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of records that could not be removed. */
                _n(
                    '%d record could not be removed because the API did not answer. Re-import from the Sync tab to finish the job.',
                    '%d records could not be removed because the API did not answer. Re-import from the Sync tab to finish the job.',
                    $failed,
                    'queryra-ai-search'
                ),
                $failed
            );
        }

        if ($capped > 0) {
            $lines[] = sprintf(
                /* translators: %d: number of further records left for a re-import. */
                _n(
                    '%d further record was left for a re-import.',
                    '%d further records were left for a re-import.',
                    $capped,
                    'queryra-ai-search'
                ),
                $capped
            );
        }

        $dismiss = wp_nonce_url(
            add_query_arg('queryra_dismiss_cleanup', '1'),
            'queryra_dismiss_cleanup'
        );

        printf(
            '<div class="notice notice-%s"><p>%s</p><p><a href="%s">%s</a></p></div>',
            $failed > 0 ? 'warning' : 'success',
            esc_html(implode(' ', $lines)),
            esc_url($dismiss),
            esc_html__('Dismiss', 'queryra-ai-search')
        );
    }

    /**
     * Clear the cleanup result once the owner has read it.
     */
    public function maybe_dismiss_index_cleanup_notice() {
        if (empty($_GET['queryra_dismiss_cleanup'])) {
            return;
        }

        if (!current_user_can('manage_options')
            || !check_admin_referer('queryra_dismiss_cleanup')
        ) {
            return;
        }

        delete_option('queryra_index_cleanup_removed');
        delete_option('queryra_index_cleanup_failed');
        delete_option('queryra_index_cleanup_capped');

        wp_safe_redirect(remove_query_arg(array('queryra_dismiss_cleanup', '_wpnonce')));
        exit;
    }

    private function maybe_upgrade() {
        $stored_version = get_option('queryra_plugin_version', '0');

        if (version_compare($stored_version, QUERYRA_VERSION, '>=')) {
            return;
        }

        // 1.1.6: ping status to register instance_id and plugin_type
        if (version_compare($stored_version, '1.1.6', '<') && get_option('queryra_api_key')) {
            $api = new Queryra_API();
            $api->get_status();
        }

        // 1.5.1: heal a cache duration that a bug set to 0 ("Disabled").
        // Every settings tab posts to one settings group, and the cache
        // duration field only existed on the Cache tab — so options.php
        // wrote an empty value over it whenever any other tab was saved,
        // and intval(null) made that 0. Sites ended up sending an API call
        // for every single search without ever choosing that.
        //
        // A deliberate "Disabled" is indistinguishable from a bug-zeroed
        // one, so this restores the default for both. The trade is
        // deliberate: leaving it costs quota, speed and backend load on
        // every affected site and is invisible to the owner, while undoing
        // it is one click on the Cache tab. Documented in the changelog and
        // the upgrade notice. Runs once — sites already on 1.5.1+ are
        // untouched, and a fresh install has no stored value to heal.
        if (version_compare($stored_version, '1.5.1', '<')
            && (int) get_option('queryra_cache_duration', 86400) === 0
        ) {
            update_option('queryra_cache_duration', 86400);
            self::log('upgrade 1.5.1 — cache duration was 0 (bug), restored to 86400');
        }

        // 1.5.6: take back records that should never have been sent — posts
        // behind a password, and products the owner excluded from search.
        // Scheduled rather than run inline because this fires on an admin page
        // load, and a run of delete calls does not belong in someone's page
        // render. The fresh-install case is decided inside the predicate, not
        // here: see Queryra_Sync::should_schedule_index_cleanup().
        if (Queryra_Sync::should_schedule_index_cleanup(
                $stored_version,
                (bool) get_option('queryra_api_key'),
                (bool) get_option('queryra_index_cleanup_done')
            )
            && !wp_next_scheduled('queryra_index_cleanup')
        ) {
            wp_schedule_single_event(time() + 120, 'queryra_index_cleanup');
            self::log('upgrade 1.5.6 — index cleanup scheduled');
        }

        update_option('queryra_plugin_version', QUERYRA_VERSION);
    }

    /**
     * Activation
     */
    public function activate() {
        // Set default options
        if (!get_option('queryra_api_key')) {
            add_option('queryra_api_key', '');
        }
        if (!get_option('queryra_api_url')) {
            add_option('queryra_api_url', 'https://queryra.com');
        }
        if (!get_option('queryra_enabled')) {
            add_option('queryra_enabled', '1'); // Enabled by default
        }
        if (!get_option('queryra_auto_sync')) {
            add_option('queryra_auto_sync', '1');
        }
        if (!get_option('queryra_ai_search')) {
            add_option('queryra_ai_search', '0'); // Disabled by default
        }
        if (!get_option('queryra_post_types')) {
            add_option('queryra_post_types', array('post', 'page'));
        }

        // Activation → send the user to the wizard. That is also where the
        // setup survey is shown, so this redirect is what makes the question
        // appear right after activating.
        set_transient('queryra_activation_redirect', true, 30);

        // Flush rewrite rules
        flush_rewrite_rules();

        // Track activation (anonymous) — DEFERRED. The activation request
        // redirects and exits almost immediately after this hook, which on
        // some hosts (local Docker, slow TLS) kills the non-blocking
        // analytics request before it ever leaves the box — activations
        // were silently missing from the events panel. Flag it here and
        // send on the first normal request instead (see init()).
        update_option('queryra_pending_activation_event', 1);

        // Where this activation came from — read HERE and nowhere else,
        // because this is the request that still carries the Referer naming
        // the wp-admin screen the owner clicked "Activate" on. By the time the
        // deferred event above goes out, that is long gone. Writes once and
        // never overwrites, so a later activation from the Plugins list cannot
        // erase the real first source.
        Queryra_Analytics::record_install_source();
    }

    /**
     * Deactivation
     */
    public function deactivate() {
        // feedback_status distinguishes HOW the deactivation happened
        // (spec 2026-07-20, Part I item 3):
        //   submitted — survey modal filled and sent (answer went separately
        //               via the deactivation_feedback event),
        //   skipped   — modal shown, user clicked "Skip & Deactivate",
        //   not_shown — no flag on the request: WP-CLI, bulk action, update
        //               (the plugins-page modal never existed).
        // The flag rides the deactivation request itself — a transmission
        // that happens regardless of the modal — so a skip sends interaction
        // STATE only, never a survey answer (Guideline 7 boundary).
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only telemetry state; the deactivation request itself is nonce-verified by core.
        $fb = isset($_GET['queryra_fb']) ? sanitize_key(wp_unslash($_GET['queryra_fb'])) : '';
        $feedback_status = in_array($fb, array('submitted', 'skipped'), true) ? $fb : 'not_shown';

        // Track deactivation (anonymous)
        Queryra_Analytics::track('plugin_deactivated', array(
            'feedback_status' => $feedback_status,
        ));

        // Clear the "setup survey already handled" flag. No survey data is
        // stored on the site — only this flag — and dropping it here means a
        // deactivate/activate cycle asks the question again.
        delete_option('queryra_site_profile_done');

        wp_clear_scheduled_hook(Queryra_Search_Integration::RECHECK_HOOK);

        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
     * Render a floating notice overlay on the WP 7.0 Connectors screen ONLY.
     * The React-driven Connectors UI covers the standard admin_notices area
     * and unconditionally shows a misleading "connected successfully" toast.
     * We read the validation status server-side and inject it once, then
     * render green/red status on top so the user always sees the
     * authoritative result. No REST endpoint, no polling.
     */
    public function render_connectors_floating_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }

        // GATE: emit ONLY on the WP 7.0 Connectors screen. That screen is the
        // one place the React UI hides the standard admin_notices area and
        // shows a misleading toast we must correct. Emitting anywhere else put
        // this script (previously with a REST-polling loop) on every admin
        // page including the post editor — a production incident on
        // rate-limited hosts (429 cascade → broken jQuery/editor assets).
        // Match by screen id AND URL: WP/ai registers the screen under
        // different parents across releases.
        $screen      = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id   = $screen ? $screen->id : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection, no state change
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        // 'options-connectors' is the one that actually matches a released
        // WordPress. Core serves the screen from wp-admin/options-connectors.php,
        // registered in menu.php as a submenu of Settings, in 7.0, 7.1 and 7.2
        // alike — so get_current_screen()->id is 'options-connectors' and the
        // URL carries no page= argument at all. The four ids below are the
        // shapes a ?page=connectors submenu would have produced; none of them
        // ever fired, which is why this notice had never appeared on any
        // version. They stay in case the screen moves again.
        $known_ids   = array('options-connectors', 'settings_page_connectors', 'toplevel_page_connectors', 'ai_page_connectors', 'connectors');
        $is_connectors_screen =
            in_array($screen_id, $known_ids, true) ||
            (strpos($request_uri, 'page=connectors') !== false);

        if (!$is_connectors_screen) {
            return;
        }

        // Authoritative status, read SERVER-SIDE from the persisted validation
        // option and injected into the page once. No REST endpoint, no
        // polling, no setInterval. (Same shape the old REST handler returned.)
        $validation = get_option('queryra_api_key_validation');
        if (empty($validation) || empty($validation['level'])) {
            $status = array(
                'level'   => get_option('queryra_api_key') ? 'unknown' : 'missing',
                'message' => '',
            );
        } else {
            $status = array(
                'level'    => $validation['level'],
                'message'  => isset($validation['message']) ? $validation['message'] : '',
                'key_hash' => isset($validation['key_hash']) ? $validation['key_hash'] : null,
            );
        }

        self::log('render_connectors_floating_notice — Connectors screen, level=' . $status['level']);

        $settings_url = esc_url(admin_url('admin.php?page=queryra-search&tab=settings'));
        $debug_flag   = defined('WP_DEBUG') && WP_DEBUG;
        ?>
        <div id="queryra-connectors-floating-notice" style="display:none;"></div>
        <script>
        (function() {
            var INITIAL_STATUS = <?php echo wp_json_encode($status); ?>;
            var SETTINGS_URL   = <?php echo wp_json_encode($settings_url); ?>;
            var DEBUG          = <?php echo wp_json_encode($debug_flag); ?>;
            var PREFIX         = '[Queryra JS]';

            // Console logging only when WP_DEBUG is on — silent in production.
            function log() {
                if (DEBUG && window.console && console.log) {
                    var args = Array.prototype.slice.call(arguments);
                    args.unshift(PREFIX);
                    console.log.apply(console, args);
                }
            }

            var el = document.getElementById('queryra-connectors-floating-notice');
            if (!el) {
                log('init — ERROR: floating notice element not found in DOM');
                return;
            }

            // ====================================================================
            // Persistent dismiss state via localStorage. Key = validation key_hash,
            // so a NEW validation result (key changed or status flipped) shows
            // again automatically, but the same result the user already saw and
            // dismissed stays hidden across page loads.
            // ====================================================================
            function getDismissedHash() {
                try { return localStorage.getItem('queryra_floating_dismissed') || ''; }
                catch (e) { return ''; }
            }
            function setDismissedHash(h) {
                try { localStorage.setItem('queryra_floating_dismissed', h); }
                catch (e) { /* private mode etc — non-fatal */ }
            }

            // Auto-dismiss timer for success notices (errors stay until dismissed).
            var autoDismissTimer = null;

            function showFloatingNotice(status) {
                if (!status || !status.level || status.level === 'unknown' || status.level === 'missing') {
                    el.style.display = 'none';
                    return;
                }

                // If the user already dismissed THIS exact validation result, stay hidden.
                var hash = status.key_hash || (status.level + ':' + (status.message || ''));
                if (getDismissedHash() === hash) {
                    log('showFloatingNotice — user previously dismissed this status (hash=' + hash.slice(0, 8) + '), skipping');
                    el.style.display = 'none';
                    return;
                }

                var isError = status.level === 'error';
                var bg      = isError ? '#dc3232' : '#46b450';
                var icon    = isError ? '⚠' : '✓';
                var prefix  = isError ? 'API key invalid' : 'API key verified';
                var msg     = status.message || '';

                el.style.cssText = [
                    'position:fixed','top:46px','right:20px','z-index:999999',
                    'padding:14px 18px','border-radius:6px','background:' + bg,
                    'color:#fff','box-shadow:0 4px 14px rgba(0,0,0,0.2)',
                    'max-width:420px','font-size:13px','line-height:1.5','display:block',
                    'transition:opacity 0.4s ease'
                ].join(';');

                el.innerHTML =
                    '<div style="display:flex;align-items:flex-start;gap:8px;">' +
                        '<span style="font-size:18px;line-height:1;">' + icon + '</span>' +
                        '<div style="flex:1;">' +
                            '<strong>Queryra: ' + prefix + '</strong>' +
                            (msg ? ' &mdash; ' + escapeHtml(msg) : '') +
                            ' <a href="' + SETTINGS_URL + '" style="color:#fff;text-decoration:underline;">Open Queryra Settings &rarr;</a>' +
                        '</div>' +
                        '<span class="queryra-dismiss" style="cursor:pointer;font-size:18px;line-height:1;opacity:0.8;" title="Dismiss">&times;</span>' +
                    '</div>';

                // Click × → persist dismiss for this hash, hide notice.
                var dismissBtn = el.querySelector('.queryra-dismiss');
                if (dismissBtn) {
                    dismissBtn.addEventListener('click', function() {
                        setDismissedHash(hash);
                        el.style.opacity = '0';
                        setTimeout(function() { el.style.display = 'none'; }, 400);
                        log('showFloatingNotice — user dismissed, stored hash=' + hash.slice(0, 8));
                    });
                }

                // SUCCESS notice fades on its own after 6 seconds (less critical).
                // ERROR notice stays until user dismisses (actionable).
                if (autoDismissTimer) { clearTimeout(autoDismissTimer); autoDismissTimer = null; }
                if (!isError) {
                    autoDismissTimer = setTimeout(function() {
                        setDismissedHash(hash);
                        el.style.opacity = '0';
                        setTimeout(function() { el.style.display = 'none'; }, 400);
                        log('showFloatingNotice — success auto-dismissed after 6s');
                    }, 6000);
                }

                log('showFloatingNotice — rendered level=' + status.level + ' hash=' + hash.slice(0, 8));
            }

            function escapeHtml(s) {
                return String(s).replace(/[&<>"']/g, function(c) {
                    return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
                });
            }

            // ====================================================================
            // TOAST HIJACKER
            // Watches the DOM for WP/ai's "connected successfully" toast for the
            // Queryra connector and, if the server-injected status (INITIAL_STATUS)
            // says the key is actually invalid, rewrites the toast in place.
            // ====================================================================
            function looksLikeWpAiToast(node) {
                if (!node || node.nodeType !== 1) return false;
                var text = (node.textContent || '').toLowerCase();
                if (text.indexOf('queryra') === -1) return false;
                // Match either successful or failed save messages from WP/ai
                if (text.indexOf('connect') === -1 && text.indexOf('disconnect') === -1) return false;
                return true;
            }

            function hijackToast(toastEl) {
                // Decision uses the server-injected status — no network call.
                var status = INITIAL_STATUS;
                if (!status || status.level !== 'error') {
                    log('hijackToast — status not error (' + (status && status.level) + '), leaving toast as-is');
                    return;
                }
                log('hijackToast — candidate node detected, rewriting to error');

                var msg = status.message || 'Invalid API key';
                toastEl.style.background  = '#dc3232';
                toastEl.style.color       = '#fff';
                toastEl.style.borderColor = '#dc3232';
                toastEl.textContent       = 'Queryra: ' + msg;

                // React may re-render and overwrite our changes; pin it for a
                // couple of seconds by repeating the rewrite (DOM-only, bounded).
                var ticks = 0;
                var pin = setInterval(function() {
                    if (++ticks > 10) { clearInterval(pin); return; }
                    if (toastEl.isConnected) {
                        toastEl.style.background = '#dc3232';
                        toastEl.style.color = '#fff';
                        if (toastEl.textContent.indexOf('Queryra:') !== 0) {
                            toastEl.textContent = 'Queryra: ' + msg;
                        }
                    } else {
                        clearInterval(pin);
                    }
                }, 200);
            }

            // Watch the body subtree for WP/ai's toast and correct it in place
            // (we don't know exactly where WP/ai mounts its toast portal). The
            // whole function only runs on the Connectors screen, so no extra
            // gate is needed here. DOM-only — no network.
            log('init — Connectors screen, level=' + (INITIAL_STATUS && INITIAL_STATUS.level));
            var observer = new MutationObserver(function(mutations) {
                for (var i = 0; i < mutations.length; i++) {
                    var m = mutations[i];
                    for (var j = 0; j < m.addedNodes.length; j++) {
                        var n = m.addedNodes[j];
                        if (looksLikeWpAiToast(n)) {
                            hijackToast(n);
                        } else if (n.querySelectorAll) {
                            // Toast may be a child of the added node
                            var nested = n.querySelectorAll('*');
                            for (var k = 0; k < nested.length; k++) {
                                if (looksLikeWpAiToast(nested[k])) {
                                    hijackToast(nested[k]);
                                    break;
                                }
                            }
                        }
                    }
                }
            });
            observer.observe(document.body, { childList: true, subtree: true });

            // Render the floating status notice ONCE from the injected value.
            // No polling, no REST, no setInterval — status is already known
            // server-side, so a single render is all that's needed.
            showFloatingNotice(INITIAL_STATUS);
        })();
        </script>
        <?php
    }
}

// Initialize plugin
Queryra_Search::get_instance();
