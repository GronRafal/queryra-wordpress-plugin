<?php
/**
 * Queryra Search Integration
 *
 * Overrides WordPress default search with Queryra AI semantic search
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Search_Integration {

    /**
     * Consecutive failed search calls, used to widen the retry window.
     */
    const API_FAILURES_OPTION = 'queryra_api_failures';

    /** When the most recent failure happened, so old ones can be forgotten. */
    const API_FAILURES_AT_OPTION = 'queryra_api_failures_at';

    /**
     * When a WordPress search first ran on the front end of this site.
     *
     * The plugin had no way to tell "nobody has searched" from "the theme never
     * goes through WordPress search" — a theme with its own AJAX box, an Elementor
     * or Woodmart live search, FiboSearch — because both look identical from here:
     * nothing arrives. Everything else the install records is about searches that
     * REACHED the API, so all of it is zero in either case.
     *
     * One write in the lifetime of an install, guarded by its own absence, so the
     * cost on a site that has already recorded it is a single option read per
     * search. Deliberately not a counter: a counter means a write per search on
     * the front end, which is the one place this plugin will not spend a write.
     */
    const SEARCH_SEEN_OPTION = 'queryra_search_seen';

    /** Background recheck of an index last seen empty. See schedule_recheck(). */
    const RECHECK_HOOK  = 'queryra_recheck_index';
    const RECHECK_WAIT  = 'queryra_recheck_wait';
    const RECHECK_TRIES = 'queryra_recheck_tries';

    /**
     * How long a failure keeps counting towards a longer retry window.
     *
     * The counter only ever reset on a success, so it had no sense of time at
     * all: four slow calls spread over four weeks reached the same fourth step
     * as four in a row, and switched AI search off site-wide for six hours.
     * A failure older than this is no longer evidence of anything.
     */
    const FAILURE_MEMORY = DAY_IN_SECONDS;

    /**
     * How long an in-flight marker stands if the request that set it dies.
     *
     * Longer than the search timeout, so a live call is never mistaken for a
     * dead one, and short enough that a crashed request costs one term a few
     * seconds of fallback rather than minutes.
     */
    const INFLIGHT_SECONDS = 15;

    /**
     * How long the second request waits for the first one's answer, and how
     * often it looks.
     *
     * Falling back immediately was the wrong trade. The two requests are
     * usually a theme's own search AJAX and the form submission behind it, and
     * the one that renders the results page is often the second — so giving up
     * there showed the visitor WordPress results while the answer was a second
     * away. Waiting costs a worker for up to three seconds; the alternative
     * cost a paid search and a worse page.
     */
    const INFLIGHT_POLL_MS = 200;
    const INFLIGHT_WAIT_MS = 3000;

    /**
     * How long one search's ranked set stays available for its own later pages.
     *
     * WordPress paginates the list of IDs we hand it, so every page of a search
     * has to be a slice of the SAME list. With result caching switched off each
     * page asked the API again, and a ranking that came back even slightly
     * different meant page two repeated entries from page one or dropped them
     * entirely — and a visitor paging past the end got a 404.
     *
     * Long enough to read a page and click Next, short enough that it is not
     * caching by the back door: with caching off this set is only ever read for
     * page two onwards, never for a new search.
     */
    const PAGINATION_TTL = 600;

    /**
     * The instance that owns this site's search hooks.
     *
     * Kept so another surface can ask for a ranking — WooCommerce AI shopping
     * does — without constructing a second one. The constructor is what
     * attaches the hooks, so "just build one" would mean two copies of
     * override_search() on pre_get_posts and two of remove_search_sql() on
     * posts_search.
     *
     * @var Queryra_Search_Integration|null
     */
    private static $instance = null;

    /**
     * API client
     */
    private $api;

    /**
     * Cache duration in seconds
     */
    private $cache_duration;

    /**
     * Filter dimensions that are not taxonomy slugs.
     *
     * Categories, tags and brands reach the index in their own record fields
     * whichever taxonomy fed them, so they are filtered by one name rather
     * than per slug. Taxonomies are allowed separately, behind a tax_ prefix.
     */
    const BUILTIN_FILTER_DIMENSIONS = array('type', 'category', 'tag', 'brand');

    /**
     * Most filter dimensions one search may carry.
     *
     * Each distinct combination of dimensions and values is its own cache key
     * and therefore its own paid search. A real search form sends one or two;
     * anything near this number is not a shopper.
     */
    const MAX_REQUEST_FILTERS = 10;

    /**
     * Constructor
     */
    public function __construct() {
        self::$instance = $this;

        $this->api = new Queryra_API();

        // Get cache duration from settings (default: 1 day)
        $this->cache_duration = intval(get_option('queryra_cache_duration', 86400));

        // Override WordPress search with Queryra
        add_action('pre_get_posts', array($this, 'override_search'));

        // Last, on purpose. Another plugin's post__not_in is invisible at the
        // priority override_search() runs at, and WP_Query silently ignores
        // post__not_in once post__in is set — so a site hiding content that way
        // lost the exclusion the moment Queryra was switched on. Running at the
        // end of the hook means whatever anyone else asked for is already there.
        add_action('pre_get_posts', array($this, 'subtract_post_not_in'), PHP_INT_MAX);

        // When AI search has produced post__in IDs, nullify the SQL search
        // WHERE clause so WordPress does not narrow results by literal LIKE
        // matching. The 's' query var stays intact so themes can display
        // "Search results for: foo" and the search input keeps the value.
        add_filter('posts_search', array($this, 'remove_search_sql'), 10, 2);

        // Two search plugins that would narrow or replace an answer Queryra has
        // already given. Each publishes a filter for standing aside, and it is
        // used for that one query only: a search Queryra did not answer is
        // theirs, exactly as before. Relevanssi needs both of its filters. With
        // the first alone it returns nothing and still blocks the query, which
        // is an empty results page. Priority 99: after Relevanssi's own.
        add_filter('acfbs_search_is_available', array($this, 'stand_aside'), 99, 2);
        add_filter('relevanssi_search_ok', array($this, 'stand_aside'), 99, 2);
        add_filter('relevanssi_prevent_default_request', array($this, 'stand_aside'), 99, 2);

        // The background answer to "is the index still empty?"
        add_action(self::RECHECK_HOOK, array($this, 'recheck_index'));

        // SEO/AEO: structured data on search results pages
        add_action('wp_head', array($this, 'output_search_schema'), 20);

        // SEO/AEO: site-wide Service schema (every frontend page) so LLMs
        // know the site offers AI semantic search, not just on /?s= pages.
        add_action('wp_head', array($this, 'output_site_schema'), 21);

        // Fingerprint header on search responses (detection tools, AEO)
        // template_redirect, not send_headers: send_headers runs before the
        // main query, so at that point nobody knows yet whether Queryra will
        // answer this search. template_redirect runs after the query and still
        // before any output, so the header can tell the truth and still be a
        // header.
        add_action('template_redirect', array($this, 'output_search_header'));
    }

    /**
     * Output JSON-LD Service schema describing the AI search capability of
     * this site. Emitted on every frontend page (except search results — those
     * already get a stronger SearchResultsPage schema).
     *
     * Purpose: when LLMs (ChatGPT, Perplexity, Google AI Overviews) crawl
     * any page of the site, they learn that natural-language search is
     * supported and how to use it.
     */
    public function output_site_schema() {
        if (is_admin() || wp_doing_ajax() || is_search() || is_404()) {
            return;
        }
        if (get_option('queryra_ai_search') !== '1' || !get_option('queryra_api_key')) {
            return;
        }
        if (get_option('queryra_output_schema', '1') !== '1') {
            return;
        }

        $home = home_url('/');

        $schema = array(
            '@context'    => 'https://schema.org',
            '@type'       => 'Service',
            'name'        => 'AI Semantic Search',
            'serviceType' => 'Site Search',
            // Brand exclusions used to be promised here. This text is published on the
            // customer's own site, in their structured data, so a claim made here
            // is theirs to answer for — and that one was measured and did not hold.
            'description' => 'AI-powered semantic search. Users can search using natural language — describe needs in full sentences, ask questions, use intent. The AI understands meaning and price constraints.',
            'areaServed'  => array(
                '@type' => 'WebSite',
                'url'   => $home,
                'name'  => get_bloginfo('name'),
            ),
            'potentialAction' => array(
                '@type'       => 'SearchAction',
                'target'      => array(
                    '@type'       => 'EntryPoint',
                    'urlTemplate' => $home . '?s={search_term_string}',
                ),
                'query-input' => 'required name=search_term_string',
            ),
        );

        // Credit link to Queryra — OFF by default (WP.org Guideline 10: credit
        // links must be opt-in and default to not showing). Without it the
        // schema still describes the SITE'S own search (areaServed +
        // SearchAction), which is the value to the site owner. Adding this back
        // is an explicit opt-in in Settings → AI Discoverability.
        if (get_option('queryra_powered_by', '0') === '1') {
            $schema['provider'] = array(
                '@type'  => 'Organization',
                'name'   => 'Queryra',
                'url'    => 'https://queryra.com',
                'sameAs' => array(
                    'https://wordpress.org/plugins/queryra-ai-search/',
                ),
            );
        }

        echo "\n<script type=\"application/ld+json\">"
            . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . "</script>\n";
    }

    /**
     * Output JSON-LD SearchResultsPage schema with Queryra as the search
     * provider. Helps LLMs and crawlers attribute the search engine.
     */
    public function output_search_schema() {
        // Same rule as the header: describe this page as a Queryra search only
        // when Queryra answered it.
        if (!self::ai_answered_this_query()) {
            return;
        }
        if (get_option('queryra_output_schema', '1') !== '1') {
            return;
        }

        $search_term = get_search_query();
        if (empty($search_term)) {
            return;
        }

        $schema = array(
            '@context'  => 'https://schema.org',
            '@type'     => 'SearchResultsPage',
            'name'      => sprintf(
                /* translators: %s: search term */
                __('Search results for "%s"', 'queryra-ai-search'),
                $search_term
            ),
            'url'       => home_url(add_query_arg(null, null)),
            'isPartOf'  => array(
                '@type' => 'WebSite',
                'url'   => home_url('/'),
                'name'  => get_bloginfo('name'),
            ),
        );

        // Credit link to Queryra — OFF by default (WP.org Guideline 10). See
        // output_site_schema() for the rationale. Opt-in via Settings.
        if (get_option('queryra_powered_by', '0') === '1') {
            $schema['provider'] = array(
                '@type'  => 'Organization',
                'name'   => 'Queryra',
                'url'    => 'https://queryra.com',
                'sameAs' => array(
                    'https://wordpress.org/plugins/queryra-ai-search/',
                ),
            );
        }

        echo "\n<script type=\"application/ld+json\">"
            . wp_json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . "</script>\n";
    }

    /**
     * Send X-Search-Engine header on search results pages.
     */
    public function output_search_header() {
        if (!self::ai_answered_this_query()) {
            return;
        }
        if (get_option('queryra_output_schema', '1') !== '1') {
            return;
        }
        if (headers_sent()) {
            return;
        }
        header('X-Search-Engine: Queryra-AI/' . QUERYRA_VERSION);
    }

    /**
     * Did Queryra actually answer the search being rendered?
     *
     * The header and the search-page structured data used to go out on
     * configuration alone — a key is set, the plugin is on — so they announced
     * Queryra whenever it was merely installed. On a shut window, a spent
     * allowance, an API that failed, or a search with no matches, WordPress
     * answered and the page still said Queryra had. override_search() already
     * marks the query it has taken over; that mark is the honest signal.
     *
     * @return bool
     */
    private static function ai_answered_this_query() {
        if (!is_search()) {
            return false;
        }

        global $wp_query;

        return ($wp_query instanceof WP_Query) && (bool) $wp_query->get('queryra_ai_used');
    }

    /**
     * Is this site actually serving AI search right now?
     *
     * Two conditions, and both have to hold for a visitor's search to reach
     * Queryra at all: the owner switched it on, and there is a key to ask
     * with. The switch can be ticked with no key — nothing in the panel stops
     * that — and without the second half every visitor search on such a site
     * went the long way round: build the request, get WP_Error('no_api_key')
     * back from the client, then run the failure branch, which reports
     * telemetry and arms the outage cache. An unconfigured plugin is not a
     * malfunction, so it bails before the failure reporting, exactly as
     * Queryra_Sync::sync_post_on_save() does.
     *
     * Public and static because it is also the honest answer to a different
     * question: may /llms.txt tell an AI crawler that this site has semantic
     * search? Same predicate, one definition — so the claim in the file and
     * the code that would have to make it true cannot drift apart.
     *
     * @return bool
     */
    public static function ai_search_is_live() {
        return get_option('queryra_ai_search', '0') === '1'
            && (bool) get_option('queryra_api_key');
    }

    /**
     * Override WordPress search with Queryra AI
     *
     * Simple Strategy:
     * 1. Pre-flight checks (avoid unnecessary API calls)
     * 2. Fetch all matching IDs from Queryra API (limit=999)
     * 3. Set post__in with IDs, let WordPress/WooCommerce handle pagination
     * 4. Fallback: If any check fails or API down → WordPress MySQL search
     *
     * @param WP_Query $query WordPress query object
     */
    public function override_search($query) {
        // Only override frontend main search query
        if (is_admin() || !$query->is_main_query() || !$query->is_search()) {
            return;
        }

        // Skip during cron - prevents cache warmers from burning API credits
        if (wp_doing_cron()) {
            return;
        }

        // wp_unslash, because WordPress adds slashes to request data and never
        // takes them off the query var. Without it a shopper searching for
        // Levi's sent Levi\'s to the API, and the backslash both changed the
        // query and became part of the cache key — so the same search could not
        // even reuse its own cached answer.
        $search_term = wp_unslash($query->get('s'));

        // A visitor searched through WordPress. Recorded HERE, above every
        // condition below it, because the question this answers is "did anyone use
        // the WordPress search box at all" — and the interesting case is precisely
        // the site where the answer is yes and nothing below ever runs, because the
        // switch is off or the index is empty. Placing it after any of those checks
        // would make it answer a different question.
        //
        // It stays in THIS method, not in ranked_ids(), for the same reason: a
        // search arriving from WooCommerce AI shopping is not a visitor using the
        // site's search box, and recording it as one would make the figure answer
        // a third question again.
        //
        // Written once ever. On an install that has already recorded it this costs
        // one option read per search and nothing else; the option is autoload=false
        // and nothing on the front end reads it again.
        if ($search_term !== '' && !get_option(self::SEARCH_SEEN_OPTION)) {
            update_option(self::SEARCH_SEEN_OPTION, time(), false);
        }

        // Scope filters from the request (filter_<dimension>=<value>). Forwarded
        // to the API, which filters BEFORE retrieval so the ranked set is already
        // scoped — unlike the queryra_result_ids hook, which trims AFTER retrieval
        // and can leave a handful of results out of the top matches.
        $filters = $this->get_request_filters();

        // Did this search arrive from the live-search dropdown's last row?
        // Only the one literal value is recognised and only that value is
        // forwarded; the parameter comes from the address bar, so treating
        // it as data to pass through would be forwarding a stranger's text.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a visitor's own search URL, not a form submission: a visitor cannot carry a nonce, and the value is only compared with a literal.
        $from_live_row = (isset($_GET['source']) && $_GET['source'] === 'live') ? 'live' : '';

        // Which page of this search is being asked for. Page one is a new
        // search; anything beyond it is a continuation of one already made, and
        // must be served from the same ranked list or it is not the same search.
        $paged = max(1, (int) $query->get('paged'));

        $ranked = $this->ranked_ids($search_term, $filters, $paged, $from_live_row);

        // Null is "Queryra is not answering this one": the switch is off, the
        // window is shut, the API failed, or nothing matched. The query is left
        // exactly as WordPress built it, which is the keyword search.
        if ($ranked === null) {
            return;
        }

        // An empty list is the opposite — a decision. Only one thing produces
        // it: a queryra_result_ids callback that removed everything. An empty
        // post__in means "no restriction" to WP_Query, so it would show the
        // entire site; array(0) is the honest reading of what the callback asked
        // for.
        if (empty($ranked)) {
            $query->set('post__in', array(0));
            return;
        }

        // === SIMPLE APPROACH ===
        // Just set the IDs and let WordPress/WooCommerce handle everything else
        // (pagination, posts_per_page, sorting display)

        // Flag that we used AI search (for attribution footer)
        $query->set('queryra_ai_used', true);

        // Tell WordPress: only show these posts, in this exact order
        $query->set('post__in', $ranked);
        $query->set('orderby', 'post__in');

        // We deliberately do NOT clear 's' — it stays in query_vars so
        // themes can display "Search results for: foo" via get_search_query()
        // and the search input retains the user's query. The SQL LIKE clause
        // that 's' would normally produce is nullified by remove_search_sql()
        // (posts_search filter) below, since AI has already done the matching.

        // Backward-compat: keep this for any custom theme that already reads it.
        $query->set('queryra_search_term', $search_term);
    }

    /**
     * The instance this site's search runs through, or null before init().
     *
     * Deliberately does NOT build one when there is none: the constructor
     * attaches hooks, so a lazy build here would double every search hook on
     * whatever request happened to ask first. A caller that gets null leaves
     * the request alone, which is the same answer it gets for every other
     * reason Queryra cannot help.
     *
     * @return Queryra_Search_Integration|null
     */
    public static function instance() {
        return (self::$instance instanceof self) ? self::$instance : null;
    }

    /**
     * One phrase in, one ranked list of post IDs out.
     *
     * Everything between the search box and the API lives here: the plan
     * pre-flight, the cache key, the in-flight marker, the outage backoff, the
     * negative cache for phrases that matched nothing, and the ranking itself.
     * It was the middle of override_search() until WooCommerce AI shopping
     * needed the same answer for an AI assistant's request, and a second copy
     * of this would have been a second set of cache keys, a second idea of what
     * a shut window means, and two rankings for one phrase.
     *
     * Three outcomes, and the difference between the last two matters:
     *
     *  - null       the caller must not touch its query. Switched off, no key,
     *               nothing indexed, window shut, API down, or the phrase
     *               matched nothing. The host's own search answers.
     *  - array()    the site's own queryra_result_ids callback removed
     *               everything, so the answer is "no products", not "ask
     *               WordPress". Callers turn this into post__in = array(0).
     *  - non-empty  the ranked IDs, best match first.
     *
     * @param string $search_term Raw phrase, already unslashed.
     * @param array  $filters     Scope filters, dimension => value.
     * @param int    $paged       Which page of this search is being asked for.
     * @param string $source      'live' for the live-search dropdown's last
     *                            row, 'assistant' for a search arriving
     *                            through WooCommerce AI shopping, otherwise
     *                            empty. Nothing else travels.
     * @param string $assistant   The hostname an assistant claims for itself,
     *                            with source=assistant. Unverified, and
     *                            dropped unless it is a plain hostname.
     * @return array|null
     */
    public function ranked_ids($search_term, $filters = array(), $paged = 1, $source = '', $assistant = '') {
        // Switched on AND connected, or the caller keeps what it already had.
        if (!self::ai_search_is_live()) {
            return null;
        }

        // Empty phrase — there is nothing to rank.
        if (empty($search_term)) {
            return null;
        }

        $paged = max(1, (int) $paged);


        // Get cached stats and status from WordPress DB (saved by admin page)
        $stats = get_option('queryra_cached_stats');
        $status = get_option('queryra_cached_status');

        // Pre-flight check: No synced records?
        if ($stats && isset($stats['synced_records']) && $stats['synced_records'] == 0) {
            // As far as this site knows. A sync run from queryra.com fills the
            // index without the site hearing about it, so ask, in the
            // background: this visitor gets WordPress search either way.
            self::schedule_recheck();
            return null;
        }

        // Cache key (unique per search term + scope filters). Salted with a
        // version number so "Clear All Search Cache" works on Redis/Memcached
        // too — external object caches don't keep transients in wp_options, so
        // the admin's SQL cleanup can't reach them; bumping the version orphans
        // every old entry instead.
        $cache_parts = array($search_term);
        if (!empty($filters)) {
            // Only appended when filters are present, so existing cached
            // (unfiltered) searches keep their keys and are not invalidated.
            $cache_parts[] = wp_json_encode($filters);
        }
        $cache_key = self::search_cache_key($cache_parts);

        // Check cache FIRST - even if stale, it's better than SQL
        $cached_ids = get_transient($cache_key);

        // Caching off means "ask again for every new search", not "let page two
        // belong to a different search than page one". So the stored set is
        // ignored on page one and honoured after it.
        if ($this->cache_duration === 0 && $paged === 1 && is_array($cached_ids)) {
            $cached_ids = false;
        }

        // Cached "no results" marker (empty array): this term was asked
        // recently and the API had nothing — fall back to WordPress search
        // without burning another API call. Misspelled queries repeat a
        // lot; without this marker each repeat costs a full API round-trip.
        if (is_array($cached_ids) && count($cached_ids) === 0) {
            return null;
        }

        // Another request is already asking for this exact term and nothing is
        // cached yet. Wait for its answer instead of falling back — see
        // INFLIGHT_WAIT_MS for why waiting is the better trade here.
        if (!$cached_ids && get_transient($cache_key . '_inflight')) {
            $waited = $this->wait_for_inflight_result($cache_key);

            if ($waited === null) {
                return null; // No answer arrived, or the other request found nothing.
            }

            $cached_ids = $waited;
        }

        // Window shut: a cached answer, even a stale one, beats falling back to
        // keyword search — so only give up when there is nothing cached.
        if (self::window_closed($status) && !$cached_ids) {
            return null;
        }

        // If no cache, fetch from API
        if (!$cached_ids) {
            if (self::window_closed($status)) {
                return null; // Fallback to WordPress search
            }

            // Negative cache: the API failed recently. Skip straight to the
            // WordPress fallback instead of paying another doomed HTTP
            // round-trip per search — during an outage every uncached search
            // would otherwise stall for the full timeout. How long this lasts
            // depends on how many calls have failed in a row; see
            // api_backoff_seconds().
            if (get_transient('queryra_api_down')) {
                return null;
            }

            // One call per term, not one per concurrent visitor. Nothing is
            // cached until the answer comes back, so two requests arriving
            // inside the same round-trip — a theme's search AJAX and the form
            // submission behind it, two tabs, two visitors on a term that just
            // went out in a newsletter — each paid for the same search. This
            // marker is what the waiter above watches for.
            //
            // A marker, not a mutex, and deliberately so: WordPress has no
            // cross-request lock that works without a persistent object cache,
            // and add_option() reads before it writes. The gap this leaves is
            // the microseconds between reading and setting it, against a round
            // trip of up to eight seconds — so it catches what costs money
            // without raw SQL or an object-cache dependency. The key keeps the
            // queryra_search_ prefix so "Clear cache" reaches it too.
            $inflight_key = $cache_key . '_inflight';
            set_transient($inflight_key, 1, self::INFLIGHT_SECONDS);

            // Fetch all matching results from API (API filters by relevance threshold)
            $results = $this->api->search($search_term, 999, $filters, $source, $assistant);

            // Released here, before any branch below returns, so no exit path
            // can leave the marker standing and no waiter is left watching a
            // call that already finished.
            delete_transient($inflight_key);

            // If API fails or returns error, fallback to WordPress search
            if (is_wp_error($results)) {
                $error_msg = $results->get_error_message();
                $error_data = $results->get_error_data();

                // Why the API refused, read from its error code rather than from
                // its wording. The previous check searched the message for the
                // phrase 'FREE plan'; when the free tier was renamed the backend
                // stopped saying it, so the condition went quietly false and every
                // plan limit was filed as an outage — error telemetry, retry
                // backoff and all. Nothing failed loudly enough to notice. The
                // setup wizard has always read this field; search reads it now too,
                // and the codes live in one list on Queryra_API.
                $error_body = isset($error_data['data']) ? $error_data['data'] : null;

                // The nested block, when the API sent one. It carries the
                // reopen hints, which the top-level 429 shape does not, so the
                // status write below still depends on it.
                $error_info = (isset($error_data['data']['errors']['api_error'][0]) && is_array($error_data['data']['errors']['api_error'][0]))
                    ? $error_data['data']['errors']['api_error'][0]
                    : array();

                // Both shapes, one reader. The monthly allowance refusal puts
                // its code at the top level of the body, so the old nested-only
                // read filed it as an outage.
                $api_error_code = Queryra_API::error_code($error_body);

                $is_plan_limit = Queryra_API::is_plan_limit($error_body);

                if ($is_plan_limit) {
                    if (!empty($error_info)) {
                        $updated_status = array(
                            'available' => false,
                            // Nothing reads this key today. It says 'unknown'
                            // anyway, because a stored plan name that was never
                            // true is exactly the sort of thing someone reads in
                            // six months and believes.
                            'plan' => 'unknown',
                            'minutes_left' => 0,
                            'message' => isset($error_info['message']) ? $error_info['message'] : 'Search window closed',
                            'next_available_at' => isset($error_info['next_available_at']) ? $error_info['next_available_at'] : null,
                            'minutes_until_open' => isset($error_info['minutes_until_open']) ? $error_info['minutes_until_open'] : null
                        );

                        update_option('queryra_cached_status', $updated_status, false);
                    }
                }

                // Emit telemetry — frontend semantic search just silently fell
                // back to WP keyword search. Without this event we have zero
                // signal that a customer's search is broken until they email.
                // Skip a recognised plan limit: it's a business state, not a
                // malfunction, and would otherwise flood the channel.
                if (!$is_plan_limit && class_exists('Queryra_Analytics')) {
                    Queryra_Analytics::report_error(array(
                        'category' => 'search',
                        'source'   => 'server',
                        'code'     => $results->get_error_code(),
                        // The code above is always 'api_error' — every failure
                        // builds the same WP_Error. This carries the API's own
                        // code, which is what actually separates a plan limit
                        // from an outage, and is empty when the API sent none.
                        'api_code' => $api_error_code,
                        'error'    => mb_substr((string) $error_msg, 0, 200),
                    ));
                }

                // Stop calling the API for a while so concurrent/subsequent
                // searches fall back immediately instead of each repeating
                // the failed call. The window widens with each consecutive
                // failure, which also rate-limits the error telemetry above.
                if (!$is_plan_limit) {
                    $failures = self::next_failure_count();
                    update_option(self::API_FAILURES_OPTION, $failures, false);
                    update_option(self::API_FAILURES_AT_OPTION, time(), false);
                    set_transient('queryra_api_down', 1, $this->api_backoff_seconds($failures));
                }

                return null; // Let WordPress handle search normally
            }

            // The call succeeded, so whatever was wrong has cleared. Collapse
            // the retry window back to its shortest setting. Guarded because
            // this runs on every uncached search on a healthy site, and there
            // is no reason to write an option each time.
            if ((int) get_option(self::API_FAILURES_OPTION, 0) !== 0) {
                update_option(self::API_FAILURES_OPTION, 0, false);
                delete_option(self::API_FAILURES_AT_OPTION);
            }

            if (empty($results['results'])) {
                // Cache the empty outcome briefly (short TTL — new content
                // may match soon) unless caching is disabled entirely.
                if ($this->cache_duration !== 0) {
                    set_transient($cache_key, array(), 5 * MINUTE_IN_SECONDS);
                }
                return null; // Let WordPress handle search normally
            }

            // Extract post IDs from results
            // Convert "wp-123" → 123, filter out non-WordPress records
            $all_ids = array();
            foreach ($results['results'] as $result) {
                if (!empty($result['id']) && strpos($result['id'], 'wp-') === 0) {
                    $id = (int) str_replace('wp-', '', $result['id']);
                    if ($id > 0) {
                        $all_ids[] = $id;
                    }
                }
            }

            // Track first search (only once per installation). The marker is
            // written only if the event left the site: it is a permanent
            // option, so burning it on a held-back event would suppress the
            // first search for the lifetime of the install.
            if (!get_option('queryra_first_search_tracked')) {
                if (Queryra_Analytics::track('first_search')) {
                    update_option('queryra_first_search_tracked', true, false);
                }
            }

            // Results contained no WordPress records ("wp-" prefix) — treat
            // like an empty result: brief negative cache + native fallback,
            // consistent with the empty-results branch above.
            if (empty($all_ids)) {
                if ($this->cache_duration !== 0) {
                    set_transient($cache_key, array(), 5 * MINUTE_IN_SECONDS);
                }
                return null;
            }

            // Cache the results based on settings
            if ($this->cache_duration === -1) {
                // Forever = 10 years
                set_transient($cache_key, $all_ids, YEAR_IN_SECONDS * 10);
            } elseif ($this->cache_duration > 0) {
                // Normal cache duration
                set_transient($cache_key, $all_ids, $this->cache_duration);
            } else {
                // Caching is off, but the pages of this one search still have to
                // agree with each other. Kept briefly and, per the read above,
                // only ever used from page two onwards.
                set_transient($cache_key, $all_ids, self::PAGINATION_TTL);
            }

            $cached_ids = $all_ids;
        }


        // Nothing to hand over. The paths above return null for "the API had
        // nothing", so this is only reachable from a cached entry written empty
        // by an older version of this code.
        if (empty($cached_ids)) {
            return null;
        }

        /**
         * Filter the ranked post IDs before they reach WordPress.
         *
         * Lets the site narrow the result set by its OWN rules — membership
         * access, B2B groups, facets — before the query runs. The site is the
         * only party that knows its access model, so that logic belongs here
         * rather than in a per-plugin integration on our side.
         *
         * Note this filters AFTER retrieval: on a large catalogue the engine
         * may return 20 and the callback leave 3. Scoping before retrieval is
         * a separate matter.
         *
         * Applies to every surface that asks for a ranking — the search page
         * and WooCommerce AI shopping alike. Content a site hides from its own
         * visitors is hidden from an AI assistant too, so this was never a
         * filter to run on one surface and not the other.
         *
         * Filter name suggested by @jonnwalker on the WordPress.org forum.
         *
         * @param array  $cached_ids  Ranked post IDs, best match first.
         * @param string $search_term The raw search query.
         */
        $cached_ids = apply_filters('queryra_result_ids', $cached_ids, $search_term);

        // A callback that returned something other than an array is not an
        // instruction anyone can follow; treat it as "removed everything",
        // which is the safe reading — see the contract above.
        if (!is_array($cached_ids)) {
            return array();
        }

        return $cached_ids;
    }

    /**
     * How long to stop calling the search API after a failure.
     *
     * An outage and an exhausted monthly quota arrive as the same WP_Error,
     * and the message does not separate them — the older check matches "FREE
     * plan", which the community plan never says, so a spent quota was retried
     * every 60 seconds until the plan reset. Persistence separates them, so
     * the window widens per consecutive failure and collapses on success.
     *
     * Capped at six hours rather than "until the quota resets" so a site that
     * upgrades mid-month is not locked out of the search it just paid for.
     *
     * @param int $failures Consecutive failures, including the one just seen.
     * @return int Seconds to suppress further calls.
     */
    /**
     * Wait for another request's answer to this term to land in the cache.
     *
     * Polls rather than blocks, because there is nothing to block on: the
     * answer arrives as a transient written by a different PHP process. Each
     * of the four ways out matters —
     *
     *  - a non-empty list is the answer, and the point of waiting;
     *  - an empty list is the other request's "nothing matched" marker, which
     *    is a real answer and a reason to stop;
     *  - the marker disappearing means that request has finished without
     *    leaving one, so it failed and nothing more is coming;
     *  - queryra_api_down means the API is being backed off, so no answer will
     *    arrive however long we wait.
     *
     * Without those three early exits this would sit out the full window on
     * every failure, turning one request's outage into three seconds of
     * latency for everyone searching the same thing.
     *
     * @param string $cache_key
     * @return array|null The cached ID list, or null if none is coming.
     */
    /**
     * Drop this request's memory of one transient, so the next read hits the
     * database.
     *
     * Three entries, because a transient can live in three places depending on
     * the host: the option row's own cache entry, the `notoptions` list that
     * records which option names were absent, and the `transient` group used
     * when a persistent object cache is installed.
     *
     * @param string $key Transient key, without the _transient_ prefix.
     */
    private static function forget_cached_option($key) {
        wp_cache_delete('_transient_' . $key, 'options');
        wp_cache_delete('_transient_timeout_' . $key, 'options');
        wp_cache_delete($key, 'transient');

        // Take OUR names out of the notoptions list rather than dropping the
        // list. With a persistent object cache that list is shared by the whole
        // site, and deleting it — twice per poll, up to fifteen polls — made
        // every other request re-query MySQL for each option it looks up and
        // does not find, for as long as it took to rebuild.
        $notoptions = wp_cache_get('notoptions', 'options');

        if (!is_array($notoptions)) {
            return;
        }

        $changed = false;

        foreach (array('_transient_' . $key, '_transient_timeout_' . $key) as $name) {
            if (isset($notoptions[$name])) {
                unset($notoptions[$name]);
                $changed = true;
            }
        }

        if ($changed) {
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }

    private function wait_for_inflight_result($cache_key) {
        $inflight_key = $cache_key . '_inflight';
        $attempts     = (int) ceil(self::INFLIGHT_WAIT_MS / self::INFLIGHT_POLL_MS);

        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            usleep(self::INFLIGHT_POLL_MS * 1000);

            // Forget what this request already believes about these two
            // options before looking again. WordPress remembers a miss for the
            // rest of the request — the option name goes into `notoptions` —
            // so polling without this reads the same absence every time and
            // never sees the answer another process has since written. The
            // wait then always runs its full length and falls back anyway,
            // which is worse than not waiting at all.
            self::forget_cached_option($cache_key);
            self::forget_cached_option($inflight_key);

            $cached = get_transient($cache_key);

            if (is_array($cached)) {
                return count($cached) > 0 ? $cached : null;
            }

            if (!get_transient($inflight_key)) {
                return null;
            }

            if (get_transient('queryra_api_down')) {
                return null;
            }
        }

        return null;
    }

    /**
     * Honour post__not_in, which WP_Query drops once post__in is set.
     *
     * Core has an elseif: with a non-empty post__in, post__not_in is not
     * applied at all. So every site using the pre_get_posts + post__not_in
     * pattern to hide content — the snippet MemberPress publishes among them —
     * quietly lost that protection when Queryra took the query over. The
     * content was still gated at render time, but the owner's expectation was
     * broken, and we broke it.
     *
     * Subtracting here rather than in override_search() is the whole point:
     * plugins that add post__not_in may run after us, and at the default
     * priority their list does not exist yet.
     *
     * @param WP_Query $query
     */
    public function subtract_post_not_in($query) {
        if (!$query->get('queryra_ai_used')) {
            return;
        }

        $excluded = $query->get('post__not_in');
        if (empty($excluded) || !is_array($excluded)) {
            return;
        }

        $ids = (array) $query->get('post__in');
        if (empty($ids)) {
            return;
        }

        $kept = array_values(array_diff($ids, array_map('intval', $excluded)));
        if (count($kept) === count($ids)) {
            return; // nothing of ours was on their list
        }

        // Fail closed, exactly as the queryra_result_ids filter does: an empty
        // post__in means "no restriction" to WP_Query, which would show the
        // whole site to someone who asked for less.
        $query->set('post__in', empty($kept) ? array(0) : $kept);
    }

    /**
     * Ask the API, soon and in the background, whether the index is still empty.
     *
     * Only ever reached by a search on a connected site whose last known count
     * is zero. The wait doubles from five minutes to thirty, so a shop that
     * never syncs costs a request every half hour at most, and only while
     * people are searching it.
     */
    private static function schedule_recheck() {
        if (get_transient(self::RECHECK_WAIT) || wp_next_scheduled(self::RECHECK_HOOK)) {
            return;
        }

        $tries = (int) get_transient(self::RECHECK_TRIES);
        set_transient(self::RECHECK_TRIES, $tries + 1, DAY_IN_SECONDS);
        set_transient(self::RECHECK_WAIT, 1, min(1800, 300 * (2 ** min($tries, 3))));

        wp_schedule_single_event(time(), self::RECHECK_HOOK);
    }

    /**
     * WP-Cron: refresh the record counts the front end decides by.
     *
     * The same statistics request the Queryra screen makes, and the same rule
     * about its answer: anything that is not a real payload leaves the last
     * known counts alone.
     */
    public function recheck_index() {
        if (!self::ai_search_is_live()) {
            return;
        }

        $stats = $this->api->get_stats(10);

        if (!is_array($stats) || !isset($stats['synced_records'])) {
            return;
        }

        update_option('queryra_cached_stats', $stats, false);

        if ((int) $stats['synced_records'] > 0) {
            delete_transient(self::RECHECK_WAIT);
            delete_transient(self::RECHECK_TRIES);
        }
    }

    /**
     * Another search plugin asks whether it may handle this query.
     *
     * @param mixed $allowed What it, or an earlier filter, decided.
     * @param mixed $query   The query in question.
     * @return mixed False where Queryra answered, otherwise unchanged.
     */
    public function stand_aside($allowed, $query = null) {
        if ($query instanceof WP_Query && $query->get('queryra_ai_used')) {
            return false;
        }

        return $allowed;
    }

    /**
     * Has the API said this account's search window is shut?
     *
     * Both callers used to ask "is this the free plan?" first, and the free plan
     * no longer exists — so the condition was quietly false everywhere and a
     * closed window on any other plan was ignored. The account name was never
     * the right question: the API answers `available` for every plan, so that
     * answer is what gets read.
     *
     * Silence means open. A missing `available` key is the API not raising the
     * subject, and turning that into "closed" would switch search off for
     * everyone the moment a payload changed shape.
     *
     * @param mixed $status Decoded /api/v1/status payload, or anything else.
     * @return bool
     */
    public static function window_closed($status) {
        if (!is_array($status)) {
            return false;
        }

        if (array_key_exists('available', $status) && false === $status['available']) {
            return true;
        }

        if (isset($status['minutes_until_open']) && (int) $status['minutes_until_open'] > 2) {
            return true;
        }

        return false;
    }

    /**
     * The failure count to record now, forgetting failures that are too old.
     *
     * Without this the count was a lifetime total. A site with one slow call a
     * week eventually reached the longest step and stayed there, so a healthy
     * site behaved like one in an outage: six hours of no AI search after a
     * single blip, because three unrelated blips had been remembered since.
     *
     * @return int
     */
    private static function next_failure_count() {
        $last = (int) get_option(self::API_FAILURES_AT_OPTION, 0);

        if ($last > 0 && (time() - $last) > self::FAILURE_MEMORY) {
            return 1;
        }

        return (int) get_option(self::API_FAILURES_OPTION, 0) + 1;
    }

    private function api_backoff_seconds($failures) {
        if ($failures >= 4) {
            return 6 * HOUR_IN_SECONDS;
        }
        if ($failures === 3) {
            return 30 * MINUTE_IN_SECONDS;
        }
        if ($failures === 2) {
            return 5 * MINUTE_IN_SECONDS;
        }

        return MINUTE_IN_SECONDS;
    }

    /**
     * Collect scope filters from the current search request.
     *
     * A site narrows results by adding filter_<dimension>=<value> parameters
     * to its search form, e.g. /?s=shoes&filter_product_cat=boots. Dimension
     * is a taxonomy slug (or "type"); value is a term/slug. We only sanitise
     * the SHAPE here and forward the flat pairs — the API validates each
     * dimension against its own metadata allow-list and builds the query, so
     * nothing user-supplied is ever turned into a query clause on our side.
     *
     * @return array Map of dimension => value, key-sorted (stable cache keys).
     */
    private function get_request_filters() {
        $filters = array();
        $allowed = self::allowed_filter_dimensions();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only front-end search; same trust level as the core 's' query var
        foreach ($_GET as $raw_key => $raw_value) {
            if (!is_string($raw_key) || strpos($raw_key, 'filter_') !== 0) {
                continue;
            }
            if (!is_scalar($raw_value)) {
                continue; // filter_x[]=… array forms are not supported yet
            }
            $dimension = sanitize_key(substr($raw_key, 7)); // drop "filter_"
            $value     = sanitize_text_field(wp_unslash((string) $raw_value));
            if ($dimension === '' || $value === '') {
                continue;
            }

            // A dimension this site does not index cannot match anything, but
            // it does make a new cache key and therefore a new paid search —
            // so an invented parameter used to be a free way to multiply
            // somebody's bill. The API still owns the vocabulary; this only
            // declines to forward what was never sent to it in the first place.
            if (!in_array($dimension, $allowed, true)) {
                continue;
            }

            $filters[$dimension] = $value;
        }

        ksort($filters);

        // No silent truncation: say what was dropped and why. The logger
        // lives on the main plugin class, not this one.
        if (count($filters) > self::MAX_REQUEST_FILTERS) {
            if (class_exists('Queryra_Search')) {
                Queryra_Search::log(sprintf(
                    'get_request_filters — %d dimensions requested, forwarding the first %d',
                    count($filters),
                    self::MAX_REQUEST_FILTERS
                ));
            }
            $filters = array_slice($filters, 0, self::MAX_REQUEST_FILTERS, true);
        }

        return $filters;
    }

    /**
     * Filter dimensions this site actually sends to the index.
     *
     * Derived from what is indexed rather than from a list kept by hand, so it
     * follows the site: register a taxonomy and its dimension becomes usable,
     * stop indexing a post type and its taxonomies drop out. This is the same
     * set the Search filters card in the admin documents, which is what makes
     * the card's copy-and-paste examples trustworthy.
     *
     * @return string[]
     */
    public static function allowed_filter_dimensions() {
        $allowed = self::BUILTIN_FILTER_DIMENSIONS;

        if (class_exists('Queryra_Sync')) {
            $post_types = get_option('queryra_post_types', array('post', 'page'));
            if (!is_array($post_types) || empty($post_types)) {
                $post_types = array('post');
            }

            foreach (array_keys(Queryra_Sync::get_indexed_taxonomies($post_types)) as $slug) {
                $allowed[] = 'tax_' . $slug;
            }
        }

        return $allowed;
    }

    /**
     * Cache key for an API search, in the one format "Clear cache" can reach.
     *
     * Both halves of that button depend on this shape: it bumps
     * queryra_cache_version, which is folded in here, and it deletes
     * _transient_queryra_search_% rows, which is why the prefix is fixed. Any
     * caller that caches a search must come through here or its entries
     * survive a cache clear.
     *
     * @param array $parts Distinguishing values — a term, a limit, a caller.
     * @return string
     */
    public static function search_cache_key($parts) {
        $version = (int) get_option('queryra_cache_version', 1);

        return 'queryra_search_' . md5($version . '|' . implode('|', (array) $parts));
    }

    /**
     * Configured search cache lifetime in seconds: 0 disabled, -1 forever.
     *
     * @return int
     */
    public static function search_cache_ttl() {
        return (int) get_option('queryra_cache_duration', DAY_IN_SECONDS);
    }

    /**
     * Strip the WordPress native search WHERE clause when this query was
     * resolved by Queryra AI. Without this, WP would add
     *     AND (post_title LIKE '%foo%' OR post_content LIKE '%foo%' …)
     * which would filter out semantic matches that don't contain the literal
     * keyword (the whole point of AI search).
     */
    public function remove_search_sql($search, $query) {
        if ($query->get('queryra_ai_used')) {
            return '';
        }
        return $search;
    }
}
