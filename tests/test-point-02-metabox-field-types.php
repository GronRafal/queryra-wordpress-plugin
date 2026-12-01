<?php
/**
 * Point 2 — the Meta Box path, checked for the same fault as ACF.
 *
 * It never had it. Meta Box reads its field registry through the
 * rwmb_meta_boxes filter, so every field arrives with a declared type, and the
 * extractor has always worked from an allowlist — a type not named was never
 * read at all. That is the opposite failure mode to the old ACF path.
 *
 * Two changes were made here. 'email' and 'url' came off the allowlist, for
 * the same reason they are in ACF_SKIP_TYPES. And the choice fields — select,
 * radio, checkbox_list — were added, indexing the LABEL each stored key stands
 * for rather than the key: the stored value is 'mat_merino', while the words a
 * shopper would type are "Merino wool".
 */
require_once __DIR__ . '/bootstrap.php';

// wp_strip_all_tags() comes from wp-stubs.php — one definition for every file.
function get_post_type($post_id) { return $GLOBALS['q_post_type']; }

$GLOBALS['q_post_type']  = 'product';
$GLOBALS['q_meta_boxes'] = array();
$GLOBALS['q_meta_values'] = array();

function rwmb_meta($field_id, $args = '', $post_id = null) {
    return isset($GLOBALS['q_meta_values'][$field_id]) ? $GLOBALS['q_meta_values'][$field_id] : null;
}

require_once __DIR__ . '/../includes/class-queryra-postmeta.php';

function metabox_text($fields, $values, $post_types = array('product')) {
    $GLOBALS['q_meta_boxes'] = array(array('post_types' => $post_types, 'fields' => $fields));
    $GLOBALS['q_meta_values'] = $values;
    $GLOBALS['q_filters']['rwmb_meta_boxes'] = function ($value) { return $GLOBALS['q_meta_boxes']; };
    $ref = new ReflectionMethod('Queryra_Postmeta', 'extract_metabox');
    $ref->setAccessible(true);
    return $ref->invoke(null, 123);
}

echo "--- the two types taken off the allowlist ---\n";

check('email is no longer read',
    metabox_text(array(array('id' => 'contact', 'type' => 'email')),
                 array('contact' => 'orders@example.test')), '');
check('url is no longer read',
    metabox_text(array(array('id' => 'supplier', 'type' => 'url')),
                 array('supplier' => 'https://supplier.example.test')), '');

echo "--- what the allowlist still reads ---\n";

check('text',     metabox_text(array(array('id' => 'f', 'type' => 'text')),     array('f' => 'Reinforced toe cap')), 'Reinforced toe cap');
check('textarea', metabox_text(array(array('id' => 'f', 'type' => 'textarea')), array('f' => 'Two year warranty')), 'Two year warranty');
check('wysiwyg',  metabox_text(array(array('id' => 'f', 'type' => 'wysiwyg')),  array('f' => '<p>Sizing <em>guide</em></p>')), 'Sizing guide');
check('heading',  metabox_text(array(array('id' => 'f', 'type' => 'heading')),  array('f' => 'Technical details')), 'Technical details');

echo "--- types the allowlist never read, and still does not ---\n";

foreach (array('image', 'file', 'user', 'password', 'date', 'number') as $type) {
    check("$type stays out",
        metabox_text(array(array('id' => 'f', 'type' => $type)), array('f' => 'Sensitive looking prose')), '');
}

echo "--- groups follow the same allowlist ---\n";

check('text sub-field in, email sub-field out',
    metabox_text(
        array(array('id' => 'specs', 'type' => 'group', 'fields' => array(
            array('id' => 'label',   'type' => 'text'),
            array('id' => 'contact', 'type' => 'email'),
        ))),
        array('specs' => array('label' => 'Shell material', 'contact' => 'rep@example.test'))
    ), 'Shell material');

check('cloned groups walk every item',
    metabox_text(
        array(array('id' => 'specs', 'type' => 'group', 'fields' => array(
            array('id' => 'label', 'type' => 'text'),
        ))),
        array('specs' => array(
            array('label' => 'First entry'),
            array('label' => 'Second entry'),
        ))
    ), "First entry\nSecond entry");

echo "--- a cloneable text field returns an array ---\n";

