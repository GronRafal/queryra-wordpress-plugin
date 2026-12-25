<?php
/**
 * Queryra uninstall routine.
 *
 * Runs ONLY when the plugin is deleted from the WordPress admin — never on
 * deactivation. Removes the data that is pure leftover junk (caches,
 * transients, internal flags/hashes, local logs) while DELIBERATELY KEEPING:
 *
 *   - queryra_instance_id : an anonymous install handle (a random UUID, no
 *     personal data). KEPT ON PURPOSE, and not up for tidying later: it is
 *     how the backend recognises a REINSTALL of the same site, and how it
 *     tells a key carried from staging to production apart from a second,
 *     unrelated install. Support also looks an install up by the id shown on
 *     the Support tab. It is generated once and only when missing
 *     (Queryra_Analytics::get_instance_id), so deleting it here would not
 *     clean anything up — it would permanently fork one site into two
 *     installs with no shared history, and no code would report that.
 *     It survives uninstall, it survives deactivation, and it must never be
 *     added to the junk list below. Guarded by
 *     tests/test-instance-id-preserved.php.
 *   - user configuration  : API key, API URL, enable flags, post types — so a
 *     reinstall picks up exactly where the user left off.
 *
 * A future "Remove ALL Queryra data on uninstall" opt-in could extend this to
 * delete the kept SETTINGS; for now we intentionally leave them. The install
 * id is not one of those — it is not the user's data to clear, it is the only
 * thing that keeps one site one site, and an opt-in that wiped it would hand
 * us a fresh install indistinguishable from a brand-new one.
 *
 * @package Queryra_AI_Search
 */

// Security: block direct web access (Plugin Check requires the ABSPATH
// guard) and only ever execute inside WordPress' uninstall flow.
if (!defined('ABSPATH')) {
    exit;
}
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove Queryra's junk options and transients for a single site.
 */
