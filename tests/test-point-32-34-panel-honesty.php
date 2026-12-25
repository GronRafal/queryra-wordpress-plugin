<?php
/**
 * Points 32, 33 and 34 — three places the panel said something it had not checked.
 *
 * 32. "Active in WordPress" added up only what was switched on, so a shop with
 *     2,529 products and Products left off read "11" and said nothing about the
 *     rest. A number that is quietly partial answers the owner's question
 *     wrongly, and they stop asking.
 * 33. Both API endpoints were called on every page view — five tabs was ten
 *     calls, and a slow API made every click wait for two of them.
 * 34. The last wizard step announced "Your content is imported and synced" on
 *     every visit, including one where nothing had arrived; the test search
 *     below then returned nothing for a reason the screen had just denied.
 *
 * Behaviour was verified by rendering on WordPress 7.1.5; these assertions are
 * here so it cannot quietly go back.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-admin.php';

$admin  = file_get_contents(__DIR__ . '/../includes/class-queryra-admin.php');
$wizard = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');

echo "--- point 32: the count says what it leaves out ---\n";

check('excluded types are worked out at all',
    strpos($admin, '$excluded_types') !== false, true);
check('from the same whitelist the sanitiser uses',
    preg_match("/get_post_types\(array\('public' => true\)\),\s*\n\s*array\('attachment', 'revision', 'nav_menu_item', 'wp_block'\)/", $admin), 1);
check('posts are never listed as missing — they are always included',
    strpos($admin, "\$pt_name === 'post' || in_array(\$pt_name, \$selected_post_types, true)") !== false, true);
check('a type with nothing published is not listed',
    strpos($admin, 'continue; // nothing to be missing') !== false, true);
check('the line names what is missing and where to switch it on',
    strpos($admin, 'Not counted and not searchable:') !== false, true);
check('products point at their own tab',
    strpos($admin, "\$has_products ? 'woocommerce' : 'content'") !== false, true);

echo "--- point 33: one fetch serves the visit ---\n";

check('the window is a minute', Queryra_Admin::ADMIN_API_CACHE_SECONDS, 60);
check('a failure is held for less, so recovery shows quickly',
    Queryra_Admin::ADMIN_API_ERROR_CACHE_SECONDS < Queryra_Admin::ADMIN_API_CACHE_SECONDS, true);
check('and for a sensible 15 seconds', Queryra_Admin::ADMIN_API_ERROR_CACHE_SECONDS, 15);
check('the snapshot has a key', Queryra_Admin::ADMIN_API_SNAPSHOT_KEY, 'queryra_admin_api_snapshot');

check('the screen reads the snapshot before calling',
    strpos($admin, 'get_transient(self::ADMIN_API_SNAPSHOT_KEY)') !== false, true);
check('a just-saved form always refetches',
    strpos($admin, "\$force_fresh = isset(\$_GET['settings-updated'])") !== false, true);
check('the error window is chosen when something failed',
    strpos($admin, '$api_error ? self::ADMIN_API_ERROR_CACHE_SECONDS : self::ADMIN_API_CACHE_SECONDS') !== false, true);
check('clearing the cache drops the snapshot too',
    strpos($admin, 'delete_transient(self::ADMIN_API_SNAPSHOT_KEY)') !== false, true);
check('the old claim that it never caches is gone',
    strpos($admin, 'ALWAYS fetches fresh data from API (no cache)'), false);
check('the ten-second timeout is kept',
    preg_match('/get_stats\(10\)/', $admin), 1);

echo "--- point 34: the last step checks before it congratulates ---\n";

check('the step looks at the index',
    strpos($wizard, '$total_records  = (is_array($stats)') !== false, true);
check('nothing arrived has its own state',
    strpos($wizard, 'Nothing has reached Queryra yet') !== false, true);
check('arrived but unindexed has its own state',
    strpos($wizard, 'Your content arrived, but AI has not read it yet') !== false, true);
check('and "Setup Complete!" now carries the counts',
    strpos($wizard, 'records indexed.') !== false, true);
check('the unconditional claim is gone',
    strpos($wizard, 'Your content is imported and synced. AI-powered search is ready to use.'), false);

echo "--- point 34: a raw API error no longer reaches the screen ---\n";

check('neither raw passthrough is left',
    strpos($wizard, "wp_send_json_error(array('message' => \$error_message));"), false);
check('the structured message is preferred where the API supplies one',
    strpos($wizard, "\$structured !== ''") !== false, true);
check('and the payload goes to the log, not the screen',
    strpos($wizard, 'error with no readable message: ') !== false, true);
check('the detail goes to the log instead',
    strpos($wizard, 'wizard test search — unrecognised API error: ') !== false, true);
check('and the reader gets a sentence',
    strpos($wizard, 'Queryra did not answer as expected') !== false, true);
check('which is translatable',
    preg_match("/__\('The search could not be completed[^']*', 'queryra-ai-search'\)/", $wizard), 1);

queryra_summary();
