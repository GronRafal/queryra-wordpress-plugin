<?php
/**
 * Queryra dashboard widget
 *
 * What visitors searched for, on the screen a shop owner actually opens.
 * Read-only: it reports what the search-stats endpoint already knows and never
 * runs a search, so nothing here spends the account's allowance.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Dashboard_Widget {

    const WIDGET_ID = 'queryra_search_overview';

    /**
     * Shared with the Search History tab on purpose — one fetch serves both.
     */
    const STATS_TRANSIENT = 'queryra_search_stats';
    const ACCOUNT_TRANSIENT = 'queryra_dashboard_account';
    const STATS_TTL = 600;

    /** "The API did not answer a moment ago", so the next load does not wait again. */
    const DOWN_TRANSIENT = 'queryra_dashboard_down';

    /** Short, so a recovered API shows as recovered on the next page view. */
    const DOWN_TTL = 120;

    /** How many phrases each list shows. */
    const LIST_LIMIT = 5;

    /**
     * Fragments that only ever appear in automated probing.
     *
     * Deliberately specific. A bare ".php" was left out: "how to edit
     * functions.php" is a question a person might type, and hiding a real
     * unanswered search defeats the purpose of the list.
     */
    const SCANNER_MARKERS = array(
        '../', '..\\', '<script', '<?php', '${', 'union select', 'select * from',
        'wp-config', '.env', 'etc/passwd', 'base64_', 'eval(', 'onerror=',
        'phpinfo', 'javascript:', '%00',
    );

    /**
     * Dismissals for the state box, keyed by box id.
     *
     * A separate option from everything else the plugin stores, for the reason
     * class-queryra-notices.php gives about its own pair: a write that carries two
     * unrelated questions in one row is how two callers end up overwriting each
     * other's answer.
     */
    const DISMISSED_OPTION = 'queryra_widget_dismissed';

    /** How long a dismissal holds before the same condition may speak again. */
    const DISMISS_SECONDS = 2592000;        // 30 days

    /**
     * Box ids, in the order they are offered. Nothing outside this list is stored.
     *
     * "Indexed, and switched off" is NOT here. It started as a box and was promoted
     * on 30 Nov to a real admin notice (Queryra_Search::maybe_render_ai_off_notice),
     * because it is the one state where the shop is fully set up and still not
     * searching, and a widget an owner can collapse — or untick in Screen Options —
     * is not where that belongs. Leaving a copy here as well would put the same
     * sentence twice on one dashboard, forty pixels apart.
     */
    const BOXES = array('import', 'sync_waiting', 'sync_partial', 'quiet');

    /**
     * The one thing the widget says before an account is connected. Kept apart
     * from BOXES because putting it away is for good, not for thirty days.
     */
    const NO_ACCOUNT_BOX = 'no_account';

    /**
     * Days after the key first connected before silence is worth mentioning.
     *
     * Seven rather than three because the figure it reads is a 30-day window: a shop
     * that is still being built has no visitors yet, and telling its owner that nothing
     * reaches us on day three says only that they have not launched.
     */
    const QUIET_DAYS = 7;

    public function __construct() {
        add_action('wp_dashboard_setup', array($this, 'register'));
        add_action('admin_init', array($this, 'maybe_dismiss'));
    }

    /**
     * Add the widget, but only where it would say something.
     */
    public function register() {
        // wp_dashboard_setup() runs on the network dashboard too, where this
        // widget would read one site's options and show them as the network's.
        if (is_network_admin()) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        // Before a key is entered there is no account to report on. This used to
        // stay silent because the plugin's own screens already ask, but an owner
        // who closed the wizard never sees those screens again. One sentence,
        // only here, and dismissing it once is final.
        $connected = (bool) get_option('queryra_api_key');
        if (!$connected && !empty(self::dismissals()[self::NO_ACCOUNT_BOX])) {
            return;
        }

        // 'normal','high' rather than the default: called without a context and a
        // priority the widget lands at the end of the normal column, which on a
        // WooCommerce shop at 1080p puts it third or lower — off screen on arrival.
        wp_add_dashboard_widget(
            self::WIDGET_ID,
            __('Queryra AI Search', 'queryra-ai-search'),
            array($this, $connected ? 'render' : 'render_no_account'),
            null,
            null,
            'normal',
            'high'
        );
    }

    /**
     * The widget before an account is connected. No request of any kind.
     */
    public function render_no_account() {
        $live = class_exists('Queryra_Live_Search') && Queryra_Live_Search::is_enabled();
        ?>
        <p style="margin-top: 0;">
            <?php echo $live
                ? esc_html__('Suggestions are on. Add AI search with a free account.', 'queryra-ai-search')
                : esc_html__('Queryra is installed but not working yet.', 'queryra-ai-search'); ?>
        </p>
        <p style="margin-bottom: 0;">
            <?php if (!$live): ?>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=queryra-setup-wizard')); ?>"><?php esc_html_e('Finish setup', 'queryra-ai-search'); ?></a>
            <?php endif; ?>
            <?php // A bare address, not tracked_url(): see the note on guideline 11 in state_box_content(). ?>
            <a class="button <?php echo $live ? 'button-primary' : 'button-secondary'; ?>" href="https://queryra.com/signup" target="_blank" rel="noopener"><?php esc_html_e('Create free account', 'queryra-ai-search'); ?></a>
            <a href="<?php echo esc_url(self::dismiss_url(self::NO_ACCOUNT_BOX)); ?>" style="margin-left: 8px; color: #646970;"><?php esc_html_e('Dismiss', 'queryra-ai-search'); ?></a>
        </p>
        <?php
    }

    /**
     * Is this zero-result query worth showing a human?
     *
     * The list exists so an owner can see what their catalogue does not answer.
     * A scanner probing for wp-config, a bare year, or a single stray character
     * teaches them nothing and pushes a real gap off a five-row list.
     *
     * @param string $query
     * @return bool
     */
    public static function looks_like_noise($query) {
        $q = trim((string) $query);

        if ($q === '' || mb_strlen($q) < 2) {
            return true; // a single stray character
        }

        if (preg_match('/^\d+$/', $q)) {
            return true; // a bare year, or any number on its own
        }

        if (!preg_match('/\p{L}/u', $q)) {
            return true; // nothing a person would have typed looking for something
        }

        foreach (self::SCANNER_MARKERS as $marker) {
            if (stripos($q, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /* ─────────────────────────────────────────────────────────────────
     * The state box. Pure functions first: boxes() and pick_box() call NO
     * WordPress function, so the branch table below is testable without a
     * single stub and the ordering rule lives in one place instead of being
     * spread across three nested conditions in render().
     * ───────────────────────────────────────────────────────────────── */

    /**
     * Every box whose condition holds, most urgent first.
     *
     * The order is "what has to happen first", not "what is worst": an index that
     * never arrived has to be imported before a switch is worth flicking, and a
     * switch has to be on before silence means anything. A reader who fixes the
     * first box is never left with a second one that was true all along.
     *
     * Silence is the answer to not knowing. $state['total'] === null means the
     * plugin has no figures cached — a dashboard-only visit on an install whose
     * Queryra screen has never been opened, or an API that has been down since
     * the last refresh. Reporting "nothing has been imported" there would state
     * as fact the one thing we cannot see.
     *
     * @param array $state See collect_state() for the keys.
     * @return string[] Box ids from self::BOXES, in offer order. Possibly empty.
     */
    public static function boxes(array $state) {
        $total  = isset($state['total']) ? $state['total'] : null;
        $synced = isset($state['synced']) ? $state['synced'] : null;

        if ($total === null || $synced === null) {
            return array();
        }

        $out = array();

        // 1. The index. One of these three, never two.
        if ($total === 0) {
            $out[] = 'import';
        } elseif ($synced === 0) {
            $out[] = 'sync_waiting';
        } elseif (($synced * 100) < ($total * self::coverage_percent())) {
            $out[] = 'sync_partial';
        }

        // 2. A switch left off is handled by the admin notice, not here.
        //
        // 3. Nothing is reaching us. Everything above is a reason on its own, so
        //    this is only worth saying when none of them applies.
        if ($out === array() && self::quiet_applies($state)) {
            $out[] = 'quiet';
        }

        return $out;
    }

    /**
     * Share of the catalogue that counts as a finished index.
     *
     * Borrowed from the panel rather than repeated, so the widget and the Queryra
     * screen cannot disagree about what "indexed" means. Falls back to the same
     * number if that class is not loaded, which is the only case where two copies
     * of it exist at once.
     *
     * @return int
     */
    private static function coverage_percent() {
        return class_exists('Queryra_Admin') && defined('Queryra_Admin::INDEX_COVERAGE_GREEN_PERCENT')
            ? (int) Queryra_Admin::INDEX_COVERAGE_GREEN_PERCENT
            : 90;
    }

    /**
     * Is "nothing has reached us" both true and worth saying?
     *
     * Every clause here is a reason the silence has a better explanation than the
     * one the box would give. Saying "try a search on your own site" to a shop
     * whose allowance is spent, or whose searches are being held back after a run
     * of failures, sends the owner to look in the wrong place.
     *
     * @param array $state
     * @return bool
     */
    private static function quiet_applies(array $state) {
        if (empty($state['ai_on'])) {
            return false;                       // the admin notice covers this one
        }
        if (!empty($state['api_down']) || !empty($state['window_closed'])) {
            return false;                       // searches are being held back, not absent
        }
        if (isset($state['env']) && $state['env'] === 'local') {
            return false;                       // a copy on someone's laptop has no visitors
        }
        if (!isset($state['searches_30d']) || $state['searches_30d'] === null) {
            return false;                       // no figure yet; the widget's own fetch brings it
        }
        if ((int) $state['searches_30d'] > 0) {
            return false;
        }
        if (isset($state['searches_period']) && (int) $state['searches_period'] > 0) {
            return false;                       // the 30-day window missed them, the allowance did not
        }

        $connected = isset($state['connected_at']) ? (int) $state['connected_at'] : 0;
        $now       = isset($state['now']) ? (int) $state['now'] : 0;
        if ($connected <= 0 || ($now - $connected) < (self::QUIET_DAYS * DAY_IN_SECONDS)) {
            return false;
        }

        return true;
    }

    /**
     * The one box to print, or '' for none.
     *
     * At most one, always: a dashboard that opens with a stack of Queryra boxes is
     * the thing guideline 11 is about. A dismissed box steps aside for the next one
     * rather than silencing the lot, because dismissing "part of your catalogue is
     * missing" is not a statement about the switch being off.
     *
     * @param string[] $boxes     From boxes().
     * @param array    $dismissed Box id => unix time of the dismissal.
     * @param int      $now
     * @return string
     */
    public static function pick_box(array $boxes, $dismissed, $now) {
        if (!is_array($dismissed)) {
            $dismissed = array();
        }

        foreach ($boxes as $box) {
            $at = isset($dismissed[$box]) ? (int) $dismissed[$box] : 0;
            if ($at > 0 && ((int) $now - $at) < self::DISMISS_SECONDS) {
                continue;
            }
            return $box;
        }

        return '';
    }

    /**
     * Search statistics, shared with the Search History tab.
     *
     * @return array|null
     */
    private function search_stats() {
        $cached = get_transient(self::STATS_TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        // A failure a moment ago is an answer too. Without this the widget
        // re-asked a dead API on every dashboard load, for every administrator,
        // for as long as it stayed dead.
        if (get_transient(self::DOWN_TRANSIENT)) {
            return null;
        }

        $api    = new Queryra_API();
        // 8s, not the 30s default: this runs while an administrator waits for
        // wp-admin/index.php, and the call below waits too. Thirty plus eight
        // on a host with max_execution_time=30 means the dashboard is cut off
        // mid-render and everything under this widget disappears.
        $stats  = $api->get_search_stats('30', 8);

        if (is_wp_error($stats) || !is_array($stats)) {
            set_transient(self::DOWN_TRANSIENT, 1, self::DOWN_TTL);
            return null;
        }

        set_transient(self::STATS_TRANSIENT, $stats, self::STATS_TTL);

        return $stats;
    }

    /**
     * The account's own numbers, for the allowance line.
     *
     * Prefers whatever the plugin's screens last fetched, so opening the
     * dashboard right after the settings page costs nothing.
     *
     * @return array|null
     */
    /**
     * The date this account's search allowance renews, formatted for the site.
     *
     * The allowance period runs from the last reset, not from the first of the
     * month, so "this month" was wrong for most accounts and the widget had no
     * way to say anything better. `allowance_resets_at` (ISO-8601 UTC) is the
     * API's answer to that: the one date the plugin does not have to derive.
     *
     * Returns '' for every shape that is not a usable instant, which is the
     * whole point of doing this in one place: the field may be null, may be
     * absent on an older API, and isset() is false for null — so a null and a
     * missing field take the same branch without a second condition anywhere.
     * A day that has already passed goes the same way, for the reason given at
     * the comparison below.
     *
     * Public and static for the second caller: the settings panel shows the
     * same two figures and must not reach its own verdict about what counts as
     * a date — one reader, so the widget and the panel cannot print different
     * renewal dates, or one of them a date and the other none.
     *
     * @param mixed $account Decoded /api/v1/records/stats body, or anything else.
     * @return string Localised date, or '' when the API did not say.
     */
    public static function renewal_date($account) {
        if (!is_array($account)
            || !isset($account['allowance_resets_at'])
            || !is_string($account['allowance_resets_at'])) {
            return '';
        }

        $raw = trim($account['allowance_resets_at']);

        if ($raw === '') {
            return '';
        }

        $timestamp = strtotime($raw);

        // strtotime() returns false on nonsense, and a 0 or negative stamp is
        // not a renewal date either — printing 1 January 1970 to an owner is
        // worse than printing nothing.
        if (!is_int($timestamp) || $timestamp <= 0) {
            return '';
        }

        // A renewal date can arrive from cache rather than from the API: the
        // `queryra_cached_stats` option is the last-known-good fallback and it
        // never expires, so a site whose API has been unreachable since the
        // period rolled over keeps serving the instant it last heard about.
        // "Renewing on 11 December" read on the 12th is worse than saying
        // nothing — it dates the figures beside it, which are just as stale —
        // so a day that has gone drops the date and every sentence falls back
        // to its form that names none. No extra API call to find that out.
        //
        // Compared by CALENDAR DAY in the site's timezone, not by instant: a
        // plain '2026-12-18' parses to midnight, which is in the past for the
        // whole of the day it names, and an owner reading "renewing on 18
        // December" on the 18th is being told the truth. The healthy path
        // cannot reach this branch anyway — the panel's snapshot is at most a
        // minute old and the widget's account transient ten.
        $today = wp_date('Y-m-d', time());
        $day   = wp_date('Y-m-d', $timestamp);

        if (is_string($today) && is_string($day) && $day < $today) {
            return '';
        }

        // wp_date(), not date_i18n(): it renders in the site's timezone, which
        // is what the owner reads the rest of wp-admin in.
        $formatted = wp_date(get_option('date_format', 'F j, Y'), $timestamp);

        return is_string($formatted) ? $formatted : '';
    }

    /**
     * The account figures this site already has, without asking for them.
     *
     * Split out of account_stats() because two callers need the figures without
     * paying for them: this widget's own fallback, and the "indexed, and switched
     * off" notice, which runs on admin_notices — including on plugins.php, where
     * nothing in this plugin fetches anything at all. Same cascade, freshest first,
     * stopping exactly where the network would begin.
     *
     * Public and static for the second caller. One cascade, so the notice and the
     * widget on the same dashboard cannot read two different sets of figures.
     *
     * @return array|null
     */
    public static function cached_account() {
        if (class_exists('Queryra_Admin')) {
            $snapshot = get_transient(Queryra_Admin::ADMIN_API_SNAPSHOT_KEY);
            if (is_array($snapshot) && !empty($snapshot['stats']) && is_array($snapshot['stats'])) {
                return $snapshot['stats'];
            }
        }

        $cached = get_transient(self::ACCOUNT_TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        $fallback = get_option('queryra_cached_stats');

        return is_array($fallback) ? $fallback : null;
    }

    private function account_stats() {
        if (class_exists('Queryra_Admin')) {
            $snapshot = get_transient(Queryra_Admin::ADMIN_API_SNAPSHOT_KEY);
            if (is_array($snapshot) && !empty($snapshot['stats']) && is_array($snapshot['stats'])) {
                return $snapshot['stats'];
            }
        }

        $cached = get_transient(self::ACCOUNT_TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        if (get_transient(self::DOWN_TRANSIENT)) {
            // Same reason as in search_stats(): do not queue a second wait
            // behind the first one on a dashboard that is already slow.
            $fallback = get_option('queryra_cached_stats');
            return is_array($fallback) ? $fallback : null;
        }

        $stats = (new Queryra_API())->get_stats(8);
        if (is_array($stats) && class_exists('Queryra_Notices')) {
            Queryra_Notices::ingest($stats, 'stats');
        } elseif (is_wp_error($stats) && class_exists('Queryra_Notices')) {
            Queryra_Notices::ingest_from_error($stats, 'stats');
        }
        if (is_wp_error($stats) || !is_array($stats)) {
            set_transient(self::DOWN_TRANSIENT, 1, self::DOWN_TTL);

            // Last known good rather than nothing — the allowance line is
            // better slightly old than absent.
            $fallback = get_option('queryra_cached_stats');
            return is_array($fallback) ? $fallback : null;
        }

        set_transient(self::ACCOUNT_TRANSIENT, $stats, self::STATS_TTL);

        return $stats;
    }

    /**
     * Take the first few usable rows out of an API list.
     *
     * @param mixed    $rows
     * @param callable $keep
     * @return array
     */
    private static function take($rows, $keep = null) {
        $out = array();

        foreach ((array) $rows as $row) {
            if (!is_array($row) || !isset($row['query'])) {
                continue;
            }
            if (is_callable($keep) && !call_user_func($keep, $row['query'])) {
                continue;
            }
            $out[] = array(
                'query' => (string) $row['query'],
                'count' => isset($row['count']) ? (int) $row['count'] : 0,
            );
            if (count($out) >= self::LIST_LIMIT) {
                break;
            }
        }

        return $out;
    }

    /**
     * Everything the state box decides from.
     *
     * Takes the two payloads render() has already obtained rather than fetching or
     * re-reading: this is what makes the box cost nothing AND keeps it honest.
     *
     * The first draft read the caches directly and ran above both fetches. It was
     * wrong in a way that only showed up live: right after an import from the
     * Records tab, the cached figures still said zero while the fetch twelve lines
     * below returned the real count — so the box announced "nothing has been
     * imported" on the same screen whose allowance line was reporting the import.
     * A box that contradicts the action it just asked for is worse than no box.
     *
     * @param array|null $account      Decoded /records/stats, as render() has it.
     * @param array|null $search_stats Decoded /records/search-stats, or null.
     * @return array
     */
    private function collect_state($account, $search_stats) {
        // Last resort only: account_stats() already falls back to the stored option,
        // so this covers the case where even that is missing and the answer has to
        // be "we do not know", not "nothing is indexed".
        if (!is_array($account)) {
            $account = self::cached_account();
        }

        $total  = (is_array($account) && isset($account['total_records']))  ? (int) $account['total_records']  : null;
        $synced = (is_array($account) && isset($account['synced_records'])) ? (int) $account['synced_records'] : null;

        // Null when the search-stats call did not answer. The silence box then says
        // nothing, which is right: "no searches have reached Queryra" must not be
        // printed on the strength of a figure we failed to read.
        $searches_30d = (is_array($search_stats) && isset($search_stats['total_searches']))
            ? (int) $search_stats['total_searches']
            : null;

        return array(
            'total'           => $total,
            'synced'          => $synced,
            'ai_on'           => get_option('queryra_ai_search', '0') === '1',
            'searches_30d'    => $searches_30d,
            'searches_period' => (is_array($account) && isset($account['searches_this_month']))
                ? (int) $account['searches_this_month'] : 0,
            'connected_at'    => class_exists('Queryra_Analytics')
                ? (int) get_option(Queryra_Analytics::CONNECTED_OPTION, 0) : 0,
            'now'             => time(),
            'env'             => class_exists('Queryra_Analytics')
                ? Queryra_Analytics::detect_environment() : 'production',
            'api_down'        => (bool) get_transient('queryra_api_down'),
            'window_closed'   => class_exists('Queryra_Search_Integration')
                ? Queryra_Search_Integration::window_closed(get_option('queryra_cached_status'))
                : false,
            // Set by the front-end search path the first time a WordPress search
            // runs on this install. Absent means either nobody has searched or the
            // theme never goes through WordPress search — two causes one sentence
            // has to cover, which is why that sentence names both.
            'search_seen'     => class_exists('Queryra_Search_Integration')
                ? (bool) get_option(Queryra_Search_Integration::SEARCH_SEEN_OPTION)
                : false,
        );
    }

    /**
     * The sentence, the link and the colour for one box.
     *
     * The three index sentences are the Queryra screen's own words
     * (class-queryra-admin.php:2547, :2592, :2600), deliberately: an owner who
     * reads both screens must not have to work out whether two differently-worded
     * boxes are describing the same thing. The only change is punctuation — the
     * panel's em dash becomes a full stop, because new text in this release carries
     * none.
     *
     * @param string $box
     * @param array  $state
     * @return array|null
     */
    private function state_box_content($box, array $state) {
        $synced = isset($state['synced']) ? (int) $state['synced'] : 0;
        $total  = isset($state['total']) ? (int) $state['total'] : 0;

        switch ($box) {
            case 'import':
                return array(
                    'tone'  => 'info',
                    'text'  => __('No content has been sent to Queryra yet, so visitors get standard WordPress search.', 'queryra-ai-search'),
                    'label' => __('Import your content', 'queryra-ai-search'),
                    'url'   => admin_url('admin.php?page=queryra-search&tab=records'),
                );

            case 'sync_waiting':
                return array(
                    'tone'  => 'warning',
                    'text'  => sprintf(
                        /* translators: 1: records indexed, 2: records in total. */
                        __('%1$s of %2$s records indexed. Visitors get standard WordPress search until a sync runs.', 'queryra-ai-search'),
                        number_format_i18n($synced),
                        number_format_i18n($total)
                    ),
                    'label' => __('Open the Sync tab', 'queryra-ai-search'),
                    'url'   => admin_url('admin.php?page=queryra-search&tab=sync'),
                );

            case 'sync_partial':
                return array(
                    'tone'  => 'warning',
                    'text'  => sprintf(
                        /* translators: 1: records indexed, 2: records in total. */
                        __('%1$s of %2$s records indexed. Run a sync to include the rest. The records left out cannot be found yet.', 'queryra-ai-search'),
                        number_format_i18n($synced),
                        number_format_i18n($total)
                    ),
                    'label' => __('Open the Sync tab', 'queryra-ai-search'),
                    'url'   => admin_url('admin.php?page=queryra-search&tab=sync'),
                );

            case 'quiet':
                $text = __('No searches have reached Queryra in the last 30 days. Try a search on your own site.', 'queryra-ai-search');
                if (empty($state['search_seen'])) {
                    $text .= ' ' . __('If your theme has its own search box, it may not use WordPress search.', 'queryra-ai-search');
                }

                return array(
                    'tone'  => 'info',
                    'text'  => $text,
                    'label' => __('See the docs', 'queryra-ai-search'),
                    // A bare address, NOT Queryra_Search::tracked_url(). That helper
                    // appends utm_source and utm_content=<instance_id>, and guideline
                    // 11 forbids "tracking referrals via dashboard advertising" by
                    // name. A link on wp-admin/index.php whose moment of appearing we
                    // choose is exactly the shape of that clause.
                    'url'   => 'https://queryra.com/blog/queryra-not-showing-results-fix',
                );
        }

        return null;
    }

    /** Stored dismissals, keyed by box id. */
    private static function dismissals() {
        $stored = get_option(self::DISMISSED_OPTION, array());

        return is_array($stored) ? $stored : array();
    }

    /** Nonce-scoped per box, so one dismissal cannot stand in for another. */
    private static function dismiss_url($box) {
        return wp_nonce_url(
            add_query_arg(array('queryra_widget_dismiss' => $box), admin_url('index.php')),
            'queryra_widget_dismiss_' . $box
        );
    }

    /**
     * Put one box away for DISMISS_SECONDS.
     *
     * Not screen-gated: the link is on the dashboard but the redirect may land
     * anywhere. Gated instead by capability, by an id-scoped nonce and by the id
     * being one of BOXES, so a crafted URL can neither insert keys nor grow the row.
     */
    public function maybe_dismiss() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only; the nonce is verified below, before anything is written.
        if (empty($_GET['queryra_widget_dismiss']) || !is_string($_GET['queryra_widget_dismiss'])) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified by check_admin_referer() on the next statement, which needs this value to build the action.
        $box = sanitize_key(wp_unslash($_GET['queryra_widget_dismiss']));
        $known = array_merge(self::BOXES, array(self::NO_ACCOUNT_BOX));
        if (!in_array($box, $known, true)) {
            return;
        }

        check_admin_referer('queryra_widget_dismiss_' . $box);

        $dismissed       = self::dismissals();
        $dismissed[$box] = time();

        // Whitelist on the way out as well as on the way in: a row that can only
        // ever hold the ids in BOXES cannot be grown by anything.
        $dismissed = array_intersect_key($dismissed, array_flip($known));

        update_option(self::DISMISSED_OPTION, $dismissed, false);

        wp_safe_redirect(remove_query_arg(array('queryra_widget_dismiss', '_wpnonce')));
        exit;
    }

    /**
     * Print the one box, if there is one.
     *
     * Inline styles for the same reason the allowance line below uses them: the
     * plugin enqueues no stylesheet on index.php and is not going to start.
     */
    private function render_state_box($account, $search_stats) {
        $state = $this->collect_state($account, $search_stats);
        $box   = self::pick_box(self::boxes($state), self::dismissals(), $state['now']);

        if ($box === '') {
            return;
        }

        $c = $this->state_box_content($box, $state);
        if (!is_array($c)) {
            return;
        }

        $colour = $c['tone'] === 'warning' ? '#dba617' : '#72aee6';
        $bg     = $c['tone'] === 'warning' ? '#fcf9e8' : '#f0f6fc';
        $outside = strpos($c['url'], 'http') === 0;
        ?>
        <p style="margin: 0 0 12px 0; padding: 8px 10px; background: <?php echo esc_attr($bg); ?>; border-left: 3px solid <?php echo esc_attr($colour); ?>;">
            <?php echo esc_html($c['text']); ?>
            <a href="<?php echo esc_url($c['url']); ?>"<?php echo $outside ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html($c['label']); ?></a>
            <a href="<?php echo esc_url(self::dismiss_url($box)); ?>" style="margin-left: 8px; color: #646970;"><?php esc_html_e('Dismiss', 'queryra-ai-search'); ?></a>
        </p>
        <?php
    }

    public function render() {
        // First statement, above both fetches. It reads an option and needs no network,
        // while the calls below are slowest exactly when a condition worth announcing is
        // true: the search-stats call hands the client no timeout at all, so the 30
        // second default applies, and on a host with max_execution_time=30 the page is
        // cut off mid-call and nothing after it prints.
        if (class_exists('Queryra_Notices')) {
            Queryra_Notices::render_block();
        }

        $stats   = $this->search_stats();
        $account = $this->account_stats();

        // Above the early return, below the fetches, and that position is the whole
        // design. Below the fetches, so it reads the same figures as the allowance
        // line and cannot contradict it. Above the early return, so the one screen
        // that says "search figures are not available right now" still carries the
        // states an owner can act on without the API answering at all — an empty
        // index, a switch left off. It adds no request of its own either way.
        $this->render_state_box($account, $stats);

        if ($stats === null) {
            echo '<p>' . esc_html__('Search figures are not available right now. They will appear here once Queryra answers again.', 'queryra-ai-search') . '</p>';
            return;
        }

        $total    = isset($stats['total_searches']) ? (int) $stats['total_searches'] : 0;
        $previous = isset($stats['prev_period_searches']) ? (int) $stats['prev_period_searches'] : 0;
        $trend    = isset($stats['trend_percent']) ? (float) $stats['trend_percent'] : 0.0;
        $period   = isset($stats['period']) ? (string) $stats['period'] : __('Last 30 days', 'queryra-ai-search');

        $top  = self::take(isset($stats['top_queries']) ? $stats['top_queries'] : array());
        $zero = self::take(
            isset($stats['zero_results_queries']) ? $stats['zero_results_queries'] : array(),
            function ($query) { return !self::looks_like_noise($query); }
        );
        ?>
        <div class="queryra-dashboard-widget">

            <p style="margin: 0 0 14px 0;">
                <strong style="font-size: 22px; line-height: 1;"><?php echo esc_html(number_format_i18n($total)); ?></strong>
                <span style="color: #646970;">
                    <?php echo esc_html(sprintf(
                        /* translators: %s: period described by the API, e.g. "Last 30 days". */
                        _n('search, %s', 'searches, %s', $total, 'queryra-ai-search'),
                        strtolower($period)
                    )); ?>
                </span>
                <?php
                // A percentage against zero is not a trend, it is a division by
                // nothing dressed up as insight.
                if ($previous > 0 && abs($trend) >= 1):
                    $up = $trend > 0;
                    ?>
                    <span style="margin-left: 6px; color: <?php echo $up ? '#46b450' : '#d63638'; ?>;">
                        <?php echo $up ? '&#9650;' : '&#9660;'; ?>
                        <?php echo esc_html(number_format_i18n(abs($trend)) . '%'); ?>
                    </span>
                <?php endif; ?>
            </p>

            <?php if (!empty($top)): ?>
                <h3 style="margin: 0 0 6px 0; font-size: 13px;"><?php esc_html_e('Searched most', 'queryra-ai-search'); ?></h3>
                <ul style="margin: 0 0 14px 0;">
                    <?php foreach ($top as $row): ?>
                        <li style="display: flex; justify-content: space-between; gap: 12px; margin: 0 0 3px 0;">
                            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?php echo esc_html($row['query']); ?></span>
                            <span style="color: #646970;"><?php echo esc_html(number_format_i18n($row['count'])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if (!empty($zero)): ?>
                <h3 style="margin: 0 0 6px 0; font-size: 13px;"><?php esc_html_e('Found nothing', 'queryra-ai-search'); ?></h3>
                <ul style="margin: 0 0 6px 0;">
                    <?php foreach ($zero as $row): ?>
                        <li style="display: flex; justify-content: space-between; gap: 12px; margin: 0 0 3px 0;">
                            <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"><?php echo esc_html($row['query']); ?></span>
                            <span style="color: #646970;"><?php echo esc_html(number_format_i18n($row['count'])); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p style="margin: 0 0 14px 0; font-size: 12px; color: #646970;">
                    <?php esc_html_e('Queryra had no answer for these, so visitors got standard WordPress search instead.', 'queryra-ai-search'); ?>
                </p>
            <?php endif; ?>

            <?php
            $used  = (is_array($account) && isset($account['searches_this_month'])) ? (int) $account['searches_this_month'] : null;
            $limit = (is_array($account) && isset($account['searches_limit'])) ? (int) $account['searches_limit'] : 0;

            // Empty unless the API said when the allowance renews. Both
            // sentences below drop the words "this month" without it: the
            // period starts at the last reset, so naming a calendar month was a
            // guess the plugin could not back up.
            $renews = self::renewal_date($account);
            ?>
            <?php if ($used !== null && $limit > 0): ?>
                <?php if ($used >= $limit): ?>
                    <p style="margin: 0 0 10px 0; padding: 8px 10px; background: #fcf9e8; border-left: 3px solid #dba617;">
                        <?php echo esc_html($renews !== ''
                            ? sprintf(
                                /* translators: 1: searches used, 2: the allowance, 3: the date the allowance renews. */
                                __('Searches are used up (%1$s of %2$s). Visitors get standard WordPress search until your allowance renews on %3$s.', 'queryra-ai-search'),
                                number_format_i18n($used),
                                number_format_i18n($limit),
                                $renews
                            )
                            : sprintf(
                                /* translators: 1: searches used, 2: the allowance. */
                                __('Searches are used up (%1$s of %2$s). Visitors get standard WordPress search until the allowance resets.', 'queryra-ai-search'),
                                number_format_i18n($used),
                                number_format_i18n($limit)
                            )); ?>
                        <a href="<?php echo esc_url(Queryra_Search::tracked_url('https://queryra.com/pricing')); ?>" target="_blank" rel="noopener"><?php esc_html_e('See plans', 'queryra-ai-search'); ?></a>
                    </p>
                <?php else: ?>
                    <p style="margin: 0 0 10px 0; color: #646970;">
                        <?php echo esc_html($renews !== ''
                            ? sprintf(
                                /* translators: 1: searches used, 2: the allowance, 3: the date the allowance renews. */
                                __('%1$s of %2$s searches used, renewing on %3$s', 'queryra-ai-search'),
                                number_format_i18n($used),
                                number_format_i18n($limit),
                                $renews
                            )
                            : sprintf(
                                /* translators: 1: searches used, 2: the allowance. */
                                __('%1$s of %2$s searches used', 'queryra-ai-search'),
                                number_format_i18n($used),
                                number_format_i18n($limit)
                            )); ?>
                    </p>
                <?php endif; ?>
            <?php endif; ?>

            <?php
            $history = (isset($stats['dashboard_url']) && $stats['dashboard_url'] !== '')
                ? (string) $stats['dashboard_url']
                : 'https://queryra.com/dashboard/searches';
            ?>
            <p style="margin: 0;">
                <a href="<?php echo esc_url(Queryra_Search::tracked_url($history)); ?>" target="_blank" rel="noopener">
                    <?php esc_html_e('See every search', 'queryra-ai-search'); ?> &rarr;
                </a>
            </p>
        </div>
        <?php
    }
}
