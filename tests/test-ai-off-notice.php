<?php
/**
 * "Your records are indexed, and AI search is switched off" (decision of 30 Nov 2026).
 *
 * This started as one of the dashboard widget's boxes and was promoted to a real
 * admin notice, because it is the one state in the set where the shop is finished
 * and still not searching: content imported, index built, allowance untouched, and
 * every visitor getting WordPress keyword search. A widget an owner can collapse,
 * untick in Screen Options, or simply never scroll to is not where that belongs.
 * It is also the state the plugin reaches by its own default route — the switch
 * ships off and nothing but the Settings checkbox has ever turned it on.
 *
 * What this test locks in:
 *   - the condition, as a table: key, index, switch, snooze,
 *   - the three screens it may appear on, and that the wizard is not one of them,
 *   - that it stands down for every other Queryra notice, so a dashboard never
 *     carries two of ours at once and a broken key always wins,
 *   - that the button is nonce'd and capability-gated, like any other write,
 *   - that the sentence does not also live in the widget,
 *   - that nothing here reaches for the network.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

/** A shop that is finished and switched off: the one state that should speak. */
function qoff($over = array()) {
    $now = 1800000000;

    return array_merge(array(
        'screen'             => 'dashboard',
        'network_admin'      => false,
        'has_key'            => true,
        'ai_on'              => false,
        'synced'             => 2529,
        'snoozed_at'         => 0,
        'now'                => $now,
        'key_cleared'        => false,
        'key_notice_pending' => false,
        'server_notice'      => false,
        'cleanup_report'     => false,
    ), $over);
}

function qoff_applies($over = array()) {
    return Queryra_Search::ai_off_state_applies(qoff($over));
}

echo "--- the state it exists for ---\n";

check('connected, indexed, switch off', qoff_applies(), true);

echo "\n--- and every reason it must stay quiet ---\n";

check('no key at all',            qoff_applies(array('has_key' => false)), false);
check('switch already on',        qoff_applies(array('ai_on' => true)), false);
check('nothing indexed',          qoff_applies(array('synced' => 0)), false);

// Not the same as zero. Zero is a fact; null is "this install has no figures
// cached", and announcing a state we cannot see is the thing the widget's own
// table refuses to do as well.
check('no figures cached at all',  qoff_applies(array('synced' => null)), false);
check('one record is enough',      qoff_applies(array('synced' => 1)), true);

echo "\n--- the three screens, and no fourth ---\n";

foreach (array('dashboard', 'plugins', 'toplevel_page_queryra-search') as $screen) {
    check(sprintf('%-30s speaks', $screen), qoff_applies(array('screen' => $screen)), true);
}

// The wizard is the first screen after activation and a WordPress.org reviewer is
// redirected onto it within ninety seconds. A warning box above step 1 of
// onboarding is the worst possible place for this, and on that screen the state is
// not even true yet. Same reasoning as Queryra_Notices::is_notice_screen(), which
// carries a "do not fix this back" note for exactly this reason.
foreach (array(
    'toplevel_page_queryra-setup-wizard',
    'post', 'page', 'upload', 'options-general', 'themes', 'users', 'edit-post',
    'settings_page_connectors',
) as $screen) {
    check(sprintf('%-34s stays quiet', $screen), qoff_applies(array('screen' => $screen)), false);
}

check('and the network dashboard is not a shop',
    qoff_applies(array('network_admin' => true)), false);

check('the list itself is exactly three long', count(Queryra_Search::AI_OFF_SCREENS), 3);
check('and the wizard is not in it',
    in_array('toplevel_page_queryra-setup-wizard', Queryra_Search::AI_OFF_SCREENS, true), false);

echo "\n--- at most one Queryra notice, and the switch has the lowest claim ---\n";

// Three of these four describe a reason the switch would not help anyway, and the
// fourth is a report the owner asked for. Guideline 11 is about the total number of
// boxes a plugin puts on a screen, not about any one of them.
check('a key that will not validate wins',
    qoff_applies(array('key_notice_pending' => true)), false);
check('a key the owner cleared wins',
    qoff_applies(array('key_cleared' => true)), false);
check('a message from our own API wins',
    qoff_applies(array('server_notice' => true)), false);
check('the index-cleanup report wins on Queryra screens',
    qoff_applies(array('cleanup_report' => true, 'screen' => 'toplevel_page_queryra-search')), false);

// That report is gated by strpos($screen->id, 'queryra'), so it cannot appear on
// the dashboard or the plugins list and must not silence us there.
check('but it cannot reach the dashboard, so it does not silence us there',
    qoff_applies(array('cleanup_report' => true, 'screen' => 'dashboard')), true);
check('nor the plugins list',
    qoff_applies(array('cleanup_report' => true, 'screen' => 'plugins')), true);

echo "\n--- put away for 30 days, then back if nothing changed ---\n";

$now    = 1800000000;
$snooze = Queryra_Search::AI_OFF_SNOOZE;

