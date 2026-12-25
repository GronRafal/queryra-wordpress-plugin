<?php
/**
 * Queryra Analytics - Anonymous plugin usage tracking
 *
 * Collects anonymous usage data to improve the plugin.
 * No personal data is collected. See https://queryra.com/privacy
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Analytics {

    /**
     * Analytics API endpoint
     */
    const API_ENDPOINT = 'https://queryra.com/api/v1/analytics/events';

    /**
     * Option holding the local "Recent issues" log shown in wp-admin.
     */
    const RECENT_ERRORS_OPTION = 'queryra_recent_errors';

    /**
     * Maximum number of entries kept in the local issue log.
     */
    const RECENT_ERRORS_MAX = 10;

    /**
     * When this install first had a working API key. Absent = never had one.
     *
     * A timestamp rather than a flag so the backend question "how long did
     * this install take to connect" stays answerable later, and because a
     * timestamp reads as a fact where a bare 1 reads as a setting.
     *
     * Deliberately NOT derived from the current validation state on every
     * call: queryra_api_key_validation is overwritten with 'error' by any
     * later failure and deleted outright when the key is cleared, so a live
     * read would silence an install exactly when its key stopped working —
     * the moment its errors matter most. This latches once and stays.
     */
    const CONNECTED_OPTION = 'queryra_key_connected_at';

    /**
     * Option holding where this install came from, recorded once at activation.
     *
     * Three fields and nothing else: which Add Plugins tab the owner activated
     * from, what they typed into that screen's search box, and the language of
     * their own admin account. Never a full address and never a domain — the
     * Referer line is read, mapped to one of a fixed set of words, and thrown
     * away. The three key names are fixed by the backend: the events panel and
     * the database query read exactly install_tab, install_search_phrase and
     * admin_locale.
     */
    const INSTALL_SOURCE_OPTION = 'queryra_install_source';

    /**
     * Longest search phrase we keep, in characters.
     */
    const INSTALL_PHRASE_MAX = 100;

    /**
     * Record that a key just validated, once.
     *
     * Called from the success branch of the key validation rather than
     * inferred later, so the latch is set by the event it describes.
     */
    public static function mark_connected() {
        if (!get_option(self::CONNECTED_OPTION)) {
            update_option(self::CONNECTED_OPTION, time(), false);
        }
    }

    /**
     * Has this install ever had a working API key?
     *
     * Public because a one-shot event has to ask BEFORE it spends its marker.
     * maybe_send_activation_event() deletes its flag before sending, to stop
     * two concurrent requests both firing the event; asking here first is what
     * turns a suppressed activation into a DEFERRED one instead of a lost one.
     *
     * The second branch is the upgrade path, and it needs no migration: an
     * install that is already connected has a stored successful validation, so
     * the first call latches from it. An install whose key is currently broken
     * re-latches on its next successful validation, which the lazy validator
     * runs on an admin page load.
     *
     * @return bool
     */
    public static function install_is_connected() {
        if (get_option(self::CONNECTED_OPTION)) {
            return true;
        }

        $validation = get_option('queryra_api_key_validation');
        if (is_array($validation)
            && isset($validation['level'])
            && $validation['level'] === 'success'
        ) {
            self::mark_connected();
            return true;
        }

        return false;
    }

    /**
     * Record where this activation came from, once.
     *
     * Called from activate(), which runs in the same request as the click on
     * "Activate" — the only moment anything still names the screen the owner
     * came from. The activate link itself carries nothing to work with
     * (plugins.php?_wpnonce=...&action=activate&plugin=... has no tab and no
     * search phrase), so the Referer header is the single carrier, measured
     * through every install path on 2026-12-07.
     *
     * Written ONLY when the option is empty. Deactivating and activating again
     * from the Plugins list would otherwise overwrite the real source with
     * plugins-list and lose it for good — and a reinstall is exactly when that
     * happens.
     */
    public static function record_install_source() {
        // The opt-out comes first, and it stops the RECORDING, not just the
        // sending. The readme promises this switch turns off everything
        // described in its analytics section, and this field is described
        // under that promise — so on a site that set it, the option is never
        // written at all and there is nothing to leave later.
        if (defined('QUERYRA_DISABLE_ANALYTICS') && QUERYRA_DISABLE_ANALYTICS) {
            return;
        }

        if (get_option(self::INSTALL_SOURCE_OPTION)) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only header; the activation request itself is nonce-verified by core.
        $referer = isset($_SERVER['HTTP_REFERER']) ? esc_url_raw(wp_unslash($_SERVER['HTTP_REFERER'])) : '';

        // No autoload: this is read twice in the life of an install (the
        // activation report and the survey answer), so it has no business on
        // every page load.
        add_option(
            self::INSTALL_SOURCE_OPTION,
            self::parse_install_source($referer, get_user_locale()),
            '',
            false
        );
    }

    /**
     * Turn an activation Referer into the three fields we keep.
     *
     * Pure on purpose. Every branch is covered by
     * tests/test-install-source.php against headers measured on a real
     * WordPress, so the mapping can be checked without a browser.
     *
     * @param string $referer Raw Referer header; '' when there is none.
     * @param string $locale  get_user_locale() — the ADMIN ACCOUNT's language.
     *                        That is the one the plugin directory answers in,
     *                        and it is not necessarily the site's language.
     * @return array install_tab, install_search_phrase, admin_locale.
     */
    public static function parse_install_source($referer, $locale) {
        $source = array(
            'install_tab'           => 'none',
            'install_search_phrase' => '',
            'admin_locale'          => (string) $locale,
        );

        $referer = trim((string) $referer);
        if ($referer === '') {
            // No header at all: WP-CLI, a hosting installer, anything that is
            // not a browser following a link. 'none' is a measured fact here,
            // not a failure to parse.
            return $source;
        }

        $path   = (string) wp_parse_url($referer, PHP_URL_PATH);
        $query  = (string) wp_parse_url($referer, PHP_URL_QUERY);
        $args   = array();
        if ($query !== '') {
            wp_parse_str($query, $args);
        }
        // basename(), so network/plugins.php lands on the same branch as
        // plugins.php and a subdirectory install is not a special case.
        $screen = strtolower(basename($path));
        $action = isset($args['action']) ? sanitize_key($args['action']) : '';

        if ($screen === 'update.php' && $action === 'upload-plugin') {
            // A ZIP the owner uploaded. Worth telling apart from the
            // directory, which is the whole reason this field exists.
            $source['install_tab'] = 'upload';
            return $source;
        }

        if ($screen === 'plugins.php') {
            // Installed earlier, activated later from the list. The first
            // source is unknowable by then — this says so rather than guessing.
            $source['install_tab'] = 'plugins-list';
            return $source;
        }

        if ($screen === 'plugin-install.php') {
            $tab = isset($args['tab']) ? sanitize_key($args['tab']) : '';
            if ($tab === '') {
                // From the directory screen, tab unknown: core picks which tab
                // to show when the parameter is absent, so naming one would be
                // a guess. Its own value rather than 'other', because this IS
                // a known origin — counted as 'other' it would share a bucket
                // with the bare domain a strict Referrer-Policy leaves behind,
                // and "came from the directory" is not "no idea where from".
                $source['install_tab'] = 'plugin-install';
                return $source;
            }

            $source['install_tab'] = $tab;
            if ($tab === 'search') {
                $source['install_search_phrase'] = self::clean_install_phrase(
                    isset($args['s']) ? $args['s'] : ''
                );
            }
            return $source;
        }

        $source['install_tab'] = 'other';
        return $source;
    }

    /**
     * The words typed into the directory's search box, as we keep them.
     *
     * Already decoded by wp_parse_str, so "produkt%C3%B3w" arrives as
     * "produktów" and "+" as a space. Tags and control characters go, the ends
     * are trimmed, and the result is cut to INSTALL_PHRASE_MAX CHARACTERS —
     * characters, not bytes, so a Polish or Greek phrase is never cut through
     * the middle of a letter.
     *
     * @param mixed $raw Value of `s` from the Referer query string.
     * @return string
     */
    private static function clean_install_phrase($raw) {
        $phrase = trim(sanitize_text_field(is_scalar($raw) ? (string) $raw : ''));
        if ($phrase === '') {
            return '';
        }

        if (function_exists('mb_substr')) {
            return mb_substr($phrase, 0, self::INSTALL_PHRASE_MAX, 'UTF-8');
        }

        // No mbstring: cut on bytes, then drop whatever that left broken, so
        // an invalid UTF-8 tail can never reach the JSON encoder.
        return (string) wp_check_invalid_utf8(substr($phrase, 0, self::INSTALL_PHRASE_MAX), true);
    }

    /**
     * The install-source fields, ready to merge into an event's meta.
     *
     * An EMPTY array when nothing was recorded — an install that was activated
     * before this plugin version, where the header is simply not knowable
     * afterwards. Reporting 'none' there would be a lie: 'none' means the
     * header was measured and absent (WP-CLI), not that no record exists.
     *
     * Always an associative array, rebuilt key by key. The backend turns a
     * meta that arrives as a JSON list into nothing at all, and a field at the
     * top level of the payload is dropped without a word — these three only
     * count inside meta, under exactly these names.
     *
     * @return array
     */
    public static function install_source_meta() {
        // Checked here too, not only in record_install_source(): a site that
        // added the switch AFTER activating already has the option, and the
        // promise is that nothing of this leaves once the switch is on.
        if (defined('QUERYRA_DISABLE_ANALYTICS') && QUERYRA_DISABLE_ANALYTICS) {
            return array();
        }

        $source = get_option(self::INSTALL_SOURCE_OPTION);
        if (!is_array($source) || !isset($source['install_tab'])) {
            return array();
        }

        return array(
            'install_tab'           => (string) $source['install_tab'],
            'install_search_phrase' => isset($source['install_search_phrase'])
                ? (string) $source['install_search_phrase']
                : '',
            'admin_locale'          => isset($source['admin_locale'])
                ? (string) $source['admin_locale']
                : '',
        );
    }

    /**
     * Track an event.
     *
     * @param string $event          Event name.
     * @param array  $meta           Optional event-specific metadata (HTTP
     *                               status, batch info, error text, etc.).
     *                               Sanitised payload kept under 2 KB to stay
     *                               non-disruptive.
     * @param bool   $user_initiated The person filled something in and
     *                               submitted it. Only the site-profile ANSWER
     *                               and the deactivation survey answer pass
     *                               true; everything else is automatic and
     *                               waits for a working key.
     * @return bool Whether the request was dispatched.
     */
    public static function track($event, $meta = array(), $user_initiated = false) {
        // Check opt-out. First, and ahead of the connection gate, because it
        // is the stronger statement: it stops the two user-sent events too.
        if (defined('QUERYRA_DISABLE_ANALYTICS') && QUERYRA_DISABLE_ANALYTICS) {
            return false;
        }

        // Nothing automatic leaves an install that has never had a working
        // key. $user_initiated marks the events a person typed and submitted
        // — the site-profile ANSWER and the deactivation survey answer — which
        // go out whatever the key state is, because the person sending them
        // asked for that. A site-profile SKIP is not one of them: declining to
        // answer is not a submission.
        //
        // Placed above get_instance_id() on purpose: an install that sends
        // nothing never mints an install id either.
        if (!$user_initiated && !self::install_is_connected()) {
            return false;
        }

        // Build payload
        $payload = array(
            'instance_id'        => self::get_instance_id(),
            'event'              => $event,
            'environment'        => self::detect_environment(),
            'wp_version'         => get_bloginfo('version'),
            'php_version'        => phpversion(),
            'plugin_version'     => QUERYRA_VERSION,
            'woocommerce_active' => class_exists('WooCommerce'),
            // Whether the master AI-search switch is ON. It ships OFF, so
            // without this flag an install with plenty of synced records but
            // no search traffic is ambiguous: never enabled, or enabled with
            // no visitors? Those need opposite responses (onboarding vs
            // marketing), and nothing on the backend can tell them apart.
            'ai_search_enabled'  => get_option('queryra_ai_search') === '1',
            // Whether this store answers AI assistants shopping through
            // WooCommerce, and how many such searches reached it this month.
            // Two fields for one question nobody can answer today: is anything
            // out there asking, and did any owner switch this on? The count is
            // the store's own local tally — a number and nothing else, no
            // phrases and no addresses — and it is counted whether the switch
            // is on or off, so a zero here means "nothing asked", not "nothing
            // was answered". Both ride the existing payload: the opt-out above
            // covers them like everything else, and an install that sends no
            // telemetry sends none of this.
            'ucp_results_enabled' => class_exists('Queryra_UCP') && Queryra_UCP::is_enabled(),
            'ucp_searches_month'  => class_exists('Queryra_UCP') ? Queryra_UCP::searches_this_month() : 0,
            'products_count'     => self::count_products(),
            'posts_count'        => self::count_posts(),
            'pages_count'        => self::count_pages(),
            'custom_post_types'  => self::count_custom_post_types(),
            // Which content types the owner actually enabled, and how many
            // published items that adds up to. The per-type counts above are
            // raw site inventory; THIS is the number that matters — how many
            // records this install should end up with. Works the same for a
            // WooCommerce store and a blog, so a single figure describes any
            // site, and comparing it against the records actually synced
            // reveals a half-finished import.
            'post_types_enabled' => self::get_enabled_post_types(),
            'indexable_count'    => self::count_indexable(),
            'timestamp'          => gmdate('c'),
        );

        // Merge optional event-specific metadata. Hard cap on JSON length so a
        // pathological error payload (5MB stack trace, etc.) cannot block the
        // request — telemetry must be cheap and never affect site performance.
        if (!empty($meta) && is_array($meta)) {
            $encoded = wp_json_encode($meta);
            if (is_string($encoded) && strlen($encoded) > 2048) {
                $meta = array('truncated' => true, 'size' => strlen($encoded));
            }
            $payload['meta'] = $meta;
        }

        // Send non-blocking request
        // safe_ variant for consistency with the API client. The endpoint here
        // is a class constant, so there is nothing to redirect it — this costs
        // nothing and removes the need to check twice which call is which.
        wp_safe_remote_post(self::API_ENDPOINT, array(
            'body'     => wp_json_encode($payload),
            'headers'  => array('Content-Type' => 'application/json'),
            'timeout'  => 5,
            'blocking' => false,
        ));

        // "Dispatched", not "delivered" — the request is non-blocking, so
        // nothing here can know more than that. It is enough for the one
        // question a caller has: may I now spend my one-shot marker?
        return true;
    }

    /**
     * Report a plugin error: telemetry event + local issue log.
     *
     * Single entry point for every error surface (sync, search, key
     * validation, integrations). Sends the `error_reported` telemetry
     * event AND appends the error to the local "Recent issues" log
     * rendered on the Settings tab — so the site owner sees the same
     * problems we see, without digging through debug.log.
     *
     * The local log is written even when QUERYRA_DISABLE_ANALYTICS is
     * set: the opt-out covers data leaving the site, not the user's
     * own visibility into their install.
     *
     * @param array $meta Error metadata — same shape as track() meta.
     *                    Recognised keys for the local log: category,
     *                    context/stage, code/http_status, error/error_text/reason.
     */
    public static function report_error($meta) {
        $meta = self::redact_error_text($meta);

        self::track('error_reported', $meta);
        self::remember_error($meta);
    }

    /**
     * Take machine identity out of an error message before it travels.
     *
     * A failed request names the machine it could not reach — the host asked
     * for, the address it resolved to, the port refused. On a real site that
     * text is the owner's internal network: container addresses, private
     * ranges, the hostname of their database. It was leaving verbatim for our
     * analytics endpoint and being printed back in Recent issues, and an
     * ordinary DNS hiccup was enough to send it. Nobody agreed to share that.
     *
     * Both the outbound event and the local log pass through here, because
     * both read the same $meta.
     *
     * @param array $meta Error metadata as handed to report_error().
     * @return array
     */
    private static function redact_error_text($meta) {
        if (!is_array($meta)) {
            return $meta;
        }

        // The same three keys remember_error() reads a message out of.
        foreach (array('error', 'error_text', 'reason') as $key) {
            if (empty($meta[$key]) || !is_string($meta[$key])) {
                continue;
            }
            $meta[$key] = self::redact_identifiers($meta[$key]);
        }

        return $meta;
    }

    /**
     * @param string $text
     * @return string
     */
    private static function redact_identifiers($text) {
        // A transport failure keeps its number and nothing else. The number is
        // a documented, stable code — 6 is "host not resolved", 7 is
        // "connection refused", 28 is "timed out" — so it carries the entire
        // diagnosis by itself, and every other word in the sentence is a
        // detail about somebody else's network.
        if (preg_match('/\bcURL error (\d+)/i', $text, $matches)) {
            return 'cURL error ' . $matches[1];
        }

        // Anything else keeps its sentence, minus whatever names a machine.
        // Paths go first, and go out whole. A directory layout describes the
        // host as surely as its address does: /home/<account>/ carries the
        // hosting account name, a container path carries the stack, and a
        // backup filename can carry more than either. Running before the host
        // rule also matters — '.../class-queryra-api.php' ends in something
        // that looks exactly like a domain, so the host rule alone would eat
        // the filename and leave the whole directory tree standing.
        // A URL keeps its route: every slash in '//host/v1/search' follows a
        // ':' or a word character, so the lookbehind skips it, and the host
        // part is handled below.
        $text = preg_replace('#(?<![\w:/])/(?:[\w.\-]+(?: [\w.\-]+)*/)+[\w.\-]*#', '[path]', $text);
        $text = preg_replace('#\b[A-Za-z]:\\\\(?:[\w.\-]+\\\\)*[\w.\-]*#', '[path]', $text);
        // A directory name may hold spaces ("/Users/jane/My Site/..."), so a
        // segment may too — but only one space at a time and only when another
        // segment follows it, which is what keeps the match from running on
        // into the prose after the path ("/var/log/x.log and nothing else").
        // The sweep below is the backstop: the relative form has no leading
        // slash to match on, and it finishes anything the rules above cut
        // short.
        $text = preg_replace('#\b(?:wp-content|wp-includes|wp-admin|public_html|htdocs)/[\w.\-/]*#', '[path]', $text);
        $text = preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '[ip]', $text);
        $text = preg_replace('/\b(?:[0-9a-f]{1,4}:){2,}(?::|[0-9a-f]{1,4})\b/i', '[ip]', $text);
        $text = preg_replace('/(resolve host:\s*)\S+/i', '$1[host]', $text);
        $text = preg_replace('/\b(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}\b/i', '[host]', $text);
        $text = preg_replace('/\bport\s+\d+/i', 'port [n]', $text);

        return $text;
    }

    /**
     * Append an error to the local "Recent issues" ring buffer.
     *
     * Bounded on two axes so a broken API can never bloat the options
     * table: identical consecutive errors collapse into one entry with
     * a counter (a down API during a traffic spike = 1 row, not 100),
     * and the log is capped at RECENT_ERRORS_MAX entries, newest first.
     *
     * @param array $meta Error metadata (see report_error()).
     */
    private static function remember_error($meta) {
        if (!is_array($meta)) {
            return;
        }

        $message = '';
        foreach (array('error', 'error_text', 'reason') as $key) {
            if (!empty($meta[$key]) && is_string($meta[$key])) {
                $message = $meta[$key];
                break;
            }
        }

        $code = '';
        if (!empty($meta['code'])) {
            $code = (string) $meta['code'];
        } elseif (!empty($meta['http_status'])) {
            $code = 'HTTP ' . (int) $meta['http_status'];
        }

        $context = '';
        foreach (array('context', 'stage', 'integration') as $key) {
            if (!empty($meta[$key]) && is_string($meta[$key])) {
                $context = $meta[$key];
                break;
            }
        }

        $entry = array(
            'time'     => time(),
            'category' => isset($meta['category']) ? (string) $meta['category'] : 'general',
            'context'  => $context,
            'code'     => $code,
            'message'  => mb_substr($message, 0, 200),
            'count'    => 1,
        );

        $entries = get_option(self::RECENT_ERRORS_OPTION, array());
        if (!is_array($entries)) {
            $entries = array();
        }

        // Same error as the newest entry → bump its counter instead of
        // stacking duplicates.
        if (!empty($entries)
            && $entries[0]['category'] === $entry['category']
            && $entries[0]['code'] === $entry['code']
            && $entries[0]['message'] === $entry['message']
        ) {
            $entries[0]['count'] = (int) $entries[0]['count'] + 1;
            $entries[0]['time']  = $entry['time'];
        } else {
            array_unshift($entries, $entry);
            $entries = array_slice($entries, 0, self::RECENT_ERRORS_MAX);
        }

        update_option(self::RECENT_ERRORS_OPTION, $entries, false);
    }

    /**
     * Get or create unique instance ID
     *
     * @return string UUID
     */
    private static function get_instance_id() {
        $instance_id = get_option('queryra_instance_id');

        if (empty($instance_id)) {
            $instance_id = wp_generate_uuid4();
            update_option('queryra_instance_id', $instance_id);
        }

        return $instance_id;
    }

    /**
     * Detect environment type
     *
     * @return string local|staging|production
     */
    /**
     * Public since 1.5.6, read-only and still network-free.
     *
     * The dashboard widget needs it to stay quiet on a copy running on someone's
     * laptop, where "nothing has searched your site" says only that the site has no
     * visitors yet. Copying the pattern list into a second class instead would be
     * two lists to keep in step, which is how the two record counters drifted apart.
     */
    public static function detect_environment() {
        $site_url = site_url();

        // Local indicators
        $local_patterns = array(
            'localhost',
            '127.0.0.1',
            '.local',
            '.test',
            '.dev',
            '.localhost',
            ':8888',  // MAMP
            ':8080',
            ':3000',
        );

        foreach ($local_patterns as $pattern) {
            if (strpos($site_url, $pattern) !== false) {
                return 'local';
            }
        }

        // Staging indicators
        $staging_patterns = array(
            'staging.',
            'stage.',
            'dev.',
            'test.',
            'demo.',
            '.wpengine.com',
            '.pantheonsite.io',
            '.kinsta.cloud',
        );

        foreach ($staging_patterns as $pattern) {
            if (strpos($site_url, $pattern) !== false) {
                return 'staging';
            }
        }

        return 'production';
    }

    /**
     * Count WooCommerce products
     *
     * @return int
     */
    private static function count_products() {
        if (!class_exists('WooCommerce')) {
            return 0;
        }
        $count = wp_count_posts('product');
        return isset($count->publish) ? (int) $count->publish : 0;
    }

    /**
     * Count published posts
     *
     * @return int
     */
    private static function count_posts() {
        $count = wp_count_posts('post');
        return isset($count->publish) ? (int) $count->publish : 0;
    }

    /**
     * Count published pages
     *
     * @return int
     */
    private static function count_pages() {
        $count = wp_count_posts('page');
        return isset($count->publish) ? (int) $count->publish : 0;
    }

    /**
     * Post types the owner enabled for indexing (queryra_post_types).
     *
     * @return array List of post type slugs.
     */
    private static function get_enabled_post_types() {
        $types = get_option('queryra_post_types', array('post', 'page'));

        return is_array($types) ? array_values(array_filter(array_map('strval', $types))) : array();
    }

    /**
     * Published items across the enabled post types.
     *
     * Skips types that are not registered (a plugin providing a CPT may be
     * inactive while the type is still listed in the option) so a stale
     * selection cannot inflate the number.
     *
     * Counts the WordPress way, with wp_count_posts(): every published row of
     * the enabled types. That is deliberate here — telemetry asks how much
     * content the site has, not how much of it the import would send. Do not
     * confuse this with Queryra_Sync::count_indexable(), which answers the
     * second question (it drops password-protected posts, WooCommerce's working
     * pages and products hidden from search) and is what the admin screens and
     * the setup wizard show. The two names are the same on purpose only in the
     * sense that both count content; they are not interchangeable.
     *
     * @return int
     */
    private static function count_indexable() {
        $total = 0;

        foreach (self::get_enabled_post_types() as $type) {
            if (!post_type_exists($type)) {
                continue;
            }
            $count  = wp_count_posts($type);
            $total += isset($count->publish) ? (int) $count->publish : 0;
        }

        return $total;
    }

    /**
     * Map of public custom post types → published-post count.
     *
     * Excludes the built-in/handled types (post, page, product) and
     * WordPress internal types. Lets us see across installs who relies on
     * custom post types and how much content lives there — i.e. real demand
     * for CPT indexing. Keys = which CPTs, count(keys) = how many types,
     * values = how many posts each.
     *
     * @return array slug => (int) published count
     */
    private static function count_custom_post_types() {
        $exclude = array('post', 'page', 'product', 'attachment', 'revision', 'nav_menu_item', 'wp_block');
        $result  = array();

        foreach (get_post_types(array('public' => true)) as $type) {
            if (in_array($type, $exclude, true)) {
                continue;
            }
            $count = wp_count_posts($type);
            $result[$type] = isset($count->publish) ? (int) $count->publish : 0;
        }

        return $result;
    }
}
