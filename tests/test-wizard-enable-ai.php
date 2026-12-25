<?php
/**
 * Step 4 of the Setup Wizard: the button that turns AI search on (1 Dec 2026).
 *
 * Until now the last screen of the wizard ended on "Setup Complete! ... AI-powered
 * search is ready to use." without ever looking at the switch — and the switch
 * ships off, so on a clean install that sentence was false for every owner who
 * reached it. It was also the last thing the wizard said, which is the worst
 * place to be wrong: the next screen is the shop, serving WordPress keyword
 * results to visitors who were just told otherwise.
 *
 * The fix is one button, in the one state where a button is the answer: content
 * imported, index built, switch off. The two amber states above it are unchanged
 * and carry no button, because turning AI search on would not help a shop with
 * nothing indexed.
 *
 * What this test locks in:
 *   - each of the four states step 4 can be in, and which one gets the button,
 *   - that the wizard never writes the switch except behind that click,
 *   - that the click is nonce'd, capability-gated, and goes through the one
 *     shared writer the dashboard notice also uses,
 *   - that an expired token ends in a sentence with a route out, not a bare -1,
 *   - that the Settings link sits inside the sentence rather than after it,
 *   - that nothing here costs a new request, and no new telemetry rides along.
 */
require_once __DIR__ . '/bootstrap-plugin.php';

$wizard = file_get_contents(__DIR__ . '/../includes/class-queryra-setup-wizard.php');
$plugin = file_get_contents(__DIR__ . '/../queryra-ai-search.php');
$js     = file_get_contents(__DIR__ . '/../js/wizard.js');

/** Every one of these files explains itself in prose that names the strings
 *  being asserted on, so a comment would otherwise answer for the code. */
$strip  = function ($src) {
    return preg_replace('/^\s*\/\/.*$/m', '', $src);
};
$code   = $strip($wizard);
$pcode  = $strip($plugin);
$jscode = $strip($js);

/** Step 4's render method, where the four states are decided. */
$step4 = substr($code, strpos($code, 'private function render_step_test()'));
$step4 = substr($step4, 0, strpos($step4, 'public function maybe_render_site_profile_prompt()'));

echo "--- the four states step 4 can be in ---\n";

// A and B are untouched, and must stay untouched: a button that turns AI search
// on would not put a single record in front of a visitor on either of them.
check('nothing arrived yet is still its own branch',
    strpos($step4, 'if ($total_records === 0):') !== false, true);
check('arrived but not indexed is still its own branch',
    strpos($step4, 'elseif ($synced_records === 0):') !== false, true);
check('neither of them offers the button',
    substr_count(
        substr($step4, strpos($step4, 'if ($total_records === 0):'), strpos($step4, "elseif (\$ai_search_on):") - strpos($step4, 'if ($total_records === 0):')),
        'queryra-enable-ai'
    ), 0);

// C: indexed and switched on. The only state that was ever entitled to the word
// "complete", and now the only one that uses it.
check('indexed and on is a branch of its own',
    strpos($step4, "elseif (\$ai_search_on):") !== false, true);
check('and it is the one that says setup is complete',
    strpos($step4, "esc_html_e('Setup complete. AI search is on for your visitors.'") !== false, true);

// D: indexed, switch off. One step left, and the button that takes it.
check('the headline names the step that is left',
    strpos($step4, "esc_html_e('Your content is indexed. One last step: turn on AI search for your visitors.'") !== false, true);
check('the button says what it does',
    strpos($step4, "esc_html_e('Turn on AI search'") !== false, true);

// The old sentence was the whole defect. Not softened — gone.
check('"Setup Complete!" is gone from the wizard', strpos($code, 'Setup Complete!'), false);
check('so is "AI-powered search is ready to use"',
    strpos($code, 'AI-powered search is ready to use'), false);

echo "\n--- the headline and the button are above the test search ---\n";

// Asked for explicitly: the owner should meet the one remaining step before the
// search box, not under it.
$box_at    = strpos($step4, 'id="queryra-enable-ai-box"');
$search_at = strpos($step4, 'id="queryra-test-query"');
check('the box renders before the search field', $box_at !== false && $box_at < $search_at, true);

// And the note next to the test search stays, because the test can succeed while
// the shop does not use AI yet.
check('the note about the test and the switch is there, in plain words',
    strpos($step4, 'Your visitors see AI results only when AI search is on.') !== false, true);
