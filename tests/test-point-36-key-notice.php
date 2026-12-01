<?php
/**
 * Point 36, the fix inside the mechanism — a key that stops working must say so.
 *
 * queryra_api_key_notified_hash exists so one validation result is announced once
 * instead of on every page load. The hash it keyed on was md5($key) ALONE, computed
 * before the success/failure branch and written identically by both branches. So:
 *
 *   key K validates          -> hash H stored, success notice shown, notified_hash = H
 *   key K later stops working -> hash H again, equals notified_hash, notice SUPPRESSED
 *
 * The owner was never told, on any screen, that their key had died — while two comments
 * in the file claimed a flipped status would produce a different hash. This is the same
 * silent-failure class the notices channel exists to close, sitting in the mechanism one
 * would naively have reused for it.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

echo "--- the hash covers the outcome, not just the key ---\n";

$ok   = Queryra_Search::key_validation_hash('sk_test_same_key', true);
$fail = Queryra_Search::key_validation_hash('sk_test_same_key', false);

check('a success and a failure on ONE key differ', $ok === $fail, false);
check('the same key and outcome are stable',
    Queryra_Search::key_validation_hash('sk_test_same_key', true), $ok);
check('a different key differs too',
    Queryra_Search::key_validation_hash('sk_test_other_key', true) === $ok, false);
check('it is still a plain md5, so stored values stay the same shape',
    (bool) preg_match('/^[a-f0-9]{32}$/', $ok), true);

echo "\n--- and the renderer therefore speaks when the key dies ---\n";

/**
 * Drive the real renderer and report whether it printed anything.
 *
 * The hashes come from the production derivation above, never from a copy of the
 * formula written here — otherwise this would assert that my arithmetic matches my
 * arithmetic.
 */
function notice_output($level, $message, $key, $is_ok, $notified_hash) {
    $GLOBALS['q_options']['queryra_api_key_validation'] = array(
        'level'        => $level,
        'message'      => $message,
        'validated_at' => 1795435200,
        'key_hash'     => Queryra_Search::key_validation_hash($key, $is_ok),
    );
    $GLOBALS['q_options']['queryra_api_key_notified_hash'] = $notified_hash;
    $GLOBALS['q_screen_id'] = 'toplevel_page_queryra-search';

    $plugin = Queryra_Search::get_instance();
    ob_start();
    $plugin->maybe_render_api_key_notice();
    return trim(ob_get_clean());
}

queryra_reset();

$key = 'sk_test_same_key';

// The owner's key validated, and the success was announced once.
$shown = notice_output('success', 'API key verified successfully.', $key, true, '');
check('a fresh success is announced', $shown !== '', true);

$already = Queryra_Search::key_validation_hash($key, true);
$again   = notice_output('success', 'API key verified successfully.', $key, true, $already);
check('and is not repeated on the next page load', $again, '');

// Now the SAME key stops working. This is the case that was silent.
$dead = notice_output('error', 'Invalid API key.', $key, false, $already);
check('the same key going bad IS announced', $dead !== '', true);
check('and it is announced as an error', strpos($dead, 'notice-error') !== false, true);
check('with the reason in it', strpos($dead, 'Invalid API key') !== false, true);

echo "\n--- the server's words go through the same gauntlet as the notices channel ---\n";

$tagged = notice_output('error', 'Invalid <script>alert(1)</script> key', $key, false, '');
check('no script tag survives', strpos($tagged, '<script'), false);

$huge = notice_output('error', str_repeat('a', 2500), $key, false, '');
check('2500 bytes of prose do not reach the screen',
    strpos($huge, str_repeat('a', 400)), false);
check('but the box still carries a readable reason',
    strpos($huge, 'not readable') !== false, true);

echo "\n--- and it no longer prints on every screen in wp-admin ---\n";

$GLOBALS['q_options']['queryra_api_key_validation'] = array(
    'level' => 'error', 'message' => 'Invalid API key.',
    'validated_at' => 1795435200,
    'key_hash' => Queryra_Search::key_validation_hash($key, false),
);
$GLOBALS['q_options']['queryra_api_key_notified_hash'] = '';

function on_screen($screen_id) {
    $GLOBALS['q_screen_id'] = $screen_id;
    $GLOBALS['q_options']['queryra_api_key_notified_hash'] = '';
    $plugin = Queryra_Search::get_instance();
    ob_start();
    $plugin->maybe_render_api_key_notice();
    return trim(ob_get_clean()) !== '';
}

check('Queryra\'s own screen', on_screen('toplevel_page_queryra-search'), true);
check('the dashboard',         on_screen('dashboard'), true);
check('the post editor is no longer a place for this', on_screen('post'), false);
check('nor the plugins list',                          on_screen('plugins'), false);
check('nor the media library',                         on_screen('upload'), false);
check('nor the Connectors screen the overlay owns',    on_screen('settings_page_connectors'), false);
check('nor the Connectors screen id WordPress really uses', on_screen('options-connectors'), false);

// The overlay that owns that screen. Until the WordPress 7.2 testing round it
// matched four screen ids and a page=connectors URL, and core uses none of
// them: the screen is served from wp-admin/options-connectors.php, so its id
// is 'options-connectors' and the URL carries no page= argument. Measured with
// a probe on a live 7.2-RC3 site, and the same file exists in 7.0 and 7.1 —
// so the overlay had never rendered on any released WordPress.
echo "\n--- the Connectors overlay, on the screen that actually exists ---\n";

function overlay_on($screen_id, $uri = '/wp-admin/options-connectors.php') {
    $GLOBALS['q_screen_id'] = $screen_id;
    $_SERVER['REQUEST_URI'] = $uri;
    $plugin = Queryra_Search::get_instance();
    ob_start();
    $plugin->render_connectors_floating_notice();
    return trim(ob_get_clean()) !== '';
}

check('the real screen id renders it',  overlay_on('options-connectors'), true);
check('and it carries the status element',
    (function () {
        $GLOBALS['q_screen_id'] = 'options-connectors';
        $_SERVER['REQUEST_URI'] = '/wp-admin/options-connectors.php';
        ob_start();
        Queryra_Search::get_instance()->render_connectors_floating_notice();
        return strpos(ob_get_clean(), 'id="queryra-connectors-floating-notice"') !== false;
    })(), true);
check('the legacy ids still work, in case the screen moves again',
    overlay_on('settings_page_connectors'), true);
check('a page=connectors URL still works too',
    overlay_on('some_other_screen', '/wp-admin/admin.php?page=connectors'), true);

check('but it stays off the dashboard',   overlay_on('dashboard', '/wp-admin/'), false);
check('off the post editor',              overlay_on('post', '/wp-admin/post.php?post=1&action=edit'), false);
check('off the plugins list',             overlay_on('plugins', '/wp-admin/plugins.php'), false);
check("and off Queryra's own screen",
    overlay_on('toplevel_page_queryra-search', '/wp-admin/admin.php?page=queryra-search'), false);

queryra_summary();
