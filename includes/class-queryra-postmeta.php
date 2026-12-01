<?php
/**
 * Queryra Postmeta Content Extractor
 *
 * Extracts visible text content from page builders that store data in
 * wp_postmeta instead of post_content (Elementor, Breakdance, Oxygen,
 * Beaver Builder).
 *
 * Plain Gutenberg blocks, WPBakery, and Divi do not need this — their
 * text lives inside post_content as HTML or shortcodes and is already
 * captured by wp_strip_all_tags() in Queryra_Sync::build_record().
 *
 * Architecture:
 *   - One static entry point: get_content_for($post_id)
 *   - Detects which builder is in use by checking known meta keys
 *   - Each builder has a dedicated extractor (different storage formats)
 *   - Extractors return plain text; we strip CSS values, IDs, and
 *     other technical noise before returning
 *   - A developer filter (queryra_indexable_meta_content) lets sites
 *     plug in custom integrations without waiting for plugin updates
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Postmeta {

    /**
     * Whitelisted keys per builder — only values under these keys are
     * extracted as visible content. Everything else (CSS, classes, IDs,
     * widget settings) is ignored.
     */
    const ELEMENTOR_TEXT_KEYS  = array('title', 'text', 'editor', 'content', 'caption', 'description', 'heading', 'button_text', 'subtitle');
    const BREAKDANCE_TEXT_KEYS = array('text', 'title', 'content', 'heading', 'subtitle', 'caption', 'button_text', 'description');
    const OXYGEN_TEXT_KEYS     = array('text', 'content', 'heading', 'title', 'button_text');
    const OXYGEN6_TEXT_KEYS    = array('text', 'content', 'label', 'title');

    /**
     * ACF field types whose value is not content, whatever it happens to hold.
     *
     * Decided by type rather than by looking at the value, because the two
     * cannot be told apart by inspection: an internal note and a product
     * description are both prose. Credentials, addresses and identities are
     * excluded outright; the rest are references — a file, an image, a link,
     * another post — where the stored value is a URL or an ID and indexing it
     * adds noise, not findability.
     */
    const ACF_SKIP_TYPES = array(
        'password', 'email', 'user',
        'file', 'image', 'gallery',
        'link', 'url', 'page_link',
        'post_object', 'relationship',
    );

    /** ACF field types that hold other fields rather than a value. */
    const ACF_NESTED_TYPES = array('repeater', 'group', 'flexible_content');

    /**
     * Meta Box field types whose value is the text itself.
     *
     * An allowlist, which is why this path never had the leak the ACF one did:
     * a type not named here was never read at all.
     */
    const METABOX_TEXT_TYPES = array('text', 'textarea', 'wysiwyg', 'heading');

    /**
     * Meta Box field types whose value is a KEY into a list of options.
     *
     * These need translating before they are worth anything: the stored value
     * is 'mat_merino', while the thing a shopper would type is "Merino wool".
     * Indexing the key would put a token nobody searches for into the index
     * and leave the label out, so an unmapped key is skipped rather than
     * indexed raw.
     *
     * Meta Box's own 'checkbox' is a single on/off switch with no labels and
     * is deliberately not here; the multi-option field is 'checkbox_list'.
     */
    const METABOX_OPTION_TYPES = array('select', 'radio', 'checkbox_list');

    /**
     * Custom Product Tabs for WooCommerce (YIKES) — the one postmeta key the
     * product page reads.
     *
     * Checked against the plugin's own reader: the front end calls
     * get_post_meta($product_id, 'yikes_woo_products_tabs', true) and nothing
     * else. A "reusable" tab is COPIED into this key when it is applied to a
     * product, and rewritten here whenever the shared template is edited, so
     * this single key already holds everything a visitor can see. There is no
     * second lookup into the sitewide option to do.
     */
    const PRODUCT_TABS_META = 'yikes_woo_products_tabs';

    /**
     * Ceiling on the tab text taken from one product, all tabs together.
     *
     * Tab content is unrestricted WYSIWYG HTML and the number of tabs is not
     * capped either, so without this one product could dominate its record.
     */
    const PRODUCT_TABS_MAX = 20000;

    /**
     * Main entry point. Returns a single string with all visible text
     * extracted from postmeta for the given post.
     */
    public static function get_content_for($post_id) {
        $parts = array();

        $elementor = self::extract_elementor($post_id);
        if ($elementor !== '') {
            $parts[] = $elementor;
        }

        $breakdance = self::extract_breakdance($post_id);
        if ($breakdance !== '') {
            $parts[] = $breakdance;
        }

        $beaver = self::extract_beaver_builder($post_id);
        if ($beaver !== '') {
            $parts[] = $beaver;
        }

        $oxygen = self::extract_oxygen($post_id);
        if ($oxygen !== '') {
            $parts[] = $oxygen;
        }

        $acf = self::extract_acf($post_id);
        if ($acf !== '') {
            $parts[] = $acf;
        }

        $metabox = self::extract_metabox($post_id);
        if ($metabox !== '') {
            $parts[] = $metabox;
        }

        $product_tabs = self::extract_product_tabs($post_id);
        if ($product_tabs !== '') {
            $parts[] = $product_tabs;
        }

        $combined = implode("\n", $parts);

        /**
         * Filter: queryra_indexable_meta_content
         *
         * Lets developers add their own extracted content from any custom
         * field plugin (ACF, Meta Box, Pods, etc.) or unsupported builder.
         *
         * @param string $combined Text already extracted by built-in parsers.
         * @param int    $post_id  Post ID being processed.
         */
        $combined = apply_filters('queryra_indexable_meta_content', $combined, $post_id);

        return self::clean_text($combined);
    }

    /* ─────────────────────────────────────────────────────────────────
     * Elementor — stores entire page as JSON in `_elementor_data`.
     * Structure: array of sections → columns → widgets → settings.
     * Visible text lives under specific settings keys like `title`,
     * `editor`, `text`, etc.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_elementor($post_id) {
        $raw = get_post_meta($post_id, '_elementor_data', true);
        if (empty($raw)) {
            return '';
        }

        $data = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($data)) {
            return '';
        }

        $texts = array();
        self::walk_keyed_extract($data, self::ELEMENTOR_TEXT_KEYS, $texts);
        return implode("\n", array_filter($texts));
    }

    /* ─────────────────────────────────────────────────────────────────
     * Breakdance — stores tree as JSON in `_breakdance_data`.
     * Similar nested structure to Elementor; same extraction strategy.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_breakdance($post_id) {
        $raw = get_post_meta($post_id, '_breakdance_data', true);
        if (empty($raw)) {
            return '';
        }

        $data = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($data)) {
            return '';
        }

        $texts = array();
        self::walk_keyed_extract($data, self::BREAKDANCE_TEXT_KEYS, $texts);
        return implode("\n", array_filter($texts));
    }

    /* ─────────────────────────────────────────────────────────────────
     * Beaver Builder — `_fl_builder_data` is a serialized PHP array of
     * objects keyed by node ID. Each node has a `settings` property
     * (stdClass) containing visible text under various property names.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_beaver_builder($post_id) {
        $raw = get_post_meta($post_id, '_fl_builder_data', true);
        if (empty($raw)) {
            return '';
        }

        // WordPress auto-unserializes; fall back to maybe_unserialize for safety.
        $data = is_string($raw) ? maybe_unserialize($raw) : $raw;
        if (!is_array($data) && !is_object($data)) {
            return '';
        }

        $texts = array();
        // Convert to array for uniform walking.
        $data_array = json_decode(wp_json_encode($data), true);
        if (!is_array($data_array)) {
            return '';
        }

        // Beaver uses arbitrary text property names per module; do a generic
        // visible-text walk rather than a key whitelist.
        self::walk_generic_extract($data_array, $texts);
        return implode("\n", array_filter($texts));
    }

    /* ─────────────────────────────────────────────────────────────────
     * Oxygen — three storage formats depending on version:
     *   - Classic legacy: `_ct_builder_shortcodes` (shortcode string)
     *   - Classic modern: `_ct_builder_json_v2` (JSON tree)
     *   - Oxygen 6.0+:    `_oxygen_data` (JSON envelope with tree_json_string
     *                     containing a double-encoded JSON tree; element type
     *                     OxygenElements\Text, text under properties.content.content.text)
     * We try all and combine — migrated pages may keep multiple keys.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_oxygen($post_id) {
        $parts = array();

        // Classic legacy: shortcode dump
        $shortcodes = get_post_meta($post_id, '_ct_builder_shortcodes', true);
        if (!empty($shortcodes) && is_string($shortcodes)) {
            // Strip shortcode brackets/attrs, keep inner text
            $stripped = preg_replace('/\[[^\]]+\]/', ' ', $shortcodes);
            $parts[] = wp_strip_all_tags($stripped);
        }

        // Classic modern: JSON tree
        $json = get_post_meta($post_id, '_ct_builder_json_v2', true);
        if (!empty($json)) {
            $data = is_string($json) ? json_decode($json, true) : $json;
            if (is_array($data)) {
                $texts = array();
                self::walk_keyed_extract($data, self::OXYGEN_TEXT_KEYS, $texts);
                if (!empty($texts)) {
                    $parts[] = implode("\n", $texts);
                }
            }
        }

        // Oxygen 6.0+ — double-encoded JSON in `_oxygen_data.tree_json_string`
        $oxygen6 = get_post_meta($post_id, '_oxygen_data', true);
        if (!empty($oxygen6)) {
            $outer = is_string($oxygen6) ? json_decode($oxygen6, true) : $oxygen6;
            if (is_array($outer) && !empty($outer['tree_json_string']) && is_string($outer['tree_json_string'])) {
                $tree = json_decode($outer['tree_json_string'], true);
                if (is_array($tree) && !empty($tree['root'])) {
                    $texts = array();
                    self::walk_keyed_extract($tree['root'], self::OXYGEN6_TEXT_KEYS, $texts);
                    if (!empty($texts)) {
                        $parts[] = implode("\n", $texts);
                    }
                }
            }
        }

        return implode("\n", array_filter($parts));
    }

    /* ─────────────────────────────────────────────────────────────────
     * ACF (Advanced Custom Fields) — read by field TYPE, via
     * get_field_objects(). Works with both ACF Free and Pro.
     *
     * This used to call get_fields(), which returns values with no types at
     * all, and hand the lot to walk_generic_extract(). That collected every
     * string of three characters or more — so a field holding internal notes,
     * a contact address or a staff name went to the index beside the product
     * description, and nothing in the value distinguished them.
     *
     * Types in ACF_SKIP_TYPES are dropped; nested containers are walked; and
     * anything else, including a type this plugin has never heard of, is
     * indexed. An unknown type is far more likely to be someone's custom text
     * field than a credential, and the alternative — an allowlist — would
     * quietly stop indexing content as ACF grows.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_acf($post_id) {
        // Types come from get_field_objects(); get_fields() cannot provide
        // them. If ACF is too old to offer it, index nothing from ACF rather
        // than fall back to guessing from values — that guess is the bug.
        if (!function_exists('get_field_objects')) {
            return '';
        }

        $fields = get_field_objects($post_id);
        if (!is_array($fields) || empty($fields)) {
            return '';
        }

        $texts = array();

        foreach ($fields as $field) {
            self::collect_acf_field($field, $texts);
        }

        return implode("\n", array_filter($texts));
    }

    /**
     * Index one ACF field, by type.
     *
     * Used for top-level fields and for sub-fields alike, so a repeater
     * nested in a group obeys exactly the same rule as a field on its own.
     *
     * @param array $field  Field object: type, value, and for containers
     *                      sub_fields / layouts.
     * @param array $texts  Collected strings, by reference.
     */
    private static function collect_acf_field($field, &$texts) {
        if (!is_array($field) || empty($field['type']) || !is_string($field['type'])) {
            return;
        }

        if (in_array($field['type'], self::ACF_SKIP_TYPES, true)) {
            return;
        }

        if (in_array($field['type'], self::ACF_NESTED_TYPES, true)) {
            self::collect_acf_nested($field, $texts);
            return;
        }

        if (!isset($field['value'])) {
            return;
        }

        // walk_generic_extract() runs array_walk_recursive(), which needs an
        // array — a plain text field's value is a string.
        $value = is_array($field['value']) ? $field['value'] : array($field['value']);

        self::walk_generic_extract($value, $texts);
    }

    /**
     * Walk a repeater, group or flexible-content field.
     *
     * Every value inside a container is reached through its own sub-field
     * definition, so the type rule applies at every depth. A sub-field whose
     * definition cannot be found is skipped: an unreadable structure is not an
     * invitation to go back to guessing from values.
     *
     * @param array $field
     * @param array $texts  By reference.
     */
    private static function collect_acf_nested($field, &$texts) {
        if (!isset($field['value']) || !is_array($field['value']) || empty($field['value'])) {
            return;
        }

        // A group is one row of named sub-fields; a repeater and flexible
        // content are lists of such rows. Normalise so all three walk alike.
        $rows = ($field['type'] === 'group') ? array($field['value']) : $field['value'];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $definitions = self::acf_row_definitions($field, $row);

            foreach ($row as $name => $value) {
                if (!isset($definitions[$name]) || !is_array($definitions[$name])) {
                    continue;
                }

                $definition          = $definitions[$name];
                $definition['value'] = $value;

                self::collect_acf_field($definition, $texts);
            }
        }
    }

    /**
     * Sub-field definitions that apply to one row of a container.
     *
     * Repeaters and groups declare sub_fields once. Flexible content declares
     * a set per layout, and a row names its layout in acf_fc_layout — so only
     * that layout's sub-fields apply, and two layouts reusing a name with
     * different types cannot be confused with one another.
     *
     * @param array $field
     * @param array $row
     * @return array name => definition
     */
    private static function acf_row_definitions($field, $row) {
        $definitions = array();

        if (!empty($field['sub_fields']) && is_array($field['sub_fields'])) {
            foreach ($field['sub_fields'] as $sub) {
                if (is_array($sub) && !empty($sub['name']) && is_string($sub['name'])) {
                    $definitions[$sub['name']] = $sub;
                }
            }
        }

        if (!empty($field['layouts']) && is_array($field['layouts'])) {
            $row_layout = isset($row['acf_fc_layout']) && is_string($row['acf_fc_layout'])
                ? $row['acf_fc_layout']
                : null;

            foreach ($field['layouts'] as $layout) {
                if (!is_array($layout) || empty($layout['sub_fields']) || !is_array($layout['sub_fields'])) {
                    continue;
                }

                if ($row_layout !== null && isset($layout['name']) && $layout['name'] !== $row_layout) {
                    continue;
                }

                foreach ($layout['sub_fields'] as $sub) {
                    if (is_array($sub) && !empty($sub['name']) && is_string($sub['name'])) {
                        $definitions[$sub['name']] = $sub;
                    }
                }
            }
        }

        return $definitions;
    }

    /* ─────────────────────────────────────────────────────────────────
     * Meta Box — popular alternative to ACF (~600k active installs).
     * Stores field values in wp_postmeta under user-defined keys, so we
     * cannot detect them by key. Instead, we read the field registry via
     * the `rwmb_meta_boxes` filter and iterate registered text fields.
     * Group fields (Meta Box's "group" type) are walked recursively.
     * ───────────────────────────────────────────────────────────────── */
    private static function extract_metabox($post_id) {
        if (!function_exists('rwmb_meta')) {
            return ''; // Meta Box not active
        }

        $post_type = get_post_type($post_id);
        if (!$post_type) {
            return '';
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party hook owned by the Meta Box plugin; we are the consumer, not the publisher.
        $meta_boxes = apply_filters('rwmb_meta_boxes', array());
        if (empty($meta_boxes) || !is_array($meta_boxes)) {
            return '';
        }

        $texts = array();

        foreach ($meta_boxes as $meta_box) {
            // Filter to current post type
            $box_post_types = isset($meta_box['post_types']) ? (array) $meta_box['post_types'] : array('post');
            if (!in_array($post_type, $box_post_types, true)) {
                continue;
            }

            if (empty($meta_box['fields']) || !is_array($meta_box['fields'])) {
                continue;
            }

            foreach ($meta_box['fields'] as $field) {
                self::collect_metabox_field($field, $post_id, $texts);
            }
        }

        return implode("\n", array_filter($texts));
    }

    private static function collect_metabox_field($field, $post_id, &$texts) {
        if (empty($field['id']) || empty($field['type'])) {
            return;
        }

        // Group: read the stored value once, then hand each sub-field to the
        // same value handler the top level uses. Deciding what a type means in
        // two places is how the type lists drift apart.
        if ($field['type'] === 'group' && !empty($field['fields']) && is_array($field['fields'])) {
            $group_value = rwmb_meta($field['id'], '', $post_id);
            if (!is_array($group_value)) {
                return;
            }

            // Clone groups return an array of items; a single group returns one flat array.
            $items = (isset($group_value[0]) && is_array($group_value[0])) ? $group_value : array($group_value);

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                foreach ($field['fields'] as $subfield) {
                    if (empty($subfield['id']) || empty($subfield['type'])) {
                        continue;
                    }
                    if (!isset($item[$subfield['id']])) {
                        continue;
                    }
                    self::collect_metabox_value($subfield, $item[$subfield['id']], $texts);
                }
            }
            return;
        }

        self::collect_metabox_value($field, rwmb_meta($field['id'], '', $post_id), $texts);
    }

    /**
     * Index one Meta Box value according to its field's declared type.
     *
     * Shared by top-level fields and by group sub-fields, so both obey one
     * type list rather than two that can drift.
     *
     * @param array $field  Field definition (type, and options for choice fields)
     * @param mixed $value  Stored value: a string, or an array for cloned and
     *                      multi-choice fields
     * @param array $texts  By reference
     */
    private static function collect_metabox_value($field, $value, &$texts) {
        $type = $field['type'];

        if (in_array($type, self::METABOX_OPTION_TYPES, true)) {
            self::collect_metabox_options($field, $value, $texts);
            return;
        }

        if (!in_array($type, self::METABOX_TEXT_TYPES, true)) {
            return;
        }

        // Cloneable fields return an array of values.
        foreach ((is_array($value) ? $value : array($value)) as $single) {
            if (!is_string($single)) {
                continue;
            }
            $clean = wp_strip_all_tags($single);
            if (self::is_visible_text($clean)) {
                $texts[] = $clean;
            }
        }
    }

    /**
     * Index the LABELS a choice field's stored keys stand for.
     *
     * The stored value is a key; the label is the words a shopper would
     * actually type. A key with no matching label is skipped rather than
     * indexed as it stands — putting 'mat_merino' in the index helps nobody
     * and crowds out the text that would.
     *
     * @param array $field
     * @param mixed $value  One key, or an array of keys
     * @param array $texts  By reference
     */
    private static function collect_metabox_options($field, $value, &$texts) {
        if (empty($field['options']) || !is_array($field['options'])) {
            return;
        }

        foreach ((is_array($value) ? $value : array($value)) as $key) {
            if (!is_string($key) && !is_int($key)) {
                continue;
            }
            if (!isset($field['options'][$key]) || !is_string($field['options'][$key])) {
                continue;
            }

            $clean = wp_strip_all_tags($field['options'][$key]);
            if (self::is_visible_text($clean)) {
                $texts[] = $clean;
            }
        }
    }

    /* ─────────────────────────────────────────────────────────────────
     * Custom Product Tabs for WooCommerce (YIKES, ~80k installs) — extra
     * product tabs such as specification, sizing or care instructions.
     *
     * Neither WooCommerce search nor Queryra up to 1.5.6 could see this text.
     * ───────────────────────────────────────────────────────────────── */

    private static function extract_product_tabs($post_id) {
        // Plugin inactive means the tabs are not rendered either, so the text
        // is not something a visitor could have found. Leave it out.
        if (!class_exists('YIKES_Custom_Product_Tabs')) {
            return '';
        }

        $raw = get_post_meta($post_id, self::PRODUCT_TABS_META, true);

        // Some installs hold the array as a serialized string, so the single
        // unserialize get_post_meta() does is not enough; the owning plugin
        // guards against the same thing. allowed_classes is false, so no
        // object is ever built out of stored data.
        if (is_string($raw) && is_serialized($raw)) {
            // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes => false; safer than core's maybe_unserialize(), which omits it.
            $raw = unserialize(trim($raw), array('allowed_classes' => false));
        }

        if (empty($raw) || !is_array($raw)) {
            return '';
        }

        $texts = array();

        foreach ($raw as $tab) {
            if (!is_array($tab)) {
                continue;
            }

            // The front end skips a tab with an empty title outright, content
            // and all. Indexing it would put text in the record that nobody
            // can reach on the page.
            $title = isset($tab['title']) ? trim(wp_strip_all_tags((string) $tab['title'])) : '';
            if ($title === '') {
                continue;
            }

            $texts[] = $title;

            if (empty($tab['content']) || !is_string($tab['content'])) {
                continue;
            }

            // Content is echoed through the_content, so shortcodes run and the
            // visitor sees their output. flatten_content() drops the markers
            // and keeps the inner text, which is as close as we get at sync
            // time without rendering the page.
            $content = Queryra_Sync::flatten_content(wp_unslash($tab['content']));
            if ($content !== '') {
                $texts[] = $content;
            }
        }

        $out = trim(implode("\n", $texts));

        if (mb_strlen($out) > self::PRODUCT_TABS_MAX) {
            $out = trim(mb_substr($out, 0, self::PRODUCT_TABS_MAX));
        }

        return $out;
    }

    /* ─────────────────────────────────────────────────────────────────
     * Walkers — two strategies:
     *
     * 1. walk_keyed_extract — for builders with known text-bearing keys
     *    (Elementor, Breakdance, Oxygen). Precise; no false positives.
     *
     * 2. walk_generic_extract — for builders with arbitrary structure
     *    (Beaver Builder). Looser; relies on noise filtering downstream.
     * ───────────────────────────────────────────────────────────────── */

    private static function walk_keyed_extract($data, $keys, &$out) {
        if (!is_array($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                self::walk_keyed_extract($value, $keys, $out);
                continue;
            }

            if (!is_string($value) || trim($value) === '') {
                continue;
            }

            // Skip keys starting with underscore (internal settings: _padding, _margin, etc.)
            if (is_string($key) && substr($key, 0, 1) === '_') {
                continue;
            }

            if (in_array($key, $keys, true) && self::is_visible_text($value)) {
                $out[] = wp_strip_all_tags($value);
            }
        }
    }

    private static function walk_generic_extract($data, &$out) {
        array_walk_recursive($data, function($value, $key) use (&$out) {
            if (!is_string($value) || trim($value) === '') {
                return;
            }
            if (is_string($key) && substr($key, 0, 1) === '_') {
                return;
            }
            if (!self::is_visible_text($value)) {
                return;
            }
            $out[] = wp_strip_all_tags($value);
        });
    }

    /**
     * Decides whether a string looks like visible human-readable content
     * (vs. a CSS value, hex color, ID, class name, or other technical noise).
     */
    private static function is_visible_text($value) {
        $value = trim($value);
        $len   = strlen($value);

        if ($len < 3) {
            return false;
        }

        // Pure number, optionally with CSS unit
        if (preg_match('/^\d+(\.\d+)?(px|em|rem|%|vh|vw|pt|deg|s|ms)?$/i', $value)) {
            return false;
        }

        // Hex colors (#fff, #ffffff, #ffffff80)
        if (preg_match('/^#[0-9a-f]{3,8}$/i', $value)) {
            return false;
        }

        // CSS color functions
        if (preg_match('/^(rgba?|hsla?|var)\s*\(/i', $value)) {
            return false;
        }

        // Likely a CSS selector or class chain
        if (preg_match('/^[.#][\w\-]+(\s+[.#][\w\-]+)*$/', $value)) {
            return false;
        }

        // Single boolean-ish strings
        if (in_array(strtolower($value), array('yes', 'no', 'true', 'false', 'on', 'off', 'auto', 'inherit', 'none', 'default'), true)) {
            return false;
        }

        // Pure URL (image, file, page link in ACF fields — these are not content text)
        if (preg_match('/^https?:\/\/\S+$/i', $value)) {
            return false;
        }

        // Date/time formats (YYYY-MM-DD, HH:MM, timestamps)
        if (preg_match('/^\d{4}-\d{2}-\d{2}(\s\d{2}:\d{2}(:\d{2})?)?$/', $value)) {
            return false;
        }

        // No letters at all → not human text
        if (!preg_match('/[a-zA-Z\x{00C0}-\x{017F}\x{0400}-\x{04FF}\x{4E00}-\x{9FFF}]/u', $value)) {
            return false;
        }

        return true;
    }

    /**
     * Final cleanup: normalize whitespace, dedupe newlines.
     */
    private static function clean_text($text) {
        if ($text === '' || $text === null) {
            return '';
        }
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);
        return trim($text);
    }
}