check('every clone is read',
    metabox_text(array(array('id' => 'f', 'type' => 'text')),
                 array('f' => array('Front panel', 'Rear panel'))), "Front panel\nRear panel");

echo "--- the post-type gate still holds ---\n";

check('a box for another post type is ignored',
    metabox_text(array(array('id' => 'f', 'type' => 'text')),
                 array('f' => 'Should not appear'), array('page')), '');

echo "--- choice fields index labels, never keys ---\n";

$select = array(
    'id'      => 'material',
    'type'    => 'select',
    'options' => array('mat_merino' => 'Merino wool', 'mat_synth' => 'Recycled polyester'),
);

check('select: the label is indexed',
    metabox_text(array($select), array('material' => 'mat_merino')), 'Merino wool');
check('select: the key itself never appears',
    strpos(metabox_text(array($select), array('material' => 'mat_merino')), 'mat_merino'), false);
check('select: multiple selections',
    metabox_text(array($select), array('material' => array('mat_merino', 'mat_synth'))),
    "Merino wool\nRecycled polyester");

$radio = array(
    'id'      => 'fit',
    'type'    => 'radio',
    'options' => array('f_reg' => 'Regular fit', 'f_slim' => 'Slim fit'),
);
check('radio: the label is indexed',
    metabox_text(array($radio), array('fit' => 'f_slim')), 'Slim fit');

$checkbox_list = array(
    'id'      => 'features',
    'type'    => 'checkbox_list',
    'options' => array('wp' => 'Waterproof', 'ins' => 'Insulated', 'br' => 'Breathable'),
);
check('checkbox_list: every selected label',
    metabox_text(array($checkbox_list), array('features' => array('wp', 'br'))),
    "Waterproof\nBreathable");

echo "--- a key with no label is skipped, not indexed raw ---\n";

check('unmapped key produces nothing',
    metabox_text(array($select), array('material' => 'mat_removed_from_options')), '');
check('a field with no options at all',
    metabox_text(array(array('id' => 'f', 'type' => 'select')), array('f' => 'orphan_key')), '');
check('known keys survive alongside an unmapped one',
    metabox_text(array($checkbox_list), array('features' => array('wp', 'gone', 'ins'))),
    "Waterproof\nInsulated");

echo "--- integer keys work too ---\n";

$numeric = array(
    'id'      => 'season',
    'type'    => 'select',
    'options' => array(1 => 'Spring collection', 2 => 'Winter collection'),
);
check('an integer option key',
    metabox_text(array($numeric), array('season' => 2)), 'Winter collection');

echo "--- Meta Box's own on/off checkbox is still not content ---\n";

check("plain 'checkbox' stays out",
    metabox_text(array(array('id' => 'f', 'type' => 'checkbox', 'options' => array(1 => 'Yes'))),
                 array('f' => 1)), '');

echo "--- choice fields inside a group follow the same rule ---\n";

check('group sub-field label indexed, email sub-field dropped',
    metabox_text(
        array(array('id' => 'specs', 'type' => 'group', 'fields' => array(
            array('id' => 'material', 'type' => 'select', 'options' => array('m1' => 'Full grain leather')),
            array('id' => 'contact',  'type' => 'email'),
        ))),
        array('specs' => array('material' => 'm1', 'contact' => 'rep@example.test'))
    ), 'Full grain leather');

check('cloned group, choice field in every item',
    metabox_text(
        array(array('id' => 'specs', 'type' => 'group', 'fields' => array(
            array('id' => 'material', 'type' => 'select',
                  'options' => array('a' => 'Canvas upper', 'b' => 'Rubber outsole')),
        ))),
        array('specs' => array(array('material' => 'a'), array('material' => 'b')))
    ), "Canvas upper\nRubber outsole");

echo "--- the declared type lists ---\n";

check('text types', Queryra_Postmeta::METABOX_TEXT_TYPES,
    array('text', 'textarea', 'wysiwyg', 'heading'));
check('option types', Queryra_Postmeta::METABOX_OPTION_TYPES,
    array('select', 'radio', 'checkbox_list'));
check('the two lists do not overlap',
    array_intersect(Queryra_Postmeta::METABOX_TEXT_TYPES, Queryra_Postmeta::METABOX_OPTION_TYPES),
    array());

queryra_summary();
