<?php
/**
 * Point 21 — nothing automatic leaves an install that has never connected.
 *
 * The rule: automatic events (activation, deactivation, wizard opened, error
 * reports) wait for a working API key. The two things a PERSON fills in and
 * submits — the site-profile answer and the deactivation survey answer — go
 * out whatever the key state is, because whoever sent them asked for that.
 * Declining to answer is not a submission, so a skip is automatic.
 *
 * Three properties are easy to get wrong and are therefore tested by
 * execution, not by reading the source:
 *
 *  1. The owner's own "Recent issues" list must still fill up. report_error()
 *     calls track() and then remember_error(); only the first is gated.
 *  2. The gate must latch. Derived live from queryra_api_key_validation it
 *     would close again the moment a key expired — silencing an install
 *     exactly when its errors matter.
 *  3. A held-back one-shot event must be DEFERRED, not spent. The markers for
 *     activation, wizard-opened and first-search were written whether or not
 *     anything was sent, which would have dropped those events for good.
 */

// --- the telemetry transport, recorded -------------------------------------
if (!function_exists('wp_safe_remote_post')) {
    function wp_safe_remote_post($url, $args = array()) {
        $GLOBALS['q_sent'][] = json_decode(isset($args['body']) ? $args['body'] : '{}', true);
        return array('code' => 200, 'body' => '{}');
    }
}
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4() { return 'aaaaaaaa-bbbb-cccc-dddd-' . substr(md5(uniqid('', true)), 0, 12); }
}
if (!function_exists('get_bloginfo')) {
    function get_bloginfo($what = '') { return '6.9'; }
}
if (!function_exists('wp_count_posts')) {
    function wp_count_posts($type = 'post') { return (object) array('publish' => 0); }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key)); }
}
if (!function_exists('post_type_exists')) {
    function post_type_exists($type) { return true; }
}
/** The real handlers end with wp_send_json_*, which exits; this stands in. */
class Queryra_Json_Sent extends Exception {}
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($action = -1, $query_arg = false, $stop = true) { return true; }
}
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($data = null) { throw new Queryra_Json_Sent('success'); }
}
if (!function_exists('wp_send_json_error')) {
    function wp_send_json_error($data = null) {
        $GLOBALS['q_json_error'] = $data;
        throw new Queryra_Json_Sent('error');
    }
}
if (!function_exists('absint')) {
    function absint($n) { return abs((int) $n); }
}
if (!function_exists('site_url')) {
    function site_url($path = '') { return 'https://example.com' . $path; }
}
if (!function_exists('get_object_taxonomies')) {
    function get_object_taxonomies($post_type, $output = 'names') { return array(); }
}

require_once __DIR__ . '/bootstrap-plugin.php';

$GLOBALS['q_sent'] = array();

/** Telemetry requests made since the last scene(). */
function sent() { return count($GLOBALS['q_sent']); }

/** A fresh install state, with the telemetry log cleared. */
function scene($options = array()) {
    queryra_reset($options);
    $GLOBALS['q_sent'] = array();
}

echo "--- an install that never connected sends nothing automatic ---\n";

scene();
check('activation is held back',    Queryra_Analytics::track('plugin_activated'), false);
check('deactivation is held back',  Queryra_Analytics::track('plugin_deactivated'), false);
check('wizard-opened is held back', Queryra_Analytics::track('wizard_opened'), false);
check('first-search is held back',  Queryra_Analytics::track('first_search'), false);
check('nothing left the site', sent(), 0);
check('and no install id was minted',
    isset($GLOBALS['q_options']['queryra_instance_id']), false);

// A stored key is not a working key: the failing validation of a wrong key is
// the one error class that only ever happens before a working key, and it goes
// quiet. The owner still gets told, by the notice and the list below.
scene(array('queryra_api_key' => 'sk_live_wrongkey'));
check('a stored but unvalidated key does not open the gate',
    Queryra_Analytics::track('error_reported', array('category' => 'key_validation')), false);