check('and only while the switch is off',
    (bool) preg_match('/if \(!\$ai_search_on\): \?>\s*<!--[^>]*-->\s*<div id="queryra-test-note"/', $step4), true);
check('the click that turns AI search on hides it too',
    strpos(file_get_contents(__DIR__ . '/../js/wizard.js'), "$('#queryra-test-note').hide();") !== false, true);
check('and the raw relevance numbers are not shown',
    strpos(file_get_contents(__DIR__ . '/../js/wizard.js'), 'item.score'), false);

echo "\n--- nothing in the wizard turns it on by itself ---\n";

check('the wizard writes the switch nowhere',
    strpos($code, "update_option('queryra_ai_search'"), false);
check('it reads it exactly once, to decide what it may claim',
    substr_count($code, "get_option('queryra_ai_search', '0') === '1'"), 1);

/** One method's body: from its signature to the next method's, so a short
 *  function cannot be cleared by the contents of the one after it. */
$body_of = function ($fn) use ($code) {
    $at = strpos($code, 'function ' . $fn . '(');
    if ($at === false) {
        return '';          // renamed or gone: fails the check below, as it should
    }
    // Stop at the next method OR the docblock that introduces it. Only line
    // comments are stripped above, so a docblock left inside the window would
    // answer for the code with its own prose - which is how this same loop
    // first passed a method that does nothing of the kind.
    $rest = substr($code, $at + 1);
    $end  = preg_match('/\n    (?:\/\*\*|(?:public|private|protected) function )/', $rest, $m, PREG_OFFSET_CAPTURE)
        ? $m[0][1] : strlen($rest);

    return substr($rest, 0, $end);
};

// The hooks that fire without anybody clicking. If the switch were written from
// one of these, the plugin would be enabling AI search on its own.
foreach (array(
    'ajax_save_api_key', 'ajax_save_post_types', 'ajax_check_status',
    'ajax_test_search', 'ajax_mark_import_done', 'ajax_save_site_profile',
    'maybe_redirect_to_wizard',
) as $fn) {
    $body = $body_of($fn);
    check(sprintf('%-25s is still there', $fn), $body !== '', true);
    check(sprintf('%-25s does not touch the switch', $fn),
        strpos($body, 'queryra_ai_search'), false);
}

echo "\n--- the click, and the one shared writer behind it ---\n";

$handler = substr($code, strpos($code, 'public function ajax_enable_ai_search()'));
$handler = substr($handler, 0, strpos($handler, 'public function ajax_check_status()'));

check('it is registered as its own action',
    strpos($code, "add_action('wp_ajax_queryra_wizard_enable_ai_search', array(\$this, 'ajax_enable_ai_search'))") !== false, true);
check('the nonce is verified', strpos($handler, "check_ajax_referer('queryra_wizard', 'nonce', false)") !== false, true);
check('the capability is checked', strpos($handler, "current_user_can('manage_options')") !== false, true);
check('the write goes through the shared function',
    substr_count($handler, 'Queryra_Search::turn_ai_search_on()'), 1);
check('and the handler does not write the option itself',
    strpos($handler, 'update_option('), false);

// One function, both buttons. The rule "only an owner's click turns AI search on"
// is only checkable while there is one place to check it.
check('exactly one update_option writes it on, plugin-wide',
    substr_count($pcode, "update_option('queryra_ai_search', '1')"), 1);
check('and it is inside turn_ai_search_on()',
    (bool) preg_match("/function turn_ai_search_on\(\)\s*\{\s*if \(!current_user_can\('manage_options'\)\)\s*\{\s*return false;\s*\}\s*update_option\('queryra_ai_search', '1'\);/s", $pcode), true);
check('the notice uses it too, instead of its own copy',
    substr_count($pcode, 'self::turn_ai_search_on()'), 1);

// A dismissal describes a state the owner has now left. Leaving it behind would
// mute the notice for the rest of the month if AI search went off again.
check('turning it on clears the notice snooze',
    strpos($pcode, 'delete_option(self::AI_OFF_SNOOZE_OPTION)') !== false, true);

echo "\n--- and it reads its own write back correctly ---\n";

