<?php
/**
 * Clearing the API key — allowed from the tab that owns it, nowhere else.
 *
 * Emptying the field used to restore the old key silently, so a site could not
 * be disconnected. The guard it came from is still needed: credential screens
 * write masked displays back to storage as if they were keys, and before
 * point 4 a shared settings group made options.php null out fields that merely
 * lived on another tab. Neither of those arrives as a submission of the
 * Settings tab's own form with the key field present and empty, so exactly
 * that shape is let through.
 *
 * Depends on point 4: the predicate identifies the form by its settings group.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-admin.php';

$group = Queryra_Admin::GENERAL_SETTINGS_GROUP;

/** A well-formed submission of the Settings tab with an empty key field. */
function deliberate_clear_post($group, $overrides = array()) {
    queryra_reset();
    $_POST = array_merge(array(
        'queryra_api_key' => '',
        'option_page'     => $group,
        '_wpnonce'        => 'valid-' . $group . '-options',
    ), $overrides);
}

echo "--- the one shape that is allowed ---\n";

deliberate_clear_post($group);
check('Settings tab, key field present and empty',
    Queryra_Admin::is_deliberate_key_clear(), true);

echo "--- everything else stays blocked ---\n";

deliberate_clear_post($group);
unset($_POST['queryra_api_key']);
check('field absent is another form, not a clear',
    Queryra_Admin::is_deliberate_key_clear(), false);

deliberate_clear_post($group, array('option_page' => 'queryra_settings_cache'));
check('another tab cannot clear the key',
    Queryra_Admin::is_deliberate_key_clear(), false);

deliberate_clear_post($group, array('option_page' => ''));
check('no option_page at all',
    Queryra_Admin::is_deliberate_key_clear(), false);

deliberate_clear_post($group, array('_wpnonce' => 'wrong'));
check('a bad nonce is refused',
    Queryra_Admin::is_deliberate_key_clear(), false);

deliberate_clear_post($group);
unset($_POST['_wpnonce']);
check('a missing nonce is refused',
    Queryra_Admin::is_deliberate_key_clear(), false);

deliberate_clear_post($group);
$GLOBALS['q_can_manage'] = false;
check('without manage_options',
    Queryra_Admin::is_deliberate_key_clear(), false);

queryra_reset();
check('no request at all (WP-CLI, direct $wpdb, cron)',
    Queryra_Admin::is_deliberate_key_clear(), false);

echo "--- the nonce is tied to this group, not any group ---\n";

deliberate_clear_post($group, array('_wpnonce' => 'valid-queryra_settings_cache-options'));
check('a valid nonce for a different group',
    Queryra_Admin::is_deliberate_key_clear(), false);

queryra_summary();
