<?php
/**
 * The readme may only promise what the code does — and it must keep promising
 * the things the code does.
 *
 * Point 20 took 14 untrue sentences out of readme.txt and README.md. Marketing
 * copy comes back: it gets pasted from an old draft, or re-added because it
 * reads well. Every removal below is therefore paired with the CODE FACT that
 * made it untrue, so this file fails in both directions. If someone later
 * implements live search, a REST API or real boost controls, the test fails and
 * tells them to put the sentence back rather than silently leaving the readme
 * behind the code.
 *
 * Static analysis over the source: no WordPress, no execution.
 */
require_once __DIR__ . '/wp-stubs.php';

$root   = dirname(__DIR__);
$readme = file_get_contents($root . '/readme.txt');
$github = file_get_contents($root . '/README.md');

/**
 * The plugin source with every comment removed, via PHP's own tokenizer.
 *
 * This matters more than it looks. The `queryra_validate_api_key` filter is
 * documented in a comment that contains a working apply_filters() call, so a
 * naive grep over the raw source cannot tell a live hook from an example in a
 * docblock — a filter deleted from the code would still "exist" as far as this
 * test was concerned. Every code fact below is therefore checked against
 * executable code only.
 */
$code = '';
foreach (array_merge(
    array($root . '/queryra-ai-search.php', $root . '/uninstall.php'),
    glob($root . '/includes/*.php'),
    glob($root . '/includes/integrations/*.php')
) as $file) {
    foreach (token_get_all(file_get_contents($file)) as $token) {
        if (is_array($token)) {
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                continue;
            }
            $code .= $token[1];
        } else {
            $code .= $token;
        }
    }
    $code .= "\n";
}

/**
 * The readmes minus their changelog sections. Old entries record what WAS true
 * when they were written and are deliberately left alone, so searching them for
 * present-tense claims would give false hits — in both directions: the Privacy
 * and Security sections sit AFTER the changelog in readme.txt, so this cuts the
 * changelog out of the middle rather than truncating at it.
 */
function strip_section($text, $start, $end) {
    $from = strpos($text, $start);
    if ($from === false) {
        return $text;
    }
    $to = $end === null ? false : strpos($text, $end, $from);
    return $to === false
        ? substr($text, 0, $from)
        : substr($text, 0, $from) . substr($text, $to);
}
$claims    = strip_section($readme, '== Changelog ==', '== Privacy ==');
$gh_claims = strip_section($github, '## Changelog', '## License');

function says($haystack, $needle) {
    return stripos($haystack, $needle) !== false;
}

echo "--- header and structure (WordPress.org requirements) ---\n";

check('the title is the Queryra-first one',
    (bool) preg_match('/^=== Queryra AI Search for WooCommerce – Semantic Search ===$/m', $readme), true);

// The plugin header is what wp-admin shows on the Plugins screen, the readme
// title is what the directory shows. They were two different names for one
// plugin; tying them together is what stops them drifting apart again. Read
// from the raw file on purpose — $code has had its comments stripped, and the
// header IS a comment.
preg_match('/^\s*\*\s*Plugin Name:\s*(.+?)\s*$/m',
    file_get_contents($root . '/queryra-ai-search.php'), $header_name);
preg_match('/^=== (.+) ===$/m', $readme, $readme_title);
check('the plugin header name is the readme title',
    isset($header_name[1]) ? $header_name[1] : '(none)',
    isset($readme_title[1]) ? $readme_title[1] : '(none)');

preg_match('/^Tags:\s*(.+)$/m', $readme, $m);
$tags = array_filter(array_map('trim', explode(',', isset($m[1]) ? $m[1] : '')));
check('at most 5 tags', count($tags) <= 5, true);

// The short description is the line after the header block; WP.org truncates past 150.
preg_match('/^License URI:.*\n\n(.+)$/m', $readme, $m);
$short = isset($m[1]) ? trim($m[1]) : '';
check('short description is present', $short !== '', true);
check('short description is at most 150 characters', strlen($short) <= 150, true);

foreach (array('== Description ==', '== Installation ==', '== Frequently Asked Questions ==',
               '== Screenshots ==', '== Changelog ==', '== Upgrade Notice ==') as $section) {
    check('section present: ' . $section, strpos($readme, $section) !== false, true);
}

