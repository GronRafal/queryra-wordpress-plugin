<?php
/**
 * What an owner sees before a Queryra account is connected.
 *
 * Two cards, shared by the first wizard screen and the Settings tab: live
 * search, which works on the shop's own data with no account, and the free
 * account that adds AI search. One copy of each, so the two screens cannot end
 * up promising different things.
 *
 * Nothing in here sends anything to Queryra. The readme says that nothing
 * leaves a site on its own before a key is connected, and a click on "Create
 * free account" is not an exception to that.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Onboarding {

    const SIGNUP_URL   = 'https://queryra.com/signup';
    const SHOWCASE_URL = 'https://queryra.com/showcase';

    /** Tabs with nothing to show until an account is connected. */
    const ACCOUNT_TABS = array('records', 'sync', 'search-history', 'cache');

    public static function init() {
        add_action('wp_ajax_queryra_wizard_set_live_search', array(__CLASS__, 'ajax_set_live_search'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
    }

    /**
     * Is this an install without a key?
     *
     * An empty key only. A key that stopped working belongs to an owner who
     * already has an account, and offering them a new one is the wrong answer.
     *
     * @return bool
     */
    public static function needs_account() {
        return trim((string) get_option('queryra_api_key', '')) === '';
    }

    /**
     * Can live search be offered here at all?
     *
     * The same two conditions Queryra_Live_Search::is_enabled() applies, so the
     * card never offers a switch that would do nothing.
     *
     * @return bool
     */
    public static function can_offer_live_search() {
        return Queryra_Live_Search::woocommerce_active() && !Queryra_Live_Search::b2bking_active();
    }

    /** The tab to open: one that is hidden without an account becomes Settings. */
    public static function visible_tab($tab) {
        if (self::needs_account() && in_array($tab, self::ACCOUNT_TABS, true)) {
            return 'settings';
        }
        return $tab;
    }

    /** Is there a published product to suggest? */
    private static function has_products() {
        $counts = wp_count_posts('product');
        return is_object($counts) && !empty($counts->publish);
    }

    private static function shop_url() {
        $url = function_exists('wc_get_page_permalink') ? wc_get_page_permalink('shop') : '';
        return $url ? $url : home_url('/');
    }

    public static function enqueue_assets($hook) {
        $screens = array('toplevel_page_queryra-search', 'queryra_page_queryra-setup-wizard');
        if (!in_array($hook, $screens, true) || !self::needs_account()) {
            return;
        }

        $live = self::can_offer_live_search();

        // Live search first: the card's script starts it on the trial field.
        if ($live) {
            wp_enqueue_style('queryra-live-search', QUERYRA_PLUGIN_URL . 'css/live-search.css', array(), QUERYRA_VERSION);
            wp_enqueue_script('queryra-live-search', QUERYRA_PLUGIN_URL . 'js/live-search.js', array(), QUERYRA_VERSION, true);
        }

        wp_enqueue_style('queryra-onboarding', QUERYRA_PLUGIN_URL . 'css/onboarding.css', array(), QUERYRA_VERSION);
        wp_enqueue_script('queryra-onboarding', QUERYRA_PLUGIN_URL . 'js/onboarding.js', $live ? array('queryra-live-search') : array(), QUERYRA_VERSION, true);

        if (!$live) {
            return;
        }

        wp_localize_script('queryra-onboarding', 'queryraOnboarding', array(
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('queryra_wizard'),
            'shopUrl' => esc_url_raw(self::shop_url()),
            'live'    => Queryra_Live_Search::config(),
            'failed'  => __('That did not work. Reload the page and try again.', 'queryra-ai-search'),
            'copied'  => __('Copied', 'queryra-ai-search'),
        ));
    }

    /**
     * AJAX: turn live search on or off, from a click on the card.
     *
     * The only place in the setup flow that writes this switch, and only on a
     * click. It ships off and an update never touches it.
     */
    public static function ajax_set_live_search() {
        check_ajax_referer('queryra_wizard', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Unauthorized'), 403);
            return;
        }

        $on = isset($_POST['on']) && sanitize_key(wp_unslash($_POST['on'])) === '1';

        if ($on && !self::can_offer_live_search()) {
            wp_send_json_error(array('message' => 'Unavailable'), 409);
            return;
        }

        update_option(Queryra_Live_Search::OPTION, $on ? '1' : '0');

        wp_send_json_success(array('on' => $on));
    }

    /** Card 1: suggestions while they type. WooCommerce only. */
    public static function render_live_search_card() {
        if (!self::can_offer_live_search()) {
            return;
        }

        $on     = Queryra_Live_Search::is_enabled();
        $blocks = function_exists('wp_is_block_theme') && wp_is_block_theme();
        ?>
        <section class="queryra-ob-card" id="queryra-ob-live" data-on="<?php echo $on ? '1' : '0'; ?>">
            <h3><?php esc_html_e('Suggestions while they type', 'queryra-ai-search'); ?></h3>
            <p><?php esc_html_e('Name, picture and price, straight from your store. Works now, no account needed.', 'queryra-ai-search'); ?></p>

            <div class="queryra-ob-off">
                <button type="button" class="button button-secondary button-large" id="queryra-ob-live-on"><?php esc_html_e('Turn on', 'queryra-ai-search'); ?></button>
                <p class="queryra-ob-small"><?php esc_html_e('Already have suggestions from your theme or another plugin? Leave this off.', 'queryra-ai-search'); ?></p>
            </div>

            <div class="queryra-ob-on">
                <?php if (self::has_products()): ?>
                    <p class="queryra-ob-status">
                        <strong><?php esc_html_e('On. Try it: type a product name.', 'queryra-ai-search'); ?></strong>
                        <button type="button" class="button-link" id="queryra-ob-live-off"><?php esc_html_e('Turn off', 'queryra-ai-search'); ?></button>
                    </p>
                    <form role="search" method="get" action="<?php echo esc_url(home_url('/')); ?>" target="_blank" class="queryra-ob-try">
                        <label class="screen-reader-text" for="queryra-ob-try"><?php esc_html_e('Search products', 'queryra-ai-search'); ?></label>
                        <input type="search" id="queryra-ob-try" name="s" autocomplete="off" placeholder="<?php esc_attr_e('Search products…', 'queryra-ai-search'); ?>">
                        <input type="hidden" name="post_type" value="product">
                    </form>
                <?php else: ?>
                    <p class="queryra-ob-status">
                        <strong><?php esc_html_e('On. Add a product first, then try it here.', 'queryra-ai-search'); ?></strong>
                        <button type="button" class="button-link" id="queryra-ob-live-off"><?php esc_html_e('Turn off', 'queryra-ai-search'); ?></button>
                    </p>
                <?php endif; ?>
                <p class="queryra-ob-small"><?php esc_html_e('Using a page cache? Clear it so visitors see this too.', 'queryra-ai-search'); ?></p>

                <div class="queryra-ob-nobox" id="queryra-ob-nobox" hidden>
                    <p><?php esc_html_e('We couldn’t find a search box on your shop page. Add one so shoppers can use it:', 'queryra-ai-search'); ?></p>
                    <ul>
                        <li>
                            <?php if ($blocks): ?>
                                <a href="<?php echo esc_url(admin_url('site-editor.php')); ?>" target="_blank"><?php esc_html_e('Add the Search block in the theme editor', 'queryra-ai-search'); ?></a>
                            <?php else: ?>
                                <a href="<?php echo esc_url(admin_url('widgets.php')); ?>" target="_blank"><?php esc_html_e('Add a Search widget', 'queryra-ai-search'); ?></a>
                            <?php endif; ?>
                        </li>
                        <li>
                            <?php esc_html_e('Or paste this shortcode on any page:', 'queryra-ai-search'); ?>
                            <code>[queryra_search]</code>
                            <button type="button" class="button button-small" id="queryra-ob-copy" data-copy="[queryra_search]"><?php esc_html_e('Copy', 'queryra-ai-search'); ?></button>
                        </li>
                    </ul>
                </div>
            </div>
            <p class="queryra-ob-error" id="queryra-ob-live-error" role="alert" hidden></p>
        </section>
        <?php
    }

    /**
     * Card 2: the free account.
     *
     * @param string $key_target Id of the element holding the key field, shown
     *                           once the owner says they are getting a key or
     *                           already have one.
     */
    public static function render_account_card($key_target) {
        ?>
        <section class="queryra-ob-card queryra-ob-card-main">
            <h3><?php esc_html_e('AI search that understands descriptions', 'queryra-ai-search'); ?></h3>
            <p><?php echo Queryra_Live_Search::woocommerce_active()
                ? esc_html__('A shopper types “something for dry lips” and sees lip balms, even if no product has those words.', 'queryra-ai-search')
                : esc_html__('A visitor types “my tap keeps dripping” and finds your post about fixing leaks, even if it never uses those words.', 'queryra-ai-search'); ?></p>
            <p class="queryra-ob-cta">
                <a class="button button-primary button-hero" href="<?php echo esc_url(Queryra_Search::tracked_url(self::SIGNUP_URL)); ?>" target="_blank" rel="noopener" data-queryra-reveal="<?php echo esc_attr($key_target); ?>" data-queryra-new="1"><?php esc_html_e('Create free account', 'queryra-ai-search'); ?></a>
                <span class="queryra-ob-small"><?php esc_html_e('Free forever. No credit card.', 'queryra-ai-search'); ?></span>
            </p>
            <p class="queryra-ob-links">
                <a href="<?php echo esc_url(Queryra_Search::tracked_url(self::SHOWCASE_URL)); ?>" target="_blank" rel="noopener"><?php esc_html_e('See it on live sites', 'queryra-ai-search'); ?></a>
                <span aria-hidden="true">·</span>
                <a href="#<?php echo esc_attr($key_target); ?>" data-queryra-reveal="<?php echo esc_attr($key_target); ?>"><?php esc_html_e('I already have an API key', 'queryra-ai-search'); ?></a>
            </p>
        </section>
        <?php
    }

    /** The sentence above the key field, after "Create free account". */
    public static function render_key_hint() {
        ?>
        <p class="queryra-ob-keyhint" hidden><?php esc_html_e('Confirm your email, copy the API key and paste it here.', 'queryra-ai-search'); ?></p>
        <?php
    }

    /** The first wizard screen, on an install without a key. */
    public static function render_wizard_step() {
        ?>
        <div class="queryra-wizard-step queryra-ob">
            <h2>
                <?php echo Queryra_Live_Search::woocommerce_active()
                    ? esc_html__('Help shoppers find products in their own words', 'queryra-ai-search')
                    : esc_html__('Help visitors find what they need in their own words', 'queryra-ai-search'); ?>
            </h2>

            <?php
            self::render_live_search_card();
            self::render_account_card('queryra-ob-key');
            ?>

            <div class="queryra-ob-key" id="queryra-ob-key">
                <?php self::render_key_hint(); ?>
                <label for="queryra-api-key-new"><?php esc_html_e('API key', 'queryra-ai-search'); ?></label>
                <div class="queryra-ob-keyrow">
                    <input type="password" id="queryra-api-key-new" class="queryra-input" placeholder="sk_live_..." autocomplete="new-password" spellcheck="false">
                    <button type="button" id="queryra-save-new-key" class="button button-primary button-large"><?php esc_html_e('Continue', 'queryra-ai-search'); ?></button>
                </div>
                <div id="queryra-connection-status"></div>
            </div>

            <p class="queryra-ob-later">
                <a href="<?php echo esc_url(admin_url('admin.php?page=queryra-search&tab=settings')); ?>"><?php esc_html_e('Maybe later', 'queryra-ai-search'); ?></a>
            </p>
        </div>
        <?php
    }
}