check('still nothing on the wire', sent(), 0);

echo "\n--- but the owner's own issue list still fills up ---\n";

scene();
Queryra_Analytics::report_error(array(
    'category' => 'sync',
    'code'     => 'http_500',
    'error'    => 'Records endpoint said 500',
));
check('no event left the site', sent(), 0);
$log = get_option('queryra_recent_errors', array());
check('one entry was written locally', count($log), 1);
check('with its category', $log[0]['category'], 'sync');
check('and its text', $log[0]['message'], 'Records endpoint said 500');

echo "\n--- a successful validation opens the gate, and keeps it open ---\n";

scene(array('queryra_api_key' => 'sk_live_goodkey'));
Queryra_Analytics::mark_connected();
check('the latch is recorded', (bool) get_option(Queryra_Analytics::CONNECTED_OPTION), true);
check('and the next automatic event goes out',
    Queryra_Analytics::track('plugin_activated'), true);
check('once', sent(), 1);

// Property 2: expiry must not re-close it.
$GLOBALS['q_options']['queryra_api_key_validation'] = array('level' => 'error', 'validated_at' => time());
check('an expired key still reports its errors',
    Queryra_Analytics::track('error_reported', array('category' => 'search')), true);
unset($GLOBALS['q_options']['queryra_api_key_validation']);
unset($GLOBALS['q_options']['queryra_api_key']);
check('and a cleared key still reports its deactivation',
    Queryra_Analytics::track('plugin_deactivated'), true);

echo "\n--- an install already connected before this release needs no migration ---\n";

// No latch option anywhere — only the validation state every connected
// install already has on disk.
scene(array(
    'queryra_api_key'            => 'sk_live_goodkey',
    'queryra_api_key_validation' => array('level' => 'success', 'validated_at' => time()),
));
check('the gate reads the existing success', Queryra_Analytics::install_is_connected(), true);
check('and latches it on first sight',
    (bool) get_option(Queryra_Analytics::CONNECTED_OPTION), true);
check('so the event goes out', Queryra_Analytics::track('plugin_activated'), true);

scene(array(
    'queryra_api_key'            => 'sk_live_wrongkey',
    'queryra_api_key_validation' => array('level' => 'error', 'validated_at' => time()),
));
check('a recorded failure does not open it', Queryra_Analytics::install_is_connected(), false);
check('and nothing is latched',
    isset($GLOBALS['q_options'][Queryra_Analytics::CONNECTED_OPTION]), false);

echo "\n--- what a person submits is not held back ---\n";

scene();
check('a typed site-profile answer is sent',
    Queryra_Analytics::track('site_profile', array('qualification_status' => 'submitted'), true), true);
check('it is what mints the install id on a keyless install',
    strlen((string) get_option('queryra_instance_id')) > 0, true);
check('a survey answer is sent',
    Queryra_Analytics::track('deactivation_feedback', array('reason' => 'too_expensive'), true), true);
check('two requests, both of them the person\'s own', sent(), 2);

// Rafał's decision: declining to answer before connecting sends nothing.
check('declining to answer is NOT a submission',
    Queryra_Analytics::track('site_profile', array('qualification_status' => 'skipped')), false);
check('so a skip adds nothing to the wire', sent(), 2);
check('and a user-sent event does not latch the install either',
    isset($GLOBALS['q_options'][Queryra_Analytics::CONNECTED_OPTION]), false);

echo "\n--- through the wizard's own handler, on a keyless install ---\n";

/** Runs the real AJAX handler to completion. */
function wizard_site_profile($post) {
    $_POST  = $post;
    $wizard = new Queryra_Setup_Wizard();
    try {
        $wizard->ajax_save_site_profile();
    } catch (Queryra_Json_Sent $e) {
        // The handler finished; wp_send_json_* exits in production.
    }
    $_POST = array();
}