echo "\n--- live search: the line is true now, and the guard that proves it ---\n";

// This assertion used to be VACUOUS and passed for the wrong reason:
//
//   $has_frontend_js = (bool) preg_match('/wp_enqueue_script.../', $code)
//       && !preg_match('/is_admin\(\)/', $code);
//
// The main plugin file contains is_admin(), so the second term was always
// false, so the whole expression was always false, so "still no front-end
// script" passed no matter what the code did. It was meant to be the alarm
// that went off when live search arrived (point 26) — exactly the moment it
// could not detect.
//
// Rewritten as the claim that actually matters: the plugin may put a script on
// a visitor's page, but only from behind the Live Search gate.
// $code is every PHP file with comments stripped, so an admin-side enqueue
// would match too — the scope has to be the one file that runs on every
// request.
$main = file_get_contents($root . '/queryra-ai-search.php');
check('the main plugin file enqueues no front-end script',
    (bool) preg_match('/wp_enqueue_script\(/', $main), false);

$live_src = file_get_contents($root . '/includes/class-queryra-live-search.php');
check('the one front-end script belongs to live search',
    strpos($live_src, 'js/live-search.js') !== false, true);
check('and it is reachable only behind the enabled gate',
    preg_match('/if \(Queryra_Live_Search::is_enabled\(\)\)\s*\{\s*new Queryra_Live_Search\(\);\s*\}/', $code), 1);
check('its hooks are attached in the constructor, so a disabled feature has none',
    preg_match('/public function __construct\(\)\s*\{\s*add_action/', $live_src), 1);

check('the Live Product Search line is still there',
    says($claims, 'Live Product Search'), true);
check('and it now says the feature is off by default',
    says($claims, 'Off by default; switch it on in Queryra'), true);
check('the front-end script sentence names both scripts',
    says($readme, 'Two scripts of its own can appear'), true);
check('and no longer says there is only one',
    says($readme, 'The only executable script it prints on the front end'), false);

echo "\n--- removed claim ⇄ the code fact behind it ---\n";

// 1. Variations are never records of their own: nothing in the plugin touches
//    product_variation or walks children.
check('code has no variation handling',
    (bool) preg_match('/product_variation|get_children\(|get_available_variations/', $code), false);
check('readme does not claim variation-specific SKUs are indexed',
    says($claims, 'variation-specific SKUs'), false);
check('readme states a variable product is one record',
    says($claims, 'indexed as one record'), true);

// 2. There is no boost UI. Sticky and featured only set margin 0.5 / 1.0, and the
//    engine does not read that value when it orders results.
check('code boosts only via the margin field',
    (bool) preg_match("/'margin'\s*=>/", $code), true);
check('readme does not promise Boost Controls', says($claims, 'Boost Controls'), false);
check('readme does not promise featured products rank higher',
    (bool) preg_match('/rank higher|boosted automatically|boost ranking/i', $claims), false);
check('README.md does not promise Boost Control', says($gh_claims, 'Boost Control'), false);

// 3. Shop pages never reach AI search — no context detection exists.
check('code never checks shop or product-archive context',
    (bool) preg_match('/is_shop\(|is_product_cat\(|is_product_taxonomy\(/', $code), false);
check('readme does not promise Smart Context Detection',
    says($claims, 'Smart Context Detection'), false);
check('README.md does not promise Smart Context Detection',
    says($gh_claims, 'Smart Context Detection'), false);

// 4. One integration file is loaded, and only with B2BKing active.
check('code has no B2BWoo support', says($code, 'b2bwoo'), false);
check('readme does not claim B2BWoo or manual B2B setups', says($claims, 'B2BWoo'), false);

// 5. Zero lines of code for these four plugins. They may be NAMED — a shop
// owner running them still wants to know where they stand — but only as
// plugins Queryra runs alongside, never as integrations. What makes that true
// is the lead-in sentence above the bullets, so the lead-in is checked first
// and checked by position: move those bullets back up under "confirmed
// integrations" and the claim is a lie again, with the bullet text unchanged.
foreach (array('TranslatePress', 'Weglot', 'Easy Affiliate') as $plugin) {
    check('code has no ' . $plugin . ' support', says($code, $plugin), false);
    check('readme still names ' . $plugin, says($claims, $plugin), true);
}
// MemberPress appears in code comments only (a content-hiding pattern note),
// never as an integration.
check('code has no MemberPress function or hook',
    (bool) preg_match('/(mepr_|MeprUser|memberpress\/)/i', $code), false);