check('the snooze is 30 days', $snooze, 2592000);
check('never dismissed',          qoff_applies(array('snoozed_at' => 0)), true);
check('dismissed a day ago',      qoff_applies(array('snoozed_at' => $now - 86400)), false);
check('one second before it ends', qoff_applies(array('snoozed_at' => $now - $snooze + 1)), false);
check('exactly 30 days later',    qoff_applies(array('snoozed_at' => $now - $snooze)), true);

echo "\n--- the code around it ---\n";

$src  = file_get_contents(__DIR__ . '/../queryra-ai-search.php');
$code = preg_replace('/^\s*\/\/.*$/m', '', $src);

check('it hangs off admin_notices',
    strpos($code, "add_action('admin_notices', array(\$this, 'maybe_render_ai_off_notice'))") !== false, true);
check('and its two actions off admin_init',
    strpos($code, "add_action('admin_init',    array(\$this, 'maybe_handle_ai_off_action'))") !== false, true);

// Both writes, gated the same way as every other one in this file.
check('the capability is checked before either action',
    (bool) preg_match('/function maybe_handle_ai_off_action\(\)\s*\{\s*if \(!current_user_can\(.manage_options.\)\)/s', $code), true);
check('turning it on is nonce-scoped',
    strpos($code, "check_admin_referer('queryra_ai_on')") !== false, true);
check('so is putting it away',
    strpos($code, "check_admin_referer('queryra_ai_off_dismiss')") !== false, true);
check('the button writes the real switch',
    strpos($code, "update_option('queryra_ai_search', '1')") !== false, true);
check('and clears the snooze, so the state is not half-remembered',
    strpos($code, 'delete_option(self::AI_OFF_SNOOZE_OPTION)') !== false, true);
check('both actions end in a redirect that strips their own parameters',
    substr_count($code, "wp_safe_redirect(remove_query_arg(array('queryra_ai_on', '_wpnonce')))")
    + substr_count($code, "wp_safe_redirect(remove_query_arg(array('queryra_ai_off_dismiss', '_wpnonce')))"), 2);

echo "\n--- it costs no request ---\n";

$fn = substr($code, strpos($code, 'private function ai_off_notice_applies('));
$fn = substr($fn, 0, strpos($fn, 'public function maybe_render_ai_off_notice('));

check('no API client',      strpos($fn, 'new Queryra_API'), false);
check('no stats call',      strpos($fn, 'get_stats('), false);
check('it reads the figures the widget already caches',
    strpos($fn, 'Queryra_Dashboard_Widget::cached_account()') !== false, true);
check('with the stored option as the fallback',
    strpos($fn, "get_option('queryra_cached_stats')") !== false, true);

echo "\n--- the texts ---\n";

check('the sentence names the count and the consequence',
    strpos($code, 'are imported and indexed, but AI search is switched off, so visitors still get standard WordPress search.') !== false, true);
check('the button says what it does',
    strpos($code, "esc_html_e('Turn on AI search', 'queryra-ai-search')") !== false, true);
check('and the confirmation is one sentence',
    strpos($code, "esc_html_e('AI search is on for your visitors.', 'queryra-ai-search')") !== false, true);
check('shown once, then gone',
    strpos($code, 'delete_transient(self::AI_OFF_DONE_TRANSIENT)') !== false, true);

// Guideline 11 forbids "tracking referrals via dashboard advertising", and
// tracked_url() appends utm_source plus utm_content=<instance_id>. This notice sits
// on index.php and plugins.php, so every link in it is an admin_url().
$notice = substr($code, strpos($code, 'public function maybe_render_ai_off_notice('));
$notice = substr($notice, 0, strpos($notice, 'private function ai_off_return_url('));

check('no tracked_url() in the notice',  strpos($notice, 'tracked_url('), false);
check('no outside address at all',       preg_match('#https?://#', $notice), 0);
foreach (array('plan', 'pricing', 'upgrade', 'trial', 'discount', '% off') as $word) {
    check(sprintf('no "%s"', $word), stripos($notice, $word), false);
}

echo "\n--- and the widget does not say it a second time ---\n";

$widget = file_get_contents(__DIR__ . '/../includes/class-queryra-dashboard-widget.php');

check('the box id is gone from the widget',
    in_array('ai_off', Queryra_Dashboard_Widget::BOXES, true), false);
check('and so is the sentence',
    stripos($widget, 'AI search is switched off'), false);
check('the widget offers four boxes now',
    count(Queryra_Dashboard_Widget::BOXES), 4);

echo "\n--- cleaned up on uninstall ---\n";

$uninstall = file_get_contents(__DIR__ . '/../uninstall.php');

check('the snooze is on the junk list',
    (bool) preg_match("/^\s*'queryra_ai_off_snoozed',/m", $uninstall), true);
check('so is the one-shot confirmation',
    (bool) preg_match("/^\s*'queryra_ai_turned_on',/m", $uninstall), true);

queryra_summary();