scene();
wizard_site_profile(array('skipped' => '1', 'source' => 'wizard', 'nonce' => 'x'));
check('skipping sends nothing', sent(), 0);
check('and mints no install id', isset($GLOBALS['q_options']['queryra_instance_id']), false);
check('but it is still recorded, so the question is not asked twice',
    (bool) get_option('queryra_site_profile_done'), true);

scene();
wizard_site_profile(array(
    'site_profile' => 'store',
    'expectations' => array('sell_more'),
    'source'       => 'wizard',
    'nonce'        => 'x',
));
check('an answer is sent', sent(), 1);
check('as one site_profile event', $GLOBALS['q_sent'][0]['event'], 'site_profile');
check('marked as submitted', $GLOBALS['q_sent'][0]['meta']['qualification_status'], 'submitted');
check('carrying the answer', $GLOBALS['q_sent'][0]['meta']['site_profile'], 'store');

echo "\n--- the opt-out is the stronger statement and covers those two as well ---\n";

// The constant is process-wide, so this scene runs in its own PHP process.
$optout = shell_exec(
    escapeshellarg(PHP_BINARY) . ' -r '
    . escapeshellarg(
        'define("QUERYRA_DISABLE_ANALYTICS", true);'
        . 'function wp_safe_remote_post($u, $a = array()) { $GLOBALS["q_sent"][] = 1; }'
        . 'function wp_generate_uuid4() { return "x"; }'
        . 'require "' . dirname(__DIR__) . '/tests/wp-stubs.php";'
        . 'require "' . dirname(__DIR__) . '/includes/class-queryra-analytics.php";'
        . 'queryra_reset(array("queryra_key_connected_at" => time()));'
        . '$GLOBALS["q_sent"] = array();'
        . '$a = Queryra_Analytics::track("plugin_activated") ? 1 : 0;'
        . '$b = Queryra_Analytics::track("site_profile", array(), true) ? 1 : 0;'
        . 'echo $a . $b . count($GLOBALS["q_sent"]);'
    ) . ' 2>&1'
);
check('with QUERYRA_DISABLE_ANALYTICS nothing goes out at all, user-sent included',
    trim((string) $optout), '000');

echo "\n--- a held-back one-shot event is deferred, not spent ---\n";

scene(array('queryra_pending_activation_event' => 1));
$plugin = Queryra_Search::get_instance();
$plugin->maybe_send_activation_event();
check('nothing is sent while the install is unconnected', sent(), 0);
check('and the flag is still there', (bool) get_option('queryra_pending_activation_event'), true);

Queryra_Analytics::mark_connected();
$plugin->maybe_send_activation_event();
check('once a key works the activation is reported', sent(), 1);
check('it is the activation event', $GLOBALS['q_sent'][0]['event'], 'plugin_activated');
check('and the flag is spent', (bool) get_option('queryra_pending_activation_event'), false);

$plugin->maybe_send_activation_event();
check('never twice', sent(), 1);

echo "\n--- the other two markers follow the same rule ---\n";

$wizard = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');
check('the wizard sets its 24h marker only when the event went out',
    (bool) preg_match(
        '/if \(Queryra_Analytics::track\(.wizard_opened.\)\) \{\s*set_transient\(.queryra_wizard_opened_tracked./',
        $wizard
    ), true);

$search = file_get_contents(__DIR__ . '/../includes/class-queryra-search.php');
check('the first-search marker is written only when the event went out',
    (bool) preg_match(
        '/if \(Queryra_Analytics::track\(.first_search.\)\) \{\s*update_option\(.queryra_first_search_tracked./',
        $search
    ), true);

echo "\n--- only what a person submits may claim to be user-sent ---\n";

/**
 * Every Queryra_Analytics::track() call in the plugin, with the arguments it
 * passes. Balanced-paren scan rather than a regex, because the meta argument
 * is an array literal full of parentheses and commas.
 */