check('readme still names MemberPress', says($claims, 'MemberPress'), true);

check('readme says plainly that it does not hook into them',
    says($claims, 'It does not hook into them'), true);
$lead_in  = strpos($claims, 'It does not hook into them');
$coded    = strpos($claims, '**B2B:**');
$uncoded  = strpos($claims, '**Multilingual:**');
check('the lead-in separates the coded integrations from the uncoded ones',
    $lead_in !== false && $coded !== false && $uncoded !== false
        && $coded < $lead_in && $lead_in < $uncoded, true);

// The four promises these bullets used to make. Each needs code that does not
// exist: a language-aware index, or anything that reads a membership rule.
foreach (array(
    'single unified semantic index',
    'multilingual semantic search',
    'semantic search across member-only content',
    'affiliate product search with custom fields',
) as $promise) {
    check('readme drops "' . $promise . '"', says($claims, $promise), false);
}
// Neither translation plugin keeps its translations in the post, so the
// bullets must not imply the index holds them.
check('readme does not promise indexed translations',
    says($claims, 'translations are indexed') || says($claims, 'translations indexed'), false);

// 6. No REST route anywhere; the last endpoint went in 1.5.0.
check('code registers no REST routes', says($code, 'register_rest_route'), false);
check('README.md does not advertise a REST API', says($gh_claims, 'REST API Ready'), false);

// 7. No filter touches the query before it is sent.
check('readme does not promise search query rewriting',
    says($claims, 'search query rewriting'), false);

// 8. A superlative about every competitor is not checkable by anyone.
check('readme makes no "no other plugin" claim',
    says($claims, 'No other WooCommerce AI search plugin'), false);

echo "\n--- every developer filter named in the readmes exists in the code ---\n";

preg_match_all('/`(queryra_[a-z_]+)`/', $claims . $gh_claims, $named);
$named = array_unique($named[1]);
$missing = array();
foreach ($named as $hook) {
    // Either the plugin applies it, or it attaches a default handler to it.
    if (!preg_match('/(apply_filters|add_filter)\(\s*[\'"]' . preg_quote($hook, '/') . '[\'"]/', $code)) {
        $missing[] = $hook;
    }
}
check('the readmes name at least four filters', count($named) >= 4, true);
check('no readme names a filter that does not exist', $missing, array());

echo "\n--- privacy section matches what sync actually sends ---\n";

check('sync skips password-protected posts', (bool) preg_match('/post_password\s*!==\s*\'\'/', $code), true);
check('privacy section says password-protected posts are not read',
    says($claims, 'password-protected'), true);

check('sync skips products excluded from search', says($code, "'exclude-from-search'"), true);
check('privacy section names the hidden-product exclusion',
    says($claims, 'hidden from search'), true);

check('sync sends a taxonomies field', (bool) preg_match("/'taxonomies'\s*=>/", $code), true);
check('privacy section lists custom taxonomies as sent',
    says($claims, 'Custom taxonomies: term names'), true);

check('sync sends custom-field and builder text', says($code, 'Queryra_Postmeta::get_content_for'), true);
check('privacy section lists custom-field text as sent',
    says($claims, 'Text held in custom fields'), true);

check('privacy section no longer claims the data is all publicly shown',
    says($claims, 'same data your site already shows publicly'), false);

echo "\n--- the front end is described exactly ---\n";

check('code prints a generator meta tag on every page', says($code, 'name="generator"'), true);
check('readme admits the generator tag', says($claims, '`generator` meta tag'), true);
check('code prints an inline script on B2BKing forms', says($code, 'output_loader_rebrand_script'), true);
check('readme admits the B2BKing inline script', says($claims, 'inline'), true);

echo "\n--- the navigation the readme tells owners to follow ---\n";

