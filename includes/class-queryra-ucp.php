<?php
/**
 * Queryra results for WooCommerce AI shopping (UCP).
 *
 * WooCommerce 11.3 added `POST /wp-json/wc/ucp/v1/catalog/search`, the route an
 * AI assistant calls when a shopper asks it to find something in this store.
 * Free text in that request is compared with the product TITLE and the SKU and
 * nothing else, ordered by date — so "something warm to wear" matches nothing in
 * a catalogue full of hoodies, and the assistant tells the shopper the store has
 * none.
 *
 * This class hands that one route the ranking the shop's own search box already
 * gets. Everything else about the response stays WooCommerce's: prices, images,
 * stock, the price and category filters, the page size, the cursor, and which
 * products a shopper is allowed to see at all.
 *
 * Three things are deliberate:
 *
 *  - It is off until the owner switches it on. The route needs no login, so a
 *    bot could otherwise spend a store's monthly searches without anyone having
 *    agreed to it.
 *  - It never changes the response. Where Queryra cannot answer — switched off,
 *    no key, nothing indexed, the API down, the allowance spent, the hourly
 *    ceiling reached, or no match at all — the request runs exactly as it would
 *    without this plugin. An assistant gets plain WooCommerce results, never an
 *    error.
 *  - It asks the same question as the search page, through the same method, so
 *    one phrase cannot rank two ways and one phrase cannot cost two searches.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_UCP {

    /**
     * The one route this class touches.
     *
     * Written out rather than derived, because every other UCP route — the
     * product lookup, the cart, the checkout — must be left alone, and a
     * prefix test would quietly start covering whatever WooCommerce adds next.
     */
    const ROUTE = '/wc/ucp/v1/catalog/search';

    /** The owner's switch. Absent means off, exactly like Live Search. */
    const ENABLED_OPTION = 'queryra_ucp_search';

    /**
     * How many AI shopping searches with text arrived this month.
     *
     * array('month' => 'YYYY-MM', 'count' => int). Counted whether the switch
     * is on or off, because the question it answers is the one an owner cannot
     * answer today: is anything out there even asking? No phrases, no
     * addresses, no times — a single number that resets with the month.
     *
     * autoload=false, and one write per AI shopping search. That is the one
     * write this plugin spends on a public request; it is not spent on visitor
     * searches, which are far more numerous (see SEARCH_SEEN_OPTION).
     */
    const COUNT_OPTION = 'queryra_ucp_searches';

    /** Searches answered in the hour just gone, for the ceiling below. */
    const HOUR_TRANSIENT = 'queryra_ucp_hour';

    /** The owner put the suggestion away. Permanent — they were asked once. */
    const NOTICE_OFF_OPTION = 'queryra_ucp_notice_off';

    /** WooCommerce's own feature flag, read when its API is not available. */
    const WC_FEATURE_OPTION = 'woocommerce_feature_ucp_enabled';

    /** WooCommerce's feature id for AI shopping. */
    const WC_FEATURE_ID = 'ucp';

    /**
     * Longest free-text query we will rank, in bytes.
     *
     * The same bound WooCommerce puts on the field
     * (CatalogSearch::MAX_QUERY_LENGTH). Anything longer is refused by
     * WooCommerce with its own error code after this filter has run, so
     * ranking it would be a search paid for an answer nobody receives.
     */
    const MAX_QUERY_BYTES = 256;

    /**
     * Most searches one store answers for assistants in any one hour.
     *
     * The route is public and unauthenticated. Without a ceiling a single
     * script could walk a thesaurus through it and spend a month's allowance
     * in an afternoon, and the first the owner would hear of it is their own
     * shoppers dropping to keyword search.
     *
     * It counts every search this class takes over, cached or not, rather than
     * only those that reach the API: a count of API calls would need this class
     * to know what the cache did, and the simpler number is also the honest
     * promise — no more than sixty answers an hour, whatever they cost.
     */
    const HOURLY_CEILING = 60;

    /**
     * Share of the monthly allowance kept for the store's own shoppers.
     *
     * An assistant's search and a customer's search come out of the same
     * monthly figure. When four fifths of it is gone, assistants stop being
     * answered and the rest belongs to people standing in the shop.
     *
     * Read from the figures the admin screen last stored, so on a site nobody
     * opens wp-admin on it can be out of date; the API's own refusal is the
     * backstop underneath it, and that one is never stale.
     */
    const CUSTOMER_RESERVE_PERCENT = 20;

    /**
     * Hooks, and only the ones this install can use.
     *
     * Constructed by the main plugin only when WooCommerce AI shopping is
     * switched on (see available()), so on every other site not one callback of
     * this class is attached — the same rule Live Search follows.
     */
    public function __construct() {
        // Before the route's own callback runs, so the query it is about to
        // build can be told which products to return and in what order. The
        // response itself is never touched. Only where WooCommerce actually
        // serves the route: on every other store this filter would run on
        // every REST request to answer "not my route".
        if (self::available()) {
            add_filter('rest_request_before_callbacks', array($this, 'maybe_rank'), 10, 3);
        }

        if (is_admin()) {
            // The readiness list's two buttons. Registered here rather than in
            // the admin class because admin-ajax.php is not that class's
            // screen, and both answers are about this module.
            Queryra_UCP_Checklist::init();

            // The box on WooCommerce's own screen attaches wherever that
            // screen exists, AI shopping on or off: an owner setting this up
            // for the first time is looking at it with the feature still off,
            // and that is the moment Queryra has to be visible.
            add_action('woocommerce_sections_ai-tools', array($this, 'render_woocommerce_box'), 20);

            // The dashboard notice is the opposite case — it only makes sense
            // once WooCommerce is actually serving assistants.
            if (self::available()) {
                add_action('admin_notices', array($this, 'maybe_render_notice'));
                add_action('admin_init', array($this, 'maybe_dismiss_notice'));
            }
        }
    }

    /* ─────────────────────────────────────────────────────────────────
     * State
     * ───────────────────────────────────────────────────────────────── */

    /**
     * Is WooCommerce serving the UCP routes at all?
     *
     * Through WooCommerce's own public helper where it exists, because the
     * feature flag is theirs to name: FeaturesUtil is the supported way to ask,
     * and the option read underneath is the fallback for a version that has the
     * routes but not that helper. A store on WooCommerce below 11.3, or with AI
     * shopping switched off, answers false here and nothing else in this class
     * ever runs.
     *
     * @return bool
     */
    public static function available() {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')
            && method_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil', 'feature_is_enabled')
        ) {
            return (bool) \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled(self::WC_FEATURE_ID);
        }

        $flag = get_option(self::WC_FEATURE_OPTION);

        return ($flag === 'yes' || $flag === '1' || $flag === 1 || $flag === true);
    }

    /**
     * Did the owner switch Queryra results on for assistants?
     *
     * Stored as '1'/'' so a missing option means off, which is what every
     * install that upgrades to this version has: an update must not start
     * spending a plan nobody agreed to spend.
     *
     * @return bool
     */
    public static function is_enabled() {
        return get_option(self::ENABLED_OPTION, '') === '1';
    }

    /**
     * Everything that has to be true before an assistant's search is ranked.
     *
     * The third condition is the AI search switch itself: Queryra results for
     * assistants are the same results, from the same index, paid out of the
     * same allowance, so a store with AI search off is not a store that half
     * agreed to this.
     *
     * @return bool
     */
    public static function is_live() {
        return self::available()
            && self::is_enabled()
            && class_exists('Queryra_Search_Integration')
            && Queryra_Search_Integration::ai_search_is_live();
    }

    /* ─────────────────────────────────────────────────────────────────
     * The one hook that does the work
     * ───────────────────────────────────────────────────────────────── */

    /**
     * Give the catalog search the ranking the shop's search box gets.
     *
     * Returns $response untouched in every case — this is a filter on the way
     * IN, used for its timing and not for its value. The only thing it can do
     * is arrange for one pre_get_posts callback to run while WooCommerce builds
     * its product query.
     *
     * @param mixed            $response Whatever an earlier filter decided, usually null.
     * @param array            $handler  The route handler. Unused.
     * @param \WP_REST_Request $request  The request.
     * @return mixed $response, unchanged.
     */
    public function maybe_rank($response, $handler, $request) {
        if (!($request instanceof WP_REST_Request) || self::ROUTE !== $request->get_route()) {
            return $response;
        }

        // Something has already refused this request — a permission callback,
        // another plugin's filter. Nothing to rank.
        if (is_wp_error($response)) {
            return $response;
        }

        $body  = $request->get_json_params();
        $query = (is_array($body) && isset($body['query'])) ? trim((string) $body['query']) : '';

        // No text: the assistant is browsing the catalogue, not searching it.
        // Browsing is WooCommerce's job, it costs nothing from the plan, and it
        // is not an AI shopping SEARCH, so it is not counted either.
        if ('' === $query) {
            return $response;
        }

        // Counted first, and whether or not anything below happens. An owner
        // with the switch off is exactly the owner who needs to know that
        // assistants are asking.
        self::count_search();

        if (!self::is_live()) {
            return $response;
        }

        // WooCommerce refuses this one itself, a moment after this filter, with
        // its own error code. Ranking it would buy an answer nobody reads.
        if (strlen($query) > self::MAX_QUERY_BYTES) {
            return $response;
        }

        if (!self::within_quota()) {
            return $response;
        }

        $ranker = class_exists('Queryra_Search_Integration')
            ? Queryra_Search_Integration::instance()
            : null;

        if (!$ranker) {
            return $response;
        }

        self::spend_hourly_slot();

        // A cursor means "the next page of the search I already made", so it
        // must be served from the same ranked list or the two pages are not the
        // same search. ranked_ids() keeps a stored set for exactly that, and
        // reads it for anything past page one.
        $paged = self::cursor_offset($body) > 0 ? 2 : 1;

        $ids = $ranker->ranked_ids(self::phrase_with_price($query, $body), array(), $paged, 'assistant', self::agent_host($request));

        // Null is "Queryra is not answering this one". The request runs as it
        // would without this plugin: title and SKU, which is never worse than
        // today, and is the whole of requirement 5 in one line.
        if (null === $ids) {
            return $response;
        }

        // An empty list is the site's own queryra_result_ids callback saying
        // there is nothing this caller may see. array(0) matches no product;
        // an empty post__in would mean "no restriction" to WP_Query and show
        // the whole catalogue, which is the opposite of what was asked.
        $ids = empty($ids) ? array(0) : $ids;

        $swap = function ($wp_query) use ($query, $ids, &$swap) {
            // The query WooCommerce built for THIS search, and no other. The
            // route puts the phrase in the `search` query var (ProductQuery
            // uses `search` rather than `s` on purpose), so matching on it
            // identifies the query without guessing from post type or context.
            if ((string) $wp_query->get('search') !== $query) {
                return;
            }

            // Once. A single request can run more than one product query —
            // WooCommerce counts, and other plugins add their own — and only
            // the first one is the search.
            remove_action('pre_get_posts', $swap, 5);

            // Clear the phrase so no LIKE over titles and SKUs narrows our
            // ranking. Deliberately not done by rewriting the request:
            // CatalogSearch reads the ORIGINAL request to decide that this is a
            // search and not browsing, and that decision is what keeps products
            // hidden from search out of the results. Changing the request would
            // hand an assistant products the store hides from its own search.
            $wp_query->set('search', '');

            $wp_query->set('post__in', $ids);
            $wp_query->set('orderby', 'post__in');
        };

        add_action('pre_get_posts', $swap, 5);

        return $response;
    }

    /**
     * The phrase to rank, with the assistant's price limit said in words.
     *
     * WooCommerce applies filters.price itself, but only to the list Queryra
     * already returned. Ranked without the limit, "gift for mom" came back as a
     * short list of mostly dearer products and one survived. The search API
     * reads a price out of the sentence, the way a shopper types it, so the
     * limit goes there and the list is short of nothing.
     *
     * The word "price" is not decoration. "Clothes for women up to 45" reads as
     * an age, and came back with products at 55 and 90.
     *
     * A variable product is indexed at its lowest price, so one that starts
     * below a lower limit is not offered even if a dearer variation fits.
     *
     * @param string $query The phrase as the assistant sent it.
     * @param mixed  $body  The decoded request body. Prices are in minor units.
     * @return string
     */
    public static function phrase_with_price($query, $body) {
        $price = (is_array($body) && isset($body['filters']['price']) && is_array($body['filters']['price']))
            ? $body['filters']['price']
            : array();

        $unit  = 10 ** (function_exists('wc_get_price_decimals') ? (int) wc_get_price_decimals() : 2);
        $plain = function ($bound) use ($price, $unit) {
            if (!isset($price[$bound]) || !is_numeric($price[$bound]) || $price[$bound] <= 0) {
                return '';
            }
            return rtrim(rtrim(number_format($price[$bound] / $unit, 2, '.', ''), '0'), '.');
        };
        $min = $plain('min');
        $max = $plain('max');

        if ($min !== '' && $max !== '') {
            $phrase = $query . ' price between ' . $min . ' and ' . $max;
        } elseif ($max !== '') {
            $phrase = $query . ' price up to ' . $max;
        } elseif ($min !== '') {
            $phrase = $query . ' price from ' . $min;
        } else {
            return $query;
        }

        return strlen($phrase) > self::MAX_QUERY_BYTES ? $query : $phrase;
    }

    /**
     * The host an assistant names for itself, or an empty string.
     *
     * UCP asks a caller to send a `UCP-Agent` header carrying a `profile`
     * parameter — a URL to its own published description — and WooCommerce
     * reads the same field when it attributes an order
     * (CheckoutSessionsComplete::agent_profile_host). This reads it for the
     * one purpose of telling the shop owner WHICH assistant searched, next to
     * the search in their history.
     *
     * Nothing here is verified, and nothing downstream verifies it either: an
     * agent states this about itself and could state anything. That is why it
     * is the vendor's published host and never a shopper's address, why only a
     * plain hostname survives Queryra_API::assistant_host(), and why an absent
     * or unreadable header simply means the search is recorded as an
     * assistant's with no name attached.
     *
     * The parsing is ours rather than WooCommerce's: their reader lives on an
     * internal class whose namespace already moved once between 11.3 and 11.4,
     * and a header this small is not worth a dependency that renames itself.
     *
     * @param \WP_REST_Request $request
     * @return string
     */
    public static function agent_host($request) {
        $header = (string) $request->get_header('UCP-Agent');

        if ($header === '' || !class_exists('Queryra_API')) {
            return '';
        }

        // profile="https://agent.example/.well-known/ucp-agent", and only when
        // the name is the whole parameter name — so a `profile` inside another
        // parameter's quoted text is not mistaken for this one.
        if (!preg_match('/(?:^|[\s;,])profile="((?:[^"\\\\]|\\\\.)*)"/', $header, $m)) {
            return '';
        }

        $profile = strtr($m[1], array('\\"' => '"', '\\\\' => '\\'));

        return Queryra_API::assistant_host($profile);
    }

    /**
     * Which result the assistant is asking to start from.
     *
     * WooCommerce's cursor is base64 of "offset:N" and it decodes it the same
     * way (CatalogSearch::decode_cursor); anything else it cannot read it
     * treats as the beginning, so this does too. Nothing here trusts the
     * value — it only decides whether this request is a first page or a
     * continuation, and a wrong guess costs a repeated ranking, not a wrong
     * answer.
     *
     * @param array $body Decoded request body.
     * @return int Offset, 0 for the first page.
     */
    public static function cursor_offset($body) {
        if (!is_array($body) || empty($body['pagination']['cursor'])) {
            return 0;
        }

        $cursor = (string) $body['pagination']['cursor'];

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading WooCommerce's own cursor format, not obfuscation.
        $decoded = base64_decode($cursor, true);

        if (false === $decoded || strpos($decoded, 'offset:') !== 0) {
            return 0;
        }

        return max(0, (int) substr($decoded, 7));
    }

    /* ─────────────────────────────────────────────────────────────────
     * Spending
     * ───────────────────────────────────────────────────────────────── */

    /**
     * May another assistant search be answered right now?
     *
     * Two bounds, both local and both cheap: the hour, and the share of the
     * month kept for the store's own shoppers. Neither is a setting — there is
     * one switch on this feature and it says on or off.
     *
     * @return bool
     */
    public static function within_quota() {
        if ((int) get_transient(self::HOUR_TRANSIENT) >= self::HOURLY_CEILING) {
            return false;
        }

        return !self::reserve_reached(get_option('queryra_cached_stats'));
    }

    /**
     * Is the customers' share of the monthly allowance all that is left?
     *
     * Pure, so the arithmetic can be tested without a database. Silence means
     * yes, go ahead: a store whose figures we do not have is not a store to
     * switch a paid-for feature off in, and the API refuses for itself when the
     * allowance really is gone.
     *
     * @param mixed $stats Decoded /stats payload, or anything else.
     * @return bool
     */
    public static function reserve_reached($stats) {
        if (!is_array($stats)) {
            return false;
        }

        $limit = isset($stats['searches_limit']) ? (int) $stats['searches_limit'] : 0;

        if ($limit <= 0) {
            return false;
        }

        if (!isset($stats['searches_this_month'])) {
            return false;
        }

        $used     = (int) $stats['searches_this_month'];
        $for_them = $limit * (100 - self::CUSTOMER_RESERVE_PERCENT);

        // ($used * 100) >= ($limit * 80) without dividing, so no rounding.
        return ($used * 100) >= $for_them;
    }

    /** Record that one more assistant search was answered this hour. */
    private static function spend_hourly_slot() {
        $spent = (int) get_transient(self::HOUR_TRANSIENT);

        set_transient(self::HOUR_TRANSIENT, $spent + 1, HOUR_IN_SECONDS);
    }

    /* ─────────────────────────────────────────────────────────────────
     * The count the owner is shown
     * ───────────────────────────────────────────────────────────────── */

    /** One more AI shopping search with text, this month. */
    private static function count_search() {
        $row = self::count_row();

        $row['count'] = (int) $row['count'] + 1;

        update_option(self::COUNT_OPTION, $row, false);
    }

    /**
     * This month's row, reset when the month has turned.
     *
     * @return array month, count
     */
    private static function count_row() {
        $month = gmdate('Y-m');
        $row   = get_option(self::COUNT_OPTION);

        if (!is_array($row) || !isset($row['month'], $row['count']) || $row['month'] !== $month) {
            return array('month' => $month, 'count' => 0);
        }

        return array('month' => $month, 'count' => (int) $row['count']);
    }

    /**
     * How many AI shopping searches with text this store has seen this month.
     *
     * @return int
     */
    public static function searches_this_month() {
        $row = self::count_row();

        return (int) $row['count'];
    }

    /**
     * The count as the owner reads it, or an empty string when it is zero.
     *
     * Not "AI assistants searched…": some of those requests are bots, and the
     * plugin cannot tell the difference. It says what it knows.
     *
     * @return string
     */
    public static function count_sentence() {
        $count = self::searches_this_month();

        if ($count < 1) {
            return '';
        }

        return sprintf(
            /* translators: %s: number of searches. */
            __('AI shopping searches this month: %s', 'queryra-ai-search'),
            number_format_i18n($count)
        );
    }

    /* ─────────────────────────────────────────────────────────────────
     * Telling the owner this exists
     * ───────────────────────────────────────────────────────────────── */

    /**
     * Should the suggestion print?
     *
     * Pure: no WordPress call, so the whole condition table is testable without
     * a stub — the same shape, and the same reason, as
     * Queryra_Search::ai_off_state_applies().
     *
     * @param array $s screen, network_admin, ucp_on, queryra_on, ai_live,
     *                 dismissed, server_notice
     * @return bool
     */
    public static function notice_state_applies(array $s) {
        if (empty($s['screen'])) {
            return false;
        }
        if (!empty($s['network_admin'])) {
            return false;
        }

        // The state itself: their switch on, ours off.
        if (empty($s['ucp_on'])) {
            return false;
        }
        if (!empty($s['queryra_on'])) {
            return false;
        }

        // Nothing to suggest on a store where AI search itself is off or
        // unconnected. That store has a different first step, and its own
        // notice already says so.
        if (empty($s['ai_live'])) {
            return false;
        }

        // Put away, for good.
        if (!empty($s['dismissed'])) {
            return false;
        }

        // At most one Queryra notice on a screen, and this is the quietest
        // thing the plugin has to say.
        if (!empty($s['server_notice'])) {
            return false;
        }

        return true;
    }

    /**
     * The same question, asked of this install. Every read is local.
     *
     * @return bool
     */
    private function notice_applies() {
        if (!current_user_can('manage_options')) {
            return false;
        }

        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = $screen ? $screen->id : '';

        if (!class_exists('Queryra_Notices') || !Queryra_Notices::is_notice_screen($screen_id)) {
            return false;
        }

        return self::notice_state_applies(array(
            'screen'        => $screen_id,
            'network_admin' => function_exists('is_network_admin') && is_network_admin(),
            'ucp_on'        => self::available(),
            'queryra_on'    => self::is_enabled(),
            'ai_live'       => class_exists('Queryra_Search_Integration')
                && Queryra_Search_Integration::ai_search_is_live(),
            'dismissed'     => (bool) get_option(self::NOTICE_OFF_OPTION),
            'server_notice' => Queryra_Notices::items_for($screen_id) !== array(),
        ));
    }

    /** The suggestion itself. */
    public function maybe_render_notice() {
        if (!$this->notice_applies()) {
            return;
        }

        $dismiss = wp_nonce_url(
            add_query_arg('queryra_dismiss_ucp', '1', $this->return_url()),
            'queryra_dismiss_ucp'
        );
        $settings = admin_url('admin.php?page=queryra-search&tab=woocommerce');
        $count    = self::count_sentence();
        ?>
        <div class="notice notice-info">
            <p>
                <strong>Queryra:</strong>
                <?php esc_html_e('WooCommerce AI shopping is on in your store, but it only matches product titles and SKUs. Turn on Queryra results so assistants can find products by meaning.', 'queryra-ai-search'); ?>
            </p>
            <?php if ($count !== ''): ?>
                <p><?php echo esc_html($count); ?></p>
            <?php endif; ?>
            <p>
                <a href="<?php echo esc_url($settings); ?>" class="button button-primary"><?php esc_html_e('Open the setting', 'queryra-ai-search'); ?></a>
                <a href="<?php echo esc_url($dismiss); ?>" style="margin-left: 10px;"><?php esc_html_e('No thanks', 'queryra-ai-search'); ?></a>
            </p>
        </div>
        <?php
    }

    /**
     * Put the suggestion away for good.
     *
     * Permanent on purpose: it is a suggestion about a feature, asked once. A
     * thirty-day snooze on something this quiet is just the same sentence
     * arriving twelve times a year.
     */
    public function maybe_dismiss_notice() {
        if (empty($_GET['queryra_dismiss_ucp'])) {
            return;
        }

        check_admin_referer('queryra_dismiss_ucp');

        if (!current_user_can('manage_options')) {
            return;
        }

        update_option(self::NOTICE_OFF_OPTION, time(), false);

        wp_safe_redirect(remove_query_arg(array('queryra_dismiss_ucp', '_wpnonce')));
        exit;
    }

    /**
     * Where "No thanks" comes back to.
     *
     * @return string
     */
    private function return_url() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen && $screen->id === 'dashboard') {
            return admin_url('index.php');
        }

        return admin_url('admin.php?page=queryra-search&tab=woocommerce');
    }

    /**
     * Which of the four things the owner is told, on WooCommerce's own screen.
     *
     * Pure, so the order of precedence is a thing a test can hold still.
     *
     * The order is not the order the states were written in. A store with no
     * API key is told that first, even when AI shopping is off, because
     * turning switches on changes nothing until Queryra can answer at all —
     * sending that owner to flip two switches would waste their time and end
     * in a shop that still returns WooCommerce's own matches.
     *
     * @param bool $wc_on         WooCommerce AI shopping is on.
     * @param bool $queryra_live  Queryra has a key and AI search is on.
     * @param bool $queryra_on    The owner switched our results on for assistants.
     * @return string connect|wc_off|queryra_off|on
     */
    public static function box_state($wc_on, $queryra_live, $queryra_on) {
        if (!$queryra_live) {
            return 'connect';
        }
        if (!$wc_on) {
            return 'wc_off';
        }

        return $queryra_on ? 'on' : 'queryra_off';
    }

    /**
     * A small Queryra box on WooCommerce → Settings → AI tools.
     *
     * On `woocommerce_sections_ai-tools`, which WooCommerce leaves empty
     * (AgenticCommerceSettingsPage::output_sections() has no body), so the box
     * sits under the tab bar and above the screen's own content, where it is
     * read without scrolling. It is deliberately NOT a field and NOT an admin
     * notice: that section is a React root fed one JSON blob, and a notice
     * would follow the owner to screens this has nothing to do with.
     *
     * Overview and AI shopping only. The health screen is for a store that has
     * all of this working already.
     *
     * Rendered even when WooCommerce AI shopping is off, which is the whole
     * point: an owner who is setting this up for the first time is looking at
     * exactly this screen, and until now Queryra was invisible here.
     *
     * @return void
     */
    public function render_woocommerce_box() {
        global $current_section;

        $section = (string) $current_section;
        if ('' !== $section && 'shopping' !== $section) {
            return;
        }
        if (!current_user_can('manage_options')) {
            return;
        }

        $live = class_exists('Queryra_Search_Integration')
            && Queryra_Search_Integration::ai_search_is_live();

        $state    = self::box_state(self::available(), $live, self::is_enabled());
        $settings = admin_url('admin.php?page=queryra-search&tab=woocommerce');
        $queryra  = admin_url('admin.php?page=queryra-search');

        switch ($state) {
            case 'connect':
                $text   = __('Queryra can answer AI assistants once AI search is connected and on.', 'queryra-ai-search');
                $label  = __('Open Queryra', 'queryra-ai-search');
                $url    = $queryra;
                $button = false;
                break;

            case 'wc_off':
                $text   = __('Queryra works with AI shopping. On its own, WooCommerce matches product titles and SKUs. Turn on AI shopping here, then AI shopping results in Queryra, and assistants can find products by meaning.', 'queryra-ai-search');
                $label  = __('Open Queryra setting', 'queryra-ai-search');
                $url    = $settings;
                $button = true;
                break;

            case 'queryra_off':
                $text   = __('AI shopping is on, but assistants still get matches on product titles and SKUs only. Turn on Queryra results so they can find products by meaning.', 'queryra-ai-search');
                $label  = __('Turn on in Queryra', 'queryra-ai-search');
                $url    = $settings;
                $button = true;
                break;

            default:
                $text   = __('Queryra results are on for AI assistants. These searches count toward your plan.', 'queryra-ai-search');
                $label  = __('Settings', 'queryra-ai-search');
                $url    = $settings;
                $button = false;
                break;
        }
        ?>
        <?php // 632px centred is WooCommerce's own card column on this screen, measured in 11.4.1. ?>
        <div style="background: #fff; border: 1px solid #dcdcde; border-left: 4px solid <?php echo 'on' === $state ? '#00a32a' : '#2271b1'; ?>; border-radius: 2px; padding: 12px 16px; margin: 16px auto 0; max-width: 632px; box-sizing: border-box;">
            <p style="margin: 0 0 8px; font-size: 13px; line-height: 1.6;">
                <?php echo esc_html($text); ?>
            </p>
            <p style="margin: 0;">
                <a href="<?php echo esc_url($url); ?>"<?php echo $button ? ' class="button button-secondary"' : ''; ?>><?php echo esc_html($label); ?></a>
            </p>
        </div>
        <?php
    }

}
