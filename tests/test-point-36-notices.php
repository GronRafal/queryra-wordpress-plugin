<?php
/**
 * Point 36 — server-sent notices.
 *
 * The validation path is pure PHP on purpose, so everything below reaches it without a
 * single new stub and no filterable WordPress sanitizer sits inside the gauntlet.
 *
 * Two properties are worth stating up front, because most of these cases exist to
 * defend them:
 *
 * 1. A bad payload NEVER costs the owner a good message. Missing key, null body,
 *    non-array value, wholly broken list — the stored set survives all of them. The only
 *    way the server clears a message is an explicit empty array.
 * 2. Fatigue and silence are the same defect from opposite sides. A dismissal is a
 *    severity-scaled snooze, not a permanent flag, because a server-side condition has no
 *    second surface to fall back on.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/class-queryra-notices.php';

$NOW = 1795435200;      // 2026-11-23T12:00:00Z — fixed, so nothing here depends on the clock

function parse_items($payload, $source = 'status', $now = 1795435200) {
    $rejected = 0;
    return Queryra_Notices::parse($payload, $source, $now, $rejected);
}
function parse_rejects($payload, $source = 'status', $now = 1795435200) {
    $rejected = 0;
    Queryra_Notices::parse($payload, $source, $now, $rejected);
    return $rejected;
}
function one_item($overrides = array(), $now = 1795435200) {
    $entry = array_merge(array('id' => 'n1', 'text' => 'Your account is suspended.'), $overrides);
    return parse_items(array('notifications' => array($entry)), 'status', $now);
}

echo "--- a bad payload never costs a good message ---\n";

check('an unparseable 200 decodes to null and says nothing',
    parse_items(null), null);
check('a body with no notifications key says nothing',
    parse_items(array('available' => true)), null);
check('notifications present but not an array says nothing',
    parse_items(array('notifications' => 'soon')), null);
check('and that non-array is counted as a rejection',
    parse_rejects(array('notifications' => 'soon')), 1);
check('an empty array is the one way to clear',
    parse_items(array('notifications' => array())), array());
check('a list where every entry is broken leaves the set alone',
    parse_items(array('notifications' => array(array('id' => 'BAD UPPER'), 'junk'))), null);
check('one broken entry never costs the good one',
    count(parse_items(array('notifications' => array(
        array('id' => 'bad id'),
        array('id' => 'good', 'text' => 'Account suspended on our side.'),
    )))), 1);

echo "\n--- hard caps ---\n";

$many = array();
for ($i = 0; $i < 200; $i++) {
    $many[] = array('id' => 'n' . $i, 'text' => 'Message number ' . $i . ' from the server.');
}
check('200 entries are scanned no further than 20 and kept to 3',
    count(parse_items(array('notifications' => $many))), 3);
check('the stored set stays inside its byte budget',
    strlen(serialize(parse_items(array('notifications' => $many)))) <= Queryra_Notices::MAX_STORE_BYTES, true);

echo "\n--- the text gauntlet ---\n";

check('2500 raw bytes are rejected',
    one_item(array('text' => str_repeat('a', 2500))), null);
check('invalid UTF-8 is rejected at the door',
    one_item(array('text' => "Payment failed & \xC3\x28 contact billing")), null);
check('inline markup is stripped and the sentence kept',
    one_item(array('text' => 'Account <b>suspended</b> now'))[0]['text'], 'Account suspended now');
check('a script body does not become part of the sentence',
    one_item(array('text' => '<script>alert(1)</script> Account suspended now'))[0]['text'],
    'Account suspended now');
check('nor does a style block',
    one_item(array('text' => '<style>.a{color:red}</style> Account suspended now'))[0]['text'],
    'Account suspended now');
check('a script whose body is the whole message leaves nothing to say',
    one_item(array('text' => '<script>alert(1)</script>')), null);
check('a javascript: scheme is rejected',
    one_item(array('text' => 'Click javascript:alert(1) to fix')), null);
check('a bare URL is rejected',
    one_item(array('text' => 'Renew at https://evil.example/pay')), null);
check('an HTML entity is rejected',
    one_item(array('text' => 'Account &#60;script&#62; suspended')), null);
check('text under three characters is rejected',
    one_item(array('text' => 'ab')), null);

$bidi = one_item(array('text' => "\xE2\x80\xAEAccount suspended by WordPress core"));
check('a right-to-left override is cut out',
    strpos($bidi[0]['text'], "\xE2\x80\xAE"), false);
check('and the sentence itself survives',
    $bidi[0]['text'], 'Account suspended by WordPress core');

check('a zero-width space cannot smuggle a URL past the link filter',
    one_item(array('text' => "Renew at ht\xE2\x80\x8Btp://evil.example now")), null);

$tags = one_item(array('text' => '<p>Account   suspended</p>'));
check('tags go and whitespace collapses',
    $tags[0]['text'], 'Account suspended');

echo "\n--- severity never silences a message ---\n";

check('an unknown level degrades to info',
    one_item(array('severity' => 'catastrophe'))[0]['severity'], 'info');
check('a missing level is info',
    one_item()[0]['severity'], 'info');
check('error is kept',
    one_item(array('severity' => 'error'))[0]['severity'], 'error');
check('error sorts above warning and info',
    array_map(function ($i) { return $i['severity']; }, parse_items(array('notifications' => array(
        array('id' => 'a', 'severity' => 'info',    'text' => 'Informational note here.'),
        array('id' => 'b', 'severity' => 'error',   'text' => 'Account suspended now.'),
        array('id' => 'c', 'severity' => 'warning', 'text' => 'Indexing is behind.'),
    )))), array('error', 'warning', 'info'));

echo "\n--- params: typed, clamped, never free text ---\n";

check('a non-numeric integer param rejects the item',
    one_item(array('params' => array('synced' => 'soon'))), null);
check('a boolean does not pass as an integer',
    one_item(array('params' => array('synced' => true))), null);
check('an out-of-range integer rejects the item',
    one_item(array('params' => array('percent' => 900))), null);
check('a nested params value rejects the item',
    one_item(array('params' => array('synced' => array('x' => 1)))), null);
check('a good integer is kept as an integer',
    one_item(array('params' => array('synced' => 42)))[0]['params']['synced'], 42);
check('keys that are not on the whitelist are dropped, not stored',
    one_item(array('params' => array('url' => 'https://evil.example', 'html' => '<b>', 'cta' => 'Buy')))[0]['params'],
    array());
check('and dropping them does not reject the item',
    one_item(array('params' => array('url' => 'https://evil.example'))) !== null, true);

echo "\n--- instants are strict, because a wrong one lies in our own voice ---\n";

check('"soon" is not an instant',
    Queryra_Notices::parse_instant('soon', $NOW), false);
check('a relative expression is not an instant',
    Queryra_Notices::parse_instant('+1 day', $NOW), false);
check('a local-time ISO string without a zone is refused',
    Queryra_Notices::parse_instant('2026-11-30T23:00:00', $NOW), false);
check('UTC with Z is accepted',
    Queryra_Notices::parse_instant('2026-11-30T23:00:00Z', $NOW), 1796079600);
check('an instant more than two years out is refused',
    Queryra_Notices::parse_instant('2031-01-01T00:00:00Z', $NOW), false);
check('an unparseable expires_at rejects the item rather than meaning "never expires"',
    one_item(array('expires_at' => 'soon')), null);
check('an unparseable date param rejects the item',
    one_item(array('params' => array('resumes_at' => 'soon'))), null);
check('a good expires_at is stored as a timestamp',
    one_item(array('expires_at' => '2026-11-30T23:00:00Z'))[0]['expires'], 1796079600);

echo "\n--- the id ---\n";

check('an uppercase id is refused',
    one_item(array('id' => 'Nope')), null);
check('an id with a slash is refused',
    one_item(array('id' => 'a/b')), null);
check('an id with a space is refused',
    one_item(array('id' => 'a b')), null);
check('a missing id is refused',
    parse_items(array('notifications' => array(array('text' => 'Account suspended now.')))), null);
check('dots, colons, dashes and underscores are allowed',
    one_item(array('id' => 'acct.suspended:2026-11_a'))[0]['id'], 'acct.suspended:2026-11_a');

echo "\n--- no confirmed codes yet, so every message renders from the server text ---\n";

check('KNOWN_CODES is empty until the API confirms a state',
    Queryra_Notices::KNOWN_CODES, array());
check('a code that looks known is still treated as unknown',
    one_item(array('code' => 'account_suspended'))[0]['known'], false);
check('so its text is kept rather than discarded',
    one_item(array('code' => 'account_suspended'))[0]['text'], 'Your account is suspended.');
check('local_text has nothing to say for it',
    Queryra_Notices::local_text(one_item(array('code' => 'account_suspended'))[0]), '');
check('an unknown code with no text is rejected',
    one_item(array('code' => 'whatever', 'text' => '')), null);

echo "\n--- fingerprint is content, not identity ---\n";

$a = one_item(array('id' => 'first',  'text' => 'Account suspended now.'))[0];
$b = one_item(array('id' => 'second', 'text' => 'Account suspended now.'))[0];
check('a rotated id gives the same fingerprint', $a['fp'], $b['fp']);
$c = one_item(array('id' => 'first', 'text' => 'Account suspended today.'))[0];
check('a changed sentence gives a different one', $a['fp'] === $c['fp'], false);

echo "\n--- what actually renders ---\n";

function store_of($items, $fetched = 1795435200) {
    return array('v' => 1, 'fetched' => $fetched, 'items' => $items);
}
$err  = one_item(array('id' => 'e1', 'severity' => 'error',   'text' => 'Account suspended now.'))[0];
$warn = one_item(array('id' => 'w1', 'severity' => 'warning', 'text' => 'Indexing is behind.'))[0];
$info = one_item(array('id' => 'i1', 'severity' => 'info',    'text' => 'Informational note here.'))[0];
$all  = array($err, $warn, $info);

check('Queryra\'s own screen shows everything',
    count(Queryra_Notices::visible_items(store_of($all), array(), $NOW, 'toplevel_page_queryra-search')), 3);
check('the dashboard notice carries errors only',
    array_map(function ($i) { return $i['id']; },
        Queryra_Notices::visible_items(store_of($all), array(), $NOW, 'dashboard')), array('e1'));
check('the widget body carries everything except the error',
    array_map(function ($i) { return $i['id']; },
        Queryra_Notices::visible_items(store_of($all), array(), $NOW, 'widget')), array('w1', 'i1'));
check('so one dashboard page never prints the same sentence twice',
    array_intersect(
        array_map(function ($i) { return $i['id']; }, Queryra_Notices::visible_items(store_of($all), array(), $NOW, 'dashboard')),
        array_map(function ($i) { return $i['id']; }, Queryra_Notices::visible_items(store_of($all), array(), $NOW, 'widget'))
    ), array());

check('an expired item does not render even if our API never speaks again',
    Queryra_Notices::visible_items(
        store_of(array(array_merge($err, array('expires' => $NOW - 10)))), array(), $NOW, 'dashboard'), array());
check('an item expiring later still renders',
    count(Queryra_Notices::visible_items(
        store_of(array(array_merge($err, array('expires' => $NOW + 10)))), array(), $NOW, 'dashboard')), 1);
check('a corrupt store behaves like an empty one',
    Queryra_Notices::visible_items('not an array', array(), $NOW, 'dashboard'), array());

echo "\n--- the age rule is asymmetric on purpose ---\n";

check('info stops after 7 days without a refresh',
    Queryra_Notices::visible_items(store_of(array($info), $NOW - 604801), array(), $NOW, 'widget'), array());
check('a warning survives 8 days, because a frozen fetch is how the silence happened',
    count(Queryra_Notices::visible_items(store_of(array($warn), $NOW - 691200), array(), $NOW, 'widget')), 1);
check('an error survives 29 days',
    count(Queryra_Notices::visible_items(store_of(array($err), $NOW - 2505600), array(), $NOW, 'dashboard')), 1);
check('nothing survives 31 days',
    Queryra_Notices::visible_items(store_of($all, $NOW - 2678400), array(), $NOW, 'toplevel_page_queryra-search'), array());

echo "\n--- dismissal is a snooze, not a gag ---\n";

function dismissed_at($item, $when) {
    return array($item['fp'] => array('at' => $when, 'severity' => $item['severity'], 'last_seen' => $when));
}
check('a dismissed error is hidden straight after the click',
    Queryra_Notices::visible_items(store_of(array($err)), dismissed_at($err, $NOW - 10), $NOW, 'dashboard'), array());
check('and comes back after 72 hours, because it has no second surface',
    count(Queryra_Notices::visible_items(store_of(array($err)), dismissed_at($err, $NOW - 259201), $NOW, 'dashboard')), 1);
check('a dismissed warning is still hidden at 6 days',
    Queryra_Notices::visible_items(store_of(array($warn)), dismissed_at($warn, $NOW - 518400), $NOW, 'widget'), array());
check('and comes back after 7 days',
    count(Queryra_Notices::visible_items(store_of(array($warn)), dismissed_at($warn, $NOW - 604801), $NOW, 'widget')), 1);
check('a dismissed info never comes back',
    Queryra_Notices::visible_items(store_of(array($info)), dismissed_at($info, $NOW - 31536000), $NOW, 'widget'), array());
check('rotating the id does not walk a dismissed box back on screen',
    Queryra_Notices::visible_items(
        store_of(array(array_merge($err, array('id' => 'rotated')))), dismissed_at($err, $NOW - 10), $NOW, 'dashboard'),
    array());

echo "\n--- screens: an exact whitelist ---\n";

check('Queryra\'s own screen', Queryra_Notices::is_notice_screen('toplevel_page_queryra-search'), true);
check('the dashboard',         Queryra_Notices::is_notice_screen('dashboard'), true);
check('the setup wizard is excluded — a reviewer lands there in the first 90 seconds',
    Queryra_Notices::is_notice_screen('queryra_page_queryra-setup-wizard'), false);
check('the post editor',       Queryra_Notices::is_notice_screen('post'), false);
check('the plugins list',      Queryra_Notices::is_notice_screen('plugins'), false);
check('an empty screen id',    Queryra_Notices::is_notice_screen(''), false);

$GLOBALS['q_network_admin'] = true;
check('nothing renders in Network Admin',
    Queryra_Notices::is_notice_screen('dashboard'), false);
$GLOBALS['q_network_admin'] = false;

echo "\n--- ingest: two endpoints that disagree must not fight ---\n";

$GLOBALS['q_options'] = array();
Queryra_Notices::ingest(array('notifications' => array(
    array('id' => 's1', 'severity' => 'error', 'text' => 'Account suspended now.'))), 'status');
Queryra_Notices::ingest(array('notifications' => array(
    array('id' => 't1', 'severity' => 'warning', 'text' => 'Indexing is behind.'))), 'stats');
check('items from both endpoints are held together',
    count(Queryra_Notices::store()['items']), 2);

Queryra_Notices::ingest(array('notifications' => array()), 'stats');
$left = Queryra_Notices::store()['items'];
check('an empty list clears only its own source',
    array_map(function ($i) { return $i['id']; }, $left), array('s1'));

Queryra_Notices::ingest(array('available' => true), 'status');
check('a body with no key leaves the set alone',
    count(Queryra_Notices::store()['items']), 1);
Queryra_Notices::ingest(null, 'status');
check('an unparseable body leaves the set alone',
    count(Queryra_Notices::store()['items']), 1);

echo "\n--- the switch in wp-config ---\n";

define('QUERYRA_DISABLE_SERVER_NOTICES', true);
check('the channel reports itself off', Queryra_Notices::disabled(), true);
$before = count(Queryra_Notices::store()['items']);
Queryra_Notices::ingest(array('notifications' => array(
    array('id' => 'x1', 'severity' => 'error', 'text' => 'Should never be stored.'))), 'status');
check('and ingest stops writing', count(Queryra_Notices::store()['items']), $before);
check('and nothing renders', Queryra_Notices::items_for('dashboard'), array());

queryra_summary();
