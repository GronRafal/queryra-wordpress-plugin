<?php
/**
 * Queryra Admin
 *
 * Handles admin interface and settings
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Admin {

    /**
     * How much of the catalogue must be indexed before the status card calls
     * AI search healthy, as a percentage.
     *
     * Not 100: a catalogue is edited constantly, and a shop that publishes one
     * product would sit on a warning until the next sync — the false alarm that
     * kept this card silent in the first place. Ninety leaves room for ordinary
     * editing while still catching the case this threshold exists for, a third
     * of the catalogue missing from the index.
     */
    const INDEX_COVERAGE_GREEN_PERCENT = 90;

    /**
     * API client
     */
    private $api;

    /**
     * Constructor
     */
    public function __construct() {
        $this->api = new Queryra_API();

        // Add admin menu
        add_action('admin_menu', array($this, 'add_admin_menu'));

        // Register settings
        add_action('admin_init', array($this, 'register_settings'));

        // Enqueue admin scripts
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));

        // AJAX handler for clearing cache
        add_action('wp_ajax_queryra_clear_cache', array($this, 'ajax_clear_cache'));

        // AJAX handler for dismissing the UX tip (shared between Settings tab and wizard)
        add_action('wp_ajax_queryra_dismiss_ux_tip', array($this, 'ajax_dismiss_ux_tip'));

        // Plugins page row links
        add_filter('plugin_action_links_' . QUERYRA_PLUGIN_BASENAME, array($this, 'add_action_links'));
        add_filter('plugin_row_meta', array($this, 'add_row_meta'), 10, 2);
    }

    /**
     * Add "Settings" link to plugin action links (left side on Plugins page).
     */
    public function add_action_links($links) {
        $settings_link = '<a href="' . esc_url(admin_url('admin.php?page=queryra-search&tab=settings')) . '">' . esc_html__('Settings', 'queryra-ai-search') . '</a>';
        array_unshift($links, $settings_link);

        // Show "Get API Key" only if no key configured yet.
        if (!get_option('queryra_api_key')) {
            $get_key_link = '<a href="' . esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard')) . '" target="_blank" rel="noopener" style="font-weight:600;color:#2271b1;">' . esc_html__('Get API Key', 'queryra-ai-search') . '</a>';
            array_unshift($links, $get_key_link);
        }

        return $links;
    }

    /**
     * Add meta links (right side on Plugins page) below the description.
     */
    public function add_row_meta($links, $file) {
        if ($file !== QUERYRA_PLUGIN_BASENAME) {
            return $links;
        }
        $links[] = '<a href="' . esc_url(Queryra_Search::tracked_url('https://woo.queryra.com')) . '" target="_blank" rel="noopener">' . esc_html__('Live Demo', 'queryra-ai-search') . '</a>';
        $links[] = '<a href="' . esc_url(Queryra_Search::tracked_url('https://queryra.com/docs')) . '" target="_blank" rel="noopener">' . esc_html__('Docs', 'queryra-ai-search') . '</a>';
        $links[] = '<a href="https://wordpress.org/support/plugin/queryra-ai-search/" target="_blank" rel="noopener">' . esc_html__('Support', 'queryra-ai-search') . '</a>';
        return $links;
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        $hook = add_menu_page(
            'Queryra Search',
            'Queryra',
            'manage_options',
            'queryra-search',
            array($this, 'render_settings_page'),
            'dashicons-search',
            80
        );

        // Prime the API snapshot BEFORE admin-header.php runs, because that is where
        // admin_notices fires — earlier than this page's own callback. Without it the
        // notice renderer would read the previous page view's data and could stand a
        // stale line above a panel saying the opposite. The 60-second transient makes
        // the callback's own call free, so notice and panel read one payload.
        if ($hook) {
            add_action('load-' . $hook, array($this, 'prime_api_snapshot'));
        }
    }

    /** Fill the snapshot so admin_notices and the panel agree within one request. */
    public function prime_api_snapshot() {
        if (!current_user_can('manage_options')) {
            return;
        }
        if (get_option('queryra_api_key', '') !== '') {
            $this->api_snapshot();
        }
    }

    /**
     * Fetch, or reuse, the admin-side API snapshot.
     *
     * Also the one place that ingests server notices from these two responses, including
     * from a WP_Error body — which is what makes a message deliverable during the very
     * condition it reports, rather than only when the API answers 200.
     *
     * @return array array('stats' => mixed, 'status' => mixed, 'error' => bool)
     */
    public function api_snapshot() {
        // A save is the one moment the screen must show the consequence of
        // what the owner just did, so it always refetches.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only, no value is used
        $force_fresh = isset($_GET['settings-updated']);

        $cached = $force_fresh ? false : get_transient(self::ADMIN_API_SNAPSHOT_KEY);

        if (is_array($cached)) {
            // Never ingest from a cache hit: rendering reads the OPTION, not this
            // transient, so re-ingesting here is what would walk a dismissal back.
            return array(
                'stats'  => isset($cached['stats']) ? $cached['stats'] : null,
                'status' => isset($cached['status']) ? $cached['status'] : null,
                'error'  => !empty($cached['error']),
            );
        }

        $stats     = null;
        $status    = null;
        $api_error = false;

        $api = new Queryra_API();

        // 10s timeout rather than the default 30: this runs on a page
        // view, and a slow API must not hold the screen for a minute.
        $stats_response = $api->get_stats(10);
        // is_array(), not !is_wp_error(): is_wp_error(null) is false, so an
        // unreadable HTTP 200 used to be written straight over the cached stats
        // — the very thing the comment in the else branch says cannot happen.
        // The front end's pre-flight reads this option, and an empty one makes
        // every visitor search look like "nothing is indexed".
        if (is_array($stats_response)) {
            $stats = $stats_response;
            // Save to DB for search integration to use
            update_option('queryra_cached_stats', $stats, false);
            if (class_exists('Queryra_Notices')) {
                Queryra_Notices::ingest($stats_response, 'stats');
            }
        } else {
            // Keep the last-known-good cached value. The frontend search
            // path relies on queryra_cached_stats/status for its
            // pre-flight checks — wiping them on a transient admin-side
            // failure would make every search fire doomed API calls.
            $api_error = true;
            if (class_exists('Queryra_Notices')) {
                Queryra_Notices::ingest_from_error($stats_response, 'stats');
            }
        }

        $status_response = $api->get_status(10);
        // is_array(), not just !is_wp_error(): an unparseable HTTP 200 decodes to null,
        // and is_wp_error(null) is false, so null used to be written over a perfectly
        // good cached status — while the stats branch above kept its last good value.
        // The frontend pre-flight reads this option.
        if (is_array($status_response)) {
            // Convert UTC time to WordPress timezone for display
            $status = $this->convert_status_to_wp_timezone($status_response);
            // Save to DB for search integration to use
            update_option('queryra_cached_status', $status, false);
            if (class_exists('Queryra_Notices')) {
                Queryra_Notices::ingest($status_response, 'status');
            }
        } else {
            $api_error = true;
            if (is_wp_error($status_response) && class_exists('Queryra_Notices')) {
                Queryra_Notices::ingest_from_error($status_response, 'status');
            }
        }

        set_transient(
            self::ADMIN_API_SNAPSHOT_KEY,
            array('stats' => $stats, 'status' => $status, 'error' => $api_error),
            $api_error ? self::ADMIN_API_ERROR_CACHE_SECONDS : self::ADMIN_API_CACHE_SECONDS
        );

        return array('stats' => $stats, 'status' => $status, 'error' => $api_error);
    }

    /**
     * One settings group per tab, holding only what that tab actually edits.
     *
     * There used to be a single group with every option in it. options.php
     * writes NULL for every option registered in the submitted group that is
     * missing from $_POST, so each tab had to re-post all the others as hidden
     * fields or saving one tab would wipe the rest. That workaround is the
     * mechanism behind a whole family of faults: it silently zeroed the cache
     * duration (healed by the 1.5.1 migration), it put the production API key
     * into the HTML of three tabs that have nothing to do with it, and it made
     * the Auto Import checkbox impossible to switch off, because the hidden
     * copy of the current value was submitted after the unchecked box.
     *
     * With one group per tab, an option absent from $_POST is simply not in
     * that group, so nothing touches it and no hidden copies are needed. The
     * remaining hidden inputs are a different thing and stay: a value="0"
     * companion so an unchecked box can submit a value, and the post-types
     * composition, where two tabs each edit part of one array.
     *
     * queryra_post_types is in two groups on purpose — the Content tab edits
     * the list, the WooCommerce tab edits the product entry in it, and each
     * submits the whole array. queryra_api_url is in NO group, deliberately:
     * see register_settings().
     */
    /** The group owning the API key — the one tab allowed to clear it. */
    const GENERAL_SETTINGS_GROUP = 'queryra_settings_general';

    /** Share of the monthly search allowance that turns the panel's note amber. */
    const SEARCH_USAGE_WARN_PERCENT = 80;

    /**
     * How long one fetch of stats and status serves the admin screen.
     *
     * Both endpoints were called on every single page view, so moving between
     * five tabs was ten calls, and a slow API made each click wait for two of
     * them. A minute is short enough that the card still answers "what is true
     * now" and long enough that reading the screen is not a stream of traffic.
     */
    const ADMIN_API_CACHE_SECONDS = 60;

    /** Shorter, so a recovered API shows as recovered quickly. */
    const ADMIN_API_ERROR_CACHE_SECONDS = 15;

    /** Where that one fetch is kept. */
    const ADMIN_API_SNAPSHOT_KEY = 'queryra_admin_api_snapshot';

    const SETTINGS_GROUPS = array(
        self::GENERAL_SETTINGS_GROUP => array(
            'queryra_api_key',
            'queryra_ai_search',
            'queryra_output_schema',
            'queryra_powered_by',
            'queryra_generate_llms_txt',
            'queryra_generate_llms_full_txt',
        ),
        'queryra_settings_content' => array(
            'queryra_post_types',
            'queryra_auto_sync',
        ),
        'queryra_settings_woocommerce' => array(
            'queryra_post_types',
            // Queryra results for WooCommerce AI shopping. Its tab, its form,
            // so its group — the same rule the Live Search toggle follows
            // below, and for the same reason.
            'queryra_ucp_search',
        ),
        'queryra_settings_cache' => array(
            'queryra_cache_duration',
        ),
        // Live Search owns its tab, so it owns its group. Registering it in
        // queryra_settings_general instead would mean every save of the
        // Settings tab writes NULL over it — the shape of fault that zeroed
        // queryra_cache_duration until the 1.5.1 migration.
        'queryra_settings_live_search' => array(
            'queryra_live_search',
            // The dropdown's three visible texts. Same tab, same form, so the
            // same group: an option registered in a group no form submits is
            // never saved, and one registered in another tab's group is nulled
            // out by options.php when that tab is saved.
            'queryra_ls_text_ai',
            'queryra_ls_text_plain',
            'queryra_ls_text_none',
        ),
    );

    /**
     * Was an empty API key submitted deliberately, from the tab that owns it?
     *
     * Every other empty write stays blocked. The guard exists because more
     * than one credential screen writes a masked display straight back to
     * storage, and because a shared settings group used to make options.php
     * null out fields that were merely on another tab. Neither of those ever
     * arrives as a submission of THIS form with the key field present and
     * empty, so that one shape can be allowed through — which is what makes
     * "disconnect this site" possible at all.
     *
     * The nonce and capability are re-checked here rather than trusted from
     * the caller, so the rule holds wherever the filter happens to run.
     *
     * @return bool
     */
    public static function is_deliberate_key_clear() {
        // Absent is not the same as empty: absent means another form.
        if (!isset($_POST['queryra_api_key'])) {
            return false;
        }

        $page = isset($_POST['option_page'])
            ? sanitize_text_field(wp_unslash($_POST['option_page']))
            : '';

        if ($page !== self::GENERAL_SETTINGS_GROUP) {
            return false;
        }

        if (!current_user_can('manage_options')) {
            return false;
        }

        $nonce = isset($_POST['_wpnonce'])
            ? sanitize_text_field(wp_unslash($_POST['_wpnonce']))
            : '';

        // Checked in a condition rather than cast and returned, because Plugin
        // Check reads the cast form as an unchecked call
        // (PluginCheck.Security.VerifyNonce). The result is identical for every
        // input: wp_verify_nonce() answers 1, 2 or false. check_admin_referer()
        // is not an option here — it exits, and this method's whole job is to
        // answer a question for its caller.
        if (!wp_verify_nonce($nonce, self::GENERAL_SETTINGS_GROUP . '-options')) {
            return false;
        }

        return true;
    }

    /**
     * Register settings
     *
     * queryra_api_url is intentionally absent. No field on any tab edits it:
     * it is created with a default on activation and read by the API client,
     * and the only reason it appeared in four forms was the shared-group
     * workaround above. Leaving it out of every group means options.php can
     * never write it, which also closes the settings screen as a way to point
     * the plugin's outgoing requests somewhere else. Code that needs to change
     * it can still call update_option() directly.
     */
    public function register_settings() {
        foreach (self::SETTINGS_GROUPS as $group => $options) {
            foreach ($options as $option) {
                register_setting($group, $option, $this->setting_args($option));
            }
        }
    }

    /**
     * Type, sanitiser and default for one option, independent of its group.
     *
     * Kept in one table so an option registered in two groups cannot end up
     * with two different sanitisers.
     *
     * @param string $option
     * @return array
     */
    private function setting_args($option) {
        $args = array(
            'queryra_api_key' => array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => ''
            ),
            'queryra_auto_sync' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => true
            ),
            'queryra_ai_search' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false
            ),
            'queryra_post_types' => array(
                'type' => 'array',
                'sanitize_callback' => array($this, 'sanitize_post_types'),
                'default' => array('post', 'page')
            ),
            'queryra_cache_duration' => array(
                'type' => 'integer',
                'sanitize_callback' => array($this, 'sanitize_cache_duration'),
                'default' => 86400
            ),
            // AI Discoverability — enabled by default so the plugin earns
            // attribution from LLMs (ChatGPT, Perplexity, Claude) out of the box.
            'queryra_generate_llms_txt' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => true
            ),
            'queryra_generate_llms_full_txt' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => true
            ),
            'queryra_output_schema' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => true
            ),
            // Instant product suggestions. Off by default and stored as
            // '1'/'' so a missing option means disabled — no migration for
            // existing installs, the same shape as queryra_powered_by below.
            'queryra_live_search' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false
            ),
            // The dropdown's three texts. An option that setting_args() does
            // not know returns array() below, and register_setting() with no
            // sanitize_callback stores whatever arrives - so leaving them out
            // here would fail open and silently.
            'queryra_ls_text_ai' => array(
                'type' => 'string',
                'sanitize_callback' => array('Queryra_Live_Search', 'sanitize_text'),
                'default' => ''
            ),
            'queryra_ls_text_plain' => array(
                'type' => 'string',
                'sanitize_callback' => array('Queryra_Live_Search', 'sanitize_text'),
                'default' => ''
            ),
            'queryra_ls_text_none' => array(
                'type' => 'string',
                'sanitize_callback' => array('Queryra_Live_Search', 'sanitize_text'),
                'default' => ''
            ),
            // Queryra results for AI assistants shopping through WooCommerce.
            // Off by default, and stored as '1'/'' so a missing option means
            // off: an update must not start spending a store's allowance on
            // requests the owner has not agreed to answer.
            'queryra_ucp_search' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false
            ),
            // "Powered by Queryra" credit link inside the structured data.
            // OFF by default per WP.org Guideline 10 (credit links must be opt-in
            // and default to not show). Stored as '1'/'' so a missing option =
            // disabled — no upgrade migration needed for existing installs.
            'queryra_powered_by' => array(
                'type' => 'boolean',
                'sanitize_callback' => 'rest_sanitize_boolean',
                'default' => false
            ),
        );

        return isset($args[$option]) ? $args[$option] : array();
    }

    /**
     * Sanitize the cache duration, preserving it when the field is absent.
     *
     * options.php writes NULL for every option registered in the submitted
     * group that is missing from $_POST. With a plain intval() that turned
     * into 0 = "Disabled", so saving any tab that did not carry a
     * cache-duration field silently switched search caching off.
     *
     * SETTINGS_GROUPS removed the cause: this option now belongs to the Cache
     * tab's group alone, so no other tab's save can reach it. The guard stays
     * as a safety net for any other write path — WP-CLI, a REST call, or a
     * future form that submits the group without the field.
     *
     * @param mixed $value Raw submitted value (null when the field is absent).
     * @return int Seconds, -1 = forever, 0 = disabled.
     */
    public function sanitize_cache_duration($value) {
        if ($value === null || $value === '') {
            return (int) get_option('queryra_cache_duration', 86400);
        }

        $value   = intval($value);
        $allowed = array(0, 60, 600, 3600, 86400, 604800, -1);

        return in_array($value, $allowed, true) ? $value : 86400;
    }

    /**
     * Sanitize post types array
     */
    public function sanitize_post_types($value) {
        // Posts are ALWAYS included (hardcoded)
        $result = array('post');

        // If not array, just return posts only
        if (!is_array($value)) {
            return $result;
        }

        // Whitelist = any public post type registered on this site, minus
        // internal/system types. This lets custom post types (recipes,
        // vehicles, portfolios, etc.) be indexed: the sync query, ACF
        // extraction and taxonomy collection are all post-type agnostic,
        // so accepting CPTs here is the only gate that needs opening.
        $exclude      = array('attachment', 'revision', 'nav_menu_item', 'wp_block');
        $public_types = get_post_types(array('public' => true));
        $allowed      = array_diff($public_types, $exclude);

        // sanitize_key matches WordPress' own post-type slug rules
        // (lowercase, alphanumerics, hyphen/underscore).
        $sanitized = array_map('sanitize_key', $value);
        foreach ($sanitized as $type) {
            if ($type === '' || $type === 'post') {
                continue; // empty placeholder / already included
            }
            if (in_array($type, $allowed, true) && !in_array($type, $result, true)) {
                $result[] = $type;
            }
        }

        return $result;
    }

    /**
     * Render the "tell your visitors about AI search" tip card.
     * Shared between Settings tab and the setup wizard so both surfaces
     * carry the same message and dismiss state.
     *
     * Returns nothing if the user already dismissed the tip.
     */
    public static function render_ux_tip() {
        if (get_option('queryra_ux_tip_dismissed') === '1') {
            return;
        }
        $nonce = wp_create_nonce('queryra_dismiss_ux_tip');
        ?>
        <div class="queryra-ux-tip" style="background: #fffaf0; border: 1px solid #ccd0d4; border-left: 4px solid #f0b849; box-shadow: 0 1px 1px rgba(0,0,0,.04); padding: 20px; margin: 20px 0;">
            <h2 style="margin: 0 0 10px 0; padding-bottom: 10px; border-bottom: 1px solid #eee; font-size: 20px;">
                <span class="dashicons dashicons-lightbulb" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px; color: #f0b849;"></span>
                Tip: tell your visitors you have AI search
            </h2>
            <p style="margin: 0 0 12px 0;">
                Most visitors search like on Google — one or two keywords. They won't unlock AI semantic search unless they know it's there. A few tiny tweaks change everything:
            </p>

            <div style="display: grid; grid-template-columns: 28px 1fr; gap: 8px 12px; margin: 12px 0; align-items: start;">
                <div style="font-size: 18px;">🏷️</div>
                <div>
                    <strong>Relabel the search field</strong><br>
                    <code>Search</code> → <code>AI Search</code> or <code>Smart Search</code>
                </div>

                <div style="font-size: 18px;">✏️</div>
                <div>
                    <strong>Update the placeholder text</strong><br>
                    <code>Search products...</code> → <code>Describe what you need...</code> or <code>Ask in your own words...</code>
                </div>

                <div style="font-size: 18px;">💬</div>
                <div>
                    <strong>Add a hint below the search bar</strong><br>
                    e.g. <em>"Try a full sentence or question"</em>, <em>"Powered by AI — search naturally"</em>
                </div>
            </div>

            <p style="margin: 12px 0 0 0; font-size: 13px; color: #646970;">
                Where to change this depends on your theme: block themes use the Site Editor, page builders (Elementor, Divi) have a search widget, classic themes use <code>searchform.php</code>.
            </p>

            <p style="margin-top: 16px;">
                <button type="button" class="button button-primary queryra-ux-tip-dismiss" data-nonce="<?php echo esc_attr($nonce); ?>">
                    Got it
                </button>
            </p>
        </div>
        <script>
        (function($) {
            $(document).on('click', '.queryra-ux-tip-dismiss', function() {
                var $btn = $(this);
                var $card = $btn.closest('.queryra-ux-tip');
                $.post(ajaxurl, {
                    action: 'queryra_dismiss_ux_tip',
                    _ajax_nonce: $btn.data('nonce')
                });
                $card.slideUp(300, function() { $card.remove(); });
            });
        })(jQuery);
        </script>
        <?php
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_scripts($hook) {
        if ($hook !== 'toplevel_page_queryra-search') {
            return;
        }

        wp_enqueue_style('queryra-admin', QUERYRA_PLUGIN_URL . 'css/admin.css', array(), QUERYRA_VERSION);
        wp_enqueue_script('queryra-admin', QUERYRA_PLUGIN_URL . 'js/admin.js', array('jquery'), QUERYRA_VERSION, true);

        wp_localize_script('queryra-admin', 'queryraData', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('queryra_sync'),
            'cacheNonce' => wp_create_nonce('queryra_cache'),
            'hasApiKey' => !empty(get_option('queryra_api_key'))
        ));
    }

    /**
     * Convert status time from UTC to WordPress timezone
     *
     * @param array $status Status from API (with UTC times)
     * @return array Status with WordPress timezone times
     */
    private function convert_status_to_wp_timezone($status) {
        if (!isset($status['next_opens_at'])) {
            return $status;
        }

        // Get WordPress timezone
        $wp_timezone = wp_timezone();

        try {
            // Parse UTC time from API (format: "12:00 UTC")
            $utc_time_string = str_replace(' UTC', '', $status['next_opens_at']);

            // Create DateTime in UTC
            $utc_datetime = new DateTime($utc_time_string . ' UTC');

            // Convert to WordPress timezone
            $utc_datetime->setTimezone($wp_timezone);

            // Format as "13:00" (local time, no timezone label)
            $status['next_opens_at'] = $utc_datetime->format('H:i');

        } catch (Exception $e) {
            // If conversion fails, keep original
        }

        return $status;
    }

    /**
     * Render settings page
     */
    /**
     * Render the "Site profile" card (Settings tab).
     *
     * Lets the user give (or update) the answer to the wizard's "What kind of
     * site is this for?" question at any time — SPEC 2026-07-20 §3 wants the
     * answer to be changeable. Stateless by design: the answer is sent as an
     * event and nothing about it is stored on the site, so the control has no
     * "current value" to preselect. POST handled in render_settings_page().
     */
    private function render_site_profile_setting() {
        $profiles = array(
            'store'     => 'An online store — I sell products',
            'content'   => 'A blog, news or content site',
            'directory' => 'A directory, catalog or knowledge base',
            'client'    => "I'm building this for a client",
            'exploring' => 'Just exploring for now',
        );
        ?>
        <div class="queryra-card">
            <h2>
                <span class="dashicons dashicons-admin-users" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                Site Profile
            </h2>
            <p style="color: #646970;">
                What kind of site is this for? Your answer helps us make the plugin better for
                sites like yours (optional). It is sent to Queryra and not stored on your site.
            </p>
            <form method="post">
                <?php wp_nonce_field('queryra_site_profile_setting'); ?>
                <select name="queryra_site_profile_value" style="min-width: 320px;">
                    <option value="">— Select —</option>
                    <?php foreach ($profiles as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>">
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" name="queryra_save_site_profile_setting" value="1" class="button button-secondary" style="margin-left: 8px;">
                    Send
                </button>
            </form>
        </div>
        <?php
    }

    /**
     * Render the "Search filters" reference (Support tab).
     *
     * Lists the filter parameters that work ON THIS SITE, with ready-to-copy
     * examples built from the site's own taxonomies and terms. Reference
     * material rather than a tip, so it is not dismissible — this is what
     * someone comes back to months later while building a search form.
     *
     * The exact parameter cannot be guessed: taxonomy filters carry a tax_
     * prefix (the search index's own naming) and match on the term NAME, not
     * its slug. Printing the real strings is the only dependable way to get
     * it right, and it keeps the reference honest — a taxonomy that is not
     * indexed simply never appears here.
     */
    private function render_filters_reference() {
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        if (!is_array($post_types) || empty($post_types)) {
            $post_types = array('post');
        }

        $taxonomies = class_exists('Queryra_Sync')
            ? Queryra_Sync::get_indexed_taxonomies($post_types)
            : array();

        // Built-in dimensions. Categories, tags and brands reach the index in
        // their own record fields no matter which taxonomy fed them (posts use
        // category/post_tag, products use product_cat/product_tag), which is
        // why they are filtered by a single name rather than a taxonomy slug.
        $rows = array(
            array(
                'param'    => 'filter_type',
                'label'    => 'Content type',
                'values'   => $post_types,
                // The complete set, unlike the term rows below which show a
                // sample — so no trailing ellipsis.
                'complete' => true,
            ),
            array(
                'param'  => 'filter_category',
                'label'  => 'Category',
                'values' => $this->sample_terms(array('category', 'product_cat')),
            ),
            array(
                'param'  => 'filter_tag',
                'label'  => 'Tag',
                'values' => $this->sample_terms(array('post_tag', 'product_tag')),
            ),
        );

        if (class_exists('WooCommerce')) {
            $rows[] = array(
                'param'  => 'filter_brand',
                'label'  => 'Product brand',
                'values' => $this->sample_terms(array('product_brand', 'yith_product_brand', 'pwb-brand')),
            );
        }

        // Custom taxonomies, which keep their slug behind a tax_ prefix.
        // Sample values come from the site's own terms, so the examples are
        // literally copy-and-paste rather than illustrative.
        $primary = null;
        foreach ($taxonomies as $slug => $tax_object) {
            $terms = $this->sample_terms(array($slug));

            $rows[] = array(
                'param'  => 'filter_tax_' . $slug,
                'label'  => isset($tax_object->labels->name) ? $tax_object->labels->name : $slug,
                'values' => $terms,
            );

            if ($primary === null && !empty($terms)) {
                $primary = array('param' => 'filter_tax_' . $slug, 'value' => $terms[0]);
            }
        }

        // Prefer a custom taxonomy for the worked example, then a category,
        // and finally the type dimension — so the card still teaches something
        // on a site with no taxonomies at all.
        if ($primary === null) {
            foreach ($rows as $row) {
                if (!empty($row['values'])) {
                    $primary = array('param' => $row['param'], 'value' => reset($row['values']));
                    break;
                }
            }
        }
        if ($primary === null) {
            $primary = array('param' => 'filter_type', 'value' => reset($post_types));
        }

        $example_param = $primary['param'] . '=' . rawurlencode($primary['value']);
        $example_url   = home_url('/') . '?s=' . rawurlencode(strtolower($primary['value'])) . '&' . $example_param;
        ?>
        <div class="queryra-card">
            <h2>
                <span class="dashicons dashicons-filter" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                Search filters
            </h2>
            <p style="color: #646970;">
                Narrow AI search results by adding parameters to your search URL. Filtering happens before ranking,
                so the results you get back are the best matches <em>within</em> the filter — not a top-10 list with
                most of it removed. Searches without <code>filter_</code> parameters behave exactly as before.
            </p>

            <p style="margin-bottom: 4px;"><strong>Add to your search form:</strong></p>
            <p><code style="padding: 6px 10px; background: #f0f0f0; user-select: all; display: inline-block;">&amp;<?php echo esc_html($example_param); ?></code></p>

            <p style="margin-bottom: 4px;"><strong>Full example:</strong></p>
            <p><code style="padding: 6px 10px; background: #f0f0f0; user-select: all; display: inline-block; word-break: break-all;"><?php echo esc_html($example_url); ?></code></p>

            <table class="widefat striped" style="margin: 18px 0;">
                <thead>
                    <tr>
                        <th style="width: 40%;">Parameter</th>
                        <th>Values on this site</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row) : ?>
                    <tr>
                        <td>
                            <code><?php echo esc_html($row['param']); ?></code>
                            <br><span style="color: #646970; font-size: 12px;"><?php echo esc_html($row['label']); ?></span>
                        </td>
                        <td>
                            <?php if (!empty($row['values'])) : ?>
                                <?php echo esc_html(implode(', ', $row['values'])); ?><?php echo (empty($row['complete']) && count($row['values']) >= 3) ? ', …' : ''; ?>
                            <?php else : ?>
                                <span style="color: #646970;">nothing on this site yet</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <p class="description">
                <span class="dashicons dashicons-info" style="font-size: 14px; width: 14px; height: 14px;"></span>
                Values are the <strong>term name</strong>, not the slug — <code>software development</code>, not
                <code>software-development</code>. Encode spaces as <code>%20</code>. Capitalisation does not matter.
                Combining several filters narrows further; each one must match.
            </p>

            <?php if ($this->course_scope_hint_applies($post_types)) : ?>
            <div style="margin: 18px 0 0; padding: 12px 14px; background: #f6f7f7; border-left: 4px solid #72aee6;">
                <p style="margin: 0;">
                    <strong>Running a course or membership site?</strong>
                    Lessons usually aren't tagged with their parent course, so they can't be narrowed by course yet.
                    <a href="<?php echo esc_url('https://queryra.com/docs/search-inside-one-course?utm_source=plugin&utm_medium=support_tab'); ?>" target="_blank" rel="noopener noreferrer">How to add that&nbsp;&rarr;</a>
                </p>
            </div>
            <?php endif; ?>

            <p style="margin-top: 18px;">
                <a href="<?php echo esc_url('https://queryra.com/docs/search-filters?utm_source=plugin&utm_medium=support_tab'); ?>" target="_blank" rel="noopener noreferrer">Full guide with worked examples&nbsp;&rarr;</a>
            </p>
        </div>
        <?php
    }

    /**
     * A few real term names from the first of the given taxonomies that has any.
     *
     * Used to build copy-and-paste examples from the site's own content rather
     * than invented ones. Several taxonomies can feed a single filter — posts
     * use `category` while products use `product_cat`, and both arrive in the
     * index as the same field — so the first one with terms wins.
     *
     * @param array $taxonomies Candidate taxonomy slugs, in priority order.
     * @param int   $limit      How many names to return.
     * @return array Term names (possibly empty).
     */
    private function sample_terms($taxonomies, $limit = 3) {
        foreach ((array) $taxonomies as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }
            $terms = get_terms(array(
                'taxonomy'   => $taxonomy,
                'hide_empty' => true,
                'number'     => $limit,
                'fields'     => 'names',
            ));
            if (!is_wp_error($terms) && !empty($terms)) {
                return array_values($terms);
            }
        }

        return array();
    }

    /**
     * Whether this site teaches lessons but cannot narrow a search to one course.
     *
     * Looks for a term in USE rather than a registered taxonomy: MemberPress
     * registers mpcs-curriculum-categories and mpcs-curriculum-tags on lessons
     * and almost nobody fills them in, so a registration test would stay
     * silent on the very platform this hint exists for. Any assigned term
     * means something can already narrow the search, so the hint also retires
     * itself once course tagging is in place.
     *
     * @param array $post_types The post types being indexed.
     * @return bool
     */
    private function course_scope_hint_applies($post_types) {
        // MemberPress Courses, LifterLMS, LearnDash.
        $lesson_types = array_filter(
            array_intersect((array) $post_types, array('mpcs-lesson', 'lesson', 'sfwd-lessons')),
            'post_type_exists'
        );

        if (empty($lesson_types)) {
            return false;
        }

        foreach ($lesson_types as $lesson_type) {
            foreach (get_object_taxonomies($lesson_type, 'objects') as $tax_name => $tax_object) {
                if (empty($tax_object->public)) {
                    continue;
                }

                $terms = get_terms(array(
                    'taxonomy'   => $tax_name,
                    'hide_empty' => true,
                    'number'     => 1,
                    'fields'     => 'ids',
                ));

                if (!is_wp_error($terms) && !empty($terms)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Render the "Recent issues" card (Settings tab).
     *
     * Surfaces the local error log written by
     * Queryra_Analytics::report_error() — the same problems the plugin
     * reports to telemetry, shown to the site owner so import, search,
     * key, and integration failures are visible without digging through
     * debug.log. Renders nothing when the log is empty, so a healthy
     * install never sees this card.
     */
    private function render_recent_issues() {
        $entries = get_option(Queryra_Analytics::RECENT_ERRORS_OPTION, array());
        if (empty($entries) || !is_array($entries)) {
            return;
        }

        // Human-friendly category labels + a suggested next step shown
        // once per category present in the log.
        $labels = array(
            'sync'           => 'Content sync',
            'search'         => 'AI search',
            'key_validation' => 'API key',
            'integration'    => 'Integration',
        );
        $hints = array(
            'sync'           => 'Some content failed to reach the Queryra index. Retry the import from the Records tab — if it keeps failing, import posts/pages and products separately.',
            'search'         => 'A visitor\'s search temporarily fell back to standard WordPress keyword search. If this repeats, check your API key and plan limits.',
            'key_validation' => 'Your API key could not be verified. Check the key in Settings below, or get a new one from the Queryra dashboard.',
            'integration'    => 'A plugin integration (e.g. B2BKing) hit a problem and used its safe fallback.',
        );

        $categories_present = array();
        ?>
        <div class="queryra-card" style="border-left: 4px solid #f0b849;">
            <h2 style="margin-bottom: 4px;">
                <span class="dashicons dashicons-warning" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px; color: #f0b849;"></span>
                Recent issues
            </h2>
            <p style="color: #646970; margin-top: 0;">
                Problems the plugin ran into recently (last <?php echo esc_html(Queryra_Analytics::RECENT_ERRORS_MAX); ?> kept, stored only on your site).
            </p>

            <table class="widefat striped" style="margin: 10px 0;">
                <thead>
                    <tr>
                        <th style="width: 110px;">When</th>
                        <th style="width: 130px;">Area</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($entries as $entry): ?>
                    <?php
                    $category = isset($entry['category']) ? (string) $entry['category'] : 'general';
                    $categories_present[$category] = true;

                    $detail_parts = array();
                    if (!empty($entry['message'])) {
                        $detail_parts[] = $entry['message'];
                    }
                    if (!empty($entry['code'])) {
                        $detail_parts[] = '(' . $entry['code'] . ')';
                    }
                    if (!empty($entry['context'])) {
                        $detail_parts[] = '— ' . str_replace('_', ' ', $entry['context']);
                    }
                    $detail = $detail_parts ? implode(' ', $detail_parts) : 'No details recorded';

                    $count = isset($entry['count']) ? (int) $entry['count'] : 1;
                    ?>
                    <tr>
                        <td style="white-space: nowrap;">
                            <?php echo !empty($entry['time']) ? esc_html(human_time_diff((int) $entry['time'], time()) . ' ago') : '—'; ?>
                        </td>
                        <td>
                            <?php echo esc_html(isset($labels[$category]) ? $labels[$category] : ucfirst($category)); ?>
                        </td>
                        <td>
                            <?php echo esc_html($detail); ?>
                            <?php if ($count > 1): ?>
                                <span style="background: #f0b849; color: #1d2327; border-radius: 10px; padding: 1px 8px; font-size: 11px; font-weight: 600; margin-left: 6px;">
                                    &times;<?php echo esc_html($count); ?>
                                </span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php foreach (array_keys($categories_present) as $category): ?>
                <?php if (isset($hints[$category])): ?>
                    <p style="color: #646970; margin: 6px 0;">
                        <span class="dashicons dashicons-info" style="font-size: 14px; width: 14px; height: 14px;"></span>
                        <strong><?php echo esc_html($labels[$category]); ?>:</strong>
                        <?php echo esc_html($hints[$category]); ?>
                    </p>
                <?php endif; ?>
            <?php endforeach; ?>

            <form method="post" style="margin-top: 10px;">
                <?php wp_nonce_field('queryra_clear_recent_errors'); ?>
                <button type="submit" name="queryra_clear_recent_errors" value="1" class="button button-secondary">
                    Clear list
                </button>
            </form>
        </div>
        <?php
    }

    public function render_settings_page() {
        // Handle "Clear list" from the Recent issues card.
        $recent_errors_cleared = false;
        if (isset($_POST['queryra_clear_recent_errors'])) {
            check_admin_referer('queryra_clear_recent_errors');
            if (current_user_can('manage_options')) {
                delete_option(Queryra_Analytics::RECENT_ERRORS_OPTION);
                $recent_errors_cleared = true;
            }
        }

        // Handle the site-profile answer from the Settings tab (the wizard
        // question can be answered/updated here — decency requirement, SPEC
        // 2026-07-20 §3). Same standalone-form pattern as "Clear list".
        // Stateless: the answer is sent as an event, never stored locally.
        // The only thing recorded is the flag saying the question was dealt
        // with, so the wizard modal stops asking.
        $site_profile_saved = false;
        if (isset($_POST['queryra_save_site_profile_setting'])) {
            check_admin_referer('queryra_site_profile_setting');
            if (current_user_can('manage_options')) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above by check_admin_referer.
                $new_profile      = isset($_POST['queryra_site_profile_value']) ? sanitize_key(wp_unslash($_POST['queryra_site_profile_value'])) : '';
                $allowed_profiles = array('store', 'content', 'directory', 'client', 'exploring');
                if (in_array($new_profile, $allowed_profiles, true)) {
                    // Answered via a visible, explicit control = consent, so
                    // this goes out whatever the key state is (third argument).
                    // Same event, same three install-source fields as the
                    // wizard's answer — this is the same question, answered
                    // later from Settings.
                    Queryra_Analytics::track('site_profile', array_merge(array(
                        'qualification_status' => 'submitted',
                        'site_profile'         => $new_profile,
                        'expectations'         => array(),
                        'site_profile_source'  => 'settings',
                        'site_profile_at'      => gmdate('c'),
                    ), Queryra_Analytics::install_source_meta()), true);
                    update_option('queryra_site_profile_done', 1, false);
                    $site_profile_saved = true;
                }
            }
        }

        // Get current settings
        $api_key = get_option('queryra_api_key', '');
        $api_url = get_option('queryra_api_url', 'https://queryra.com');
        $auto_sync = get_option('queryra_auto_sync', '1');
        $ai_search = get_option('queryra_ai_search', '0'); // Disabled by default
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        $generate_llms_txt      = get_option('queryra_generate_llms_txt', '1');
        $generate_llms_full_txt = get_option('queryra_generate_llms_full_txt', '1');
        $output_schema          = get_option('queryra_output_schema', '1');
        $powered_by             = get_option('queryra_powered_by', '0');
        // Used by the Cache tab's own select, and by nothing else. The hidden
        // fields this used to feed are gone: the tabs no longer share one
        // settings group, so options.php can only null out an option the
        // submitted tab actually owns. See SETTINGS_GROUPS.
        $cache_duration         = get_option('queryra_cache_duration', 86400);

        // Get available post types (exclude attachment/media and revisions)
        $all_post_types = get_post_types(array('public' => true), 'objects');
        $available_post_types = array();

        // Filter out unwanted types
        $exclude = array('attachment', 'revision', 'nav_menu_item', 'wp_block');
        foreach ($all_post_types as $post_type) {
            if (!in_array($post_type->name, $exclude)) {
                $available_post_types[$post_type->name] = $post_type;
            }
        }

        // Get API data if API key is set.
        $stats = null;
        $status = null;
        $api_error = false;

        if (!empty($api_key)) {
            $snapshot  = $this->api_snapshot();
            $stats     = $snapshot['stats'];
            $status    = $snapshot['status'];
            $api_error = $snapshot['error'];
        }

        // Get active tab
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce not needed for tab display
        $active_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'settings';

        ?>
        <div class="wrap">
            <h1>Queryra Search</h1>

            <?php
            // Show success message after saving settings
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP settings API pattern
            if (isset($_GET['settings-updated']) && $_GET['settings-updated'] === 'true') {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Settings saved.</strong></p></div>';
            }

            if ($recent_errors_cleared) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Recent issues cleared.</strong></p></div>';
            }

            if ($site_profile_saved) {
                echo '<div class="notice notice-success is-dismissible"><p><strong>Thanks — your answer was sent to Queryra.</strong></p></div>';
            }
            ?>

            <?php settings_errors('queryra_post_types'); ?>

            <!-- Tab Navigation -->
            <h2 class="nav-tab-wrapper">
                <a href="?page=queryra-search&tab=settings"
                   class="nav-tab <?php echo $active_tab === 'settings' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-admin-generic" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Settings
                </a>
                <a href="?page=queryra-search&tab=content"
                   class="nav-tab <?php echo $active_tab === 'content' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-media-document" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Content
                </a>
                <a href="?page=queryra-search&tab=woocommerce"
                   class="nav-tab <?php echo $active_tab === 'woocommerce' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-cart" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    WooCommerce
                </a>
                <a href="?page=queryra-search&tab=records"
                   class="nav-tab <?php echo $active_tab === 'records' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-list-view" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Records
                </a>
                <a href="?page=queryra-search&tab=sync"
                   class="nav-tab <?php echo $active_tab === 'sync' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-update" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Sync
                </a>
                <a href="?page=queryra-search&tab=search-history"
                   class="nav-tab <?php echo $active_tab === 'search-history' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-chart-line" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Search History
                </a>
                <a href="?page=queryra-search&tab=cache"
                   class="nav-tab <?php echo $active_tab === 'cache' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-performance" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Cache
                </a>
                <a href="?page=queryra-search&tab=live-search"
                   class="nav-tab <?php echo $active_tab === 'live-search' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-search" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Live Search
                </a>
                <a href="?page=queryra-search&tab=support"
                   class="nav-tab <?php echo $active_tab === 'support' ? 'nav-tab-active' : ''; ?>">
                    <span class="dashicons dashicons-sos" style="font-size: 16px; width: 16px; height: 16px; margin-top: 6px;"></span>
                    Support
                </a>
            </h2>

            <div class="queryra-container">
                <!-- Settings Form -->
                <div class="queryra-main">

                    <?php if ($active_tab === 'settings'): ?>
                    <!-- Settings Tab -->

                    <?php $this->render_recent_issues(); ?>

                    <form method="post" action="options.php">
                        <?php settings_fields('queryra_settings_general'); ?>

                        <div class="queryra-card">
                            <h2>
                                <span class="dashicons dashicons-admin-generic" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                Settings
                            </h2>

                            <table class="form-table">
                                <tr>
                                    <th scope="row">
                                        <label for="queryra_api_key">API Key</label>
                                    </th>
                                    <td>
                                        <input type="password"
                                               id="queryra_api_key"
                                               name="queryra_api_key"
                                               value="<?php echo esc_attr($api_key); ?>"
                                               class="regular-text"
                                               autocomplete="new-password"
                                               spellcheck="false"
                                               placeholder="sk_live_xxxxxxxxxxxxx">
                                        <button type="button" class="button queryra-reveal-key" data-target="queryra_api_key" aria-pressed="false">Show</button>
                                        <p class="description">
                                            <?php
                                            // The browser hides the characters; the field's value is always
                                            // the real key. What stood here before wrote a row of bullets
                                            // INTO the field and put the key back just before submit, which
                                            // held only on the event path someone had hooked. The last four
                                            // characters live in this note instead, so the owner can still
                                            // tell which key is set without the field ever lying.
                                            if ($api_key !== '') {
                                                printf(
                                                    /* translators: %s: last four characters of the stored API key. */
                                                    esc_html__('Key is set and ends in %s. Use Show to check it.', 'queryra-ai-search'),
                                                    esc_html(substr($api_key, -4))
                                                );
                                            } else {
                                                esc_html_e('Your Queryra API key.', 'queryra-ai-search');
                                            }
                                            ?>
                                        </p>
                                        <script>
                                        (function($) {
                                            if (window.queryraRevealBound) { return; }
                                            window.queryraRevealBound = true;
                                            $(document).on('click', '.queryra-reveal-key', function() {
                                                var $b = $(this);
                                                var $i = $('#' + $b.data('target'));
                                                var reveal = $i.attr('type') === 'password';
                                                $i.attr('type', reveal ? 'text' : 'password');
                                                $b.attr('aria-pressed', reveal ? 'true' : 'false')
                                                  .text(reveal ? 'Hide' : 'Show');
                                            });
                                        })(jQuery);
                                        </script>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">
                                        Plugin Enabled
                                    </th>
                                    <td>
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_ai_search"
                                                   value="1"
                                                   <?php checked($ai_search, '1'); ?>>
                                            <strong>Enable Queryra AI Search</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            When enabled, WordPress native search will automatically use Queryra AI for intelligent, semantic search results.
                                        </p>
                                        <?php if (!empty($api_key) && $ai_search === '1'): ?>
                                            <p style="margin-top: 10px;">
                                                <a href="<?php echo esc_url(admin_url('admin.php?page=queryra-setup-wizard&step=4')); ?>" class="button button-secondary">
                                                    <span class="dashicons dashicons-search" style="font-size: 16px; width: 16px; height: 16px; vertical-align: text-bottom;"></span>
                                                    Try a test search
                                                </a>
                                                <span class="description" style="margin-left: 6px;">Run a sample query in the wizard sandbox.</span>
                                            </p>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>

                            <p style="margin-top: 20px;">
                                <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/api-keys')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                    Open Dashboard
                                    <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                </a>
                            </p>
                        </div>

                        <?php
                        // Show "tell your visitors about AI search" tip only when AI is enabled
                        // and the user hasn't dismissed it yet.
                        if ($ai_search === '1') {
                            self::render_ux_tip();
                        }
                        ?>

                        <div class="queryra-card">
                            <h2>
                                <span class="dashicons dashicons-share-alt2" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                AI Discoverability
                            </h2>
                            <p>
                                Help LLMs (ChatGPT, Perplexity, Claude, Google AI Overviews) discover this site and its AI search capability.
                                Improves how AI assistants describe your store to users.
                            </p>
                            <p style="background:#f0f6fc;border-left:4px solid #2271b1;padding:8px 12px;margin:12px 0;">
                                <strong>Safe by design:</strong> nothing is written to your filesystem. All discoverability files are generated on-the-fly when an AI crawler asks for them. If a real <code>llms.txt</code> already exists on your server, it always takes priority.
                            </p>

                            <table class="form-table">
                                <tr>
                                    <th scope="row">Structured data</th>
                                    <td>
                                        <input type="hidden" name="queryra_output_schema" value="0">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_output_schema"
                                                   value="1"
                                                   <?php checked($output_schema, '1'); ?>>
                                            <strong>Output JSON-LD schema &amp; X-Search-Engine header</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            Adds <code>SearchResultsPage</code> schema on search pages and <code>Service</code> schema site-wide,
                                            describing your site's AI search so LLMs and crawlers understand it. Disable only if your SEO plugin already handles this.
                                        </p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Structured-data credit</th>
                                    <td>
                                        <input type="hidden" name="queryra_powered_by" value="0">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_powered_by"
                                                   value="1"
                                                   <?php checked($powered_by, '1'); ?>>
                                            <strong>Credit Queryra as the search provider in this site's structured data</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            Off by default and entirely optional. This only adds a link to queryra.com <em>inside the JSON-LD metadata</em> that search engines and AI crawlers read — nothing appears anywhere on your site. The plugin works exactly the same whether this is on or off.
                                        </p>
                                    </td>
                                </tr>
                                <?php
                                $llms_state      = Queryra_LLMS::detect_static_file_state('llms.txt');
                                $llms_full_state = Queryra_LLMS::detect_static_file_state('llms-full.txt');
                                $llms_helper     = new Queryra_LLMS();
                                ?>
                                <tr>
                                    <th scope="row">/llms.txt</th>
                                    <td>
                                        <?php // When checkbox is active: hidden=0 lets unchecking disable.
                                              // When checkbox is disabled (static file): preserve current option value. ?>
                                        <input type="hidden" name="queryra_generate_llms_txt" value="<?php echo $llms_state === 'none' ? '0' : esc_attr($generate_llms_txt); ?>">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_generate_llms_txt"
                                                   value="1"
                                                   <?php disabled($llms_state !== 'none'); ?>
                                                   <?php checked($generate_llms_txt, '1'); ?>>
                                            <strong>Modify <code>/llms.txt</code> response</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            When an AI crawler requests <code>/llms.txt</code>, the plugin responds with a brief site identity, plus an AI Search section while AI search is switched on and connected — it does not announce a capability the next visitor would not get.
                                            Proposed standard by <a href="https://llmstxt.org/" target="_blank" rel="noopener">llmstxt.org</a>.
                                            No file is written to disk.
                                        </p>

                                        <?php if ($llms_state === 'none'): ?>
                                            <p style="margin-top: 8px;">
                                                📄 <a href="<?php echo esc_url(home_url('/llms.txt')); ?>" target="_blank" rel="noopener">View current /llms.txt →</a>
                                            </p>
                                        <?php elseif ($llms_state === 'has_section'): ?>
                                            <div class="notice notice-success inline" style="margin: 10px 0; padding: 8px 12px;">
                                                <p style="margin: 0;">
                                                    ✓ Static <code>/llms.txt</code> detected with a Queryra AI Search section.
                                                    Looking good — your file is served as-is by the web server.
                                                </p>
                                            </div>
                                        <?php else: ?>
                                            <div class="notice notice-warning inline" style="margin: 10px 0; padding: 8px 12px;">
                                                <p style="margin: 0 0 8px 0;">
                                                    ⚠ Static <code>/llms.txt</code> detected at your site root, but it does <strong>not</strong> contain the Queryra AI Search section.
                                                    The web server serves your file directly, so the plugin can't add this automatically.
                                                </p>
                                                <p style="margin: 8px 0 4px 0;">
                                                    <strong>To get AEO benefit, copy this snippet into your <code>/llms.txt</code>:</strong>
                                                </p>
                                                <textarea readonly rows="9" class="large-text code queryra-snippet" onclick="this.select()"><?php echo esc_textarea($llms_helper->get_snippet_short()); ?></textarea>
                                                <button type="button" class="button button-secondary queryra-copy-snippet" data-target=".queryra-snippet:eq(0)" style="margin-top: 6px;">
                                                    <span class="dashicons dashicons-clipboard" style="vertical-align: text-bottom;"></span> Copy snippet
                                                </button>
                                                <span class="queryra-copy-feedback" style="margin-left: 8px; color: #46b450; display: none;">✓ Copied!</span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">/llms-full.txt</th>
                                    <td>
                                        <input type="hidden" name="queryra_generate_llms_full_txt" value="<?php echo $llms_full_state === 'none' ? '0' : esc_attr($generate_llms_full_txt); ?>">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_generate_llms_full_txt"
                                                   value="1"
                                                   <?php disabled($llms_full_state !== 'none'); ?>
                                                   <?php checked($generate_llms_full_txt, '1'); ?>>
                                            <strong>Modify <code>/llms-full.txt</code> response</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            Expanded version with detailed AI search capabilities — for deeper AI ingestion.
                                            Same standard as <code>/llms.txt</code>, and the same rule about when the AI Search section appears.
                                        </p>

                                        <?php if ($llms_full_state === 'none'): ?>
                                            <p style="margin-top: 8px;">
                                                📄 <a href="<?php echo esc_url(home_url('/llms-full.txt')); ?>" target="_blank" rel="noopener">View current /llms-full.txt →</a>
                                            </p>
                                        <?php elseif ($llms_full_state === 'has_section'): ?>
                                            <div class="notice notice-success inline" style="margin: 10px 0; padding: 8px 12px;">
                                                <p style="margin: 0;">
                                                    ✓ Static <code>/llms-full.txt</code> detected with a Queryra AI Search section.
                                                    Looking good.
                                                </p>
                                            </div>
                                        <?php else: ?>
                                            <div class="notice notice-warning inline" style="margin: 10px 0; padding: 8px 12px;">
                                                <p style="margin: 0 0 8px 0;">
                                                    ⚠ Static <code>/llms-full.txt</code> detected, but missing the Queryra AI Search section.
                                                </p>
                                                <p style="margin: 8px 0 4px 0;">
                                                    <strong>Copy this expanded snippet into your <code>/llms-full.txt</code>:</strong>
                                                </p>
                                                <textarea readonly rows="20" class="large-text code queryra-snippet" onclick="this.select()"><?php echo esc_textarea($llms_helper->get_snippet_full()); ?></textarea>
                                                <button type="button" class="button button-secondary queryra-copy-snippet" data-target=".queryra-snippet:eq(1)" style="margin-top: 6px;">
                                                    <span class="dashicons dashicons-clipboard" style="vertical-align: text-bottom;"></span> Copy snippet
                                                </button>
                                                <span class="queryra-copy-feedback" style="margin-left: 8px; color: #46b450; display: none;">✓ Copied!</span>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>

                            <script>
                            (function($) {
                                $(document).on('click', '.queryra-copy-snippet', function() {
                                    var $btn = $(this);
                                    var $textarea = $btn.closest('.notice').find('textarea.queryra-snippet');
                                    if (!$textarea.length) return;
                                    $textarea[0].select();
                                    try {
                                        document.execCommand('copy');
                                        $textarea[0].setSelectionRange(0, 0);
                                        var $feedback = $btn.siblings('.queryra-copy-feedback');
                                        $feedback.fadeIn(150);
                                        setTimeout(function() { $feedback.fadeOut(300); }, 2000);
                                    } catch (e) {
                                        // Fallback: textarea is already selected, user can Ctrl/Cmd+C.
                                    }
                                });
                            })(jQuery);
                            </script>
                        </div>

                        <?php submit_button('Save Settings'); ?>
                    </form>

                    <?php $this->render_site_profile_setting(); ?>

                    <?php elseif ($active_tab === 'content'): ?>
                    <!-- Content Tab -->
                    <form method="post" action="options.php">
                        <?php settings_fields('queryra_settings_content'); ?>
                        <!-- Preserve product post type if selected in WooCommerce tab -->
                        <?php if (in_array('product', $post_types)): ?>
                            <input type="hidden" name="queryra_post_types[]" value="product">
                        <?php endif; ?>
                        <!-- Empty value to ensure callback is called even when no checkboxes selected -->
                        <input type="hidden" name="queryra_post_types[]" value="">

                        <div class="queryra-card">
                            <h2>
                                <span class="dashicons dashicons-media-document" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                WordPress Content
                            </h2>
                            <p>Select which post types to sync with Queryra and include in AI search</p>

                            <table class="form-table">
                                <tr>
                                    <th scope="row">Post Types</th>
                                    <td>
                                        <!-- Posts always enabled -->
                                        <label style="display: block; margin-bottom: 8px;">
                                            <input type="checkbox" checked disabled>
                                            <strong>Posts</strong>
                                            <span style="color: #646970; font-size: 13px; margin-left: 8px;">(always enabled)</span>
                                        </label>

                                        <!-- Pages optional -->
                                        <label style="display: block; margin-bottom: 8px;">
                                            <input type="checkbox"
                                                   name="queryra_post_types[]"
                                                   value="page"
                                                   <?php checked(in_array('page', $post_types)); ?>>
                                            <strong>Pages</strong>
                                        </label>

                                        <?php
                                        // Custom post types registered on this site (recipes,
                                        // vehicles, portfolios, etc.). 'post' is always on,
                                        // 'page' has its own row above, and 'product' is
                                        // configured on the dedicated WooCommerce tab — so we
                                        // skip those three and list the rest dynamically.
                                        $cpt_skip = array('post', 'page', 'product');
                                        foreach ($available_post_types as $pt_name => $pt_object):
                                            if (in_array($pt_name, $cpt_skip, true)) {
                                                continue;
                                            }
                                            $pt_label = isset($pt_object->labels->name) ? $pt_object->labels->name : $pt_name;
                                        ?>
                                        <label style="display: block; margin-bottom: 8px;">
                                            <input type="checkbox"
                                                   name="queryra_post_types[]"
                                                   value="<?php echo esc_attr($pt_name); ?>"
                                                   <?php checked(in_array($pt_name, $post_types)); ?>>
                                            <strong><?php echo esc_html($pt_label); ?></strong>
                                            <span style="color: #646970; font-size: 13px; margin-left: 8px;">(custom post type)</span>
                                        </label>
                                        <?php endforeach; ?>

                                        <p class="description">
                                            <span class="dashicons dashicons-info" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                            Posts are always included. Check any other content type to include it in AI search. After enabling a new type, run <strong>Import All</strong> to send its existing content to Queryra.
                                        </p>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">
                                        Auto Import
                                    </th>
                                    <td>
                                        <?php // Lets an unchecked box submit a value. Previously a hidden
                                              // copy of the CURRENT value sat at the top of this form, after
                                              // which the unchecked box submitted nothing — so the last value
                                              // in $_POST was the old one and Auto Import could not be
                                              // switched off at all. ?>
                                        <input type="hidden" name="queryra_auto_sync" value="0">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_auto_sync"
                                                   value="1"
                                                   <?php checked($auto_sync, '1'); ?>>
                                            <strong>Automatically import content to Queryra when published or updated</strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            <span class="dashicons dashicons-chart-line" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                            <strong>Search Boost:</strong> All posts/pages: 0.5 | Sticky posts: 1.0
                                        </p>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <?php submit_button('Save Settings'); ?>
                    </form>

                    <?php elseif ($active_tab === 'records'): ?>
                    <!-- Records Tab -->
                    <div class="queryra-card">
                        <h2>
                            <span class="dashicons dashicons-list-view" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                            Records in Queryra
                        </h2>
                        <p style="color: #646970;">Records are your WordPress content (posts, pages, products) imported to Queryra. AI uses these records to understand your content and deliver accurate search results.</p>

                        <table class="form-table" style="background: #f9f9f9; padding: 20px; border-radius: 5px; margin: 20px 0;">
                            <?php if (!empty($api_key) && $stats): ?>
                                <!-- Queryra Records -->
                                <tr>
                                    <th scope="row" style="padding: 8px 0; width: 180px;">
                                        <span class="dashicons dashicons-cloud" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                        Imported to Queryra
                                    </th>
                                    <td style="padding: 8px 0;">
                                        <?php
                                        $total = isset($stats['total_records']) ? $stats['total_records'] : 0;
                                        $limit = isset($stats['record_limit']) ? $stats['record_limit'] : 0;
                                        $percentage = isset($stats['usage_percentage']) ? $stats['usage_percentage'] : 0;

                                        // Determine progress bar color based on usage
                                        $bar_color = '#00a32a'; // Green (< 70%)
                                        if ($percentage >= 90) {
                                            $bar_color = '#d63638'; // Red (>= 90%)
                                        } elseif ($percentage >= 70) {
                                            $bar_color = '#f0b849'; // Yellow (70-89%)
                                        }
                                        ?>
                                        <div style="margin-bottom: 8px;">
                                            <strong style="font-size: 18px;">
                                                <?php echo esc_html(number_format($total)); ?>
                                                <?php if ($limit > 0): ?>
                                                    / <?php echo esc_html(number_format($limit)); ?>
                                                    <span style="color: #646970; font-size: 14px;">(<?php echo esc_html($percentage); ?>%)</span>
                                                <?php else: ?>
                                                    <span style="color: #646970; font-size: 14px;">(No metering on this plan)</span>
                                                <?php endif; ?>
                                            </strong>
                                        </div>

                                        <?php if ($limit > 0): ?>
                                            <!-- Progress Bar -->
                                            <div style="background: #f0f0f1; border-radius: 4px; height: 12px; overflow: hidden; max-width: 300px; position: relative;">
                                                <div style="background: <?php echo esc_attr($bar_color); ?>; height: 100%; width: <?php echo esc_attr($percentage); ?>%; transition: width 0.3s ease, background-color 0.3s ease; border-radius: 4px;"></div>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <tr>
                                    <td colspan="2" style="padding: 8px 0;">
                                        <span style="color: #f0b849;">
                                            <span class="dashicons dashicons-warning" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                            Connect your API key in Settings to view records
                                        </span>
                                    </td>
                                </tr>
                            <?php endif; ?>

                            <?php
                            // Get selected post types from settings
                            $selected_post_types = get_option('queryra_post_types', array('post'));
                            if (!is_array($selected_post_types)) {
                                $selected_post_types = array('post');
                            }

                            // Posts (always active).
                            //
                            // Counted with the same query the import uses, via
                            // Queryra_Sync::count_indexable(), so this screen and
                            // the setup wizard can never disagree. wp_count_posts()
                            // counted every published row and knew nothing about
                            // passwords, hidden products or WooCommerce's own pages.
                            $published_posts = Queryra_Sync::count_indexable('post');

                            // Pages (optional) — the category where Cart,
                            // Checkout and My account used to inflate the number.
                            $published_pages = Queryra_Sync::count_indexable('page');
                            $pages_active = in_array('page', $selected_post_types);

                            // Products (optional, WooCommerce)
                            $published_products = 0;
                            $products_active = false;
                            if (class_exists('WooCommerce')) {
                                $published_products = Queryra_Sync::count_indexable('product');
                                $products_active = in_array('product', $selected_post_types);
                            }

                            // Calculate total active content (posts always + pages/products if enabled)
                            $active_count = $published_posts;
                            if ($pages_active) {
                                $active_count += $published_pages;
                            }
                            if ($products_active) {
                                $active_count += $published_products;
                            }

                            // Custom post types selected for sync (recipes,
                            // vehicles, etc.) — counted into the active total
                            // and the breakdown alongside posts/pages/products.
                            $cpt_skip = array('post', 'page', 'product');
                            $active_custom_types = array();
                            foreach ($selected_post_types as $pt_name) {
                                if (in_array($pt_name, $cpt_skip, true)) {
                                    continue;
                                }
                                $pt_obj = get_post_type_object($pt_name);
                                if (!$pt_obj) {
                                    continue; // type no longer registered
                                }
                                $cpt_published = Queryra_Sync::count_indexable($pt_name);
                                $active_custom_types[] = array(
                                    'label' => isset($pt_obj->labels->name) ? $pt_obj->labels->name : $pt_name,
                                    'count' => $cpt_published,
                                );
                                $active_count += $cpt_published;
                            }

                            // Published content this number does NOT cover.
                            //
                            // The count only ever added what was switched on, so a shop
                            // with 2,529 products and Products left off read "11" and
                            // said nothing about the other 2,529. A number that is
                            // quietly partial is worse than no number: it answers the
                            // owner's question wrongly and they stop asking.
                            //
                            // Same whitelist the sanitiser uses, so this lists exactly
                            // what could be indexed and is not.
                            $excluded_types = array();
                            $indexable_types = array_diff(
                                get_post_types(array('public' => true)),
                                array('attachment', 'revision', 'nav_menu_item', 'wp_block')
                            );

                            foreach ($indexable_types as $pt_name) {
                                // Posts are always included, so they are never missing.
                                if ($pt_name === 'post' || in_array($pt_name, $selected_post_types, true)) {
                                    continue;
                                }

                                // Also counted the indexable way: what is listed
                                // as missing has to be content we could actually
                                // index. A type whose only published entries are
                                // WooCommerce's working pages drops out here, rather
                                // than being offered as content the owner is losing.
                                $published = Queryra_Sync::count_indexable($pt_name);
                                if ($published < 1) {
                                    continue; // nothing to be missing
                                }

                                $pt_obj = get_post_type_object($pt_name);
                                $excluded_types[] = array(
                                    'name'  => $pt_name,
                                    'label' => ($pt_obj && isset($pt_obj->labels->name)) ? $pt_obj->labels->name : $pt_name,
                                    'count' => $published,
                                );
                            }
                            ?>

                            <!-- WordPress Active Content -->
                            <tr>
                                <th scope="row" style="padding: 8px 0;">
                                    <span class="dashicons dashicons-wordpress" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                    Active in WordPress
                                </th>
                                <td style="padding: 8px 0;">
                                    <strong style="font-size: 18px;">
                                        <?php echo esc_html(number_format($active_count)); ?>
                                    </strong>
                                    <span style="color: #646970; font-size: 14px; margin-left: 5px;">
                                        (<?php
                                        $parts = array();
                                        if ($published_posts > 0) {
                                            $parts[] = number_format($published_posts) . ' post' . ($published_posts != 1 ? 's' : '');
                                        }
                                        if ($pages_active && $published_pages > 0) {
                                            $parts[] = number_format($published_pages) . ' page' . ($published_pages != 1 ? 's' : '');
                                        }
                                        if ($products_active && $published_products > 0) {
                                            $parts[] = number_format($published_products) . ' product' . ($published_products != 1 ? 's' : '');
                                        }
                                        foreach ($active_custom_types as $ct) {
                                            if ($ct['count'] > 0) {
                                                $parts[] = number_format($ct['count']) . ' ' . strtolower($ct['label']);
                                            }
                                        }
                                        echo esc_html(implode(', ', $parts));
                                        ?>)
                                    </span>

                                    <?php if (!empty($excluded_types)): ?>
                                        <?php
                                        $missing = array();
                                        foreach ($excluded_types as $ex) {
                                            $missing[] = number_format($ex['count']) . ' ' . strtolower($ex['label']);
                                        }
                                        // Products have their own tab; everything else is chosen on Content.
                                        $has_products = false;
                                        foreach ($excluded_types as $ex) {
                                            if ($ex['name'] === 'product') { $has_products = true; break; }
                                        }
                                        ?>
                                        <p style="margin: 6px 0 0 0; font-size: 13px; color: #646970;">
                                            <span class="dashicons dashicons-info-outline" style="font-size: 14px; width: 14px; height: 14px; color: #f0b849;"></span>
                                            Not counted and not searchable:
                                            <strong><?php echo esc_html(implode(', ', $missing)); ?></strong>.
                                            <a href="?page=queryra-search&amp;tab=<?php echo $has_products ? 'woocommerce' : 'content'; ?>">Turn <?php echo $has_products ? 'products' : 'them'; ?> on</a>
                                        </p>
                                    <?php endif; ?>
                                </td>
                            </tr>

                            <!-- Auto Import Status - Posts & Pages -->
                            <tr>
                                <th scope="row" style="padding: 8px 0; border-top: 1px solid #ddd; padding-top: 15px;">
                                    <span class="dashicons dashicons-media-document" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                    Auto Import (Posts & Pages)
                                </th>
                                <td style="padding: 8px 0; border-top: 1px solid #ddd; padding-top: 15px;">
                                    <strong style="font-size: 16px;">
                                        <?php echo $auto_sync === '1' ? 'Enabled' : 'Disabled'; ?>
                                    </strong>
                                    <span style="color: #646970; font-size: 14px; margin-left: 8px;">
                                        (<a href="?page=queryra-search&tab=content">Configure in Content</a>)
                                    </span>
                                </td>
                            </tr>

                            <!-- Auto Import Status - Products -->
                            <?php if (class_exists('WooCommerce')): ?>
                                <tr>
                                    <th scope="row" style="padding: 8px 0;">
                                        <span class="dashicons dashicons-cart" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                        Auto Import (Products)
                                    </th>
                                    <td style="padding: 8px 0;">
                                        <strong style="font-size: 16px;">
                                            <?php echo ($auto_sync === '1' && $products_active) ? 'Enabled' : 'Disabled'; ?>
                                        </strong>
                                        <span style="color: #646970; font-size: 14px; margin-left: 8px;">
                                            (<a href="?page=queryra-search&tab=woocommerce">Configure in WooCommerce</a>)
                                        </span>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </table>

                        <div style="background: #f0f6fc; border: 1px solid #d0e4f7; border-radius: 5px; padding: 15px; margin: 20px 0;">
                            <h3 style="margin-top: 0; color: #2271b1;">
                                <span class="dashicons dashicons-upload" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                Import Content to Queryra
                            </h3>
                            <p style="color: #646970; margin: 10px 0;">Send all published posts and pages to Queryra for indexing</p>
                            <button type="button" id="queryra-sync-all" class="button button-primary" style="margin-top: 10px;">
                                <span class="dashicons dashicons-upload" style="font-size: 16px; width: 16px; height: 16px; margin-top: 4px;"></span>
                                Import All to Queryra
                            </button>
                            <p class="description" style="margin-top: 8px;">
                                <span class="dashicons dashicons-info" style="font-size: 14px; width: 14px; height: 14px;"></span>
                                Content is imported in batches. Keep this tab open during import. If interrupted, you can safely re-run.
                            </p>
                            <div id="queryra-sync-status" style="margin-top: 10px;"></div>
                        </div>

                        <p style="color: #646970; margin-top: 20px;">View all indexed content in Queryra Dashboard:</p>
                        <ul style="color: #646970; margin-left: 20px;">
                            <li>Browse all imported posts, pages, and products</li>
                            <li>View record details (title, content, metadata)</li>
                            <li>Delete individual records</li>
                            <li>Filter and search your indexed content</li>
                        </ul>

                        <p style="margin-top: 20px;">
                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/records')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                Open Dashboard
                                <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                            </a>
                        </p>
                    </div>

                    <?php elseif ($active_tab === 'sync'): ?>
                    <!-- Sync Tab -->
                    <div class="queryra-card">
                        <h2>
                            <span class="dashicons dashicons-update" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                            Sync
                        </h2>

                        <p style="color: #646970; line-height: 1.6;">
                            Sync prepares your <strong>imported records</strong> (posts, pages, products in Queryra) for AI search.
                            Only content that has been imported to Records can be synced and made searchable.
                        </p>

                        <?php if (!empty($api_key) && $stats): ?>
                            <!-- Sync Status -->
                            <?php if (isset($stats['synced_records']) && isset($stats['unsynced_records'])): ?>
                            <?php
                                // Calculate sync progress
                                $synced = $stats['synced_records'];
                                $unsynced = $stats['unsynced_records'];
                                $total_sync = $synced + $unsynced;

                                // Nothing imported is 0%, not 100%.
                                //
                                // The old expression read "no records divided by no
                                // records = finished", so an empty index drew a full
                                // green bar over the words "0 / 0". That is the first
                                // screen an owner opens after setup fails, and it told
                                // them setup had succeeded. Red would be the other
                                // wrong answer — nothing is broken, nothing has arrived
                                // — so the empty case gets a neutral grey of its own.
                                $sync_percentage = $total_sync > 0 ? round(($synced / $total_sync) * 100) : 0;

                                // Determine sync progress bar color
                                $sync_bar_color = '#00a32a'; // Green (complete or nearly complete)
                                if ($total_sync === 0) {
                                    $sync_bar_color = '#c3c4c7'; // Grey (nothing to report yet)
                                } elseif ($sync_percentage < 50) {
                                    $sync_bar_color = '#d63638'; // Red (< 50%)
                                } elseif ($sync_percentage < 100) {
                                    $sync_bar_color = '#f0b849'; // Yellow (50-99%)
                                }
                            ?>

                            <table class="form-table" style="background: #f9f9f9; padding: 20px; border-radius: 5px; margin: 20px 0;">
                                <!-- Sync Progress Overview -->
                                <tr>
                                    <th scope="row" style="padding: 8px 0; width: 180px;">
                                        <span class="dashicons dashicons-update" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                        Sync Progress
                                    </th>
                                    <td style="padding: 8px 0;">
                                        <div style="margin-bottom: 8px;">
                                            <strong style="font-size: 18px;">
                                                <?php echo esc_html(number_format($synced)); ?> / <?php echo esc_html(number_format($total_sync)); ?>
                                                <span style="color: #646970; font-size: 14px;">(<?php echo esc_html($sync_percentage); ?>%)</span>
                                            </strong>
                                        </div>
                                        <!-- Sync Progress Bar -->
                                        <div style="background: #f0f0f1; border-radius: 4px; height: 12px; overflow: hidden; max-width: 300px; position: relative;">
                                            <div style="background: <?php echo esc_attr($sync_bar_color); ?>; height: 100%; width: <?php echo esc_attr($sync_percentage); ?>%; transition: width 0.3s ease, background-color 0.3s ease; border-radius: 4px;"></div>
                                        </div>
                                    </td>
                                </tr>

                                <tr>
                                    <th scope="row" style="padding: 8px 0; width: 180px;">
                                        <span class="dashicons dashicons-yes-alt" style="font-size: 18px; width: 18px; height: 18px; color: #46b450;"></span>
                                        Synced Records
                                    </th>
                                    <td style="padding: 8px 0;">
                                        <strong style="font-size: 18px; color: #46b450;">
                                            <?php echo esc_html(number_format($stats['synced_records'])); ?>
                                        </strong>
                                        <span style="color: #646970; font-size: 14px; margin-left: 8px;">Ready for AI search</span>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="padding: 8px 0;">
                                        <span class="dashicons dashicons-clock" style="font-size: 18px; width: 18px; height: 18px; color: #f0b849;"></span>
                                        Unsynced Records
                                    </th>
                                    <td style="padding: 8px 0;">
                                        <strong style="font-size: 18px; color: #f0b849;">
                                            <?php echo esc_html(number_format($stats['unsynced_records'])); ?>
                                        </strong>
                                        <span style="color: #646970; font-size: 14px; margin-left: 8px;">Waiting to be processed</span>
                                    </td>
                                </tr>
                            </table>
                            <?php endif; ?>
                        <?php else: ?>
                            <div style="background: #fff3cd; border-left: 4px solid #f0b849; padding: 15px; margin: 20px 0;">
                                <p style="margin: 0;">
                                    <span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    <strong>Connect your API key in Settings to view sync status</strong>
                                </p>
                            </div>
                        <?php endif; ?>

                        <!-- Important Info Box -->
                        <div style="background: #e7f3ff; border-left: 4px solid #2271b1; padding: 15px; margin: 20px 0; border-radius: 3px;">
                            <p style="margin: 0 0 10px 0;">
                                <span class="dashicons dashicons-info" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                <strong style="font-size: 15px;">Sync is a resource-intensive process</strong>
                            </p>
                            <p style="margin: 0 0 10px 0; color: #2c3338; line-height: 1.6;">
                                Sync analyzes and processes your content for AI understanding. This takes significant
                                computing resources, so how often it can run depends on your plan.
                            </p>
                            <?php
                            // A date computed for THIS account, never a rule restated
                            // here. Stating the rule is what put "once per month" on
                            // this screen and kept it there after the rule changed —
                            // and a rule cannot describe an account whose cadence
                            // differs without the screen revealing that other cadences
                            // exist. Until the API sends the date, the Dashboard is the
                            // only honest answer.
                            $next_sync = '';
                            if (isset($status['next_sync_available_at']) && $status['next_sync_available_at'] !== '') {
                                $next_sync = (string) $status['next_sync_available_at'];
                            } elseif (isset($stats['next_sync_available_at']) && $stats['next_sync_available_at'] !== '') {
                                $next_sync = (string) $stats['next_sync_available_at'];
                            }
                            ?>
                            <p style="margin: 0; color: #646970; font-size: 14px;">
                                <?php if ($next_sync !== ''): ?>
                                    Next sync available: <strong><?php echo esc_html($next_sync); ?></strong>
                                <?php else: ?>
                                    <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard')); ?>" target="_blank" rel="noopener">Check your sync schedule in the Dashboard</a>
                                <?php endif; ?>
                            </p>
                        </div>

                        <div style="background: #f0f6fc; border: 1px solid #d0e4f7; border-radius: 5px; padding: 15px; margin: 20px 0;">
                            <h3 style="margin-top: 0; color: #2271b1;">
                                <span class="dashicons dashicons-update" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                Run Sync
                            </h3>
                            <p style="color: #646970; margin: 10px 0; line-height: 1.6;">
                                Sync happens in Queryra Dashboard where your records are processed and prepared for AI search.
                                View sync history, logs, and trigger sync manually.
                            </p>
                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/sync')); ?>" target="_blank" rel="noopener" class="button button-secondary" style="margin-top: 10px;">
                                Open Dashboard
                                <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                            </a>
                        </div>
                    </div>

                    <?php elseif ($active_tab === 'search-history'): ?>
                    <!-- Search History Tab -->
                    <?php
                    // Fetch search stats from API (cached for 10 minutes)
                    $search_stats = null;
                    if (!empty($api_key)) {
                        $cache_key = 'queryra_search_stats';
                        $search_stats = get_transient($cache_key);

                        if ($search_stats === false) {
                            $search_stats = $this->api->get_search_stats('30');
                            if (!is_wp_error($search_stats)) {
                                set_transient($cache_key, $search_stats, 10 * MINUTE_IN_SECONDS);
                            } else {
                                $search_stats = null;
                            }
                        }
                    }
                    ?>
                    <div class="queryra-card">
                        <h2>
                            <span class="dashicons dashicons-chart-line" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                            Search Analytics
                        </h2>

                        <?php if (!$api_key): ?>
                            <div style="background: #fff3cd; border-left: 4px solid #f0b849; padding: 15px; margin: 20px 0;">
                                <p style="margin: 0;">
                                    <span class="dashicons dashicons-warning"></span>
                                    <strong>Connect your API key in Settings to view search analytics</strong>
                                </p>
                            </div>
                        <?php elseif (!$search_stats): ?>
                            <div style="background: #fff3cd; border-left: 4px solid #f0b849; padding: 15px; margin: 20px 0;">
                                <p style="margin: 0;">
                                    <span class="dashicons dashicons-warning"></span>
                                    <strong>Unable to load search analytics. Check your API connection.</strong>
                                </p>
                            </div>
                        <?php else: ?>
                            <!-- Total Searches Card -->
                            <div style="background: #f0f6fc; border: 1px solid #c3c4c7; border-radius: 4px; padding: 20px; margin-bottom: 20px;">
                                <span style="font-size: 36px; font-weight: 600; color: #1d2327;">
                                    <?php echo esc_html(number_format($search_stats['total_searches'])); ?>
                                </span>
                                <p style="margin: 5px 0 0 0; color: #646970;">
                                    searches in the last 30 days
                                </p>
                            </div>

                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                                <!-- Top 10 Searches -->
                                <div style="background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 20px;">
                                    <h3 style="margin-top: 0; display: flex; align-items: center; gap: 8px;">
                                        <span class="dashicons dashicons-star-filled" style="color: #f0b849;"></span>
                                        Top 10 Searches
                                    </h3>
                                    <?php if (empty($search_stats['top_queries'])): ?>
                                        <p style="color: #646970;">No searches yet.</p>
                                    <?php else: ?>
                                        <table style="width: 100%; border-collapse: collapse;">
                                            <?php foreach (array_slice($search_stats['top_queries'], 0, 10) as $i => $query): ?>
                                                <tr style="border-bottom: 1px solid #f0f0f1;">
                                                    <td style="padding: 8px 0; color: #646970; width: 30px;"><?php echo esc_html($i + 1); ?>.</td>
                                                    <td style="padding: 8px 0;"><?php echo esc_html($query['query']); ?></td>
                                                    <td style="padding: 8px 0; text-align: right; color: #646970;">
                                                        <strong><?php echo esc_html($query['count']); ?></strong>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </table>
                                    <?php endif; ?>
                                </div>

                                <!-- Zero Results (Opportunity!) -->
                                <div style="background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 20px;">
                                    <h3 style="margin-top: 0; display: flex; align-items: center; gap: 8px;">
                                        <span class="dashicons dashicons-warning" style="color: #d63638;"></span>
                                        Zero Results (Opportunity!)
                                    </h3>
                                    <p style="color: #646970; font-size: 13px; margin-bottom: 15px;">
                                        Customers searched for these but found nothing.
                                    </p>
                                    <?php
                                    // "All searches returned results" needs searches.
                                    //
                                    // With an empty list and a zero total the green tick
                                    // was answering a question nobody had asked: a shop
                                    // where nothing has been searched got told that
                                    // every search had succeeded. Same reason the trend
                                    // arrow above is hidden when the previous period is
                                    // zero — a statement about nothing is not good news.
                                    $searches_counted = isset($search_stats['total_searches'])
                                        ? (int) $search_stats['total_searches'] : 0;
                                    ?>
                                    <?php if (empty($search_stats['zero_results_queries']) && $searches_counted > 0): ?>
                                        <p style="color: #00a32a;">
                                            <span class="dashicons dashicons-yes-alt"></span>
                                            All searches returned results.
                                        </p>
                                    <?php elseif (empty($search_stats['zero_results_queries'])): ?>
                                        <p style="color: #646970;">
                                            No searches recorded in this period.
                                        </p>
                                    <?php else: ?>
                                        <table style="width: 100%; border-collapse: collapse;">
                                            <?php foreach (array_slice($search_stats['zero_results_queries'], 0, 10) as $query): ?>
                                                <tr style="border-bottom: 1px solid #f0f0f1;">
                                                    <td style="padding: 8px 0;"><?php echo esc_html($query['query']); ?></td>
                                                    <td style="padding: 8px 0; text-align: right; color: #d63638;">
                                                        <strong><?php echo esc_html($query['count']); ?></strong>×
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </table>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <p style="margin-top: 20px;">
                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/searches')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                View Full Analytics in Dashboard
                                <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                            </a>
                        </p>
                    </div>

                    <?php elseif ($active_tab === 'woocommerce'): ?>
                    <!-- WooCommerce Tab -->
                    <?php if (class_exists('WooCommerce')): ?>
                        <!-- WooCommerce Active -->
                        <form method="post" action="options.php">
                            <?php settings_fields('queryra_settings_woocommerce'); ?>
                            <!-- Preserve non-product post types from Content tab -->
                            <?php foreach ($post_types as $pt): ?>
                                <?php if ($pt !== 'product'): ?>
                                    <input type="hidden" name="queryra_post_types[]" value="<?php echo esc_attr($pt); ?>">
                                <?php endif; ?>
                            <?php endforeach; ?>

                            <div class="queryra-card">
                                <h2>
                                    <span class="dashicons dashicons-cart" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                    WooCommerce Products
                                </h2>

                                <!-- WooCommerce Detected -->
                                <div style="background: #e7f7ed; border-left: 4px solid #00a32a; padding: 15px; margin: 20px 0;">
                                    <p style="margin: 0;">
                                        <span class="dashicons dashicons-yes-alt" style="font-size: 20px; width: 20px; height: 20px; margin-right: 5px; color: #00a32a;"></span>
                                        <strong>WooCommerce Detected</strong>
                                    </p>
                                    <p style="margin: 10px 0 0 0; font-size: 13px;">
                                        WooCommerce plugin is active. Enable product search below.
                                    </p>
                                </div>

                                <table class="form-table">
                                    <tr>
                                        <th scope="row">
                                            Include Products
                                        </th>
                                        <td>
                                            <label>
                                                <input type="checkbox"
                                                       name="queryra_post_types[]"
                                                       value="product"
                                                       <?php checked(in_array('product', $post_types)); ?>>
                                                <strong>Enable Product Search</strong>
                                            </label>
                                            <p class="description" style="margin-top: 8px;">
                                                Include WooCommerce products in AI search results and sync them to Queryra.
                                            </p>
                                        </td>
                                    </tr>
                                </table>

                                <!-- What's Included -->
                                <div style="background: #e7f3ff; border-left: 4px solid #2271b1; padding: 15px; margin: 20px 0;">
                                    <h4 style="margin: 0 0 10px 0; font-size: 14px;">
                                        <span class="dashicons dashicons-info" style="font-size: 18px; width: 18px; height: 18px;"></span>
                                        What's Automatically Included for Products
                                    </h4>
                                    <p style="margin: 0 0 10px 0; font-size: 13px;">
                                        When you enable product search, Queryra automatically includes these fields in AI embeddings:
                                    </p>
                                    <ul style="margin: 0; padding-left: 20px; font-size: 13px; line-height: 1.8;">
                                        <li><strong>Product Title & Description</strong> - Full product content</li>
                                        <li><strong>Short Description</strong> - Product summary</li>
                                        <li><strong>SKU</strong> - Product code for exact matches</li>
                                        <li><strong>Price & Stock</strong> - Current pricing and availability</li>
                                        <li><strong>Product Categories & Tags</strong> - Taxonomy classification</li>
                                        <li><strong>Attributes</strong> - Color, Size, Material, and custom attributes</li>
                                        <li><strong>Featured Products</strong> - Boosted ranking (like sticky posts)</li>
                                    </ul>
                                </div>

                            </div>

                            <?php
                            // Queryra results for WooCommerce AI shopping (UCP).
                            //
                            // In the same form as the product switch above, so
                            // the one Save button saves both, and in the same
                            // settings group — see SETTINGS_GROUPS and
                            // tests/test-point-04-settings-groups.php, which
                            // reads the name="" attributes out of this file.
                            $ucp_on        = class_exists('Queryra_UCP') && Queryra_UCP::is_enabled();
                            $ucp_available = class_exists('Queryra_UCP') && Queryra_UCP::available();
                            $ucp_ai_live   = class_exists('Queryra_Search_Integration')
                                && Queryra_Search_Integration::ai_search_is_live();
                            $ucp_count     = class_exists('Queryra_UCP') ? Queryra_UCP::count_sentence() : '';
                            ?>
                            <div class="queryra-card">
                                <h2>
                                    <span class="dashicons dashicons-superhero-alt" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                    <?php esc_html_e('AI shopping results', 'queryra-ai-search'); ?>
                                </h2>

                                <table class="form-table">
                                    <tr>
                                        <th scope="row"><?php esc_html_e('AI shopping results', 'queryra-ai-search'); ?></th>
                                        <td>
                                            <?php
                                            // The hidden companion is what lets an unchecked box
                                            // submit a value; without it the switch can be turned
                                            // on and never off.
                                            ?>
                                            <input type="hidden" name="queryra_ucp_search" value="0">
                                            <label>
                                                <input type="checkbox"
                                                       name="queryra_ucp_search"
                                                       value="1"
                                                       <?php checked($ucp_on, true); ?>>
                                                <strong><?php esc_html_e('Answer AI assistants with Queryra results', 'queryra-ai-search'); ?></strong>
                                            </label>
                                            <p class="description" style="margin-top: 8px;">
                                                <?php esc_html_e('When AI assistants search your store through WooCommerce AI shopping, show them Queryra results. These searches count toward your plan.', 'queryra-ai-search'); ?>
                                            </p>

                                            <?php if (!$ucp_available): ?>
                                                <p class="description" style="margin-top: 10px; padding: 8px 10px; background: #fcf9e8; border-left: 3px solid #dba617;">
                                                    <?php esc_html_e('AI shopping is off in WooCommerce, so no assistant can reach your catalogue yet. Turn it on first, under WooCommerce → Settings → AI tools → AI shopping. Until then this switch has no effect.', 'queryra-ai-search'); ?>
                                                </p>
                                            <?php elseif (!$ucp_ai_live): ?>
                                                <p class="description" style="margin-top: 10px; padding: 8px 10px; background: #fcf9e8; border-left: 3px solid #dba617;">
                                                    <?php esc_html_e('These are the same results your own search box serves, so this needs AI search switched on and an API key. Without both, assistants keep getting WooCommerce results.', 'queryra-ai-search'); ?>
                                                </p>
                                            <?php endif; ?>

                                            <?php if ($ucp_count !== ''): ?>
                                                <p class="description" style="margin-top: 10px;">
                                                    <strong><?php echo esc_html($ucp_count); ?></strong>
                                                </p>
                                            <?php endif; ?>

                                            <p class="description" style="margin-top: 10px;">
                                                <?php esc_html_e('Needs WooCommerce 11.4 or newer. With this off, assistants are matched against product titles and SKUs by WooCommerce, exactly as they are today.', 'queryra-ai-search'); ?>
                                            </p>
                                        </td>
                                    </tr>
                                </table>
                            </div>

                            <?php submit_button('Save Settings'); ?>
                        </form>
                    <?php else: ?>
                        <!-- WooCommerce Not Active -->
                        <div class="queryra-card">
                            <h2>
                                <span class="dashicons dashicons-cart" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                WooCommerce Products
                            </h2>

                            <!-- WooCommerce Not Detected -->
                            <div style="background: #fff3cd; border-left: 4px solid #f0b849; padding: 15px; margin: 20px 0;">
                                <p style="margin: 0;">
                                    <span class="dashicons dashicons-warning" style="font-size: 20px; width: 20px; height: 20px; margin-right: 5px; color: #f0b849;"></span>
                                    <strong>WooCommerce Not Detected</strong>
                                </p>
                                <p style="margin: 10px 0 0 0; font-size: 13px;">
                                    WooCommerce plugin is not active. Install and activate WooCommerce to enable product search.
                                </p>
                            </div>

                            <!-- Information about WooCommerce integration -->
                            <div style="background: #f0f0f1; padding: 15px; margin: 20px 0; border-radius: 3px;">
                                <h3 style="margin-top: 0;">About WooCommerce Integration</h3>
                                <p>When you install and activate WooCommerce, you'll be able to:</p>
                                <ul style="line-height: 1.8;">
                                    <li>Include products in AI search results</li>
                                    <li>Automatically sync product data (title, description, SKU, categories, tags, attributes)</li>
                                    <li>Boost featured products in search rankings</li>
                                    <li>Enable customers to find products using natural language queries</li>
                                </ul>
                                <p style="margin-bottom: 0;">
                                    <a href="https://wordpress.org/plugins/woocommerce/" target="_blank" rel="noopener" class="button button-secondary">
                                        Learn More About WooCommerce
                                        <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                    </a>
                                </p>
                            </div>
                        </div>
                    <?php endif; ?>

                    <?php elseif ($active_tab === 'cache'): ?>
                    <!-- Cache Tab -->
                    <form method="post" action="options.php">
                        <?php settings_fields('queryra_settings_cache'); ?>

                        <div class="queryra-card">
                            <h2>
                                <span class="dashicons dashicons-performance" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                                Search Cache
                            </h2>

                            <div class="queryra-info-box" style="background: #e7f3ff; border-left: 4px solid #2271b1; padding: 15px; margin: 15px 0;">
                                <p style="margin: 0 0 12px 0;">
                                    <strong>How cache reduces API calls:</strong>
                                </p>
                                <ul style="margin: 5px 0 5px 20px; padding: 0; list-style: disc;">
                                    <li><strong>Without cache:</strong> Every search = 1 API call</li>
                                    <li><strong>With cache:</strong> Same search repeated = 0 API calls</li>
                                    <li><strong>Result:</strong> 10x-100x fewer API calls, faster responses</li>
                                </ul>
                                <p style="margin: 12px 0 0 0; font-size: 13px; color: #646970;">
                                    Cache is managed automatically by WordPress using Transients API.
                                    <a href="https://developer.wordpress.org/apis/transients/" target="_blank" rel="noopener" style="color: #2271b1;">Learn about WordPress Transients →</a>
                                </p>
                            </div>

                            <table class="form-table">
                                <tr>
                                    <th scope="row">
                                        <label for="queryra_cache_duration">Cache Duration</label>
                                    </th>
                                    <td>
                                        <select name="queryra_cache_duration" id="queryra_cache_duration" style="min-width: 200px;">
                                            <option value="0" <?php selected($cache_duration, 0); ?>>Disabled (no cache)</option>
                                            <option value="60" <?php selected($cache_duration, 60); ?>>1 minute</option>
                                            <option value="600" <?php selected($cache_duration, 600); ?>>10 minutes</option>
                                            <option value="3600" <?php selected($cache_duration, 3600); ?>>1 hour</option>
                                            <option value="86400" <?php selected($cache_duration, 86400); ?>>1 day (recommended)</option>
                                            <option value="604800" <?php selected($cache_duration, 604800); ?>>1 week</option>
                                            <option value="-1" <?php selected($cache_duration, -1); ?>>Forever (until cleared)</option>
                                        </select>
                                        <p class="description" style="margin-top: 8px;">
                                            How long to cache search results. Longer = fewer API calls, but slower updates when content changes.
                                        </p>
                                    </td>
                                </tr>
                            </table>

                            <?php submit_button('Save Settings'); ?>

                            <hr style="margin: 30px 0; border: none; border-top: 1px solid #ddd;">

                            <h3 style="margin-top: 0;">
                                <span class="dashicons dashicons-trash" style="font-size: 20px; width: 20px; height: 20px; margin-right: 8px;"></span>
                                Clear Cache
                            </h3>
                            <p style="color: #646970; margin-bottom: 15px;">
                                Clears all cached search results. Next search will fetch fresh data from Queryra API.
                            </p>
                            <button type="button" id="queryra-clear-cache" class="button button-secondary">
                                <span class="dashicons dashicons-trash" style="font-size: 16px; width: 16px; height: 16px; margin-top: 4px;"></span>
                                Clear All Search Cache
                            </button>
                            <span id="queryra-cache-status" style="margin-left: 10px;"></span>
                        </div>
                    </form>

                    <?php elseif ($active_tab === 'live-search'): ?>
                    <!-- Live Search Tab -->
                    <?php
                    $live_on       = get_option('queryra_live_search', '') === '1';
                    $b2bking_here  = class_exists('Queryra_Live_Search') && Queryra_Live_Search::b2bking_active();
                    $woo_here      = class_exists('Queryra_Live_Search') && Queryra_Live_Search::woocommerce_active();
                    $ai_live       = class_exists('Queryra_Search_Integration')
                        && Queryra_Search_Integration::ai_search_is_live();
                    ?>
                    <form method="post" action="options.php">
                        <?php settings_fields('queryra_settings_live_search'); ?>
                        <div class="queryra-card">
                            <h3><?php esc_html_e('Instant suggestions', 'queryra-ai-search'); ?></h3>

                            <table class="form-table" role="presentation">
                                <tr>
                                    <th scope="row"><?php esc_html_e('Live Search', 'queryra-ai-search'); ?></th>
                                    <td>
                                        <?php
                                        // The hidden companion is what lets an unchecked box
                                        // submit a value; without it the toggle can be switched
                                        // on and never off. It stays even when the checkbox is
                                        // disabled below, so saving this tab on a B2BKing shop
                                        // records "off" rather than writing nothing.
                                        ?>
                                        <input type="hidden" name="queryra_live_search" value="0">
                                        <label>
                                            <input type="checkbox"
                                                   name="queryra_live_search"
                                                   value="1"
                                                   <?php checked($live_on, true); ?>
                                                   <?php disabled($b2bking_here, true); ?>>
                                            <strong><?php esc_html_e('Show instant product suggestions as customers type', 'queryra-ai-search'); ?></strong>
                                        </label>
                                        <p class="description" style="margin-top: 8px;">
                                            <?php esc_html_e('If your theme already shows its own suggestions, leave this off — two dropdowns at once is worse than either.', 'queryra-ai-search'); ?>
                                        </p>

                                        <?php
                                        // Found on a real shop: the owner switched this on, saw it
                                        // working, and visitors did not — the page cache was still
                                        // serving the version from before, without the snippet that
                                        // starts it. Being logged in bypasses the cache, so the one
                                        // person checking is the one person who cannot see the
                                        // problem. The plugin does not clear anyone's cache for
                                        // them; it says what to do.
                                        ?>
                                        <p class="description" style="margin-top: 8px;">
                                            <?php esc_html_e('If your site uses a page cache — WP Super Cache, WP Rocket, LiteSpeed and the like — clear the whole cache after switching this on or off, not just the current page: visitors keep being served the old version, and you will not notice, because being logged in bypasses the cache.', 'queryra-ai-search'); ?>
                                        </p>

                                        <?php if (!$woo_here): ?>
                                            <p class="description" style="margin-top: 10px; padding: 8px 10px; background: #fcf9e8; border-left: 3px solid #dba617;">
                                                <?php esc_html_e('Suggestions are matched in your WooCommerce catalogue, so this needs WooCommerce. Without it the switch has no effect.', 'queryra-ai-search'); ?>
                                            </p>
                                        <?php endif; ?>

                                        <?php if ($b2bking_here): ?>
                                            <p class="description" style="margin-top: 10px; padding: 8px 10px; background: #fcf9e8; border-left: 3px solid #dba617;">
                                                <?php esc_html_e('B2BKing is active on this shop and brings its own product suggestions, which already use Queryra. Turning this on would draw a second dropdown over the first.', 'queryra-ai-search'); ?>
                                            </p>
                                        <?php elseif ($ai_live): ?>
                                            <p class="description" style="margin-top: 10px;">
                                                <?php esc_html_e('The last row of the dropdown hands the query to Queryra AI, so a shopper who describes what they want instead of naming it still gets an answer.', 'queryra-ai-search'); ?>
                                            </p>
                                        <?php else: ?>
                                            <p class="description" style="margin-top: 10px;">
                                                <?php esc_html_e('Suggestions work without a Queryra API key — they are matched here, in your shop. With a key, the last row also searches with AI for queries that do not match a product name.', 'queryra-ai-search'); ?>
                                            </p>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>
                        </div>

                        <?php
                        // The dropdown's own words, for owners who want different
                        // ones or a language this plugin has no pack for. Same
                        // form and same settings group as the switch above, so
                        // the single submit button at the end saves both.
                        //
                        // Written out one field at a time rather than looped:
                        // tests/test-point-04-settings-groups.php reads the
                        // name="" attributes straight out of this file to prove
                        // that every option in a group is really submitted by
                        // that group's form, and a name built at runtime is a
                        // name that test cannot see.
                        ?>
                        <div class="queryra-card">
                            <h3><?php esc_html_e('Dropdown texts', 'queryra-ai-search'); ?></h3>
                            <p style="color: #646970;">
                                <?php esc_html_e('Leave a field empty to keep the text shown below it, in your site\'s language where this plugin has been translated. Fill one in and your shoppers see exactly what you type, untranslated.', 'queryra-ai-search'); ?>
                            </p>
                            <p style="color: #646970;">
                                <?php
                                // Said out loud, because an owner who writes "with AI"
                                // into the second field undoes the one guarantee the
                                // two fields exist for.
                                esc_html_e('There are two last-row texts because the dropdown only promises AI when the search really will reach Queryra. Without a key, with the switch off, during an outage or with the monthly allowance spent, it shows the second one instead. Please do not mention AI there.', 'queryra-ai-search');
                                ?>
                            </p>

                            <table class="form-table">
                                <tr>
                                    <th scope="row">
                                        <label for="queryra_ls_text_ai"><?php esc_html_e('Last row, when the search reaches Queryra', 'queryra-ai-search'); ?></label>
                                    </th>
                                    <td>
                                        <input type="text"
                                               id="queryra_ls_text_ai"
                                               name="queryra_ls_text_ai"
                                               class="regular-text"
                                               maxlength="<?php echo esc_attr(Queryra_Live_Search::TEXT_MAX); ?>"
                                               placeholder="<?php echo esc_attr(__('Search with AI: “%s”', 'queryra-ai-search')); ?>"
                                               value="<?php echo esc_attr(get_option('queryra_ls_text_ai', '')); ?>">
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">
                                        <label for="queryra_ls_text_plain"><?php esc_html_e('Last row, when it does not', 'queryra-ai-search'); ?></label>
                                    </th>
                                    <td>
                                        <input type="text"
                                               id="queryra_ls_text_plain"
                                               name="queryra_ls_text_plain"
                                               class="regular-text"
                                               maxlength="<?php echo esc_attr(Queryra_Live_Search::TEXT_MAX); ?>"
                                               placeholder="<?php echo esc_attr(__('Search: “%s”', 'queryra-ai-search')); ?>"
                                               value="<?php echo esc_attr(get_option('queryra_ls_text_plain', '')); ?>">
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">
                                        <label for="queryra_ls_text_none"><?php esc_html_e('When nothing matched', 'queryra-ai-search'); ?></label>
                                    </th>
                                    <td>
                                        <input type="text"
                                               id="queryra_ls_text_none"
                                               name="queryra_ls_text_none"
                                               class="regular-text"
                                               maxlength="<?php echo esc_attr(Queryra_Live_Search::TEXT_MAX); ?>"
                                               placeholder="<?php echo esc_attr(__('No products matched', 'queryra-ai-search')); ?>"
                                               value="<?php echo esc_attr(get_option('queryra_ls_text_none', '')); ?>">
                                    </td>
                                </tr>
                            </table>

                            <p class="description">
                                <?php echo esc_html(sprintf(
                                    /* translators: 1: the literal placeholder %s, 2: how many characters a text may have. */
                                    __('%1$s is replaced with what the shopper typed, and only the first one in a text counts. Leave it out and the text shows without the query. Up to %2$s characters, plain text: tags and links are removed.', 'queryra-ai-search'),
                                    '%s',
                                    number_format_i18n(Queryra_Live_Search::TEXT_MAX)
                                )); ?>
                            </p>
                            <p class="description">
                                <?php esc_html_e('These texts are part of the page your visitors are served, so clear your page cache after changing them, the same as when switching suggestions on or off.', 'queryra-ai-search'); ?>
                            </p>

                            <?php submit_button(); ?>
                        </div>

                        <div class="queryra-card">
                            <h3><?php esc_html_e('If your theme has no search field', 'queryra-ai-search'); ?></h3>
                            <p style="color: #646970;">
                                <?php esc_html_e('Suggestions attach themselves to the search field your theme already renders. Some block themes render none on the home page or the shop page — place this shortcode where you want a field:', 'queryra-ai-search'); ?>
                            </p>
                            <p><code>[queryra_search]</code></p>
                        </div>

                        <div class="queryra-card">
                            <h3><?php esc_html_e('Not matching by SKU?', 'queryra-ai-search'); ?></h3>
                            <p style="color: #646970;">
                                <?php esc_html_e('If suggestions find products by name but never by code, WooCommerce\'s product lookup table is out of date — it is the table the search reads SKUs from. Rebuild it in WooCommerce → Status → Tools → “Regenerate product lookup tables”.', 'queryra-ai-search'); ?>
                            </p>
                        </div>
                    </form>

                    <?php elseif ($active_tab === 'support'): ?>
                    <!-- Support Tab -->
                    <div class="queryra-card">
                        <h2>
                            <span class="dashicons dashicons-sos" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                            Help & Support
                        </h2>
                        <p>Quick links to help you get the most out of Queryra</p>

                        <table class="form-table">
                            <tr>
                                <th scope="row">
                                    <span class="dashicons dashicons-dashboard" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    Dashboard
                                </th>
                                <td>
                                    <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                        Open Dashboard
                                        <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                    </a>
                                    <p class="description">Manage your synced records, view usage stats, and configure settings</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <span class="dashicons dashicons-book" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    Resources
                                </th>
                                <td>
                                    <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/docs/wordpress-integration')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                        View Resources
                                        <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                    </a>
                                    <p class="description">Getting started guides, plugin compatibility matrix (translation plugins, WooCommerce extensions), FAQs, and troubleshooting</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <span class="dashicons dashicons-format-chat" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    Community Help
                                </th>
                                <td>
                                    <a href="https://wordpress.org/support/plugin/queryra-ai-search/" target="_blank" rel="noopener" class="button button-secondary">
                                        Visit Forum
                                        <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                    </a>
                                    <p class="description">Independent community support on WordPress.org</p>
                                </td>
                            </tr>
                            <?php
                            // The Clubs row stood here: a Sandbox invitation in
                            // exchange for a backlink, and partner clubs paying
                            // commission. Both are shut to new applicants, so the
                            // panel was inviting people to a door that does not
                            // open — and asking for a link in return for it.
                            ?>
                            <tr>
                                <th scope="row">
                                    <span class="dashicons dashicons-cloud-upload" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    Need more records or searches?
                                </th>
                                <td>
                                    <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard')); ?>" target="_blank" rel="noopener" class="button button-secondary">
                                        Open Dashboard
                                        <span class="dashicons dashicons-external" style="font-size: 14px; width: 14px; height: 14px; margin-left: 5px;"></span>
                                    </a>
                                    <p class="description">If you need more space for testing — more products or posts than your current limit — feel free to send us a request from the dashboard.</p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <span class="dashicons dashicons-admin-generic" style="font-size: 20px; width: 20px; height: 20px;"></span>
                                    Instance ID
                                </th>
                                <td>
                                    <code style="padding: 4px 8px; background: #f0f0f0; user-select: all;"><?php echo esc_html(get_option('queryra_instance_id', 'N/A')); ?></code>
                                    <p class="description">Share this with support if requested</p>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <?php $this->render_filters_reference(); ?>

                    <?php endif; ?>

                </div>

                <!-- Sidebar -->
                <div class="queryra-sidebar">
                    <?php if ($api_error): ?>
                        <!-- API Error -->
                        <div class="queryra-card" style="border-left: 4px solid #dc3232;">
                            <h3>
                                <span class="dashicons dashicons-warning" style="color: #dc3232;"></span>
                                API Status
                            </h3>
                            <p style="margin: 10px 0; color: #646970;">
                                <span class="dashicons dashicons-dismiss" style="color: #dc3232;"></span>
                                API unavailable
                            </p>
                            <p style="margin: 10px 0; font-size: 13px; color: #646970;">
                                Check your API key or try again later.
                            </p>
                            <?php
                            // The index state, from the last answer this site kept.
                            //
                            // Everything below this branch — the whole AI Search card —
                            // lives in the elseif ($stats) arm, so an API that does not
                            // answer used to take the index state off the screen with it.
                            // That is the worst moment to remove it: the owner is already
                            // looking at an error and now cannot tell whether their
                            // catalogue is indexed. No new sentence, the same
                            // "N of M records indexed" the card prints, read from the
                            // option the front end's pre-flight already relies on.
                            $last = get_option('queryra_cached_stats');
                            if (is_array($last) && isset($last['total_records'], $last['synced_records'])):
                                ?>
                                <p style="margin: 10px 0; font-size: 13px; color: #646970;">
                                    <?php echo esc_html(sprintf(
                                        '%s of %s records indexed',
                                        number_format((int) $last['synced_records']),
                                        number_format((int) $last['total_records'])
                                    )); ?>
                                    <br>
                                    <span style="color: <?php echo $ai_search === '1' ? '#46b450' : '#d63638'; ?>;">
                                        <?php echo $ai_search === '1'
                                            ? esc_html__('AI search: On', 'queryra-ai-search')
                                            : esc_html__('AI search: Off', 'queryra-ai-search'); ?>
                                    </span>
                                </p>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($stats): ?>
                        <!-- Connection Status -->
                        <div class="queryra-card">
                            <h3>
                                <span class="dashicons dashicons-admin-network"></span>
                                Connection
                            </h3>

                            <p style="margin: 10px 0; color: #46b450;">
                                <span class="dashicons dashicons-yes-alt" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                <strong>Connected to Queryra</strong>
                            </p>
                            <p style="margin: 10px 0; font-size: 14px; color: #646970;">
                                <?php echo esc_html(number_format(isset($stats['synced_records']) ? (int) $stats['synced_records'] : 0)); ?> records synced | Plan: <?php echo esc_html(ucfirst(isset($stats['plan']) ? $stats['plan'] : 'unknown')); ?>
                            </p>
                        </div>

                        <!-- AI Search Status -->
                        <div class="queryra-card">
                            <h3>
                                <span class="dashicons dashicons-search"></span>
                                AI Search
                            </h3>

                            <?php
                            // Check all conditions for AI search.
                            // isset-guarded: the stats/status payload shape
                            // depends on the API version and plan — a missing
                            // key must not throw PHP 8 warnings into the page.
                            $plugin_enabled = $ai_search === '1';
                            $has_synced = !empty($stats['synced_records']);

                            // Asked of the API, not of the plan name. This used to
                            // read the window only for the free plan, which no longer
                            // exists — so every account was treated as permanently
                            // open, and one that the API had actually paused showed
                            // nothing here while its visitors quietly got keyword
                            // search.
                            $window_open = class_exists('Queryra_Search_Integration')
                                ? !Queryra_Search_Integration::window_closed($status)
                                : true;

                            // Monthly search usage, shown for every plan. Hitting the
                            // ceiling is the one limit a shop owner feels without
                            // being told: results go back to WordPress and nothing on
                            // this screen says why.
                            $searches_used  = isset($stats['searches_this_month']) ? (int) $stats['searches_this_month'] : null;
                            $searches_limit = isset($stats['searches_limit']) ? (int) $stats['searches_limit'] : 0;
                            $searches_known = ($searches_used !== null && $searches_limit > 0);
                            $searches_spent = $searches_known && $searches_used >= $searches_limit;
                            $searches_low   = $searches_known
                                && (($searches_used * 100) >= ($searches_limit * self::SEARCH_USAGE_WARN_PERCENT));

                            // When the allowance renews, read from the same
                            // /records/stats body through the widget's reader rather
                            // than parsed again here: the panel and the widget then
                            // cannot print different dates, or one of them a date and
                            // the other none. '' whenever the API did not say — every
                            // sentence below has a form that names no date, which is
                            // the whole reason the old "this month" had to go.
                            $searches_renews = ($searches_known && class_exists('Queryra_Dashboard_Widget'))
                                ? Queryra_Dashboard_Widget::renewal_date($stats)
                                : '';

                            // A spent allowance is as much a reason for visitors to be
                            // getting WordPress search as a shut window is. Leaving it out
                            // of this condition is what let the card say "active" while
                            // search had in fact stopped — the defect this point is about.
                            $can_search = $plugin_enabled && $has_synced && $window_open && !$searches_spent;

                            // How much of the catalogue actually reached the index.
                            // $has_synced above only answers "anything at all?", which
                            // is why one indexed record out of a hundred thousand read
                            // the same as a finished import: both simply "synced".
                            // Integer maths on purpose — no float comparison decides
                            // what colour a shop owner sees.
                            $total_records  = isset($stats['total_records']) ? (int) $stats['total_records'] : 0;
                            $synced_records = isset($stats['synced_records']) ? (int) $stats['synced_records'] : 0;

                            $index_complete = ($total_records > 0)
                                && (($synced_records * 100) >= ($total_records * self::INDEX_COVERAGE_GREEN_PERCENT));

                            // The count is shown in every state; the colour changes
                            // only when the gap is large. People who read numbers are
                            // served either way — the colour exists for the ones who
                            // do not, and they are the ones who leave without asking.
                            $index_counts = sprintf(
                                '%s of %s records indexed',
                                number_format($synced_records),
                                number_format($total_records)
                            );
                            ?>

                            <?php if ($total_records === 0): ?>
                                <!-- A: nothing sent to Queryra yet. Not a fault and not
                                     a warning — an unfinished setup, so it stays neutral
                                     and points at the import button rather than the
                                     Dashboard, where there would be nothing to act on. -->
                                <div style="padding: 10px; background: #f0f6fc; border-left: 3px solid #72aee6; border-radius: 3px; margin: 10px 0;">
                                    <p style="margin: 0 0 5px 0; color: #2271b1;">
                                        <span class="dashicons dashicons-info" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                        <strong>Setup not finished</strong>
                                    </p>
                                    <p style="margin: 0; font-size: 13px; color: #646970;">
                                        No content has been sent to Queryra yet, so visitors get standard WordPress search.
                                        <a href="?page=queryra-search&tab=records">Import your content</a>
                                    </p>
                                </div>
                            <?php elseif ($can_search && $index_complete): ?>
                                <!-- D: index effectively complete. -->
                                <div style="padding: 10px; background: #e7f5e7; border-left: 3px solid #46b450; border-radius: 3px; margin: 10px 0;">
                                    <p style="margin: 0 0 5px 0; color: #46b450;">
                                        <span class="dashicons dashicons-yes-alt" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                        <strong>AI search is active</strong>
                                    </p>
                                    <p style="margin: 0; font-size: 13px; color: #646970;">
                                        <?php echo esc_html($index_counts); ?>
                                    </p>
                                </div>
                            <?php else: ?>
                                <?php
                                // B and C are both amber, but they are not the same
                                // claim. With nothing indexed, AI search genuinely is
                                // not running. With a partial index it IS running — it
                                // just cannot see part of the catalogue. Heading them
                                // both "Unavailable" would swap one false statement for
                                // another, which is the defect this screen is fixing.
                                $search_running  = $plugin_enabled && $window_open && !$searches_spent && $synced_records > 0;
                                $amber_headline  = $search_running
                                    ? 'Some content is missing from search'
                                    : 'AI Search Unavailable';
                                ?>
                                <div style="padding: 10px; background: #fff3cd; border-left: 3px solid #f0b849; border-radius: 3px; margin: 10px 0;">
                                    <p style="margin: 0 0 8px 0; color: #f0b849;">
                                        <span class="dashicons dashicons-warning" style="font-size: 16px; width: 16px; height: 16px;"></span>
                                        <strong><?php echo esc_html($amber_headline); ?></strong>
                                    </p>

                                    <?php if (!$plugin_enabled): ?>
                                        <!-- This line used to call the plugin itself disabled,
                                             which was never true: the plugin is active, or this
                                             screen would not be rendering. What is off is AI
                                             search, and an owner reading the old wording went
                                             looking for a plugin to switch on somewhere. Kept
                                             shorter than the dashboard notice on purpose, so the
                                             two never repeat a sentence. -->
                                        <p style="margin: 0 0 5px 0; font-size: 13px; color: #646970;">
                                            • <?php esc_html_e('AI search is switched off.', 'queryra-ai-search'); ?>
                                            <a href="?page=queryra-search&tab=settings"><?php esc_html_e('Turn it on in Settings', 'queryra-ai-search'); ?></a>
                                        </p>
                                    <?php endif; ?>

                                    <?php if ($synced_records === 0): ?>
                                        <!-- B: content reached Queryra but none of it is
                                             indexed. The Dashboard is the right place —
                                             the plugin cannot run a sync itself. -->
                                        <p style="margin: 0 0 5px 0; font-size: 13px; color: #646970;">
                                            • <?php echo esc_html($index_counts); ?>. Visitors get standard WordPress search until a sync runs.
                                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/sync')); ?>" target="_blank" rel="noopener">Sync in Dashboard</a>
                                        </p>
                                    <?php elseif (!$index_complete): ?>
                                        <!-- C: search works, but part of the catalogue is
                                             invisible to it. Saying so is the entire point
                                             of this card. -->
                                        <p style="margin: 0 0 5px 0; font-size: 13px; color: #646970;">
                                            • <?php echo esc_html($index_counts); ?> — run a sync to include the rest. The records left out cannot be found yet.
                                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/dashboard/sync')); ?>" target="_blank" rel="noopener">Sync in Dashboard</a>
                                        </p>
                                    <?php endif; ?>

                                    <?php if ($plugin_enabled && $has_synced && $searches_spent && $window_open): ?>
                                        <!-- The ceiling, said out loud. Without this the
                                             owner's first sign is results getting worse. -->
                                        <p style="margin: 0 0 5px 0; font-size: 13px; color: #646970;">
                                            • <?php
                                            // The dated form is the widget's own sentence,
                                            // word for word, so its translations apply here
                                            // too. The dateless one below is this screen's
                                            // existing string, left exactly as it was: it is
                                            // already translated in several locales and a
                                            // reworded msgid would throw all of that away.
                                            echo esc_html($searches_renews !== ''
                                                ? sprintf(
                                                    /* translators: 1: searches used, 2: the allowance, 3: the date the allowance renews. */
                                                    __('Searches are used up (%1$s of %2$s). Visitors get standard WordPress search until your allowance renews on %3$s.', 'queryra-ai-search'),
                                                    number_format_i18n($searches_used),
                                                    number_format_i18n($searches_limit),
                                                    $searches_renews
                                                )
                                                : sprintf(
                                                    /* translators: 1: searches used, 2: the allowance. */
                                                    __('Searches are used up (%1$s of %2$s), so visitors get standard WordPress search until the allowance resets.', 'queryra-ai-search'),
                                                    number_format_i18n($searches_used),
                                                    number_format_i18n($searches_limit)
                                                )); ?>
                                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/pricing')); ?>" target="_blank" rel="noopener"><?php esc_html_e('See plans', 'queryra-ai-search'); ?></a>
                                        </p>
                                    <?php endif; ?>

                                    <?php if ($plugin_enabled && $has_synced && !$window_open): ?>
                                        <?php
                                        // The reason is whatever the API said. This line used to name
                                        // the plan and count down the minutes itself, so the panel went
                                        // on describing a rule after the rule had changed.
                                        // Through the same gauntlet as the notices channel:
                                        // this line had no length limit and no tag
                                        // stripping, and a compromised API needs no
                                        // notifications field when it can answer with
                                        // two megabytes of prose in `message`.
                                        $paused_reason = '';
                                        if (isset($status['message']) && class_exists('Queryra_Notices')) {
                                            $paused_reason = Queryra_Notices::sanitize_message($status['message']);
                                        }
                                        if ($paused_reason === '') {
                                            $paused_reason = 'AI search is paused on your current plan.';
                                        }
                                        ?>
                                        <p style="margin: 0 0 5px 0; font-size: 13px; color: #646970;">
                                            • <?php echo esc_html($paused_reason); ?>
                                            <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/pricing')); ?>" target="_blank" rel="noopener">See plans</a>
                                        </p>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <!-- Status Details -->
                            <div style="margin: 10px 0; font-size: 13px;">
                                <p style="margin: 0 0 5px 0; color: #646970;">
                                    <span class="dashicons dashicons-<?php echo $plugin_enabled ? 'yes' : 'no'; ?>" style="font-size: 14px; width: 14px; height: 14px; color: <?php echo $plugin_enabled ? '#46b450' : '#d63638'; ?>;"></span>
                                    <?php echo $plugin_enabled
                                        ? esc_html__('AI search: On', 'queryra-ai-search')
                                        : esc_html__('AI search: Off', 'queryra-ai-search'); ?>
                                </p>
                                <p style="margin: 0 0 5px 0; color: #646970;">
                                    <span class="dashicons dashicons-<?php echo $has_synced ? 'yes' : 'no'; ?>" style="font-size: 14px; width: 14px; height: 14px; color: <?php echo $has_synced ? '#46b450' : '#d63638'; ?>;"></span>
                                    Synced: <?php echo esc_html(number_format(isset($stats['synced_records']) ? (int) $stats['synced_records'] : 0)); ?> records
                                </p>
                                <?php if ($searches_known): ?>
                                    <p style="margin: 0 0 5px 0; color: #646970;">
                                        <span class="dashicons dashicons-<?php echo $searches_low ? 'warning' : 'yes'; ?>" style="font-size: 14px; width: 14px; height: 14px; color: <?php echo $searches_low ? '#f0b849' : '#46b450'; ?>;"></span>
                                        <?php
                                        // Was "Searches: X of Y this month" — hardcoded
                                        // English AND a calendar claim nothing backed.
                                        // Both sentences are the widget's, word for word,
                                        // so the two screens read alike and the existing
                                        // translations carry over untouched.
                                        echo esc_html($searches_renews !== ''
                                            ? sprintf(
                                                /* translators: 1: searches used, 2: the allowance, 3: the date the allowance renews. */
                                                __('%1$s of %2$s searches used, renewing on %3$s', 'queryra-ai-search'),
                                                number_format_i18n($searches_used),
                                                number_format_i18n($searches_limit),
                                                $searches_renews
                                            )
                                            : sprintf(
                                                /* translators: 1: searches used, 2: the allowance. */
                                                __('%1$s of %2$s searches used', 'queryra-ai-search'),
                                                number_format_i18n($searches_used),
                                                number_format_i18n($searches_limit)
                                            )); ?>
                                    </p>
                                <?php endif; ?>
                                <?php if (!$window_open): ?>
                                    <!-- Only when it is shut. "Window: Open" on every plan
                                         every day is a line nobody reads twice. -->
                                    <p style="margin: 0; color: #646970;">
                                        <span class="dashicons dashicons-no" style="font-size: 14px; width: 14px; height: 14px; color: #d63638;"></span>
                                        Window: Closed
                                    </p>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>

                    <div class="queryra-card">
                        <h3>Support</h3>
                        <p>Need help? Contact us:</p>
                        <p><a href="mailto:contact@queryra.com">contact@queryra.com</a></p>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * AJAX: Clear all search cache
     */
    public function ajax_clear_cache() {
        check_ajax_referer('queryra_cache', 'nonce');

        // Capability first, state second. A nonce proves the request came from
        // a page this user was served, not that this user may clear a cache —
        // a subscriber with any Queryra screen open holds a valid one.
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized');
            return;
        }

        // The screen's own snapshot of stats and status goes too, so the page
        // the owner lands on after this shows the result rather than the minute
        // before it.
        delete_transient(self::ADMIN_API_SNAPSHOT_KEY);

        // Invalidate every cached search by bumping the version salt that
        // is part of each cache key. This works regardless of where
        // transients actually live — on Redis/Memcached hosts they are not
        // in wp_options, so the SQL cleanup below alone would delete zero
        // rows while reporting success.
        $cache_version = (int) get_option('queryra_cache_version', 1);
        update_option('queryra_cache_version', $cache_version + 1);

        global $wpdb;

        // Delete orphaned transient rows from the DB (sites without an
        // external object cache).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk transient cleanup
        $deleted = $wpdb->query("
            DELETE FROM {$wpdb->options}
            WHERE option_name LIKE '_transient_queryra_search_%'
            OR option_name LIKE '_transient_timeout_queryra_search_%'
        ");

        if ($deleted !== false) {
            wp_send_json_success(array(
                'message' => 'Cache cleared successfully',
                'deleted' => $deleted
            ));
        } else {
            wp_send_json_error('Failed to clear cache');
        }
    }

    /**
     * AJAX: Persist that the user has dismissed the "tell visitors about AI search" tip.
     * Shared option between Settings tab and wizard step 4.
     */
    public function ajax_dismiss_ux_tip() {
        check_ajax_referer('queryra_dismiss_ux_tip');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized', 403);
            return;
        }
        update_option('queryra_ux_tip_dismissed', '1');
        wp_send_json_success();
    }
}