// Found live on 1 Dec 2026, not here: the button wrote the switch and then told
// the owner it could not. queryra_ai_search is registered with
// rest_sanitize_boolean(), so update_option() leaves boolean true in the option
// cache for the rest of THAT request while the row holds '1'. A === '1' read-back
// in the same request therefore reports a failure after a write that worked.
// These stubs have no sanitize_option filter, which is exactly why the suite was
// blind to it, so the shape test is the part that can live here.
check("the string, as every later request sees it", Queryra_Search::ai_search_is_on('1'), true);
check("boolean true, as the cache holds it after the write", Queryra_Search::ai_search_is_on(true), true);
check("and the integer, for a hand-written row", Queryra_Search::ai_search_is_on(1), true);
check("the shipped default is off",   Queryra_Search::ai_search_is_on('0'), false);
check("so is an empty string",        Queryra_Search::ai_search_is_on(''), false);
check("so is boolean false",          Queryra_Search::ai_search_is_on(false), false);
check("and an absent option",         Queryra_Search::ai_search_is_on(null), false);

check('turn_ai_search_on() uses it rather than comparing to a string',
    strpos($pcode, "return self::ai_search_is_on(get_option('queryra_ai_search', '0'));") !== false, true);
check('and the old same-request comparison is gone',
    strpos($pcode, "return get_option('queryra_ai_search', '0') === '1';"), false);

echo "\n--- an expired token gets a sentence ---\n";

// check_ajax_referer dies with a bare "-1" and a 403 by default, which reaches a
// fetch() as a failure with nothing to show. Step 4 is a page people leave open,
// so this is the likeliest way the button fails.
check('the non-fatal form is used on purpose',
    strpos($handler, ", 'nonce', false)") !== false, true);
check('and the refusal carries the way out',
    strpos($handler, "Couldn't turn it on here. Turn it on in %s.") !== false, true);

// Same sentence from the browser side, for the failures that never reach PHP at
// all: a dead connection, or a security plugin answering 403 first.
check('wizard.js has an error path', strpos($jscode, 'error: function()') !== false, true);
check('the fallback sentence is in the JS too',
    strpos($jscode, "Couldn't turn it on here. Turn it on in %s.") !== false, true);

echo "\n--- the link sits inside the sentence ---\n";

// Both sentences end in "...in Settings.", so a link bolted on after the full
// stop would read "in Settings. Settings". The placeholder keeps the anchor
// inside the sentence in any language.
check('the confirmation carries a placeholder',
    strpos($code, 'You can turn it off any time in %s.') !== false, true);
check('so does the refusal', strpos($code, 'Turn it on in %s.') !== false, true);
check('both are handed to the browser translated',
    strpos($code, "'aiOn' => array(") !== false, true);
check('with the URL built by admin_url(), not guessed in JavaScript',
    strpos($code, "'settingsUrl' => admin_url('admin.php?page=queryra-search&tab=settings')") !== false, true);
check('the substitution happens after escaping',
    (bool) preg_match('/var text = escapeHtml\(sentence \|\| fallback\);\s*return text\.indexOf\(.%s.\) === -1 \? text : text\.replace\(.%s., link\);/s', $jscode), true);
check('a sentence without the placeholder is still printed, not dropped',
    strpos($jscode, "text.indexOf('%s') === -1 ? text") !== false, true);

echo "\n--- it costs no request, and reports nothing ---\n";

check('step 4 asks the API for stats once, as before',
    substr_count($step4, 'get_stats('), 1);
check('the click handler asks it nothing',
    strpos($handler, 'new Queryra_API'), false);
check('and sends no event',
    strpos($handler, 'Queryra_Analytics') === false && strpos($handler, 'track(') === false, true);

// Guideline 11 again: tracked_url() appends utm_source and utm_content=<instance_id>.
// The two new sentences point at this WordPress install's own Settings tab.
$newbox = substr($step4, strpos($step4, 'id="queryra-enable-ai-box"'));
$newbox = substr($newbox, 0, strpos($newbox, '<?php endif; ?>'));
check('no tracked_url() in the new box', strpos($newbox, 'tracked_url('), false);
check('no outside address in it', preg_match('#https?://#', $newbox), 0);

echo "\n--- and it says nothing twice ---\n";

// The dashboard notice covers the same state once the owner leaves the wizard.
// The wizard is deliberately not one of its screens, so an owner who clicks here
// never sees it, and an owner who does not gets it on the dashboard instead.
check('the wizard is not a notice screen',
    in_array('toplevel_page_queryra-setup-wizard', Queryra_Search::AI_OFF_SCREENS, true), false);
check('the notice headline is not repeated in the wizard',
    stripos($code, 'but AI search is switched off'), false);

queryra_summary();
