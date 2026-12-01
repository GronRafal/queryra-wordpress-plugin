<?php
/**
 * Point 4 — one settings group per tab.
 *
 * The invariant worth guarding is not the constant on its own, it is the
 * agreement between the constant and the forms. options.php writes NULL for
 * every option registered in the submitted group that is missing from $_POST,
 * so a group listing an option its form does not submit is a silent reset
 * waiting to happen — and a form submitting an option its group does not list
 * is a save that quietly does nothing.
 *
 * This reads the real markup out of class-queryra-admin.php rather than
 * rendering it, so it needs no WordPress and still fails if someone adds a
 * field to a tab and forgets the group (or the reverse).
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-admin.php';

$groups = Queryra_Admin::SETTINGS_GROUPS;

echo "--- the declared groups ---\n";

check('five groups, one per tab that saves something', count($groups), 5);
check('group names', array_keys($groups), array(
    'queryra_settings_general',
    'queryra_settings_content',
    'queryra_settings_woocommerce',
    'queryra_settings_cache',
    'queryra_settings_live_search',
));

// Point 26's own guard against the fault this whole file exists for. The Live
// Search toggle is rendered on its own tab, so it must be registered in its own
// group: left in queryra_settings_general it would be written NULL by every
// save of the Settings tab, which is exactly what zeroed the cache duration
// until the 1.5.1 migration.
// The toggle and the dropdown's three texts, and nothing else. They share a
// group because they share a tab and a form: an option in a group no form
// submits is never saved, and one in another tab's group is written as NULL by
// options.php the moment that other tab is saved. Listed exactly, so adding a
// fourth option here is a decision somebody has to make on purpose.
check('the live search toggle is in its own group',
    $groups['queryra_settings_live_search'], array(
        'queryra_live_search',
        'queryra_ls_text_ai',
        'queryra_ls_text_plain',
        'queryra_ls_text_none',
    ));
check('and nowhere else', in_array('queryra_live_search', $groups['queryra_settings_general'], true), false);

$admin_src = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');
check('its form submits that group and no other',
    preg_match_all("/settings_fields\('queryra_settings_live_search'\)/", $admin_src), 1);
check('with the hidden companion, so it can be switched OFF',
    strpos($admin_src, '<input type="hidden" name="queryra_live_search" value="0">') !== false, true);

$empty = array_filter($groups, function ($options) { return count($options) === 0; });
check('no empty group', count($empty), 0);

$appearances = array();
foreach ($groups as $group => $options) {
    check("no duplicate option inside $group", count($options), count(array_unique($options)));
    foreach ($options as $option) {
        $appearances[$option] = isset($appearances[$option]) ? $appearances[$option] + 1 : 1;
    }
}

check('API key is in exactly one group', $appearances['queryra_api_key'], 1);
check('API key is in the general group',
    in_array('queryra_api_key', $groups['queryra_settings_general'], true), true);
check('post types is shared by exactly two tabs', $appearances['queryra_post_types'], 2);
check('api_url is in no group at all', isset($appearances['queryra_api_url']), false);

echo "--- the forms agree with the groups ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');
check('the old shared group is gone', strpos($src, "'queryra_settings'") === false, true);

preg_match_all("/settings_fields\\(\\s*'([a-z_]+)'\\s*\\)/", $src, $found, PREG_OFFSET_CAPTURE);
$forms = array();

foreach ($found[1] as $match) {
    $group = $match[0];
    $start = $match[1];
    $end   = strpos($src, '</form>', $start);
    $end   = ($end === false) ? strlen($src) : $end;
    $body  = substr($src, $start, $end - $start);

    $submitted = array();
    if (preg_match_all('/<(?:input|select|textarea)\\b(.*?)>/s', $body, $tags)) {
        foreach ($tags[1] as $attrs) {
            if (preg_match('/name=["\']([^"\']+)["\']/', $attrs, $nm)
                && strpos($nm[1], 'queryra_') === 0
            ) {
                $submitted[] = rtrim($nm[1], '[]');
            }
        }
    }
    $forms[$group] = array_values(array_unique($submitted));
}

check('every group has exactly one form', count($forms), count($groups));

foreach ($groups as $group => $options) {
    $submitted = isset($forms[$group]) ? $forms[$group] : array();
    sort($options);
    sort($submitted);

    check("$group: form submits nothing outside its group",
        array_values(array_diff($submitted, $options)), array());
    check("$group: group lists nothing the form omits",
        array_values(array_diff($options, $submitted)), array());
}

echo "--- the key does not appear where it is not edited ---\n";

foreach (array('queryra_settings_content', 'queryra_settings_woocommerce', 'queryra_settings_cache') as $group) {
    check("$group never names the API key",
        in_array('queryra_api_key', $forms[$group], true), false);
}

check('no form names api_url any more',
    in_array('queryra_api_url', call_user_func_array('array_merge', array_values($forms)), true), false);

queryra_summary();
