<?php
/**
 * Point 15 — markup and shortcodes before the text reaches the index.
 *
 * wp_strip_all_tags() removes a tag without leaving anything where it was, so
 * "<p>One</p><p>Two</p>" was indexed as "OneTwo": one token nobody searches
 * for, standing in for two they might. And it leaves shortcodes alone, so a
 * builder's "[vc_row]" went into the embedding as prose.
 *
 * strip_shortcodes() cannot be used for the second: on an enclosing shortcode
 * it removes the enclosed text too, which on a page builder is the content.
 */
require_once __DIR__ . '/bootstrap.php';

// Only these are registered on this site; anything else in brackets is prose.
$GLOBALS['shortcode_tags'] = array(
    'vc_row'         => '__return_empty_string',
    'vc_column_text' => '__return_empty_string',
    'gallery'        => '__return_empty_string',
    'et_pb_section'  => '__return_empty_string',
);

$flat = function ($html) { return Queryra_Sync::flatten_content($html); };

echo "--- words must not be welded together ---\n";

check('two paragraphs', $flat('<p>One</p><p>Two</p>'), 'One Two');
check('list items',     $flat('<ul><li>Red</li><li>Blue</li></ul>'), 'Red Blue');
check('a heading and a paragraph',
    $flat('<h2>Waterproof boots</h2><p>For alpine routes</p>'), 'Waterproof boots For alpine routes');
check('table cells',    $flat('<tr><td>Weight</td><td>480g</td></tr>'), 'Weight 480g');
check('a line break',   $flat('Front<br>Back'), 'Front Back');
check('inline tags do not add gaps where there were none',
    $flat('<p>A <strong>very</strong> good boot</p>'), 'A very good boot');

echo "--- script and style go with their contents ---\n";

check('script', $flat('<p>Keep</p><script>var x = "drop";</script>'), 'Keep');
check('style',  $flat('<style>.a{color:red}</style><p>Keep</p>'), 'Keep');

echo "--- registered shortcodes: markers out, text kept ---\n";

check('an enclosing builder shortcode keeps its content',
    $flat('[vc_row][vc_column_text]Merino wool lining[/vc_column_text][/vc_row]'),
    'Merino wool lining');
check('with attributes',
    $flat('[vc_row css=".vc_custom_1{margin:0}"]Real text[/vc_row]'), 'Real text');
check('a self-closing one just goes',
    $flat('Before [gallery ids="1,2,3"] after'), 'Before after');
check('mixed with markup',
    $flat('[et_pb_section]<p>One</p><p>Two</p>[/et_pb_section]'), 'One Two');

echo "--- brackets that are not shortcodes are left alone ---\n";

check('a bracketed note in prose',
    $flat('<p>The spelling [sic] is theirs</p>'), 'The spelling [sic] is theirs');
check('a footnote marker',
    $flat('<p>As described [1] above</p>'), 'As described [1] above');
check('an unregistered tag survives — it is probably prose',
    $flat('<p>Size [large] only</p>'), 'Size [large] only');

echo "--- entities and spacing ---\n";

check('named entities',   $flat('<p>Caf&eacute; &amp; bar</p>'), 'Café & bar');
check('non-breaking space collapses',  $flat('<p>One&nbsp;&nbsp;Two</p>'), 'One Two');
check('runs of whitespace collapse',   $flat("<p>One</p>\n\n\t<p>Two</p>"), 'One Two');
check('leading and trailing space goes', $flat('   <p>Trimmed</p>   '), 'Trimmed');

echo "--- input that is not markup ---\n";

check('plain text is untouched', $flat('Just a sentence.'), 'Just a sentence.');
check('empty string',            $flat(''), '');
check('null',                    $flat(null), '');
check('an array',                $flat(array('x')), '');

echo "--- nothing calls wp_strip_all_tags for content any more ---\n";

$src = file_get_contents(__DIR__ . '/../includes/class-queryra-sync.php');
check('all three sites converted',
    preg_match_all('/self::flatten_content\(/', $src), 3);
check('and none left behind',
    preg_match_all('/=\s*wp_strip_all_tags\(/', $src), 0);

queryra_summary();