function track_call_sites() {
    $root  = dirname(__DIR__);
    $files = array_merge(
        array($root . '/queryra-ai-search.php'),
        glob($root . '/includes/*.php'),
        glob($root . '/includes/integrations/*.php')
    );

    $calls = array();
    foreach ($files as $file) {
        $src    = file_get_contents($file);
        $needle = 'Queryra_Analytics::track(';
        $from   = 0;
        while (($at = strpos($src, $needle, $from)) !== false) {
            $i     = $at + strlen($needle);
            $depth = 1;
            $quote = '';
            $len   = strlen($src);
            while ($i < $len && $depth > 0) {
                $c = $src[$i];
                if ($quote !== '') {
                    if ($c === '\\') { $i += 2; continue; }
                    if ($c === $quote) { $quote = ''; }
                } elseif ($c === "'" || $c === '"') {
                    $quote = $c;
                } elseif ($c === '(' || $c === '[') {
                    $depth++;
                } elseif ($c === ')' || $c === ']') {
                    $depth--;
                }
                $i++;
            }
            $args    = substr($src, $at + strlen($needle), $i - $at - strlen($needle) - 1);
            $calls[] = array(
                'file'      => basename($file),
                'event'     => preg_match("/^\s*'([a-z_]+)'/", $args, $m) ? $m[1] : '(dynamic)',
                'user_sent' => (bool) preg_match('/,\s*true\s*$/s', $args),
            );
            $from = $i;
        }
    }
    return $calls;
}

$calls     = track_call_sites();
$user_sent = array();
foreach ($calls as $call) {
    if ($call['user_sent']) {
        $user_sent[] = $call['file'] . ':' . $call['event'];
    }
}
sort($user_sent);

check('every track() call site was found', count($calls) >= 8, true);
printf("      (%d track() call sites; user-sent: %s)\n", count($calls), implode(', ', $user_sent));
check('exactly the three a person submits from are marked user-sent', $user_sent, array(
    'class-queryra-admin.php:site_profile',
    'class-queryra-deactivation-survey.php:deactivation_feedback',
    'class-queryra-setup-wizard.php:site_profile',
));
check('report_error never claims to be user-sent',
    (bool) preg_match(
        '/self::track\(.error_reported., \$meta\);/',
        file_get_contents(__DIR__ . '/../includes/class-queryra-analytics.php')
    ), true);

echo "\n--- and the gate sits above the install id, not below it ---\n";

$analytics = file_get_contents(__DIR__ . '/../includes/class-queryra-analytics.php');
$gate_at   = strpos($analytics, 'if (!$user_initiated && !self::install_is_connected())');
$id_at     = strpos($analytics, "'instance_id'        => self::get_instance_id()");
check('both are where they are expected to be', $gate_at !== false && $id_at !== false, true);
check('the gate comes first', $gate_at < $id_at, true);
check('the opt-out comes before the gate',
    strpos($analytics, 'QUERYRA_DISABLE_ANALYTICS') < $gate_at, true);

echo "\n--- no key, no outbound work (point 21 item 2) ---\n";

scene(array('queryra_ai_search' => '1'));   // switched on, no key
$sync   = new Queryra_Sync();
$result = $sync->sync_posts(array(1, 2, 3));
check('the import refuses before building a record', $result['success'], false);
check('and says why', $result['message'], 'API key is required');
check('without reporting a malfunction', sent(), 0);

// And through the handler the Import button actually calls.
scene();
$GLOBALS['q_json_error'] = null;
$_POST = array('nonce' => 'x', 'offset' => 0, 'batch_size' => 50);
try {
    (new Queryra_Sync())->ajax_sync_batch();
} catch (Queryra_Json_Sent $e) {
    // handler finished
}
$_POST = array();
check('pressing Import with no key is refused', (bool) $GLOBALS['q_json_error'], true);
check('with a sentence that says what to do',
    (bool) preg_match('/API key in Settings first/', $GLOBALS['q_json_error']['message']), true);
check('and no error event is sent for it', sent(), 0);

