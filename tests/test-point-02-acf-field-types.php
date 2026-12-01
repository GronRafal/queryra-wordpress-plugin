<?php
/**
 * Point 2 — ACF is read by field type, not by looking at the value.
 *
 * The old path called get_fields(), which returns values with no types, and
 * collected every string of three characters or more. A field holding internal
 * notes, a contact address or a staff name therefore went to the index beside
 * the product description, and nothing in the value told them apart.
 *
 * Decided with Rafał: skip password, email, user, file, image, gallery, link,
 * url, page_link, post_object, relationship. Keep text, textarea, wysiwyg,
 * select, checkbox, radio, number, repeater, group — and every unknown type,
 * because an unknown type is far more likely to be somebody's custom text
 * field than a credential.
 */
require_once __DIR__ . '/bootstrap.php';

// wp_strip_all_tags() comes from wp-stubs.php — one definition for every file.

$GLOBALS['q_acf_fields'] = array();
function get_field_objects($post_id, $format_value = true, $load_value = true) {
    return $GLOBALS['q_acf_fields'];
}

require_once __DIR__ . '/../includes/class-queryra-postmeta.php';

/** Run the ACF extractor over a set of field objects and return the text. */
function acf_text($fields) {
    $GLOBALS['q_acf_fields'] = $fields;
    return queryra_call_static('Queryra_Postmeta', 'extract_acf', array(123));
}

function queryra_call_static($class, $method, $args = array()) {
    $ref = new ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invokeArgs(null, $args);
}

/** A minimal field object. */
function f($type, $value, $extra = array()) {
    return array_merge(array('type' => $type, 'value' => $value), $extra);
}

echo "--- types that must never reach the index ---\n";

$secrets = array(
    'password'     => 'hunter2horsebattery',
    'email'        => 'owner@example.test',
    'user'         => 'Katarzyna Nowak',
    'file'         => 'https://example.test/internal-pricing.pdf',
    'image'        => 'https://example.test/photo.jpg',
    'gallery'      => array('https://example.test/one.jpg'),
    'link'         => array('title' => 'Internal wiki', 'url' => 'https://wiki.example.test'),
    'url'          => 'https://supplier.example.test',
    'page_link'    => 'https://example.test/private-page',
    'post_object'  => 'Some Draft Title',
    'relationship' => array('Another Draft Title'),
);

foreach ($secrets as $type => $value) {
    $text = acf_text(array(f($type, $value)));
    check("$type is dropped entirely", $text, '');
}

check('every skip type is covered by this test',
    count($secrets), count(Queryra_Postmeta::ACF_SKIP_TYPES));

echo "--- types that must still be indexed ---\n";

check('text',     acf_text(array(f('text', 'Waterproof hiking boots'))), 'Waterproof hiking boots');
check('textarea', acf_text(array(f('textarea', 'Suitable for alpine routes'))), 'Suitable for alpine routes');
check('wysiwyg',  acf_text(array(f('wysiwyg', '<p>Breathable <strong>membrane</strong></p>'))), 'Breathable membrane');
check('select',   acf_text(array(f('select', 'Merino wool'))), 'Merino wool');
check('checkbox', acf_text(array(f('checkbox', array('Waterproof', 'Insulated')))), "Waterproof\nInsulated");
check('radio',    acf_text(array(f('radio', 'Unisex fit'))), 'Unisex fit');

echo "--- an unknown type is kept, as decided ---\n";

check('a type this plugin has never heard of',
    acf_text(array(f('some_future_acf_type', 'Hand stitched in Kraków'))), 'Hand stitched in Kraków');
check('a third-party custom type',
    acf_text(array(f('acfe_advanced_whatever', 'Limited winter edition'))), 'Limited winter edition');

echo "--- a number field: type kept, value still dropped downstream ---\n";

check('bare digits do not survive is_visible_text()',
    acf_text(array(f('number', '42'))), '');
check('nor does a longer numeral',
    acf_text(array(f('number', '129900'))), '');

echo "--- repeater: every row, by sub-field type ---\n";

$repeater = f('repeater', array(
    array('spec_name' => 'Outer shell', 'supplier_email' => 'sales@supplier.test'),
    array('spec_name' => 'Inner lining', 'supplier_email' => 'other@supplier.test'),
), array('sub_fields' => array(
    array('name' => 'spec_name',      'type' => 'text'),
    array('name' => 'supplier_email', 'type' => 'email'),
)));

check('text sub-fields from both rows, emails from neither',
    acf_text(array($repeater)), "Outer shell\nInner lining");

echo "--- group: one row of named sub-fields ---\n";

$group = f('group', array('care' => 'Machine washable', 'contact' => 'help@example.test'),
    array('sub_fields' => array(
        array('name' => 'care',    'type' => 'textarea'),
        array('name' => 'contact', 'type' => 'email'),
    )));

check('group walks its single row', acf_text(array($group)), 'Machine washable');

echo "--- a sub-field with no definition is skipped, not guessed at ---\n";

$undeclared = f('repeater', array(
    array('known' => 'Declared and indexed', 'mystery' => 'Undeclared internal note'),
), array('sub_fields' => array(
    array('name' => 'known', 'type' => 'text'),
)));

check('only the declared sub-field', acf_text(array($undeclared)), 'Declared and indexed');

echo "--- flexible content: only the row's own layout applies ---\n";

$flexible = f('flexible_content', array(
    array('acf_fc_layout' => 'prose',   'body' => 'Designed for long descents'),
    array('acf_fc_layout' => 'contact', 'body' => 'orders@example.test'),
), array('layouts' => array(
    array('name' => 'prose',   'sub_fields' => array(array('name' => 'body', 'type' => 'textarea'))),
    array('name' => 'contact', 'sub_fields' => array(array('name' => 'body', 'type' => 'email'))),
)));

check('same sub-field name, different type per layout',
    acf_text(array($flexible)), 'Designed for long descents');
check('the layout marker itself is never indexed',
    strpos(acf_text(array($flexible)), 'prose'), false);

echo "--- a container inside a container obeys the same rule ---\n";

$nested = f('group', array(
    'intro' => 'Collection overview',
    'specs' => array(
        array('label' => 'Weight', 'internal_contact' => 'warehouse@example.test'),
        array('label' => 'Volume', 'internal_contact' => 'depot@example.test'),
    ),
), array('sub_fields' => array(
    array('name' => 'intro', 'type' => 'text'),
    array('name' => 'specs', 'type' => 'repeater', 'sub_fields' => array(
        array('name' => 'label',            'type' => 'text'),
        array('name' => 'internal_contact', 'type' => 'email'),
    )),
)));

check('repeater nested in a group, emails still dropped',
    acf_text(array($nested)), "Collection overview\nWeight\nVolume");

echo "--- malformed input does not throw ---\n";

check('no fields at all',            acf_text(array()), '');
check('a field with no type',        acf_text(array(array('value' => 'orphan'))), '');
check('a null value',                acf_text(array(f('text', null))), '');
check('a container with no rows',    acf_text(array(f('repeater', array()))), '');
check('a container whose rows are scalars',
    acf_text(array(f('repeater', array('not-a-row'), array('sub_fields' => array())))), '');

queryra_summary();
