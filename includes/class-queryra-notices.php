<?php
/**
 * Server-sent notices (release point 36).
 *
 * The plugin already tells the owner everything it can WORK OUT LOCALLY from the
 * `stats` payload: a spent allowance, a partial index, a disabled plugin, a key that
 * failed validation. Each of those sentences lives in class-queryra-admin.php and, for
 * the allowance, in class-queryra-dashboard-widget.php as well.
 *
 * What none of them can state is a condition that is only true on OUR side: an account
 * suspended, a key revoked server-side, an index wedged in our own pipeline. There is no
 * field in `stats` to derive those from, so today they reach the owner nowhere, ever.
 * That is the gap this channel closes, and the reason the four locally-derived conditions
 * above are deliberately NOT part of it: the same sentence twice, forty pixels apart, is
 * the fastest way to teach someone to close Queryra's boxes without reading them.
 *
 * Shape of the thing: a message is DATA IN A LOCKED BOX. The working assumption is that
 * our own API is one day compromised or simply buggy, so nothing it sends may harm the
 * shop and nothing it sends may get the plugin pulled. No executable code, no field that
 * becomes a URL, no class or colour from the wire, hard caps everywhere, and text that
 * runs a five-layer gauntlet in a fixed order before it is ever echoed.
 *
 * parse(), sanitize_message(), fingerprint(), visible_items() and is_notice_screen() call
 * NO WordPress function at all. Two reasons: the test harness reaches them without a
 * single new stub, and no filterable WordPress sanitizer sits in the validation path.
 *
 * @package Queryra
 * @since 1.5.6
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Notices {

    /** Accepted items, plus the moment of the last successful ingest. autoload = false. */
    const OPTION = 'queryra_notices';

    /**
     * Dismissals, keyed by fingerprint.
     *
     * Deliberately a SEPARATE option from the item set. A single shared option is how
     * class-queryra-search.php and class-queryra-admin.php drift apart on
     * `queryra_cached_status`: one rebuilds it from six keys, the other writes the whole
     * response. Here an ingest can never wipe a dismissal, and a dismissal can never
     * wipe the item set.
     */
    const DISMISSED_OPTION = 'queryra_notices_dismissed';

    const SCHEMA = 1;

    /** Entries scanned before we stop. 200,000 of them may not loop a wp-admin render. */
    const MAX_SCAN = 20;

    /** Items kept and rendered, after sorting by severity. */
    const MAX_ITEMS = 3;

    /** Raw bytes allowed before the text is rejected WITHOUT running any regex. */
    const MAX_TEXT_RAW = 2000;

    /** Characters kept after normalisation. */
    const MAX_TEXT = 300;

    /** Serialized ceiling for the whole item set. */
    const MAX_STORE_BYTES = 4096;

    /** Dismissals retained, FIFO. */
    const MAX_DISMISSED = 20;

    /** Params accepted on one item. */
    const MAX_PARAMS = 8;

    /** Two exact screens. A future screen cannot arrive here by accident. */
    const SCREENS = array('toplevel_page_queryra-search', 'dashboard');

    /**
     * Codes whose sentence the PLUGIN owns, mapped to the params that sentence needs.
     *
     * EMPTY ON PURPOSE. Rafał's decision of 23 Nov 2026: a code goes in only once the API
     * confirms it is a real account state, because a dictionary entry with no backend
     * behind it is dead code plus a wasted translation. Until then every message renders
     * from the server's own `text`, which is the designed path and not a fallback.
     *
     * Candidates awaiting that answer: account_suspended, key_revoked, indexing_stalled.
     * (billing_hold and maintenance_window were dropped — there is no billing and there
     * are no planned outages.)
     *
     * Adding one later means two edits and no release-blocking work: a line here, and a
     * __() template in local_text(). Nothing else in this file changes.
     */
    const KNOWN_CODES = array();

    /** Age at which an `info` stops rendering without a successful refresh. */
    const INFO_MAX_AGE = 604800;        // 7 days

    /** Outer age limit for `warning` and `error`. Deliberately not the same as info. */
    const ALERT_MAX_AGE = 2592000;      // 30 days

    /** A dismissal is only cleared once the item has been absent this long. */
    const DISMISS_GRACE = 86400;        // 24 h

    /** How long a dismissal holds, by severity. 0 means it never comes back. */
    const SNOOZE = array(
        'info'    => 0,
        'warning' => 604800,            // 7 days
        'error'   => 259200,            // 72 h
    );

    const SEVERITIES = array('info', 'warning', 'error');

    /** Rank for sorting. Higher is more important. */
    const SEVERITY_RANK = array('error' => 3, 'warning' => 2, 'info' => 1);

    /**
     * Every param the wire may carry, with its type and range.
     *
     * No free-text values at all, and that is load-bearing rather than fussy: a
     * 100-character string in `params` would go straight into a %s inside a TRANSLATED
     * sentence the owner trusts. That is worse than prose in an obviously foreign
     * English sentence. Integers stay integers so number_format_i18n() and wp_date()
     * can give a Polish shop Polish grouping and a Polish date in its own timezone.
     */
    const PARAM_SPEC = array(
        'days'       => array('type' => 'int',  'min' => 0, 'max' => 3650),
        'percent'    => array('type' => 'int',  'min' => 0, 'max' => 100),
        'synced'     => array('type' => 'int',  'min' => 0, 'max' => 1000000000),
        'total'      => array('type' => 'int',  'min' => 0, 'max' => 1000000000),
        'resumes_at' => array('type' => 'date'),
        'since'      => array('type' => 'date'),
    );

    /** Two years, the furthest a timestamp from the wire may sit from now. */
    const DATE_WINDOW = 63072000;

    /** Keys an item may carry. Anything else is dropped before storage. */
    const ITEM_KEYS = array('id', 'code', 'severity', 'text', 'params', 'expires_at');

    /* ─────────────────────────────────────────────────────────────────
     * The gauntlet. Pure PHP, fixed order, no WordPress.
     * ───────────────────────────────────────────────────────────────── */

    /**
     * Normalise one string from the wire, or return '' to reject it.
     *
     * Shared with the two renderers that already print server text today
     * (class-queryra-admin.php's paused reason and the API key notice), because closing
     * a new door while two wider ones stand open beside it is not a threat model.
     *
     * The order of the first three steps is not interchangeable:
     *
     * 1. Raw byte length first, BEFORE any pattern runs. A 2 MB string must never reach
     *    a regex; that is a PCRE backtracking limit, not a style rule.
     * 2. Invalid UTF-8 is rejected at the door. It beats an output-side emptiness check,
     *    because esc_html() -> _wp_specialchars() -> wp_check_invalid_utf8() returns ''
     *    for a string with invalid UTF-8 *when it also contains one of & < > " '*. So
     *    "Payment failed & \xC3\x28 contact billing" passes an input check (tags gone,
     *    not empty, under the limit) and renders as an alarming red box with NO SENTENCE
     *    IN IT. Without the '&' the bad bytes go out unescaped instead.
     * 3. Control characters and the bidi/format set are cut BEFORE the content filter in
     *    step 5. A ZWNJ inside "ht<U+200B>tp://" walks straight past a '://' filter if
     *    the bidi set is still there. Neither strip_tags() nor esc_html() removes or
     *    escapes any of these, and one U+202E at the front renders the rest of the line
     *    right-to-left — which puts the plugin's own "Queryra:" prefix and its dismiss
     *    link visually AFTER the attacker's sentence. That is an attack on rendering,
     *    not on the DOM, so "the line always carries our prefix" is no answer to it.
     *
     * @param mixed $raw Value straight off the wire.
     * @return string Normalised text, or '' when it must not be shown.
     */
    public static function sanitize_message($raw) {
        if (!is_string($raw) || $raw === '') {
            return '';
        }

        // 1. Raw bytes, before any pattern.
        if (strlen($raw) > self::MAX_TEXT_RAW) {
            return '';
        }

        // 2. Valid UTF-8 or nothing.
        if (preg_match('//u', $raw) !== 1) {
            return '';
        }

        // 3. Control characters, then the bidi/format set.
        $text = preg_replace('/[\x00-\x1F\x7F]/u', '', $raw);
        $text = preg_replace(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}]/u',
            '',
            (string) $text
        );

        // 4. Script and style go WITH their contents, then the rest of the markup.
        //    strip_tags() alone removes the tags and keeps what is between them, so
        //    "<script>alert(1)</script> Account suspended" survived as
        //    "alert(1) Account suspended". Escaped on output and therefore not an XSS,
        //    but the script body ends up in the sentence the owner reads. Same pattern
        //    as Queryra_Sync::flatten_content(), and safe to run here because the raw
        //    byte limit in step 1 has already applied.
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', ' ', (string) $text);
        // wp_strip_all_tags() rather than strip_tags(): it does the same job
        // plus its own script/style sweep, and Plugin Check rejects the bare
        // PHP function. The line above still runs first and must: WordPress
        // replaces those elements with nothing, which glues the words either
        // side together, while a space keeps the sentence readable.
        $text = wp_strip_all_tags((string) $text);
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $text);
        $text = trim((string) $text);

        // 5. Explicit encoding: slicing at 300 under a different mb_internal_encoding
        //    can itself manufacture an invalid sequence out of valid input.
        if (function_exists('mb_substr')) {
            $text = mb_substr($text, 0, self::MAX_TEXT, 'UTF-8');
        } else {
            $text = substr($text, 0, self::MAX_TEXT);
        }

        // 6. Anything still shaped like markup, an entity, or a link is not text.
        if ($text === ''
            || strpos($text, '<') !== false
            || strpos($text, '>') !== false
            || strpos($text, '&#') !== false
            || stripos($text, '://') !== false
            || stripos($text, 'javascript:') !== false
            || stripos($text, 'data:') !== false) {
            return '';
        }

        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length < 3) {
            return '';
        }

        return $text;
    }

    /**
     * Validate one ISO-8601 UTC instant from the wire.
     *
     * strtotime() is far too forgiving to use on its own: it returns a timestamp for
     * 'now' and '+1 day', and date_i18n() substitutes THE CURRENT TIME when handed a
     * non-numeric timestamp. So `resumes_at: "soon"` would not fail, would not warn and
     * would not degrade — it would print today's date as the reset date, in correct
     * Polish, inside the plugin's own translated template. The owner waits a day, nothing
     * resets, and it is the PLUGIN that lied to them.
     *
     * @return int|false Unix timestamp, or false when it must reject the item.
     */
    public static function parse_instant($raw, $now) {
        if (!is_string($raw) || $raw === '' || strlen($raw) > 40) {
            return false;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|\+00:?00)$/i', $raw)) {
            return false;
        }
        $ts = strtotime($raw);
        if ($ts === false || $ts <= 0) {
            return false;
        }
        if (abs($ts - (int) $now) > self::DATE_WINDOW) {
            return false;
        }
        return (int) $ts;
    }

    /**
     * Cast and clamp the params, dropping anything not on the whitelist.
     *
     * number_format_i18n() on a non-numeric scalar is an UNCAUGHT TypeError on PHP 8:
     * number_format() declares its first parameter as float and PHP 8 throws rather than
     * coercing, and is_scalar() happily passes "soon", true and 1e999 (which json_decode
     * gives as INF). The widget box renders as the first statement of render(), so that
     * fatal lands on wp-admin/index.php — a white dashboard for every administrator,
     * renewed each time the transient expires. Hence: cast and clamp here, in the pure
     * validator, and reject rather than coerce.
     *
     * @param mixed $raw   Params off the wire.
     * @param int   $now   Reference time for date params.
     * @param bool  $fatal Set true when a value was present but unusable.
     * @return array Clean params.
     */
    public static function clean_params($raw, $now, &$fatal) {
        $fatal = false;
        $out   = array();

        if ($raw === null || $raw === array()) {
            return $out;
        }
        if (!is_array($raw)) {
            $fatal = true;
            return $out;
        }

        $seen = 0;
        foreach ($raw as $key => $value) {
            if (!is_string($key) || !isset(self::PARAM_SPEC[$key])) {
                continue;   // not on the whitelist: dropped before storage
            }
            if (++$seen > self::MAX_PARAMS) {
                break;
            }

            $spec = self::PARAM_SPEC[$key];

            if ($spec['type'] === 'int') {
                // No nesting, no booleans, no INF, no numeric strings pretending.
                if (!is_int($value) && !(is_float($value) && is_finite($value) && floor($value) === $value)) {
                    $fatal = true;
                    continue;
                }
                $n = (int) $value;
                if ($n < $spec['min'] || $n > $spec['max']) {
                    $fatal = true;
                    continue;
                }
                $out[$key] = $n;
                continue;
            }

            $ts = self::parse_instant($value, $now);
            if ($ts === false) {
                $fatal = true;
                continue;
            }
            $out[$key] = $ts;
        }

        return $out;
    }

    /**
     * Identity of a message's CONTENT, deliberately excluding `id`.
     *
     * A dismissal keys on this, so rotating the id on every response cannot walk a
     * dismissed box back onto the screen.
     */
    public static function fingerprint(array $item) {
        return md5(
            (isset($item['code']) ? $item['code'] : '') . '|' .
            (isset($item['severity']) ? $item['severity'] : '') . '|' .
            (isset($item['text']) ? $item['text'] : '') . '|' .
            serialize(isset($item['params']) ? $item['params'] : array())
        );
    }

    /**
     * Turn a decoded response body into items, or null for "no opinion".
     *
     * The order of the first four checks carries the whole failure design:
     *
     * - not an array            -> null, set untouched. This is also what closes the hole
     *                              where an unparseable HTTP 200 decodes to null and the
     *                              plugin treats it as a successful response.
     * - no `notifications` key  -> null, set untouched. A missing key NEVER clears a good
     *                              set, so the plugin may ship ahead of the API with no
     *                              visible effect, and an older API build cannot wipe what
     *                              a newer one wrote.
     * - present but not array   -> null, set untouched, counted.
     * - empty array             -> array(), the ONE way the server clears messages.
     *
     * @param mixed  $payload  Decoded body.
     * @param string $source   'status' or 'stats'.
     * @param int    $now      Reference time.
     * @param int    $rejected Out: entries thrown away.
     * @return array|null
     */
    public static function parse($payload, $source, $now, &$rejected = 0) {
        $rejected = 0;

        if (!is_array($payload)) {
            return null;
        }
        if (!array_key_exists('notifications', $payload)) {
            return null;
        }

        $raw = $payload['notifications'];
        if (!is_array($raw)) {
            $rejected++;
            return null;
        }
        if ($raw === array()) {
            return array();
        }

        $items   = array();
        $scanned = 0;

        foreach ($raw as $entry) {
            if (++$scanned > self::MAX_SCAN) {
                break;
            }
            if (!is_array($entry)) {
                $rejected++;
                continue;
            }

            // id — lowercase, no spaces or slashes, so it never reads as a URL or a path
            // and is safe both as a query-arg value and as an array key.
            $id = isset($entry['id']) ? $entry['id'] : '';
            if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9_.:-]{0,63}$/', $id)) {
                $rejected++;
                continue;
            }

            // severity — an unknown level must never silence a message, so it degrades.
            $severity = isset($entry['severity']) ? $entry['severity'] : 'info';
            if (!is_string($severity) || !in_array($severity, self::SEVERITIES, true)) {
                $severity = 'info';
            }

            $code = isset($entry['code']) ? $entry['code'] : '';
            if (!is_string($code) || !preg_match('/^[a-z0-9_]{1,40}$/', $code)) {
                $code = '';
            }

            $fatal  = false;
            $params = self::clean_params(isset($entry['params']) ? $entry['params'] : array(), $now, $fatal);
            if ($fatal) {
                // A present-but-unusable value rejects the item rather than degrading it.
                // Degrading would hand whoever controls the wire the choice of which
                // render path runs, and a half-filled translated template with a hole
                // where a number belongs is worse than no message at all.
                $rejected++;
                continue;
            }

            $known = false;
            if ($code !== '' && isset(self::KNOWN_CODES[$code])) {
                $known = true;
                foreach ((array) self::KNOWN_CODES[$code] as $required) {
                    if (!array_key_exists($required, $params)) {
                        $known = false;
                        break;
                    }
                }
                if (!$known) {
                    $rejected++;
                    continue;
                }
            }

            // text — required whenever the plugin does not own the sentence.
            $text = self::sanitize_message(isset($entry['text']) ? $entry['text'] : '');
            if (!$known && $text === '') {
                $rejected++;
                continue;
            }

            $expires = 0;
            if (array_key_exists('expires_at', $entry) && $entry['expires_at'] !== null && $entry['expires_at'] !== '') {
                $expires = self::parse_instant($entry['expires_at'], $now);
                if ($expires === false) {
                    // Rejected, NOT treated as "no expiry": a message we cannot time out
                    // is a message that outlives its own condition.
                    $rejected++;
                    continue;
                }
            }

            $item = array(
                'id'       => $id,
                'code'     => $code,
                'known'    => $known,
                'severity' => $severity,
                'text'     => $known ? '' : $text,
                'params'   => $params,
                'expires'  => (int) $expires,
                'source'   => (string) $source,
            );
            $item['fp'] = self::fingerprint($item);

            $items[] = $item;
        }

        if ($items === array()) {
            // Everything was broken. Leave the set alone rather than wiping it: a wholly
            // broken payload is our bug, and the owner is not to watch their messages
            // vanish because of it.
            return null;
        }

        usort($items, function ($a, $b) {
            $ra = isset(self::SEVERITY_RANK[$a['severity']]) ? self::SEVERITY_RANK[$a['severity']] : 0;
            $rb = isset(self::SEVERITY_RANK[$b['severity']]) ? self::SEVERITY_RANK[$b['severity']] : 0;
            if ($ra === $rb) {
                return 0;
            }
            return $rb - $ra;
        });

        $items = array_slice($items, 0, self::MAX_ITEMS);

        // Byte budget, keeping order.
        $kept = array();
        foreach ($items as $item) {
            $candidate = $kept;
            $candidate[] = $item;
            if (strlen(serialize($candidate)) > self::MAX_STORE_BYTES) {
                break;
            }
            $kept = $candidate;
        }

        return $kept;
    }

    /**
     * Decide what actually renders, given the stored set and the dismissals.
     *
     * The age rule is asymmetric on purpose. A flat limit is wrong here: on a DNS failure
     * or a timeout there is no body for ingest_from_error() to read, so `fetched` freezes
     * — and a uniform seven days would replay the twelve days of silence from the
     * augustapparel case a week later. The cost of showing a stale warning is a wasted
     * glance; the cost of suppressing a true one is twelve days of dictionary search and
     * a cancelled account.
     *
     * Dismissal is a severity-scaled snooze rather than a permanent flag, and that
     * settles the problem from both ends at once. A forever-dismissal is most dangerous
     * for exactly the class of message that justifies this feature, because a
     * server-side condition HAS no second surface. One click of "I'll think about the
     * card later" and the plugin goes quiet for the duration of the condition — the
     * augustapparel outcome with a Dismiss button in the middle of it. Without a snooze
     * the alternative is a box on every dashboard load for twenty days of a billing
     * period. Fatigue and silence are the same defect from opposite sides.
     *
     * @param array  $store     The stored option.
     * @param array  $dismissed Fingerprint => array(at, severity, last_seen).
     * @param int    $now       Reference time.
     * @param string $screen    Screen id being rendered.
     * @return array Items to render.
     */
    public static function visible_items($store, $dismissed, $now, $screen) {
        if (!is_array($store) || empty($store['items']) || !is_array($store['items'])) {
            return array();
        }
        if (!is_array($dismissed)) {
            $dismissed = array();
        }

        $fetched = isset($store['fetched']) ? (int) $store['fetched'] : 0;
        $age     = $fetched > 0 ? ((int) $now - $fetched) : PHP_INT_MAX;

        if ($age > self::ALERT_MAX_AGE) {
            return array();
        }

        $out = array();

        foreach ($store['items'] as $item) {
            if (!is_array($item) || empty($item['severity'])) {
                continue;
            }

            $severity = $item['severity'];

            if ($severity === 'info' && $age > self::INFO_MAX_AGE) {
                continue;
            }

            if (!empty($item['expires']) && (int) $item['expires'] < (int) $now) {
                continue;
            }

            // One place per severity on the dashboard PAGE, or the owner reads the same
            // sentence twice on one screen. The admin_notice above the fold carries
            // `error` only — the condition that actually switched AI search off, which
            // must not depend on the widget being scrolled to or even enabled. The widget
            // body carries the rest. Queryra's own screen carries everything.
            if ($screen === 'dashboard' && $severity !== 'error') {
                continue;
            }
            if ($screen === 'widget' && $severity === 'error') {
                continue;
            }

            $fp = isset($item['fp']) ? $item['fp'] : self::fingerprint($item);
            if (isset($dismissed[$fp]) && is_array($dismissed[$fp])) {
                $snooze = isset(self::SNOOZE[$severity]) ? self::SNOOZE[$severity] : 0;
                $at     = isset($dismissed[$fp]['at']) ? (int) $dismissed[$fp]['at'] : 0;
                if ($snooze === 0 || ((int) $now - $at) < $snooze) {
                    continue;
                }
            }

            $out[] = $item;
        }

        return $out;
    }

    /**
     * The sentence the PLUGIN owns for a known code.
     *
     * Empty today because KNOWN_CODES is empty, and that is a single code path rather
     * than an unreachable branch: render() asks here first and uses the server's text
     * only when this returns ''. Adding a template later therefore changes behaviour
     * without adding a path, and when a template does exist the server's own `text` is
     * ignored ENTIRELY — not used as a fallback — which is the only thing that
     * guarantees a translated condition cannot regress to English because the server
     * started sending prose.
     *
     * @return string Translated sentence, or '' to use the server's text.
     */
    public static function local_text(array $item) {
        if (empty($item['known']) || empty($item['code'])) {
            return '';
        }

        // When the API confirms a state, add it to KNOWN_CODES and give it its sentence
        // here, with number_format_i18n() for counts and wp_date() for instants.
        // wp_date(), never date_i18n(): date_i18n($format, $ts) treats the timestamp as
        // ALREADY shifted to local time, so handing it a raw UTC value prints UTC. For a
        // Warsaw shop in December, 2026-11-30T23:00:00Z (1 December, 00:00 local) would
        // print as 30 November — a day early, on every instant that straddles midnight.
        return '';
    }

    /** Where a message's link points. Hardcoded admin_url targets only — never the wire. */
    public static function link_for(array $item) {
        $base = 'admin.php?page=queryra-search';

        // Rendered from the path that actually produced the sentence: an unknown code
        // gets the plugin's own page and never inherits a known code's target.
        if (!empty($item['known']) && !empty($item['code']) && isset(self::KNOWN_CODES[$item['code']])) {
            $base = self::link_target($item['code']);
        }

        return admin_url($base);
    }

    /** Link target per known code. Grows with KNOWN_CODES. */
    private static function link_target($code) {
        switch ($code) {
            case 'indexing_stalled':
                return 'admin.php?page=queryra-search&tab=sync';
            case 'account_suspended':
            case 'key_revoked':
                return 'admin.php?page=queryra-search&tab=settings';
        }
        return 'admin.php?page=queryra-search';
    }

    /**
     * Exact screen whitelist.
     *
     * Not strpos($screen->id, 'queryra') the way one existing helper does it: that
     * predicate catches the SETUP WIZARD, and the wizard is the first screen after
     * activation. A WordPress.org reviewer is redirected onto it within the first ninety
     * seconds. A warning box above step 1 of onboarding is the worst possible place for
     * text nobody could review in advance. Do not "fix" this back to strpos().
     */
    public static function is_notice_screen($screen_id) {
        if (function_exists('is_network_admin') && is_network_admin()) {
            return false;
        }
        return in_array((string) $screen_id, self::SCREENS, true);
    }

    /** Whether the channel is switched off in wp-config.php. */
    public static function disabled() {
        return defined('QUERYRA_DISABLE_SERVER_NOTICES') && QUERYRA_DISABLE_SERVER_NOTICES;
    }

    /* ─────────────────────────────────────────────────────────────────
     * Storage and ingest. These do touch WordPress.
     * ───────────────────────────────────────────────────────────────── */

    public static function store() {
        $store = get_option(self::OPTION, array());
        if (!is_array($store)) {
            return array('v' => self::SCHEMA, 'fetched' => 0, 'items' => array());
        }
        return array(
            'v'       => isset($store['v']) ? (int) $store['v'] : self::SCHEMA,
            'fetched' => isset($store['fetched']) ? (int) $store['fetched'] : 0,
            'items'   => (isset($store['items']) && is_array($store['items'])) ? $store['items'] : array(),
        );
    }

    public static function dismissals() {
        $d = get_option(self::DISMISSED_OPTION, array());
        return is_array($d) ? $d : array();
    }

    /**
     * Take a decoded response body and update the set.
     *
     * Never called with a cached body. A cache hit needs no ingest, because rendering
     * reads the OPTION rather than a transient — which is what stops a dismissal from
     * walking itself back a minute later.
     */
    public static function ingest($payload, $source) {
        if (self::disabled()) {
            return;
        }

        $now      = time();
        $rejected = 0;
        $parsed   = self::parse($payload, $source, $now, $rejected);

        if ($rejected > 0 && class_exists('Queryra_Search') && method_exists('Queryra_Search', 'log')) {
            Queryra_Search::log('notices — ' . $rejected . ' entry/entries rejected from ' . $source);
        }

        if ($parsed === null) {
            return;     // no opinion: the set stays exactly as it was
        }

        $store = self::store();
        $items = array();

        // An empty array clears only the items stamped with THIS source, and we render
        // the union. Two endpoints on different cadences (60 s on Queryra's screen, 600 s
        // on the dashboard) are served by an API on its own release schedule, so one
        // `notifications: []` from the endpoint that has not caught up may not shout down
        // the other.
        foreach ($store['items'] as $item) {
            if (is_array($item) && isset($item['source']) && $item['source'] !== $source) {
                $items[] = $item;
            }
        }
        foreach ($parsed as $item) {
            $items[] = $item;
        }

        $changed = serialize(self::items_only($store['items'])) !== serialize(self::items_only($items));

        $store['v']       = self::SCHEMA;
        $store['fetched'] = $now;
        $store['items']   = $items;

        if ($changed) {
            update_option(self::OPTION, $store, false);
        } else {
            // Only the timestamp moved. Writing on every page load for that would make
            // the "no new queries" claim true of HTTP and false of the database.
            $existing = get_option(self::OPTION, array());
            if (!is_array($existing) || !isset($existing['fetched'])
                || ($now - (int) $existing['fetched']) > 3600) {
                update_option(self::OPTION, $store, false);
            }
        }

        self::touch_dismissals($items, $now);
    }

    /**
     * Signature used to decide whether a write is needed.
     *
     * Compared on the ITEMS alone, with `fetched` excluded: that timestamp moves on every
     * response, so including it would mean the optimisation never once fires. Expiry and
     * id are in, because an item whose deadline moved is a changed item even when its
     * sentence is identical.
     */
    private static function items_only($items) {
        $out = array();
        foreach ((array) $items as $item) {
            if (is_array($item)) {
                $out[] = (isset($item['fp']) ? $item['fp'] : self::fingerprint($item))
                    . '|' . (isset($item['expires']) ? (int) $item['expires'] : 0)
                    . '|' . (isset($item['id']) ? $item['id'] : '');
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Read a response body out of a WP_Error and ingest it.
     *
     * This is what makes a 429 deliverable, and it is why the channel does not depend on
     * the API answering 200 during the very condition it needs to report.
     * class-queryra-api.php puts the decoded body in the error data, and
     * class-queryra-search.php already reads it from exactly that object today, so this
     * is an established pattern rather than a new capability.
     */
    public static function ingest_from_error($error, $source) {
        if (self::disabled() || !is_wp_error($error)) {
            return;
        }
        $data = $error->get_error_data();
        if (is_array($data) && isset($data['data']) && is_array($data['data'])) {
            self::ingest($data['data'], $source);
        }
    }

    /**
     * Refresh last_seen, and clear a dismissal only after the item has been gone a day.
     *
     * Mandatory rather than cautious: without the grace period, one `notifications: []`
     * from a lagging endpoint clears the dismissals, and the next response from the other
     * endpoint restores the very box the owner just closed. On the settings screen that
     * would happen within a single request, because both bodies are ingested one after
     * the other.
     */
    private static function touch_dismissals($items, $now) {
        $dismissed = self::dismissals();
        if ($dismissed === array()) {
            return;
        }

        $present = array();
        foreach ((array) $items as $item) {
            if (is_array($item) && isset($item['fp'])) {
                $present[$item['fp']] = true;
            }
        }

        $changed = false;
        foreach ($dismissed as $fp => $row) {
            if (!is_array($row)) {
                unset($dismissed[$fp]);
                $changed = true;
                continue;
            }
            if (isset($present[$fp])) {
                $dismissed[$fp]['last_seen'] = $now;
                $changed = true;
                continue;
            }
            $last = isset($row['last_seen']) ? (int) $row['last_seen'] : 0;
            if ($last > 0 && ($now - $last) > self::DISMISS_GRACE) {
                unset($dismissed[$fp]);
                $changed = true;
            }
        }

        if ($changed) {
            update_option(self::DISMISSED_OPTION, $dismissed, false);
        }
    }

    /* ─────────────────────────────────────────────────────────────────
     * Rendering.
     * ───────────────────────────────────────────────────────────────── */

    /** Items to render on a screen, after the extension filter. */
    public static function items_for($screen) {
        if (self::disabled()) {
            return array();
        }

        $items = self::visible_items(self::store(), self::dismissals(), time(), $screen);

        /**
         * Filter: queryra_server_notices
         *
         * Last word on what the owner sees. An agency running fifty client sites gets a
         * way to say no to text it cannot review in advance; QUERYRA_DISABLE_SERVER_NOTICES
         * is the blunt version of the same choice.
         *
         * @param array  $items  Validated items about to render.
         * @param string $screen Screen id.
         */
        $items = apply_filters('queryra_server_notices', $items, $screen);

        return is_array($items) ? $items : array();
    }

    /** admin_notices on Queryra's own screen, and errors only on the dashboard. */
    public static function render_server_notices() {
        // Its own capability check rather than one inherited from the screen gate: an
        // existing notice renderer in this plugin has no capability check at all and
        // only gets away with it because of where it is shown. Not repeated here.
        if (!current_user_can('manage_options')) {
            return;
        }

        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? $screen->id : '';

        if (!self::is_notice_screen($screen_id)) {
            return;
        }

        foreach (self::items_for($screen_id) as $item) {
            self::render_notice($item);
        }
    }

    private static function render_notice(array $item) {
        $severity = isset($item['severity']) ? $item['severity'] : 'info';
        $class    = $severity === 'error' ? 'notice-error' : ($severity === 'warning' ? 'notice-warning' : 'notice-info');

        $body = self::local_text($item);
        if ($body === '') {
            $body = isset($item['text']) ? $item['text'] : '';
        }
        if ($body === '') {
            return;
        }
        ?>
        <div class="notice <?php echo esc_attr($class); ?> is-dismissible">
            <p>
                <?php
                printf(
                    /* translators: %s: message text from the Queryra API. */
                    esc_html__('Queryra: %s', 'queryra-ai-search'),
                    esc_html($body)
                );
                ?>
                <a href="<?php echo esc_url(self::link_for($item)); ?>"><?php esc_html_e('Open Queryra', 'queryra-ai-search'); ?></a>
                <a href="<?php echo esc_url(self::dismiss_url($item)); ?>" style="margin-left: 8px;"><?php esc_html_e('Dismiss', 'queryra-ai-search'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Dismiss link.
     *
     * Built from admin_url() plus the current tab rather than from REQUEST_URI: a bare
     * add_query_arg() would carry settings-updated=true along, and the settings screen
     * treats that as a reason to bypass its snapshot and make two fresh ten-second API
     * calls. A design whose headline argument is "no new queries" does not add two of
     * them to a dismissal.
     *
     * The nonce is scoped to the id so one nonce cannot dismiss everything.
     */
    private static function dismiss_url(array $item) {
        $id   = isset($item['id']) ? $item['id'] : '';
        // Plugin Check warns three times on the next line with
        // WordPress.Security.NonceVerification.Recommended, and those warnings
        // stay. This is not form processing: it reads which tab the owner is
        // looking at, while RENDERING, to build a link back to the same tab.
        // There is no submission to verify, and sanitize_key() already reduces
        // the value to [a-z0-9_-] before it reaches a URL. The is_string()
        // check is deliberate — `?tab[]=x` would hand sanitize_key() an array
        // and raise a TypeError on PHP 8.
        $tab  = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key($_GET['tab']) : '';
        $base = 'admin.php?page=queryra-search' . ($tab !== '' ? '&tab=' . $tab : '');

        return wp_nonce_url(
            add_query_arg(
                array('queryra_notice' => 'dismiss', 'queryra_notice_id' => $id),
                admin_url($base)
            ),
            'queryra_notice_' . $id
        );
    }

    /**
     * A dismissible block inside the dashboard widget.
     *
     * Called as the FIRST statement of the widget's render(), above its own stats fetch.
     * It reads an option and needs no network, while the fetches above it are slowest
     * exactly when a condition worth announcing is true: the stats call passes no
     * timeout, so the 30-second default applies, and on a host with
     * max_execution_time=30 the page is cut off mid-call and nothing below it prints.
     *
     * Inline styles because the plugin enqueues no CSS on index.php — the same reason
     * the widget's own allowance box is styled inline.
     */
    public static function render_block() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $items = self::items_for('widget');
        if ($items === array()) {
            return;
        }

        foreach ($items as $item) {
            $severity = isset($item['severity']) ? $item['severity'] : 'info';
            $colour   = $severity === 'error' ? '#d63638' : ($severity === 'warning' ? '#dba617' : '#72aee6');
            $bg       = $severity === 'error' ? '#fcf0f1' : ($severity === 'warning' ? '#fcf9e8' : '#f0f6fc');

            $body = self::local_text($item);
            if ($body === '') {
                $body = isset($item['text']) ? $item['text'] : '';
            }
            if ($body === '') {
                continue;
            }
            ?>
            <p style="margin: 0 0 10px 0; padding: 8px 10px; background: <?php echo esc_attr($bg); ?>; border-left: 3px solid <?php echo esc_attr($colour); ?>;">
                <?php
                printf(
                    /* translators: %s: message text from the Queryra API. */
                    esc_html__('Queryra: %s', 'queryra-ai-search'),
                    esc_html($body)
                );
                ?>
                <a href="<?php echo esc_url(self::link_for($item)); ?>"><?php esc_html_e('Open Queryra', 'queryra-ai-search'); ?></a>
            </p>
            <?php
        }
    }

    /**
     * Dismiss handler.
     *
     * Deliberately NOT screen-gated: the redirect may land anywhere. It is gated by
     * capability, by the id-scoped nonce, and by the id already being present in the
     * stored set — so a crafted URL cannot insert arbitrary keys and inflate the option.
     * It holds no logic beyond those checks, the write and the redirect, because what
     * cannot be tested must not decide anything.
     *
     * Dismissal is per SITE, not per user: the plugin stores no user meta anywhere, and
     * a transactional fact about the account is a fact about the site rather than one
     * person's preference. The consequence worth naming: on a shop with several
     * administrators, one dismissal hides the message from all of them. The snooze in
     * visible_items() limits the damage.
     */
    public static function handle_notice_action() {
        if (empty($_GET['queryra_notice']) || $_GET['queryra_notice'] !== 'dismiss') {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }

        // Unslashed and sanitised before the whitelist, which is what Plugin
        // Check asks for — and the whitelist below is far stricter than
        // sanitize_text_field(), so nothing it could alter would have survived
        // anyway. The is_string() guard is load-bearing: `?queryra_notice_id[]=x`
        // would otherwise reach a string cast and raise an array-to-string
        // conversion on PHP 8.
        $id = (isset($_GET['queryra_notice_id']) && is_string($_GET['queryra_notice_id']))
            ? sanitize_text_field(wp_unslash($_GET['queryra_notice_id']))
            : '';

        if (!preg_match('/^[a-z0-9][a-z0-9_.:-]{0,63}$/', $id)) {
            return;
        }
        if (!check_admin_referer('queryra_notice_' . $id)) {
            return;
        }

        $store  = self::store();
        $target = null;
        foreach ($store['items'] as $item) {
            if (is_array($item) && isset($item['id']) && $item['id'] === $id) {
                $target = $item;
                break;
            }
        }

        if ($target !== null) {
            $fp        = isset($target['fp']) ? $target['fp'] : self::fingerprint($target);
            $dismissed = self::dismissals();

            $dismissed[$fp] = array(
                'at'        => time(),
                'severity'  => isset($target['severity']) ? $target['severity'] : 'info',
                'last_seen' => time(),
            );

            if (count($dismissed) > self::MAX_DISMISSED) {
                $dismissed = array_slice($dismissed, -self::MAX_DISMISSED, null, true);
            }

            update_option(self::DISMISSED_OPTION, $dismissed, false);
        }

        wp_safe_redirect(
            remove_query_arg(array('queryra_notice', 'queryra_notice_id', '_wpnonce', 'settings-updated'))
        );
        exit;
    }
}
