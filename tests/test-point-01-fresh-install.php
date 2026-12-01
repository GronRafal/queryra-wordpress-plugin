<?php
/**
 * Point 1 — the cleanup must not run on an install with no history.
 *
 * A stored version of '0' means this plugin has never recorded a version here:
 * a fresh activation, or a clone whose options arrived in pieces. The WP 7.0
 * Connectors screen writes the API key straight to wp_options via $wpdb, so a
 * key can be present before any version was stored — and in that state the
 * index was never filled from here, so every delete would answer 404. That is
 * the traffic pattern already logged against this API as real load, so missing
 * history is read as "nothing to take back", never as "try anyway".
 */
require_once __DIR__ . '/bootstrap.php';

echo "--- should_schedule_index_cleanup() ---\n";

check('fresh install: no version, key present',
    Queryra_Sync::should_schedule_index_cleanup('0', true, false), false);
check('clone with empty version string',
    Queryra_Sync::should_schedule_index_cleanup('', true, false), false);
check('null version',
    Queryra_Sync::should_schedule_index_cleanup(null, true, false), false);

check('genuine upgrade from 1.5.5',
    Queryra_Sync::should_schedule_index_cleanup('1.5.5', true, false), true);
check('genuine upgrade from much older 1.4.3',
    Queryra_Sync::should_schedule_index_cleanup('1.4.3', true, false), true);

check('upgrade but never connected',
    Queryra_Sync::should_schedule_index_cleanup('1.5.5', false, false), false);
check('upgrade but already cleaned',
    Queryra_Sync::should_schedule_index_cleanup('1.5.5', true, true), false);

check('already on the fixed version',
    Queryra_Sync::should_schedule_index_cleanup(Queryra_Sync::CLEANUP_FROM_BELOW, true, false), false);
check('on a later version still',
    Queryra_Sync::should_schedule_index_cleanup('1.6.0', true, false), false);

echo "--- and the run itself still refuses without a key ---\n";
queryra_reset(array());
$GLOBALS['q_get_posts'] = function ($args) { return array(1, 2, 3); };
list($sync, $api) = queryra_sync_with_fake_api();
$sync->run_index_cleanup();
check('second line of defence: no deletes', count($api->calls), 0);

queryra_summary();
