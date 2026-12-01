<?php
/**
 * The anonymous install id must survive both deactivation and uninstall.
 *
 * queryra_instance_id is how the backend recognises a REINSTALL and an owner
 * who moved a key from staging to production. If a future cleanup pass adds it
 * to uninstall.php's junk list, one site silently forks into two unrelated
 * installs and that history is gone — nothing in the plugin would complain,
 * and no existing test covered it. Hence this file: a standing guard, not a
 * one-off check. Rafał's rule, 23.11.2026.
 *
 * Static analysis over the source: no WordPress, no execution.
 */
require_once __DIR__ . '/wp-stubs.php';

$root        = dirname(__DIR__);
$uninstall   = file_get_contents($root . '/uninstall.php');
$main        = file_get_contents($root . '/queryra-ai-search.php');
$files       = array_merge(
    array($root . '/queryra-ai-search.php', $root . '/uninstall.php'),
    glob($root . '/includes/*.php'),
    glob($root . '/includes/integrations/*.php')
);

echo "--- the junk list in uninstall.php ---\n";

// Every option name inside $options = array( ... );
preg_match('/\$options\s*=\s*array\((.*?)\n    \);/s', $uninstall, $m);
$deleted = array();
if (!empty($m[1])) {
    preg_match_all("/'([a-z0-9_]+)'/", $m[1], $names);
    $deleted = $names[1];
}

check('the junk list was found and is not empty', count($deleted) > 20, true);
check('queryra_instance_id is NOT deleted on uninstall',
    in_array('queryra_instance_id', $deleted, true), false);
check('the API key is NOT deleted on uninstall',
    in_array('queryra_api_key', $deleted, true), false);

echo "\n--- the comment and the code say the same thing ---\n";

// The "NOT removed (kept on purpose)" comment lists what must stay. Every name
// in it has to be absent from the junk list, or the comment is a lie.
preg_match('/NOT removed \(kept on purpose\)(.*?)\$options\s*=/s', $uninstall, $c);
preg_match_all('/queryra_[a-z0-9_]+/', isset($c[1]) ? $c[1] : '', $kept);
$kept = array_unique($kept[0]);

check('the kept list in the comment was found', count($kept) > 5, true);
check('queryra_instance_id is named in the kept list',
    in_array('queryra_instance_id', $kept, true), true);
check('nothing is in both lists at once',
    array_values(array_intersect($kept, $deleted)), array());

check('the file head explains WHY the id stays',
    (bool) preg_match('/queryra_instance_id.*?(reinstall|re-install)/s', $uninstall), true);
check('the file head names the staging → production move',
    (bool) preg_match('/staging/i', $uninstall), true);

echo "\n--- nothing anywhere deletes the id ---\n";

$deleters = array();
foreach ($files as $file) {
    $src = file_get_contents($file);
    if (preg_match_all('/delete_(?:site_)?option\(\s*[\'"]queryra_instance_id[\'"]/', $src, $hits)) {
        $deleters[] = basename($file) . ' ×' . count($hits[0]);
    }
}
check('no delete_option() call targets the id', $deleters, array());

// A wildcard DELETE over wp_options could take the id with it. Every raw
// delete in this plugin must stay inside the search-transient namespace.
$wild = array();
foreach ($files as $file) {
    $src = file_get_contents($file);
    if (!preg_match_all('/DELETE FROM \{\$wpdb->options\}(.*?)(?:";|\n\s*\)\;|\n\s*"\))/s', $src, $stmts)) {
        continue;
    }
    foreach ($stmts[1] as $where) {
        preg_match_all("/LIKE\s*'([^']+)'/", $where, $patterns);
        foreach ($patterns[1] as $pattern) {
            if (strpos($pattern, '_transient_queryra_search_') !== 0
                && strpos($pattern, '_transient_timeout_queryra_search_') !== 0) {
                $wild[] = basename($file) . ': ' . $pattern;
            }
        }
        if (empty($patterns[1])) {
            $wild[] = basename($file) . ': DELETE with no LIKE pattern';
        }
    }
}
check('every raw option DELETE is limited to search transients', $wild, array());

echo "\n--- deactivation touches one flag and nothing else ---\n";

preg_match('/public function deactivate\(\)(.*?)\n    \}/s', $main, $d);
preg_match_all('/delete_option\(\s*[\'"]([a-z0-9_]+)[\'"]/', isset($d[1]) ? $d[1] : '', $dd);
check('deactivate() was found', isset($d[1]) && strlen($d[1]) > 100, true);
check('deactivate() deletes only the setup-survey flag',
    $dd[1], array('queryra_site_profile_done'));

echo "\n--- the id is written once, and only when missing ---\n";

$writers = array();
foreach ($files as $file) {
    $src = file_get_contents($file);
    $n   = preg_match_all('/update_option\(\s*[\'"]queryra_instance_id[\'"]/', $src, $hits);
    if ($n) {
        $writers[basename($file)] = $n;
    }
}
check('exactly one place writes the id',
    $writers, array('class-queryra-analytics.php' => 1));

$analytics = file_get_contents($root . '/includes/class-queryra-analytics.php');
preg_match('/private static function get_instance_id\(\)(.*?)\n    \}/s', $analytics, $g);
$body = isset($g[1]) ? $g[1] : '';
check('the write sits behind an empty() guard, so it never regenerates',
    (bool) preg_match('/if\s*\(\s*empty\(\$instance_id\)\s*\)\s*\{[^}]*update_option\(\s*[\'"]queryra_instance_id[\'"]/s', $body),
    true);

printf("\n%d passed, %d failed\n", $GLOBALS['q_pass'], $GLOBALS['q_fail']);
exit($GLOBALS['q_fail'] > 0 ? 1 : 0);
