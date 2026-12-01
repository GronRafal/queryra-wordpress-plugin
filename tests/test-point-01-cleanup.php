<?php
/**
 * Point 1 — the one-off cleanup state machine.
 *
 * Rate and honesty are what these assert. The backend has no bulk delete, and
 * a client that fired ~70 sequential deletes in a few seconds is on record
 * against this API as real load, so the batch size is part of the contract.
 * A 404 means the record is absent, which is the desired end state, but it is
 * not counted as a removal — the number shown to the owner has to be true.
 */
require_once __DIR__ . '/bootstrap.php';

/** Enumeration returns $ids for the password query; no Woo in these cases. */
function stub_non_indexable($ids) {
    $GLOBALS['q_get_posts'] = function ($args) use ($ids) {
        return !empty($args['has_password']) ? $ids : array();
    };
}

echo "--- guards ---\n";

queryra_reset(array('queryra_api_key' => 'k', 'queryra_index_cleanup_done' => 1));
stub_non_indexable(array(1, 2, 3));
list($sync, $api) = queryra_sync_with_fake_api();
$sync->run_index_cleanup();
check('done flag: no deletes', count($api->calls), 0);

queryra_reset(array());
stub_non_indexable(array(1, 2, 3));
list($sync, $api) = queryra_sync_with_fake_api();
$sync->run_index_cleanup();
check('no API key: no deletes', count($api->calls), 0);
check('no API key: marked done', (int) get_option('queryra_index_cleanup_done'), 1);

queryra_reset(array('queryra_api_key' => 'k'));
stub_non_indexable(array());
list($sync, $api) = queryra_sync_with_fake_api();
$sync->run_index_cleanup();
check('nothing to remove: no deletes', count($api->calls), 0);
check('nothing to remove: marked done', (int) get_option('queryra_index_cleanup_done'), 1);

echo "--- batching ---\n";

queryra_reset(array('queryra_api_key' => 'k'));
stub_non_indexable(range(1, 25));
list($sync, $api) = queryra_sync_with_fake_api();

$sync->run_index_cleanup();
check('first run honours CLEANUP_BATCH', count($api->calls), Queryra_Sync::CLEANUP_BATCH);
check('first run removed count', (int) get_option('queryra_index_cleanup_removed'), 20);
check('first run not finished', (int) get_option('queryra_index_cleanup_done'), 0);
check('first run reschedules', $GLOBALS['q_scheduled'], array('queryra_index_cleanup'));

$sync->run_index_cleanup();
check('second run drains the rest', count($api->calls), 25);
check('total removed', (int) get_option('queryra_index_cleanup_removed'), 25);
check('now finished', (int) get_option('queryra_index_cleanup_done'), 1);
check('working queue dropped', get_option('queryra_index_cleanup_queue', 'absent'), 'absent');

echo "--- 404 is the desired end state, not a removal ---\n";

queryra_reset(array('queryra_api_key' => 'k'));
stub_non_indexable(array(1, 2, 3));
list($sync, $api) = queryra_sync_with_fake_api(array(2 => '404', 3 => '404'));
$sync->run_index_cleanup();
check('all three were attempted', count($api->calls), 3);
check('only real deletions counted', (int) get_option('queryra_index_cleanup_removed'), 1);
check('404 is not a failure', (int) get_option('queryra_index_cleanup_failed'), 0);
check('run completes', (int) get_option('queryra_index_cleanup_done'), 1);

echo "--- real failures are retried, then reported ---\n";

queryra_reset(array('queryra_api_key' => 'k'));
stub_non_indexable(array(1, 2));
list($sync, $api) = queryra_sync_with_fake_api(array(2 => 'fail'));
$sync->run_index_cleanup();
check('not finished while a retry is pending', (int) get_option('queryra_index_cleanup_done'), 0);
check('failure went back on the queue', get_option('queryra_index_cleanup_queue'), array(2));
check('another run was scheduled', count($GLOBALS['q_scheduled']), 1);
check('only the success counted', (int) get_option('queryra_index_cleanup_removed'), 1);

queryra_reset(array('queryra_api_key' => 'k'));
stub_non_indexable(array(1));
list($sync, $api) = queryra_sync_with_fake_api(array(1 => 'fail'));
for ($i = 0; $i < 40; $i++) { $sync->run_index_cleanup(); }
check('a permanent failure stops at MAX_PASSES',
    (int) get_option('queryra_index_cleanup_passes') <= Queryra_Sync::CLEANUP_MAX_PASSES, true);
check('and finishes rather than looping forever', (int) get_option('queryra_index_cleanup_done'), 1);
check('and is reported as failed', (int) get_option('queryra_index_cleanup_failed'), 1);
check('and stays within the attempt budget',
    count($api->calls) <= Queryra_Sync::CLEANUP_MAX_PASSES, true);

queryra_summary();