// add_menu_page puts Queryra at the top level of the admin menu, so there is
// nothing named Queryra under Settings. Both readmes used to send owners there.
check('the panel is a top-level menu, not a Settings subpage',
    (bool) preg_match('/add_menu_page\(/', $code), true);
check('nothing registers the panel under Settings',
    (bool) preg_match('/add_options_page\(|add_submenu_page\(\s*[\'"]options-general/', $code), false);
check('readme.txt never says "Settings → Queryra"',
    says($claims, 'Settings → Queryra'), false);
check('README.md never says "Settings → Queryra"',
    says($gh_claims, 'Settings → Queryra'), false);

echo "\n--- structured data is described where it actually appears ---\n";

// output_site_schema runs on every front-end page that is not a search or a
// 404, so "on search pages" understated it by the whole site.
check('code prints site-wide schema outside search pages',
    says($code, 'function output_site_schema'), true);
check('readme does not limit JSON-LD to search pages',
    says($claims, 'JSON-LD structured data on search pages'), false);
check('readme says the structured data can be switched off',
    says($claims, 'switchable'), true);
check('the setting it points at exists', says($code, 'queryra_output_schema'), true);

echo "\n--- the one step that actually turns AI search on ---\n";

// queryra_ai_search is added as '0' at activation and override_search() bails
// unless it is exactly '1'. Installation still leaves it off, and nothing turns
// it on by itself; what changed on 1 Dec 2026 is that step 4 of the wizard now
// offers a button, so the readme may name the wizard as a route to it. The
// claim being guarded is narrower than before and more useful: the switch is
// never written except in the handler behind that click.
$wizard = file_get_contents($root . '/includes/class-queryra-setup-wizard.php');
check('AI search ships off', (bool) preg_match("/add_option\('queryra_ai_search', '0'\)/", $code), true);

// The wizard reads the switch where it decides what step 4 may claim, and it
// calls the one shared writer from the click handler. Those are the only two
// mentions; anything else would be a path that enables AI search without being
// asked.
$wizard_code = preg_replace('/^\s*\/\/.*$/m', '', $wizard);
check('the wizard never writes the switch itself',
    strpos($wizard_code, "update_option('queryra_ai_search'"), false);
check('it reads it, to decide what step 4 is allowed to say',
    substr_count($wizard_code, "get_option('queryra_ai_search', '0') === '1'"), 1);

// Counted inside the handler, not over the file: the docblock above it names
// the same function in prose, which is the trap this suite keeps setting for
// itself.
check('and the write goes through the one shared function',
    substr_count(
        substr($wizard_code, strpos($wizard_code, 'public function ajax_enable_ai_search()')),
        'Queryra_Search::turn_ai_search_on()'
    ), 1);

// That function is the whole of it, for both buttons, and it refuses anyone
// without the capability.
check('exactly one place in the plugin writes it on',
    substr_count(preg_replace('/^\s*\/\/.*$/m', '', $code), "update_option('queryra_ai_search', '1')"), 1);
check('inside turn_ai_search_on()',
    (bool) preg_match("/function turn_ai_search_on\(\)\s*\{\s*if \(!current_user_can\('manage_options'\)\)/s", $code), true);

// Only a click reaches it. Neither hook that runs on its own schedule does.
$wizard_click = substr($wizard_code, strpos($wizard_code, 'function ajax_enable_ai_search('));
$wizard_click = substr($wizard_click, 0, strpos($wizard_click, 'function ajax_check_status('));
check('the click handler verifies a nonce',
    strpos($wizard_click, "check_ajax_referer('queryra_wizard', 'nonce', false)") !== false, true);
check('and the capability',
    strpos($wizard_click, "current_user_can('manage_options')") !== false, true);
check('an expired token gets a sentence, not a bare -1',
    strpos($wizard_click, "Turn it on in %s.") !== false, true);

check('the setup list names the enable step',
    says($claims, 'Enable Queryra AI Search'), true);

echo "\n--- indexing is not a background job ---\n";

