<?php
/**
 * Queryra Sync
 *
 * Handles post synchronization with Queryra
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Sync {

    /**
     * Taxonomies never sent in the `taxonomies` payload.
     *
     * The first group already travels in dedicated record fields
     * (categories / tags / brand); the second is WordPress plumbing rather
     * than content. Kept here as one source of truth so the settings screen
     * can list exactly what ends up filterable.
     */
    /** Deletes per cleanup run, and seconds between runs. Rate is the point. */
    const CLEANUP_BATCH = 20;
    const CLEANUP_INTERVAL = 60;

    /** Upper bound on one cleanup pass, and on how many times it may retry. */
    const CLEANUP_MAX = 5000;
    const CLEANUP_MAX_PASSES = 30;

    /** Versions below this one sent records without honouring is_indexable(). */
    const CLEANUP_FROM_BELOW = '1.5.6';

    /**
     * WooCommerce pages that exist to do a job, not to be read.
     *
     * The shop page is deliberately not here: it is the product archive, and a
     * store may well have written an introduction on it worth finding.
     */
    const WOO_UTILITY_PAGES = array('cart', 'checkout', 'myaccount', 'terms');

    /**
     * Shortest gap between two clearings of the search cache.
     *
     * Dropping the whole cache on every saved product was the wrong trade for
     * a shop that edits its catalogue all day: every edit sent every term back
     * to the API. The index on Queryra's side takes its own time to reflect a
     * change anyway, so clearing more often than this bought precision that
     * did not exist and spent the plan's searches for it.
     *
     * The manual "Clear cache" button does not come through here and is never
     * throttled.
     */
    const CACHE_INVALIDATION_WINDOW = 600;

    const SKIPPED_TAXONOMIES = array(
        // Already reported via dedicated fields
        'category', 'post_tag',
        'product_cat', 'product_tag',
        'product_brand', 'yith_product_brand', 'pwb-brand',
        // WordPress system / non-content
        'post_format', 'nav_menu', 'link_category',
    );

    /**
     * API client
     */
    private $api;

    /**
     * Taxonomies whose terms reach the search index for the given post types —
     * that is, exactly the dimensions a site can filter searches on.
     *
     * Same rules as collect_custom_taxonomies(), minus the per-post term
     * lookup, so the settings screen can list what is filterable without
     * inspecting individual posts.
     *
     * Note: a site using the `queryra_indexable_taxonomies` filter to alter
     * the set per post may end up with something different from this list —
     * that hook is post-specific and cannot be evaluated here.
     *
     * @param array $post_types Post type slugs (e.g. the enabled ones).
     * @return array Map of taxonomy slug => taxonomy object, key-sorted.
     */
    public static function get_indexed_taxonomies($post_types) {
        $found = array();

        foreach ((array) $post_types as $post_type) {
            if (!is_string($post_type) || !post_type_exists($post_type)) {
                continue;
            }
            foreach (get_object_taxonomies($post_type, 'objects') as $tax_name => $tax_object) {
                if (empty($tax_object->public)) {
                    continue;
                }
                if (in_array($tax_name, self::SKIPPED_TAXONOMIES, true)) {
                    continue;
                }
                $found[$tax_name] = $tax_object;
            }
        }

        ksort($found);
        return $found;
    }

    /**
     * Constructor
     */
    public function __construct() {
        $this->api = new Queryra_API();

        // Auto-sync on post save/update
        if (get_option('queryra_auto_sync', '1') === '1') {
            add_action('save_post', array($this, 'sync_post_on_save'), 10, 3);
            add_action('before_delete_post', array($this, 'delete_post_on_delete'));

            // Remove records when a post leaves `publish` (trash, draft,
            // private, pending). before_delete_post only covers permanent
            // deletion — without this hook a trashed product stays in the
            // remote index (consuming the plan's record quota and surfacing
            // in API results) until the trash is emptied, which on
            // keep-in-trash sites is never.
            add_action('transition_post_status', array($this, 'sync_post_status_transition'), 10, 3);

            // Sync when post becomes sticky/unsticky (margin changes!)
            add_action('post_stuck', array($this, 'sync_post_sticky_change'));
            add_action('post_unstuck', array($this, 'sync_post_sticky_change'));
        }

        // Outside the auto-sync guard on purpose: cron fires regardless of
        // that setting, and this is a one-off repair, not part of auto-sync.
        add_action('queryra_index_cleanup', array($this, 'run_index_cleanup'));

        // AJAX handlers for manual sync
        add_action('wp_ajax_queryra_test_connection', array($this, 'ajax_test_connection'));

        // Batched sync AJAX handlers
        add_action('wp_ajax_queryra_get_sync_info', array($this, 'ajax_get_sync_info'));
        add_action('wp_ajax_queryra_sync_batch', array($this, 'ajax_sync_batch'));

        // Client-side error reporter — JS posts here when the AJAX request to
        // queryra_sync_batch itself fails (timeout, 500, 502, 504, payload
        // limit, etc.). We forward to analytics so we can diagnose without
        // asking the customer for debug logs.
        add_action('wp_ajax_queryra_report_client_error', array($this, 'ajax_report_client_error'));
    }

    /**
     * Sync post on save
     *
     * @param int $post_id Post ID
     * @param WP_Post $post Post object
     * @param bool $update Whether this is an update
     */
    public function sync_post_on_save($post_id, $post, $update) {
        // No API key = plugin not connected yet. Bail before doing any
        // record-building work, and before the failure reporting below —
        // otherwise every save on a keyless install logs an "API key is
        // required" issue and fires telemetry for a non-problem.
        if (!get_option('queryra_api_key')) {
            return;
        }

        // Skip autosaves
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Skip revisions
        if (wp_is_post_revision($post_id)) {
            return;
        }

        // Check if post type should be synced
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        if (!in_array($post->post_type, $post_types)) {
            return;
        }

        // Only sync published posts
        if ($post->post_status !== 'publish') {
            return;
        }

        // A published post can BECOME ineligible: a password goes on a page,
        // or a product is taken out of search results. Returning here would
        // leave the record already in the index untouched, so the exclusion
        // would only ever apply to new content. Treat it like leaving
        // `publish` and take back what is there.
        if (!self::is_indexable($post)) {
            $this->delete_remote_record($post, 'excluded');
            return;
        }

        // Sync this post
        $result = $this->sync_posts(array($post_id));

        // Emit telemetry + local issue log on failure — this path is
        // otherwise completely silent: the editor saves a product, the
        // index never gets it, and nobody knows until search results
        // look stale. No admin notice here (yet) — just visibility.
        if (empty($result['success'])) {
            $this->report_auto_sync_failure('auto_save', $post, $result['message']);
        }
    }

    /**
     * Sync post when sticky status changes
     * WordPress triggers this when post becomes sticky/unsticky
     *
     * @param int $post_id Post ID
     */
    public function sync_post_sticky_change($post_id) {
        // Not connected yet — see sync_post_on_save().
        if (!get_option('queryra_api_key')) {
            return;
        }

        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        // Check if post type should be synced
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        if (!in_array($post->post_type, $post_types)) {
            return;
        }

        // Only sync published posts
        if ($post->post_status !== 'publish') {
            return;
        }

        // Sync this post with updated margin
        $result = $this->sync_posts(array($post_id));

        if (empty($result['success'])) {
            $this->report_auto_sync_failure('sticky_change', $post, $result['message']);
        }
    }

    /**
     * Delete post from Queryra
     *
     * @param int $post_id Post ID
     */
    public function delete_post_on_delete($post_id) {
        // Not connected yet — see sync_post_on_save().
        if (!get_option('queryra_api_key')) {
            return;
        }

        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        // Check if post type should be synced
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        if (!in_array($post->post_type, $post_types)) {
            return;
        }

        $this->delete_remote_record($post, 'auto_delete');
    }

    /**
     * Remove a record from Queryra when its post leaves `publish`
     * (trashed, reverted to draft, made private, unpublished).
     *
     * Counterpart to sync_post_on_save(): that hook only pushes published
     * posts, so a publish→trash/draft transition would otherwise leave a
     * stale record in the remote index. Re-publishing later re-syncs the
     * post via save_post, so deleting here loses nothing.
     *
     * @param string  $new_status New post status
     * @param string  $old_status Old post status
     * @param WP_Post $post       Post object
     */
    public function sync_post_status_transition($new_status, $old_status, $post) {
        // Only act when a post stops being publicly visible.
        if ($old_status !== 'publish' || $new_status === 'publish') {
            return;
        }

        // Not connected yet — see sync_post_on_save().
        if (!get_option('queryra_api_key')) {
            return;
        }

        $post_types = get_option('queryra_post_types', array('post', 'page'));
        if (!in_array($post->post_type, $post_types)) {
            return;
        }

        $this->delete_remote_record($post, 'unpublish');
    }

    /**
     * Delete a post's record from the remote index, with shared error
     * handling for both deletion paths (permanent delete / unpublish).
     *
     * @param WP_Post $post    Post whose record should be removed
     * @param string  $context auto_delete|unpublish (for error reporting)
     */
    private function delete_remote_record($post, $context) {
        $record_id = 'wp-' . $post->ID;
        $response = $this->api->delete_record($record_id);

        // Removed from the index, so cached results must stop naming it.
        //
        // The 'excluded' context is the privacy one: a published post has just
        // been given a password or taken out of search results, and a cached
        // result still naming it would keep it findable. That cannot wait for
        // the throttle. Other contexts are housekeeping and can.
        if (!is_wp_error($response)) {
            self::invalidate_search_cache($context === 'excluded');
            return;
        }

        // Skip 404s — WordPress/WooCommerce routinely deletes transient
        // posts that were never synced (cart/session leftovers, drafts,
        // auto-generated orders), so "record not found" is expected
        // noise, not a malfunction. Reporting it would flood the channel
        // and the user's issue log with non-problems.
        $error_data = $response->get_error_data();
        if (is_array($error_data) && isset($error_data['status']) && (int) $error_data['status'] === 404) {
            return;
        }

        // Real failure (timeout, 5xx, auth) — the record stays in the
        // index as a ghost result. Same silent-path problem as save.
        $this->report_auto_sync_failure($context, $post, $response->get_error_message());
    }

    /**
     * Report a failed automatic sync (save / sticky change / delete).
     *
     * Shared by the hook-driven sync paths, which previously discarded
     * all errors. Event name `error_reported` matches the batch-import
     * and search handlers — meta.category ("sync") and meta.context
     * narrow the surface. Bounded metadata, no PII, no post content.
     *
     * @param string  $context auto_save|sticky_change|auto_delete
     * @param WP_Post $post    The post being synced/deleted
     * @param string  $message Error message from the API layer
     */
    private function report_auto_sync_failure($context, $post, $message) {
        if (!class_exists('Queryra_Analytics')) {
            return;
        }

        Queryra_Analytics::report_error(array(
            'category'  => 'sync',
            'source'    => 'server',
            'context'   => $context,
            'post_type' => $post->post_type,
            'error'     => mb_substr((string) $message, 0, 200),
        ));
    }

    /**
     * Sync posts to Queryra
     *
     * @param array $post_ids Array of post IDs to sync
     * @return array Result with success status and message
     */
    public function sync_posts($post_ids) {
        // No API key = plugin not connected yet. Same guard, same reason, as
        // sync_post_on_save(): refuse before building any record, so a caller
        // cannot turn an unconfigured plugin into an "API key is required"
        // failure that gets reported as a malfunction.
        if (!get_option('queryra_api_key')) {
            return array(
                'success' => false,
                'message' => 'API key is required'
            );
        }

        if (empty($post_ids)) {
            return array(
                'success' => false,
                'message' => 'No posts to send'
            );
        }

        // Prefetch all postmeta for this batch in a single query. Without this,
        // each call to get_post_meta() during build_record() (post content,
        // builder data, product fields, brand taxonomy meta) would issue its
        // own SQL query — at 50K records that means hundreds of thousands of
        // queries and a brutal bulk-import slowdown.
        update_meta_cache('post', $post_ids);

        $records = array();

        foreach ($post_ids as $post_id) {
            $post = get_post($post_id);

            if (!$post || $post->post_status !== 'publish' || !self::is_indexable($post)) {
                continue;
            }

            // Build record
            $record = $this->build_record($post);
            if ($record) {
                $records[] = $record;
            }
        }

        if (empty($records)) {
            return array(
                'success' => false,
                'message' => 'No valid posts to send'
            );
        }

        // Send to API
        $response = $this->api->sync_records($records);

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'message' => $response->get_error_message()
            );
        }

        // What the index holds just changed, so the cached answers about it
        // are now claims rather than facts.
        self::invalidate_search_cache();

        return array(
            'success' => true,
            'message' => sprintf('Successfully sent %d posts to Queryra', count($records)),
            'data' => $response
        );
    }

    /**
     * Drop every cached search result.
     *
     * A cached entry is the list of post IDs that answered one term, and
     * nothing records which terms a given post answered — so there is no
     * narrower unit to invalidate than all of them. Bumping the version salt
     * is exactly what the admin's "Clear cache" button does, and it is the
     * only method that works when transients live in an external object cache
     * instead of wp_options, where the cleanup SQL cannot reach them.
     *
     * The cost is real and deliberate: the next search for each term is paid
     * for again. The alternative is an index that has the content while the
     * cache denies it, for the whole configured duration — which on "Forever"
     * is ten years, so a newly published product would never be findable.
     *
     * Throttled to CACHE_INVALIDATION_WINDOW, so a batch import clears once
     * rather than once per batch, and a shop editing products all day keeps a
     * usable cache. A change inside the window therefore reaches search when
     * the window closes rather than immediately — acceptable, because the
     * index itself updates with a delay of its own.
     *
     * $immediate skips that wait, and only privacy does: content put behind a
     * password, taken out of search results, or taken back by the one-off
     * cleanup. The throttle trades freshness for cost, and that is a fair
     * trade for a changed price and not a fair trade for a page the owner has
     * just made non-public — a cached result naming it would keep it in search
     * for up to ten more minutes.
     *
     * No autoload argument, matching the admin's own call, so this option
     * keeps the autoload setting it was created with. It is read on every
     * search.
     *
     * @param bool $immediate Clear now, whatever the throttle says.
     */
    private static function invalidate_search_cache($immediate = false) {
        if (!$immediate) {
            $last = (int) get_option('queryra_cache_invalidated_at', 0);

            if ($last > 0 && (time() - $last) < self::CACHE_INVALIDATION_WINDOW) {
                return;
            }
        }

        $version = (int) get_option('queryra_cache_version', 1);
        update_option('queryra_cache_version', $version + 1);

        // Stamped even when immediate: the cache really was just cleared, so
        // the next ordinary change has no reason to clear it again at once.
        update_option('queryra_cache_invalidated_at', time(), false);
    }

    /**
     * Build record from post
     *
     * @param WP_Post $post Post object
     * @return array Record data
     */
    /**
     * Is this post allowed in the search index?
     *
     * Two exclusions the readme already promises and the code did not honour.
     *
     * A password-protected post keeps post_status 'publish', so every gate in
     * this class waved it through — title, full content and, for a product,
     * price and SKU all went to the index. The readme's privacy section states
     * the opposite in as many words, which is what makes this one not a
     * preference.
     *
     * The product side is narrower than it looks, and deliberately so: only
     * exclude-from-search is read. A product set to "Shop only" carries that
     * term and has no business in search results; one set to "Search results
     * only" carries exclude-from-catalog instead and must stay. Reading both
     * terms would drop exactly the products the owner wanted findable.
     *
     * @param WP_Post $post
     * @return bool
     */
    public static function is_indexable($post) {
        if (!$post instanceof WP_Post) {
            return false;
        }

        if ($post->post_password !== '') {
            return false;
        }

        if (taxonomy_exists('product_visibility')
            && has_term('exclude-from-search', 'product_visibility', $post)
        ) {
            return false;
        }

        // WooCommerce's own working pages are machinery, not content. They were
        // indexed like anything else and then won searches they have no business
        // winning: on a live store "what number can I call you guys on" came back
        // with Account and Login, and "how much does the party music cost" with
        // Checkout. The honest answer to both was nothing at all.
        if ($post->post_type === 'page' && function_exists('wc_get_page_id')) {
            foreach (self::WOO_UTILITY_PAGES as $slug) {
                $page_id = (int) wc_get_page_id($slug);
                if ($page_id > 0 && $page_id === (int) $post->ID) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The same rule as is_indexable(), expressed as WP_Query arguments.
     *
     * Kept next to its predicate so the two cannot drift. sync_posts() is the
     * chokepoint that guarantees nothing excluded is ever sent; these
     * arguments keep the counting and batching queries honest, because
     * without them the importer reports a total it will never reach and
     * spends batch slots on posts that sync_posts() then drops.
     *
     * @return array
     */
    /**
     * How many published posts of these types the import would actually send.
     *
     * Same rule as is_indexable(), via the same arguments, so a screen that
     * promises a number and the import that fulfils it cannot disagree. The
     * setup wizard used to count with wp_count_posts()->publish, which knows
     * nothing about passwords, hidden products or WooCommerce's own pages: on
     * a fresh store it promised 11 records and imported 8, because Cart,
     * Checkout and My account are counted by WordPress and refused by us.
     *
     * posts_per_page is 1 on purpose — only found_posts is read, so there is
     * no reason to hydrate rows.
     *
     * @param string|array $post_types One or more post types.
     * @return int
     */
    public static function count_indexable($post_types) {
        $post_types = array_filter((array) $post_types);
        if (empty($post_types)) {
            return 0;
        }

        $query = new WP_Query(array_merge(array(
            'post_type'              => $post_types,
            'post_status'            => 'publish',
            'posts_per_page'         => 1,
            'fields'                 => 'ids',
            'ignore_sticky_posts'    => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ), self::indexable_query_args()));

        return (int) $query->found_posts;
    }

    private static function indexable_query_args() {
        $args = array('has_password' => false);

        // WooCommerce's working pages, by ID. is_indexable() already refuses
        // them at the chokepoint, so none would be sent — but a counting query
        // that includes them reports a total the import will never reach, and a
        // batch query spends slots on rows that are then dropped.
        $utility_ids = array();
        if (function_exists('wc_get_page_id')) {
            foreach (self::WOO_UTILITY_PAGES as $slug) {
                $page_id = (int) wc_get_page_id($slug);
                if ($page_id > 0) {
                    $utility_ids[] = $page_id;
                }
            }
        }
        // post__not_in and tax_query are both on the VIP list of slow queries, and
        // both are used here on purpose. This query runs on an admin-initiated
        // import, never on a visitor request, and the exclusion list is the shop's
        // own WooCommerce utility pages — a handful of ids. Rewriting it the VIP
        // way means fetching everything and filtering in PHP, which on a large
        // catalogue is slower and uses more memory than letting MySQL do it. The
        // alternative that actually matters — not excluding hidden products at
        // all — is the bug this clause exists to prevent.
        if (!empty($utility_ids)) {
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- a handful of ids, admin import only; see above.
            $args['post__not_in'] = $utility_ids;
        }

        if (taxonomy_exists('product_visibility')) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- admin import only; leaves out the products the shop hides from search.
            $args['tax_query'] = array(
                array(
                    'taxonomy' => 'product_visibility',
                    'field'    => 'slug',
                    'terms'    => array('exclude-from-search'),
                    'operator' => 'NOT IN',
                ),
            );
        }

        return $args;
    }

    /**
     * One-off removal of records that should never have been in the index.
     *
     * is_indexable() only governs what goes out from here on. Anything already
     * sent stays until something takes it back, and on a site that never
     * re-imports, that is forever — so this runs once after the upgrade, in
     * the background, and only where a key is stored. An install that never
     * connected never sent anything.
     *
     * Plain single-shot cron events rather than a queue, deliberately: there
     * is exactly one pass to make and it must not grow into standing
     * infrastructure.
     *
     * Rate is the point, not throughput. The backend has no bulk delete, and
     * a client that fired ~70 sequential deletes in a few seconds is already
     * on record against this API as real load. Twenty per run, a minute
     * apart, stays far away from that and still finishes a normal site in one
     * or two passes, because the set is small by nature.
     */
    /**
     * Should the one-off cleanup run on this install?
     *
     * Only on a genuine upgrade from a version that did the sending. A stored
     * version of '0' means this install has no recorded history: a fresh
     * activation, or a clone whose options arrived in pieces — the WP 7.0
     * Connectors screen writes the key straight to wp_options via $wpdb, so a
     * key can exist before this plugin has ever recorded a version. In those
     * cases the index was never filled from here and every delete would come
     * back 404, which is exactly the traffic pattern already on record against
     * this API as real load. No history is therefore read as nothing to take
     * back, not as "unknown, try anyway".
     *
     * Separate from maybe_upgrade() so the rule can be tested without booting
     * WordPress; the caller still owns the wp_next_scheduled() check, which is
     * scheduler state rather than a decision.
     *
     * @param string $stored_version Value of queryra_plugin_version ('0' if unset)
     * @param bool   $has_key        Whether an API key is stored
     * @param bool   $already_done   Whether the cleanup has already finished
     * @return bool
     */
    public static function should_schedule_index_cleanup($stored_version, $has_key, $already_done) {
        if ($stored_version === '0' || $stored_version === '' || $stored_version === null) {
            return false;
        }

        if (!$has_key || $already_done) {
            return false;
        }

        return version_compare($stored_version, self::CLEANUP_FROM_BELOW, '<');
    }

    public function run_index_cleanup() {
        if (get_option('queryra_index_cleanup_done')) {
            return;
        }

        // Nothing ever went out from here, so there is nothing to take back.
        if (!get_option('queryra_api_key')) {
            $this->finish_index_cleanup();
            return;
        }

        $queue = get_option('queryra_index_cleanup_queue', null);

        if (!is_array($queue)) {
            $queue = $this->collect_non_indexable_ids();
            update_option('queryra_index_cleanup_queue', $queue, false);
        }

        if (empty($queue)) {
            $this->finish_index_cleanup();
            return;
        }

        $batch   = array_splice($queue, 0, self::CLEANUP_BATCH);
        $removed = (int) get_option('queryra_index_cleanup_removed', 0);
        $failed  = array();

        foreach ($batch as $post_id) {
            $response = $this->api->delete_record('wp-' . (int) $post_id);

            if (!is_wp_error($response)) {
                $removed++;
                continue;
            }

            // A 404 is the desired end state, not a failure: the record is not
            // there. It is not counted as removed either — the number shown to
            // the owner is the number of records actually taken out.
            $data = $response->get_error_data();
            if (is_array($data) && isset($data['status']) && (int) $data['status'] === 404) {
                continue;
            }

            $failed[] = $post_id;
        }

        $passes = (int) get_option('queryra_index_cleanup_passes', 0) + 1;
        update_option('queryra_index_cleanup_passes', $passes, false);
        update_option('queryra_index_cleanup_removed', $removed, false);

        // Retry real failures, but only while the run is still young. An API
        // that is down stays down, and this must not become a job that keeps
        // rescheduling itself.
        if (!empty($failed) && $passes < self::CLEANUP_MAX_PASSES) {
            $queue = array_merge($queue, $failed);
        } elseif (!empty($failed)) {
            update_option(
                'queryra_index_cleanup_failed',
                (int) get_option('queryra_index_cleanup_failed', 0) + count($failed),
                false
            );
        }

        if (empty($queue) || $passes >= self::CLEANUP_MAX_PASSES) {
            $this->finish_index_cleanup();
            return;
        }

        update_option('queryra_index_cleanup_queue', $queue, false);
        wp_schedule_single_event(time() + self::CLEANUP_INTERVAL, 'queryra_index_cleanup');
    }

    /**
     * The exact set the importer used to send and now does not: published, in
     * an enabled post type, and excluded by the new rule.
     *
     * A named set, not a range sweep — the previous generation of this bug was
     * a plugin walking an ID range and getting 404 for every call. Two queries
     * because the condition is a union: WP_Query ANDs has_password with
     * tax_query, so "password OR hidden" cannot be one query.
     *
     * @return int[]
     */
    private function collect_non_indexable_ids() {
        $post_types = get_option('queryra_post_types', array('post', 'page'));

        $common = array(
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => self::CLEANUP_MAX + 1,
            'fields'         => 'ids',
            'orderby'        => 'ID',
            'order'          => 'ASC',
            'no_found_rows'  => true,
        );

        $ids = get_posts(array_merge($common, array('has_password' => true)));

        // The same deliberate tax_query as above: this runs during
        // cleanup after an import, and the whole point is to find the products
        // the shop hides from search so they can be removed from the index.
        if (taxonomy_exists('product_visibility')) {
            $hidden = get_posts(array_merge($common, array(
                // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- background cleanup only; finds the products the shop hides from search.
                'tax_query' => array(
                    array(
                        'taxonomy' => 'product_visibility',
                        'field'    => 'slug',
                        'terms'    => array('exclude-from-search'),
                        'operator' => 'IN',
                    ),
                ),
            )));
            $ids = array_merge($ids, $hidden);
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        // No silent truncation: if a site has more than one pass worth, say so
        // rather than report a clean finish over a partial job.
        if (count($ids) > self::CLEANUP_MAX) {
            update_option('queryra_index_cleanup_capped', count($ids) - self::CLEANUP_MAX, false);
            $ids = array_slice($ids, 0, self::CLEANUP_MAX);
        }

        return $ids;
    }

    /**
     * Close the run and drop its working state, keeping only the result.
     */
    private function finish_index_cleanup() {
        // The one-off pass took records out of the index — content behind a
        // password, and products excluded from search — so cached results from
        // before it may still name them. Immediate for the same reason: this
        // is the privacy repair itself, and it must not sit behind a throttle
        // meant for price edits.
        if ((int) get_option('queryra_index_cleanup_removed', 0) > 0) {
            self::invalidate_search_cache(true);
        }

        update_option('queryra_index_cleanup_done', 1, false);
        delete_option('queryra_index_cleanup_queue');
        delete_option('queryra_index_cleanup_passes');
    }

    /**
     * Turn stored markup into the plain text that should be indexed.
     *
     * wp_strip_all_tags() did two things wrong here. It removes a tag without
     * leaving anything in its place, so "<p>One</p><p>Two</p>" reached the index
     * as "OneTwo" — one token nobody will ever search for, standing in for two
     * they might. And it leaves shortcodes alone, so a page built with a builder
     * sent "[vc_row][vc_column_text]" into the embedding as if it were prose.
     *
     * strip_shortcodes() is not the answer to the second: for an enclosing
     * shortcode it removes the enclosed text as well, which on a page builder is
     * the content itself. So only the markers go, and only for shortcodes this
     * site has actually registered — a bracketed word in ordinary prose is left
     * where it is.
     *
     * @param string $html Raw post content, excerpt or product description.
     * @return string
     */
    public static function flatten_content($html) {
        if (!is_string($html) || $html === '') {
            return '';
        }

        // Script and style blocks go with their contents, as before.
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\1>@si', ' ', $html);

        // Shortcode markers out, their text kept.
        $tags = (isset($GLOBALS['shortcode_tags']) && is_array($GLOBALS['shortcode_tags']))
            ? array_keys($GLOBALS['shortcode_tags'])
            : array();

        if (!empty($tags)) {
            $names = array();
            foreach ($tags as $tag) {
                $names[] = preg_quote((string) $tag, '/');
            }
            $text = preg_replace('/\[\/?(?:' . implode('|', $names) . ')\b[^\]]*\]/i', ' ', $text);
        }

        // A space where each tag was, so a block boundary stays a word boundary.
        $text = preg_replace('/<[^>]*>/', ' ', $text);

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Collapse what is now whitespace, including the non-breaking spaces
        // entity decoding has just produced.
        $text = preg_replace('/[\s\x{00A0}]+/u', ' ', $text);

        return trim((string) $text);
    }

    private function build_record($post) {
        // Markup, shortcodes and entities out; word boundaries kept.
        $content = self::flatten_content($post->post_content);

        // Get categories and tags as arrays
        $categories_arr = wp_get_post_categories($post->ID, array('fields' => 'names'));
        $tags_arr = wp_get_post_tags($post->ID, array('fields' => 'names'));

        // Description: manual excerpt (if any) + full content + attributes (for semantic search).
        // We deliberately do NOT use the auto-generated excerpt (wp_trim_words of $content),
        // because that would duplicate the first 30 words of content — biasing the embedding
        // and wasting payload bytes. A manual excerpt is included only if it is not already
        // present inside $content (avoids double-counting when the author copy-pasted).
        $description_parts = array();

        if (has_excerpt($post->ID)) {
            $excerpt = self::flatten_content(get_the_excerpt($post->ID));
            if (!empty($excerpt) && ($content === '' || stripos($content, $excerpt) === false)) {
                $description_parts[] = $excerpt;
            }
        }

        if (!empty($content)) {
            $description_parts[] = $content;
        }

        // Page builder content stored outside post_content (Elementor, Breakdance,
        // Oxygen, Beaver Builder) plus any developer-supplied custom content via the
        // queryra_indexable_meta_content filter.
        $builder_content = Queryra_Postmeta::get_content_for($post->ID);
        if (!empty($builder_content) && ($content === '' || stripos($content, $builder_content) === false)) {
            $description_parts[] = $builder_content;
        }

        // WooCommerce Product Enhancement
        $price = 0.0;
        $stock = 0;
        $sku = '';
        $brand = '';
        if ($post->post_type === 'product' && class_exists('WooCommerce')) {
            $product = wc_get_product($post->ID);

            if ($product) {
                $price = (float) $product->get_price();
                $stock = (int) $product->get_stock_quantity();
                $sku = $product->get_sku() ?: '';

                // Short Description — include only if not already substring of $content
                // (overlap between long and short description is common in WooCommerce).
                $short_desc = $product->get_short_description();
                if (!empty($short_desc)) {
                    $short_desc_clean = self::flatten_content($short_desc);
                    if (!empty($short_desc_clean) && ($content === '' || stripos($content, $short_desc_clean) === false)) {
                        $description_parts[] = $short_desc_clean;
                    }
                }

                // Product Categories (taxonomy: product_cat) - override post categories
                $product_cats = get_the_terms($post->ID, 'product_cat');
                if ($product_cats && !is_wp_error($product_cats)) {
                    $categories_arr = wp_list_pluck($product_cats, 'name');
                }

                // Product Tags (taxonomy: product_tag) - override post tags
                $product_tags = get_the_terms($post->ID, 'product_tag');
                if ($product_tags && !is_wp_error($product_tags)) {
                    $tags_arr = wp_list_pluck($product_tags, 'name');
                }

                // Product Attributes (Color, Size, Material, etc.) - keep in description
                $attributes = $product->get_attributes();
                if (!empty($attributes)) {
                    foreach ($attributes as $attribute) {
                        if (is_a($attribute, 'WC_Product_Attribute')) {
                            $name = wc_attribute_label($attribute->get_name());
                            $values = $product->get_attribute($attribute->get_name());
                            if (!empty($values)) {
                                $description_parts[] = $name . ": " . $values;
                            }
                        }
                    }
                }

                // Brand: check common brand taxonomies, then product attribute
                $brand = $this->get_product_brand($post->ID, $product);
            }
        }

        $full_description = implode("\n\n", $description_parts);

        // Custom taxonomies — every public taxonomy on this post type that
        // is not already covered by a dedicated field (categories/tags/brand)
        // or is a WordPress system taxonomy. Sent as a separate `taxonomies`
        // field (slug => "term1, term2") so the API can index them with the
        // signal weight it wants, rather than mixed into description text.
        $custom_taxonomies = $this->collect_custom_taxonomies($post);

        // Get featured image
        $image_url = get_the_post_thumbnail_url($post->ID, 'medium');

        // Calculate margin based on post importance
        $margin = 0.5;
        if (is_sticky($post->ID)) {
            $margin = 1.0;
        } elseif ($post->post_type === 'product' && class_exists('WooCommerce')) {
            $product = isset($product) ? $product : wc_get_product($post->ID);
            if ($product && $product->is_featured()) {
                $margin = 1.0;
            }
        }

        // Build record with all API fields
        $record = array(
            'id'         => 'wp-' . $post->ID,
            'name'       => $post->post_title,
            'description'=> $full_description,
            'type'       => $post->post_type,
            'platform'   => 'wordpress',
            'price'      => $price,
            'url'        => get_permalink($post->ID),
            'image_url'  => $image_url ?: '',
            'stock'      => $stock,
            'margin'     => $margin,
            'sku'        => $sku,
            'categories' => !empty($categories_arr) ? implode(', ', $categories_arr) : '',
            'tags'       => !empty($tags_arr) ? implode(', ', $tags_arr) : '',
            'brand'      => $brand,
            // Cast to object so an empty map serializes as JSON {} (object),
            // not [] (array). The API validates `taxonomies` as an object;
            // an empty PHP array would JSON-encode as [] and trigger a 422
            // on every record without custom taxonomies.
            'taxonomies' => (object) $custom_taxonomies,
        );

        return $record;
    }

    /**
     * Collect terms from every public custom taxonomy registered for this
     * post type, excluding ones we already report under dedicated fields
     * (categories/tags/brand) and WordPress system taxonomies.
     *
     * Returns map: slug => "term1, term2"
     *
     * Developers can override the list via the `queryra_indexable_taxonomies`
     * filter (e.g., to remove a private internal taxonomy).
     */
    private function collect_custom_taxonomies($post) {
        $skip = self::SKIPPED_TAXONOMIES;

        $all_taxonomies = get_object_taxonomies($post->post_type, 'objects');
        if (empty($all_taxonomies)) {
            return array();
        }

        $indexable = array();
        foreach ($all_taxonomies as $tax_name => $tax_object) {
            if (empty($tax_object->public)) {
                continue;
            }
            if (in_array($tax_name, $skip, true)) {
                continue;
            }
            $indexable[$tax_name] = $tax_object;
        }

        /**
         * Filter: queryra_indexable_taxonomies
         *
         * Adjust which custom taxonomies are sent to Queryra.
         *
         * @param array  $indexable Map of slug => taxonomy object.
         * @param WP_Post $post     Post being indexed.
         */
        $indexable = apply_filters('queryra_indexable_taxonomies', $indexable, $post);

        $result = array();
        foreach ($indexable as $tax_name => $tax_object) {
            $terms = get_the_terms($post->ID, $tax_name);
            if (!$terms || is_wp_error($terms)) {
                continue;
            }
            $term_names = wp_list_pluck($terms, 'name');
            if (empty($term_names)) {
                continue;
            }
            $result[$tax_name] = implode(', ', $term_names);
        }

        return $result;
    }

    /**
     * Get product brand from taxonomy or attribute
     */
    private function get_product_brand($post_id, $product) {
        // Check common brand taxonomies (WooCommerce Brands, YITH, Perfect Brands)
        $brand_taxonomies = array('product_brand', 'yith_product_brand', 'pwb-brand');
        foreach ($brand_taxonomies as $taxonomy) {
            if (taxonomy_exists($taxonomy)) {
                $terms = get_the_terms($post_id, $taxonomy);
                if ($terms && !is_wp_error($terms)) {
                    return $terms[0]->name;
                }
            }
        }

        // Check product attribute named "brand" or "marka"
        $brand_value = $product->get_attribute('brand');
        if (!empty($brand_value)) {
            return $brand_value;
        }
        $brand_value = $product->get_attribute('marka');
        if (!empty($brand_value)) {
            return $brand_value;
        }

        return '';
    }

    /**
     * AJAX: Get sync info for batched import
     *
     * Returns plan limits, total post count, and batch size
     * so the frontend can plan the batched import.
     */
    public function ajax_get_sync_info() {
        check_ajax_referer('queryra_sync', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        // Get plan limits from API
        $stats = $this->api->get_stats();
        if (is_wp_error($stats)) {
            wp_send_json_error(array('message' => $stats->get_error_message()));
        }

        $record_limit = isset($stats['record_limit']) ? (int) $stats['record_limit'] : 100;
        $total_records = isset($stats['total_records']) ? (int) $stats['total_records'] : 0;
        // 'unknown', never a plan name. This value is reported onwards, and a
        // guessed default does not stay a display quirk — it lands in the plan
        // distribution as though the account really were on that tier, so the
        // figures used to price the product get quietly wrong. Say nothing
        // rather than say something plausible.
        $plan = isset($stats['plan']) ? $stats['plan'] : 'unknown';

        // Count published WordPress posts
        $post_types = get_option('queryra_post_types', array('post', 'page'));
        $wp_query = new WP_Query(array_merge(array(
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ), self::indexable_query_args()));
        $total_wp_posts = (int) $wp_query->found_posts;

        // How many we'll actually send (respect plan limit)
        $will_sync = ($record_limit > 0) ? min($total_wp_posts, $record_limit) : $total_wp_posts;

        // Cache stats for search integration
        update_option('queryra_cached_stats', $stats, false);

        wp_send_json_success(array(
            'total_wp_posts'  => $total_wp_posts,
            'record_limit'    => $record_limit,
            'current_records' => $total_records,
            'will_sync'       => $will_sync,
            'batch_size'      => 50,
            'plan'            => $plan,
        ));
    }

    /**
     * AJAX: Sync a single batch of posts
     *
     * Fetches a page of post IDs and syncs them to Queryra.
     * Called repeatedly by the frontend for batched import.
     */
    public function ajax_sync_batch() {
        check_ajax_referer('queryra_sync', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        // Nothing to import into. Answered before the query below runs, and
        // ahead of the telemetry in the failure branch at the end of this
        // method: pressing Import on a keyless install used to send one
        // "API key is required" error event per batch — the exact non-problem
        // sync_post_on_save() refuses to report. The owner gets a sentence
        // telling them what to do instead.
        if (!get_option('queryra_api_key')) {
            wp_send_json_error(array(
                'message' => __('Add your Queryra API key in Settings first — there is nowhere to import to yet.', 'queryra-ai-search'),
            ));
        }

        $offset     = isset($_POST['offset']) ? absint($_POST['offset']) : 0;
        $batch_size = isset($_POST['batch_size']) ? absint($_POST['batch_size']) : 50;
        $batch_size = min($batch_size, 100);

        $post_types = get_option('queryra_post_types', array('post', 'page'));

        $post_ids = get_posts(array_merge(self::indexable_query_args(), array(
            'post_type'      => $post_types,
            'post_status'    => 'publish',
            'posts_per_page' => $batch_size,
            'offset'         => $offset,
            // ID as tiebreaker: with hundreds of posts sharing one
            // post_date (CSV imports), bare date ordering is unstable
            // across queries — offset pagination could then skip some
            // posts entirely and sync others twice.
            'orderby'        => array('date' => 'DESC', 'ID' => 'DESC'),
            'fields'         => 'ids',
        )));

        if (empty($post_ids)) {
            wp_send_json_success(array(
                'synced'  => 0,
                'message' => 'No more posts to sync',
            ));
            return;
        }

        $result = $this->sync_posts($post_ids);

        if ($result['success']) {
            wp_send_json_success(array(
                'synced'  => count($post_ids),
                'message' => $result['message'],
            ));
        } else {
            // Emit server-side telemetry for the failure so we get attribution
            // even when the customer cannot share their debug.log. Bounded
            // metadata (counts + truncated message) — no PII, no post content.
            //
            // Event name `error_reported` is a generic plugin error channel —
            // meta.category narrows the kind of error ("sync" here), meta.source
            // ("server" vs "client") narrows who emitted it. One event type
            // keeps the backend API contract minimal and lets us add new
            // failure surfaces later (search errors, key validation, etc.)
            // without coordinating a backend change every time.
            if (class_exists('Queryra_Analytics')) {
                Queryra_Analytics::report_error(array(
                    'category'    => 'sync',
                    'source'      => 'server',
                    'offset'      => $offset,
                    'batch_size'  => $batch_size,
                    'post_count'  => count($post_ids),
                    'post_types'  => array_values($post_types),
                    'error'       => mb_substr((string) $result['message'], 0, 200),
                ));
            }

            wp_send_json_error(array(
                'message' => $result['message'],
            ));
        }
    }

    /**
     * AJAX: Report a client-side import error.
     *
     * Called by wizard.js / admin.js when the browser request to
     * queryra_sync_batch fails outright (HTTP error, timeout, network drop,
     * payload limit). Forwards a small bounded telemetry event so we can
     * see error patterns server-side instead of relying on customers to
     * share debug.log.
     *
     * Honours the QUERYRA_DISABLE_ANALYTICS opt-out (handled by
     * Queryra_Analytics::track), so users who disabled analytics also
     * disable error telemetry.
     */
    public function ajax_report_client_error() {
        check_ajax_referer('queryra_sync', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above by check_ajax_referer.
        $context      = isset($_POST['context']) ? sanitize_text_field(wp_unslash($_POST['context'])) : 'unknown';
        $http_status  = isset($_POST['http_status']) ? absint($_POST['http_status']) : 0;
        $error_text   = isset($_POST['error_text']) ? sanitize_text_field(wp_unslash($_POST['error_text'])) : '';
        $batch_offset = isset($_POST['batch_offset']) ? absint($_POST['batch_offset']) : 0;
        $batch_size   = isset($_POST['batch_size']) ? absint($_POST['batch_size']) : 0;
        // phpcs:enable

        if (class_exists('Queryra_Analytics')) {
            // Shared event name with the server-side handler — meta.category
            // ("sync" here) and meta.source ("client") narrow the failure
            // surface. One event type → one backend record schema → one set
            // of dashboards. Reusable for any future client-side error
            // (search failure, key check failure, etc.) — just call with a
            // different category.
            Queryra_Analytics::report_error(array(
                'category'     => 'sync',
                'source'       => 'client',
                'context'      => $context,
                'http_status'  => $http_status,
                'error_text'   => mb_substr($error_text, 0, 300),
                'batch_offset' => $batch_offset,
                'batch_size'   => $batch_size,
            ));
        }

        wp_send_json_success();
    }

    /**
     * AJAX: Test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('queryra_sync', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'));
        }

        $result = $this->api->test_connection();

        if ($result['success']) {
            wp_send_json_success($result);
        } else {
            wp_send_json_error($result);
        }
    }
}