function queryra_uninstall_cleanup() {
    global $wpdb;

    // Junk options: caches, internal flags/hashes, local logs.
    // NOT removed (kept on purpose) — the anonymous install id plus every
    // user-configured setting, so a reinstall picks up where it left off:
    //   queryra_instance_id, queryra_api_key, queryra_api_url,
    //   queryra_enabled, queryra_ai_search, queryra_auto_sync,
    //   queryra_post_types, queryra_cache_duration, queryra_output_schema,
    //   queryra_powered_by, queryra_generate_llms_txt,
    //   queryra_generate_llms_full_txt, queryra_live_search,
    //   queryra_ls_text_ai, queryra_ls_text_plain, queryra_ls_text_none.
    // The three queryra_ls_text_* rows hold wording the owner typed, often in
    // a language this plugin has no pack for, so deleting them would hand a
    // Czech shop back an English dropdown after a reinstall. They belong with
    // the settings above, not with the caches below.
    // queryra_instance_id above is the one that cannot be re-created: the
    // settings a user can type in again, that id they cannot. It identifies a
    // reinstall and a staging → production key move, so moving it into the
    // array below is a one-way loss. See the file head.
    $options = array(
        'queryra_cached_stats',
        'queryra_cached_status',
        'queryra_cache_version',
        'queryra_api_key_validation',
        'queryra_api_key_validated_hash',
        'queryra_api_key_notified_hash',
        'queryra_first_search_tracked',
        'queryra_wizard_import_done',
        'queryra_ux_tip_dismissed',
        // "Setup survey already handled" flag. Same category as the flags
        // above. No survey data is stored on the site — the answer went out
        // as an event — so nothing is lost by clearing it.
        'queryra_site_profile_done',
        // Legacy: a pre-release build briefly stored the survey ANSWER here.
        // Nothing reads it any more; clear it so no answer data is left behind.
        'queryra_site_profile',
        'queryra_plugin_version',
        'queryra_recent_errors',
        // Consecutive search-API failures, paired with the queryra_api_down
        // transient below. Runtime state, meaningless once the plugin is gone.
        'queryra_api_failures',
        // The timestamp paired with the counter above. It was missing while the counter
        // was listed, so the pair came apart on uninstall.
        'queryra_api_failures_at',
        'queryra_deactivation_feedback',
        'queryra_pending_activation_event',
        // Where the install came from (tab, search words, admin language).
        // Junk rather than kept: it describes one activation of an install
        // that is going away, and a reinstall records its own.
        'queryra_install_source',
        // Consecutive key-validation failures, driving the retry backoff.
        'queryra_api_key_validation_failures',
        // "The owner cleared the key on purpose" flag behind the standing notice.
        'queryra_api_key_cleared',
        // Throttle stamp for search-cache invalidation.
        'queryra_cache_invalidated_at',
        // One-off index cleanup: the queue and everything it reports afterwards.
        'queryra_index_cleanup_queue',
        'queryra_index_cleanup_passes',
        'queryra_index_cleanup_done',
        'queryra_index_cleanup_removed',
        'queryra_index_cleanup_failed',
        'queryra_index_cleanup_capped',
        // Server-sent notices and their dismissals.
        'queryra_notices',
        'queryra_notices_dismissed',
        // "A WordPress search has run on the front end of this site." A latch set
        // once by the search path, read only by the dashboard widget. Junk rather
        // than kept: it describes visitor behaviour on an install that is going
        // away, and a reinstall re-latches on its first search.
        'queryra_search_seen',
        // Dismissals for the dashboard widget's state box, same category as the
        // server-notice dismissals above.
        'queryra_widget_dismissed',
        // When the owner last put away the "indexed, and switched off" notice.
        'queryra_ai_off_snoozed',
        // "This install has had a working API key" — the latch that lets
        // automatic telemetry out at all. Junk rather than kept, because it is
        // re-derived from the first successful key validation, which the lazy
        // validator runs on the next admin page load of a reinstall that kept
        // its key. Nothing is lost by clearing it: the activation event of a
        // reinstall waits for the latch rather than being dropped, so it still
        // arrives, paired with the install id above.
        'queryra_key_connected_at',
    );
    foreach ($options as $option) {
        delete_option($option);
    }

    // Named transients (including the pre-1.4 legacy key-status transient).
    $transients = array(
        'queryra_recheck_wait',
        'queryra_recheck_tries',
        'queryra_api_down',
        'queryra_activation_redirect',
        'queryra_wizard_opened_tracked',
        'queryra_search_stats',
        'queryra_api_key_status',
        // The admin-side API snapshot and the dashboard widget's account cache. Both
        // were written by the plugin and neither was listed here.
        'queryra_admin_api_snapshot',
        'queryra_dashboard_account',
        // One-shot confirmation after the "Turn on AI search" button is used.
        'queryra_ai_turned_on',
    );
    foreach ($transients as $transient) {
        delete_transient($transient);
    }

    // The one cron hook this plugin schedules. Neither deactivation nor uninstall
    // cleared it, so an uninstall could leave a scheduled event behind in the cron
    // option pointing at a callback that no longer exists.
    wp_clear_scheduled_hook('queryra_index_cleanup');
    wp_clear_scheduled_hook('queryra_recheck_index');

    // Dynamic search-result transients (queryra_search_<md5>) — the keys are
    // not enumerable, so clear the rows directly. Covers sites without an
    // external object cache; on Redis/Memcached these entries expire on their
    // own TTL (and are not "database junk").
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off uninstall cleanup
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
         WHERE option_name LIKE '_transient_queryra_search_%'
            OR option_name LIKE '_transient_timeout_queryra_search_%'"
    );
}

/**
 * Dispatch cleanup across all sites (multisite) or just the current site.
 *
 * Wrapped in a function so its loop variables stay local — variables in an
 * uninstall.php run at global scope and would otherwise need a plugin prefix.
 */
function queryra_run_uninstall() {
    if (is_multisite()) {
        $queryra_blog_ids = get_sites(array('fields' => 'ids', 'number' => 0));
        foreach ($queryra_blog_ids as $queryra_blog_id) {
            switch_to_blog($queryra_blog_id);
            queryra_uninstall_cleanup();
            restore_current_blog();
        }
    } else {
        queryra_uninstall_cleanup();
    }
}

queryra_run_uninstall();