// save_post syncs inline through a blocking request. Two scheduled events exist
// and neither indexes anything: the one-off index cleanup, and (25 Dec 2026) one
// statistics request asking whether an index last seen empty still is.
check('auto-sync hangs off save_post', (bool) preg_match("/add_action\('save_post'/", $code), true);
check('the only cron hook named inline is the index cleanup',
    array_values(array_unique(array_merge(array(), (function () use ($code) {
        preg_match_all("/wp_schedule(?:_single)?_event\([^,]+,\s*'([a-z_]+)'/", $code, $m);
        return $m[1];
    })()))), array('queryra_index_cleanup'));
check('and the other one is the recheck, scheduled in one place',
    substr_count($code, 'wp_schedule_single_event(time(), self::RECHECK_HOOK)'), 1);
check('readme does not claim background indexing',
    says($claims, 'Indexing happens in the background'), false);

echo "\n--- the search request carries more than the query ---\n";

check('search() sends a limit and filter_ pairs',
    (bool) preg_match("/'limit'\s*=>/", $code) && says($code, "'filter_' . \$dimension"), true);
check('privacy no longer says only the query text is sent',
    says($claims, 'only the query text is sent'), false);
check('privacy names the filter values', says($claims, '`filter_*` scope values'), true);

echo "\n--- the status ping is a channel of its own ---\n";

check('the status call sends key, install id and plugin type',
    says($code, 'build_status_params'), true);
check('the referral case sends the site URL', says($code, "':ref='"), true);
check('privacy discloses the status call', says($claims, '**Account status:**'), true);

echo "\n--- the analytics list matches the payload ---\n";

foreach (array('environment', 'indexable_count', 'timestamp') as $field) {
    check('payload carries ' . $field, (bool) preg_match("/'" . $field . "'\s*=>/", $code), true);
}
check('payload carries per-event meta', (bool) preg_match('/payload\[.meta.\]\s*=/', $code), true);
check('privacy mentions the indexable count', says($claims, 'how many of them are indexable'), true);
check('privacy mentions the environment guess', says($claims, 'local, staging or production'), true);
check('privacy mentions the error detail', says($claims, 'what went wrong'), true);
// The redactor strips IPs, hosts, ports — and now the paths its own comment
// always claimed it did. tests/test-point-20-redact-paths.php runs the
// regexes against real error text; this only holds the readme to them.
check('the redactor strips ip, host and port',
    (bool) preg_match('/\[ip\]/', $code) && (bool) preg_match('/\[host\]/', $code), true);
check('the redactor strips file paths too', (bool) preg_match('/\[path\]/', $code), true);
check('privacy counts file paths among what is removed',
    says($claims, 'ports and file paths'), true);
check('privacy no longer admits a surviving path',
    says($claims, 'a file path can still appear'), false);

echo "\n--- the free plan has a window that closes ---\n";

check('the plugin knows a plan-limit refusal code', says($code, 'FREE_PLAN_WINDOW_CLOSED'), true);
check('readme does not say one key covers everything',
    says($claims, 'covers everything'), false);
check('readme names the monthly allowance', says($claims, 'monthly search allowance'), true);

echo "\n--- the builder extractors read named keys, not everything ---\n";

check('extraction is gated on a key allowlist',
    (bool) preg_match('/ELEMENTOR_TEXT_KEYS/', $code) && (bool) preg_match('/in_array\(\$key, \$keys, true\)/', $code), true);
check('readme does not claim it reads everything visitors see',
    says($claims, 'everything your visitors see'), false);

echo "\n--- the meta filter appends text, it does not pick fields ---\n";

// apply_filters('queryra_indexable_meta_content', $combined, $post_id) hands a
// developer the text already extracted; there is no field list to pass.
check('the filter receives extracted text and a post id',
    (bool) preg_match("/apply_filters\('queryra_indexable_meta_content', \\\$combined, \\\$post_id\)/", $code), true);
check('readme does not say the filter picks which fields to index',
    says($claims, 'to specify which fields to index'), false);

// Point 1 stopped the import from taking everything.
check('the import path applies the indexability rule', says($code, 'is_indexable'), true);
check('readme does not claim the import syncs all products',
    says($claims, 'syncs all WooCommerce products'), false);

printf("\n%d passed, %d failed\n", $GLOBALS['q_pass'], $GLOBALS['q_fail']);
exit($GLOBALS['q_fail'] > 0 ? 1 : 0);
