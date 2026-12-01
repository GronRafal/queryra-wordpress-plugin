<?php
/**
 * Point 3 — the deactivation survey must not block Network Plugins.
 *
 * The defect was two differently worded checks of the same screen: the enqueue
 * matched the hook suffix 'plugins.php', which is also the suffix in Network
 * Admin, while the modal matched the screen id 'plugins', which there is
 * 'plugins-network'. The script loaded with no modal to open, intercepted the
 * Deactivate click, and the plugin could not be deactivated at all.
 *
 * So the assertion that matters is not "does it return false in Network
 * Admin" on its own — it is that ONE predicate now answers for both callers.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-deactivation-survey.php';

queryra_reset();
$survey = new Queryra_Deactivation_Survey();

function screen_verdict($survey, $screen_id, $network) {
    $GLOBALS['q_screen_id']     = $screen_id;
    $GLOBALS['q_network_admin'] = $network;
    return queryra_call($survey, 'is_plugins_screen');
}

echo "--- is_plugins_screen() ---\n";

check('single-site Plugins screen',        screen_verdict($survey, 'plugins', false), true);
check('Network Plugins is excluded',       screen_verdict($survey, 'plugins-network', true), false);
check('network flag alone excludes',       screen_verdict($survey, 'plugins', true), false);
check('a different screen',                screen_verdict($survey, 'dashboard', false), false);
check('the plugin editor is not it',       screen_verdict($survey, 'plugin-editor', false), false);
check('no screen object yet',              screen_verdict($survey, null, false), false);

echo "--- one predicate answers for both callers ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-deactivation-survey.php');

check('the hook-suffix comparison is gone',
    strpos($src, "\$hook !== 'plugins.php'") === false, true);
check('the second screen-id comparison is gone',
    strpos($src, "\$screen->id !== 'plugins'") === false, true);
check('both callers call the predicate',
    preg_match_all('/\$this->is_plugins_screen\(\)/', $src), 2);
check('the predicate exists once',
    preg_match_all('/function is_plugins_screen\(/', $src), 1);

queryra_summary();