/** The little of WP_Query that override_search() touches. */
class Gate_Query {
    private $vars;
    public function __construct($term) { $this->vars = array('s' => $term, 'paged' => 1); }
    public function is_main_query() { return true; }
    public function is_search()     { return true; }
    public function get($k)         { return isset($this->vars[$k]) ? $this->vars[$k] : ''; }
    public function set($k, $v)     { $this->vars[$k] = $v; }
}

/** Counts what the frontend asks the API for. */
class Gate_API {
    public $searches = 0;
    public function search($query, $limit = 20, $filters = array()) {
        $this->searches++;
        return array('results' => array(array('id' => 'wp-11', 'score' => 0.9)));
    }
}

function search_with_counting_api() {
    $search = new Queryra_Search_Integration();
    $prop   = new ReflectionProperty('Queryra_Search_Integration', 'api');
    $prop->setAccessible(true);
    $fake = new Gate_API();
    $prop->setValue($search, $fake);
    return array($search, $fake);
}

// AI search can be switched on with no key — nothing in the panel stops that.
scene(array(
    'queryra_ai_search'      => '1',
    'queryra_cache_duration' => 3600,
    'queryra_cache_version'  => 1,
    'queryra_post_types'     => array('post'),
));
$GLOBALS['q_is_admin'] = false;
list($frontend, $api) = search_with_counting_api();
$frontend->override_search(new Gate_Query('running shoes'));
check('a visitor search on a keyless install asks nothing', $api->searches, 0);
check('and reports nothing', sent(), 0);
check('and arms no outage cache', isset($GLOBALS['q_transients']['queryra_api_down']), false);

// Control: the guard must be a key check, not an unconditional return.
$GLOBALS['q_options']['queryra_api_key'] = 'sk_live_goodkey';
$frontend->override_search(new Gate_Query('running shoes'));
check('with a key the same search does ask', $api->searches, 1);

echo "\n--- and the readme says all of this, in both directions ---\n";

$readme = file_get_contents(__DIR__ . '/../readme.txt');
$code   = file_get_contents(__DIR__ . '/../includes/class-queryra-analytics.php')
        . file_get_contents(__DIR__ . '/../includes/class-queryra-deactivation-survey.php');

/**
 * Substring search over the readme with its hard wrapping flattened, so a
 * needle can be written as a sentence reads rather than as the file wraps it.
 */
function readme_says($readme, $needle) {
    return stripos(preg_replace('/\s+/', ' ', $readme), preg_replace('/\s+/', ' ', $needle)) !== false;
}

// Each claim is paired with the code fact that makes it true, so the pair
// fails in both directions: drop the gate and the readme is lying, drop the
// sentence and the readme is hiding something that favours it.
check('readme states the unconfigured case',
    readme_says($readme, 'nothing leaves your site on its own'), true);
check('and the code has the gate that makes it true',
    (bool) preg_match('/!\$user_initiated && !self::install_is_connected\(\)/', $code), true);

check('readme says the latch does not reopen on expiry',
    readme_says($readme, 'even if that key later expires'), true);
check('and the code latches in a durable option',
    (bool) preg_match("/const CONNECTED_OPTION = 'queryra_key_connected_at'/", $code), true);

check('readme says the local list fills up anyway',
    readme_says($readme, '"Recent issues" list on your site whether or not anything is sent'), true);
check('and report_error still writes it after the gated send',
    (bool) preg_match('/self::track\(.error_reported., \$meta\);\s*self::remember_error\(\$meta\);/', $code), true);

check('readme says no install id exists until the first report',
    readme_says($readme, 'created by the first'), true);

check('readme says the opt-out also covers what you submit',
    readme_says($readme, 'you submit yourself included'), true);

check('readme discloses the support e-mail copy',
    readme_says($readme, 'e-mailed to our support address'), true);
check('and the survey really sends one',
    (bool) preg_match('/wp_mail\(/', $code), true);

check('readme no longer claims deactivation stops everything',
    readme_says($readme, 'Deactivate the plugin to stop all data transmission'), false);

queryra_summary();
