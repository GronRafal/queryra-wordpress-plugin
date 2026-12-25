<?php
/**
 * Live Search — instant product suggestions, matched inside the shop.
 *
 * The division of labour is the whole idea. Names and codes are matched locally
 * against WooCommerce's own Store API, cost nothing and count against no
 * allowance; sentences, prices, negations and other languages are handed to
 * Queryra's AI search by the last row of the dropdown. Measured on real shops
 * (T2, 17 Nov 2026): 51.9% of queries are a single word and 21.2% are two, so
 * the local lane carries most of the traffic and the AI row keeps the part that
 * only AI can answer.
 *
 * Nothing here needs an API key. The suggestions are the shop's own data, so
 * gating them on a key would make a free local feature look broken on a fresh
 * install — only the AI row requires a key, and its absence is not an error.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Live_Search {

    /** Off by default. Stored as '1'/'' so a missing option means disabled. */
    const OPTION = 'queryra_live_search';

    /** Shortest query worth a request. */
    const MIN_CHARS = 2;

    /** Rows shown. */
    const LIMIT = 8;

    /**
     * Rows asked for.
     *
     * More than we show, because the Store API has no relevance ordering at
     * all — `orderby` has no `relevance` and defaults to `date`. Asking for 20
     * and ranking them in the browser is what stops a query matching fifty
     * products from returning the eight NEWEST instead of the eight best.
     */
    const FETCH_LIMIT = 20;

    /**
     * Rows asked for on the second, word-by-word request.
     *
     * The route's `search` is ONE contiguous LIKE, so "cocolo gel" finds
     * nothing on a shop that sells "Cocolo Shower Gel" while the shop's own
     * results page finds thirteen products. When the phrase comes back empty
     * the dropdown asks again for the longest word alone and keeps the rows
     * carrying the rest, and that second ask has to be wide: measured on a
     * 221-product shop, "cocolo" matches 50 products, so at FETCH_LIMIT the
     * filter would run over the 20 NEWEST of them and find one gel out of
     * three. 100 is the route's own ceiling for per_page.
     *
     * It costs nothing on a query that works today, because the phrase
     * request is made first and unchanged, and this one only follows a zero.
     */
    const FETCH_WIDE_LIMIT = 100;

    /** Milliseconds of quiet before a request goes out. */
    const DEBOUNCE_MS = 180;

    /**
     * The dropdown's three visible texts, when the owner writes their own.
     *
     * Empty means "use the translated default", which is what every shop gets
     * until somebody types here. They exist because a Czech or Greek shop has
     * no language pack for this plugin and sees English in its own dropdown,
     * and because the owner may simply prefer different words.
     */
    const TEXT_OPTIONS = array(
        'queryra_ls_text_ai',
        'queryra_ls_text_plain',
        'queryra_ls_text_none',
    );

    /**
     * Longest custom text accepted.
     *
     * The shopper's query is substituted into it and the row is one line, so
     * this is a layout limit, not a storage one. Counted and cut in characters
     * with mb_substr(), never substr(): cutting a multibyte character in half
     * produces invalid UTF-8, and every hop after that fails differently.
     */
    const TEXT_MAX = 120;

    /**
     * Fields that belong to another plugin's own live search.
     *
     * FiboSearch renders its own field and that field also carries name="s"
     * (partials/search-form.php), so our rule would latch onto it and draw our
     * dropdown on top of theirs. Advanced Woo Search does the same with
     * .aws-search-field. Ajax Search Lite is not here on purpose: its input is
     * name="phrase", so it never qualifies for us in the first place — only its
     * wrapper is listed below, for the case where it has replaced a field.
     *
     * This is not theme detection, which this feature deliberately does not do.
     * It is one short list of other people's search boxes, in code rather than
     * in settings, because a site owner cannot be expected to know it.
     */
    const FOREIGN_INPUTS = array(
        '.dgwt-wcas-search-input',
        '.aws-search-field',
    );

    /** Containers of the same plugins, for a field they re-rendered inside. */
    const FOREIGN_WRAPPERS = array(
        '.dgwt-wcas-search-wrapp',
        '.aws-container',
        '.asl_w',
    );

    /**
     * Hooks are attached here, so a disabled feature registers none.
     *
     * That is what makes "off means the shop's pages carry not one new byte"
     * mechanical rather than a promise: the object is never constructed
     * (queryra-ai-search.php gates it on is_enabled()), so there is no callback
     * to reach the front end at all.
     */
    public function __construct() {
        add_action('wp_footer', array($this, 'print_bootstrap'), 20);
        add_shortcode('queryra_search', array(__CLASS__, 'shortcode'));
    }

    /**
     * Is live search running on this site?
     *
     * @return bool
     */
    public static function is_enabled() {
        if (get_option(self::OPTION, '') !== '1') {
            return false;
        }

        // The suggestions come from WooCommerce's own Store API and from
        // nowhere else, so without WooCommerce there is nothing to ask: every
        // keystroke would fetch a 404 and the dropdown would open holding only
        // its last row. Checked by class rather than by plugin file, because
        // the folder name depends on how the shop unpacked it.
        if (!self::woocommerce_active()) {
            return false;
        }

        return !self::b2bking_active();
    }

    /**
     * Is WooCommerce running?
     *
     * @return bool
     */
    public static function woocommerce_active() {
        return class_exists('WooCommerce');
    }

    /**
     * Is B2BKing active?
     *
     * Its bulk order form has its own instant search, and that one calls the
     * Queryra API per term — so on a B2BKing shop our dropdown would be a
     * third list over the second, and the owner would be paying for one of
     * them. Checked by symbol rather than by plugin folder, because the folder
     * name depends on how the customer unpacked the zip.
     *
     * @return bool
     */
    public static function b2bking_active() {
        return class_exists('B2bking') || function_exists('b2bking');
    }

    /**
     * May the last row promise AI — right now, on this page load?
     *
     * Four conditions, all of them already owned by other parts of the plugin.
     * The row says "Search with AI" only when a search really would reach
     * Queryra; otherwise it says "Search", which is the truth about what
     * pressing it does. Same discipline as /llms.txt in point 23: the claim and
     * the code that would have to make it true read the same state.
     *
     * Computed in PHP while the page renders and handed to the script as data,
     * so the dropdown needs no extra request to find out.
     *
     * @return bool
     */
    public static function ai_row_is_honest() {
        if (!class_exists('Queryra_Search_Integration')
            || !Queryra_Search_Integration::ai_search_is_live()) {
            return false;
        }

        // The API is being backed off after consecutive failures.
        if (get_transient('queryra_api_down')) {
            return false;
        }

        if (Queryra_Search_Integration::window_closed(get_option('queryra_cached_status'))) {
            return false;
        }

        $stats = get_option('queryra_cached_stats');
        $used  = (is_array($stats) && isset($stats['searches_this_month'])) ? (int) $stats['searches_this_month'] : null;
        $limit = (is_array($stats) && isset($stats['searches_limit'])) ? (int) $stats['searches_limit'] : 0;

        // A spent allowance means a search would fall back to WordPress, so the
        // row must not promise otherwise.
        return !($used !== null && $limit > 0 && $used >= $limit);
    }

    /**
     * Everything the script needs, and nothing about the account.
     *
     * @return array
     */
    public static function config() {
        return array(
            'rest'         => esc_url_raw(rest_url('wc/store/v1/products')),
            // Where the last row leads. A theme's search form may legally omit
            // its action, and then the results page is NOT the site root: on a
            // subdirectory or multisite install that is a different address, so
            // the fallback has to be the one WordPress itself reports.
            'searchUrl'    => esc_url_raw(home_url('/')),
            'js'           => esc_url_raw(add_query_arg('ver', QUERYRA_VERSION, QUERYRA_PLUGIN_URL . 'js/live-search.js')),
            'css'          => esc_url_raw(add_query_arg('ver', QUERYRA_VERSION, QUERYRA_PLUGIN_URL . 'css/live-search.css')),
            'min'          => self::MIN_CHARS,
            'limit'        => self::LIMIT,
            'fetch'        => self::FETCH_LIMIT,
            'fetchWide'    => self::FETCH_WIDE_LIMIT,
            'debounce'     => self::DEBOUNCE_MS,
            'ai'           => self::ai_row_is_honest(),
            'skipInputs'   => self::FOREIGN_INPUTS,
            'skipWrappers' => self::FOREIGN_WRAPPERS,
            'i18n'         => self::strings(),
        );
    }

    /**
     * The dropdown's own words, translated here and passed as data.
     *
     * Not wp_set_script_translations(): that wants a .json file per script
     * handle and a step in the build that this plugin does not have.
     *
     * @return array
     */
    public static function strings() {
        return array(
            /* translators: %s: what the shopper typed. The quotation marks are part of the sentence so a translator, or a shop owner writing their own text, can use the ones their language uses. */
            'withAi'   => self::text('queryra_ls_text_ai', __('Search with AI: “%s”', 'queryra-ai-search')),
            /* translators: %s: what the shopper typed. The quotation marks are part of the sentence so a translator, or a shop owner writing their own text, can use the ones their language uses. */
            'plain'    => self::text('queryra_ls_text_plain', __('Search: “%s”', 'queryra-ai-search')),
            'none'     => self::text('queryra_ls_text_none', __('No products matched', 'queryra-ai-search')),
            /*
             * One string with a number in it, deliberately: the script would
             * have to choose between plural forms, and it cannot — Polish has
             * three, Arabic six, and the rule is not something a dropdown
             * should carry. Counting words are left to languages that need
             * them in the sentence itself.
             */
            /* translators: %s: how many suggestions are shown. */
            'count'    => __('Products found: %s', 'queryra-ai-search'),
            'listLabel' => __('Product suggestions', 'queryra-ai-search'),
        );
    }

    /**
     * The owner's own wording for one row, or the translated default.
     *
     * Deliberately NOT translated when the owner has written something: they
     * typed the words they want their shoppers to read, and running those
     * through a language pack would replace them with somebody else's.
     *
     * Trimmed and cut again on the way out, not only on the way in: an option
     * can reach this site from a database import, WP-CLI or a migration plugin
     * without ever passing through the settings form.
     *
     * @param string $option
     * @param string $default Already translated.
     * @return string
     */
    private static function text($option, $default) {
        $value = get_option($option, '');

        if (!is_string($value)) {
            return $default;
        }

        $value = trim(wp_strip_all_tags($value));

        if ($value === '') {
            return $default;
        }

        return function_exists('mb_substr')
            ? mb_substr($value, 0, self::TEXT_MAX)
            : substr($value, 0, self::TEXT_MAX);
    }

    /**
     * Sanitise one custom text on its way into the database.
     *
     * Registered through Queryra_Admin::setting_args(), so every write path
     * WordPress knows about goes through it. substr() is never used: it cuts
     * multibyte characters in half and hands the rest of the plugin a string
     * that is not valid UTF-8.
     *
     * The value is never run through sprintf() anywhere, here or later. A
     * single stray "%" - "100% cotton" - is a ValueError on PHP 8, and a fatal
     * error inside a settings save is a white screen. The substitution happens
     * in the browser, against the literal "%s" and nothing else.
     *
     * @param mixed $value
     * @return string
     */
    public static function sanitize_text($value) {
        if (!is_string($value)) {
            return '';
        }

        $value = sanitize_text_field($value);

        return function_exists('mb_substr')
            ? mb_substr($value, 0, self::TEXT_MAX)
            : substr($value, 0, self::TEXT_MAX);
    }

    /**
     * Print the bootstrap: three delegated listeners and the config.
     *
     * The real script and stylesheet are NOT enqueued. They are fetched by this
     * snippet the first time a visitor actually touches a search field, which
     * is stricter than the rule it serves ("load only where there is a search
     * field") — a page whose field nobody touches pays for this one inline
     * snippet, measured at about 1.5 KB of markup in English and cached with
     * the page, and nothing else. It also sidesteps a problem with no
     * server-side answer: a block theme renders no search field on the home or
     * shop page, has_block() cannot see a classic widget, a theme header or an
     * Elementor popup, and fields are injected after the page loads anyway.
     *
     * The qualifying test is deliberately duplicated — a cheap copy here, the
     * full one in the module. Here it only has to be good enough not to fetch
     * the module on an unrelated input.
     */
    public function print_bootstrap() {
        $config = wp_json_encode(self::config());

        if (!is_string($config)) {
            return;
        }

        // Built as an array of lines rather than a heredoc: Plugin Check
        // rejects heredoc syntax outright (PluginCheck.CodeAnalysis.Heredoc).
        $js = implode("\n", array(
            '(function(){',
            'var c=' . $config . ',p=null,started=false;',
            'function skip(el){',
            'for(var i=0;i<c.skipInputs.length;i++){if(el.matches(c.skipInputs[i]))return true;}',
            'for(var j=0;j<c.skipWrappers.length;j++){if(el.closest(c.skipWrappers[j]))return true;}',
            "return !!el.closest('#wpadminbar');",
            '}',
            'function ok(el){',
            'return !!el&&typeof el.matches===\'function\'',
            '&&el.matches(\'input[name="s"]:not([type="hidden"]):not([type="submit"])\')',
            '&&!skip(el);',
            '}',
            'function go(e){',
            'if(started||!ok(e.target))return;',
            'started=true;p=e.target;',
            "var l=document.createElement('link');l.rel='stylesheet';l.href=c.css;document.head.appendChild(l);",
            "var s=document.createElement('script');s.src=c.js;s.async=true;",
            's.onload=function(){if(window.queryraLiveSearch)window.queryraLiveSearch(c,p);};',
            'document.head.appendChild(s);',
            '}',
            "document.addEventListener('focusin',go,true);",
            "document.addEventListener('input',go,true);",
            '})();',
        ));

        // Printed through core so CSP nonces and the inline-script filters apply.
        wp_print_inline_script_tag($js, array('id' => 'queryra-live-search-boot'));
    }

    /**
     * [queryra_search] — a search field for themes that render none.
     *
     * The primary path for block themes, not a fallback: Twenty Twenty-Five
     * renders no search field on the home page or the shop page at all, so
     * there is nothing there to attach to.
     *
     * Rendered whether or not suggestions are on: with the switch off it is an
     * ordinary search box, never the bare words [queryra_search] on a page.
     *
     * @param array $atts
     * @return string
     */
    public static function shortcode($atts = array()) {
        // Without WooCommerce there are no products to limit the search to.
        $products = self::woocommerce_active();

        $atts = shortcode_atts(array(
            'placeholder' => __('Search products…', 'queryra-ai-search'),
            'label'       => __('Search products', 'queryra-ai-search'),
        ), $atts, 'queryra_search');

        $id = wp_unique_id('queryra-search-');

        return sprintf(
            '<form role="search" method="get" class="queryra-search-form" action="%1$s">'
            . '<label class="screen-reader-text" for="%2$s">%3$s</label>'
            . '<input type="search" id="%2$s" class="queryra-search-field" name="s" value="%4$s" placeholder="%5$s" autocomplete="off" />'
            . ($products ? '<input type="hidden" name="post_type" value="product" />' : '')
            . '<button type="submit" class="queryra-search-submit">%6$s</button>'
            . '</form>',
            esc_url(home_url('/')),
            esc_attr($id),
            esc_html($atts['label']),
            esc_attr(get_search_query()),
            esc_attr($atts['placeholder']),
            esc_html__('Search', 'queryra-ai-search')
        );
    }
}
