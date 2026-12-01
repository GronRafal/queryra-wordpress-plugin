<?php
/**
 * Point 20 — a file path is machine identity, so it must not travel either.
 *
 * The redactor's own comment already claimed paths were treated as identifying.
 * They were not: nothing in it matched a path, so
 * "/home/<account>/public_html/..." left verbatim — the hosting account name,
 * the directory layout, sometimes a backup filename. Worse, the HOST rule
 * mangled the one harmless part: "class-queryra-api.php" ends in something
 * shaped exactly like a domain, so it became "[host]" while the whole tree in
 * front of it stayed. The readme was honest about it ("a file path can still
 * appear in it"); this test is what lets that sentence come back out.
 *
 * Executed, not grepped: the regexes are the whole fix, so the test runs them.
 */
require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../includes/class-queryra-analytics.php';

function says($haystack, $needle) {
    return stripos($haystack, $needle) !== false;
}

function redact($text) {
    $ref = new ReflectionMethod('Queryra_Analytics', 'redact_identifiers');
    $ref->setAccessible(true);
    return $ref->invoke(null, $text);
}

echo "--- an absolute path goes out whole ---\n";

$plugin_file = '/var/www/html/wp-content/plugins/queryra-ai-search/includes/class-queryra-api.php';
check('a plugin path is replaced, not trimmed', redact($plugin_file), '[path]');
check('no directory name survives it',
    (bool) preg_match('#(var|www|wp-content|plugins|includes)#', redact($plugin_file)), false);

// The real leak: shared hosting puts the customer's account name in the path.
$stream = 'file_put_contents(/home/joesmith123/public_html/wp-content/debug.log): failed to open stream: Permission denied';
check('the hosting account name is gone', says(redact($stream), 'joesmith123'), false);
check('the sentence around it survives',
    says(redact($stream), 'failed to open stream: Permission denied'), true);

check('a Windows path goes too',
    redact('require(C:\\inetpub\\wwwroot\\wp-content\\plugins\\queryra\\x.php): failed'),
    'require([path]): failed');

// A directory name with a space in it must not survive as a fragment.
check('a path with a space in it leaves nothing behind',
    redact('Could not read /Users/jane/My Site/wp-content/uploads/2026/11/x.jpg'),
    'Could not read [path]');
// ...and the match must still stop at the path, not eat the sentence after it.
check('the words after a path survive',
    redact('Wrote /var/log/queryra.log and gave up after 3 tries'),
    'Wrote [path] and gave up after 3 tries');
check('two paths in one sentence both go',
    redact('Could not copy /tmp/a.json to /var/www/b.json'),
    'Could not copy [path] to [path]');
check('a relative path goes too',
    redact('wp-content/plugins/queryra-ai-search/queryra-ai-search.php is not writable'),
    '[path] is not writable');

check('a macOS home path goes too',
    says(redact('/Users/jane/Sites/shop/wp-content/uploads/2026/11/x.jpg'), 'jane'), false);

// A line number is a code location, not a machine, and it is the one thing
// that makes a stack message useful.
check('the line number stays',
    redact('Uncaught TypeError in /var/www/shop/wp-content/plugins/q/a.php:142'),
    'Uncaught TypeError in [path]:142');

echo "\n--- what must NOT be mistaken for a path ---\n";

// Our own endpoint: which route failed is diagnosis, the host is identity.
check('a URL keeps its route and loses its host',
    redact('POST https://api.queryra.com/v1/analytics/events returned 502'),
    'POST https://[host]/v1/analytics/events returned 502');
check('a slash inside a word is left alone',
    redact('Response had no body and/or no status'),
    'Response had no body and/or no status');
check('N/A is left alone', redact('Retry-After: N/A'), 'Retry-After: N/A');
check('a bare slash is left alone', redact('Rate limit 5/s exceeded'), 'Rate limit 5/s exceeded');

echo "\n--- the rules that were already there still hold ---\n";

check('a transport failure keeps its number and nothing else',
    redact('cURL error 7: Failed to connect to 10.0.0.5 port 8080 from /var/www/html'),
    'cURL error 7');
check('an IPv4 address goes', says(redact('Connection to 192.168.1.50 refused'), '192.168'), false);
check('a resolved host goes',
    redact('curl: (6) Could not resolve host: db.internal.example.com'),
    'curl: (6) Could not resolve host: [host]');
check('a port number goes', redact('refused on port 3306'), 'refused on port [n]');
check('a message with nothing to hide is untouched',
    redact('Operation timed out after 30001 milliseconds with 0 bytes received'),
    'Operation timed out after 30001 milliseconds with 0 bytes received');

echo "\n--- both copies of the text pass through the redactor ---\n";

// The outbound event and the local "Recent issues" log read the same $meta,
// so redacting in report_error() before either one is what covers both.
$source = file_get_contents(__DIR__ . '/../includes/class-queryra-analytics.php');
preg_match('/function report_error\((.*?)\n    \}/s', $source, $m);
$body = isset($m[1]) ? $m[1] : '';
check('report_error redacts before it tracks',
    strpos($body, 'redact_error_text') !== false
    && strpos($body, 'redact_error_text') < strpos($body, "track('error_reported'"), true);
check('report_error redacts before it logs locally',
    strpos($body, 'redact_error_text') < strpos($body, 'remember_error'), true);
foreach (array('error', 'error_text', 'reason') as $key) {
    check('the ' . $key . ' key is redacted',
        (bool) preg_match("/'error',\s*'error_text',\s*'reason'/", $source), true);
}

queryra_summary();
