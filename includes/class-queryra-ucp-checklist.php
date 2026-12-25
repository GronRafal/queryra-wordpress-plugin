<?php
/**
 * What is still missing before AI assistants can shop this store.
 *
 * WooCommerce has its own readiness checklist on its AI tools screen, and this
 * is deliberately not a copy of it: that one covers WooCommerce's side of the
 * job (HTTPS, payments, shipping), this one covers the whole path a search
 * actually travels, Queryra included, in the order an owner has to fix it.
 *
 * It also carries the one thing neither side reports today. WooCommerce tells
 * an assistant a product is available only when it is BOTH purchasable and in
 * stock (ProductFeed/Mapping/UcpProductMapper.php, 'availability'). A catalogue
 * store with buying switched off is therefore found by assistants and then
 * described as out of stock — while WooCommerce's own checklist counts every
 * one of those products as Visible and none as Not supported. Step 5 is the
 * only place an owner is told.
 *
 * Nothing here touches the network while the page loads. Steps 1 to 6 read
 * options the store already holds; step 7 makes a request only when the owner
 * asks it to.
 *
 * @package Queryra_AI_Search
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_UCP_Checklist {

    /**
     * The WooCommerce version that first shipped the AI tools screen.
     *
     * 11.3 has the feature and the route but no screen to switch it on with,
     * so for an owner it may as well not be there.
     */
    const MIN_WC = '11.4';

    /** Result of the last "Check now", so the list can settle after a success. */
    const REACH_OPTION = 'queryra_ucp_reach_check';

    /** Sampled answer to "can anything here be bought", kept for an hour. */
    const BUY_TRANSIENT = 'queryra_ucp_can_buy';

    /** How many published products step 5 looks at. Never the whole catalogue. */
    const BUY_SAMPLE = 20;

    /**
     * Attach the two things the list asks the server for, both on click.
     *
     * @return void
     */
    public static function init() {
        add_action('wp_ajax_queryra_ucp_check_reach', array(__CLASS__, 'ajax_check_reach'));
        add_action('wp_ajax_queryra_ucp_try_search', array(__CLASS__, 'ajax_try_search'));
    }

    /**
     * The installed WooCommerce version, or '' when WooCommerce is not here.
     *
     * @return string
     */
    public static function wc_version() {
        if (defined('WC_VERSION')) {
            return (string) WC_VERSION;
        }
        if (function_exists('WC') && isset(WC()->version)) {
            return (string) WC()->version;
        }

        return '';
    }

    /**
     * Whether this WooCommerce is new enough to have the AI tools screen.
     *
     * An unreadable version counts as new enough: refusing to show the rest of
     * the list because a version string could not be parsed helps nobody.
     *
     * @return bool
     */
    public static function wc_is_current() {
        $version = self::wc_version();

        return '' === $version || version_compare($version, self::MIN_WC, '>=');
    }

    /**
     * Whether Queryra has products indexed and nothing left to send.
     *
     * Read from the stats the plugin already cached. No request is made here:
     * this runs on every page load of the settings screen.
     *
     * @return bool
     */
    public static function products_are_synced() {
        $stats = get_option('queryra_cached_stats');
        if (!is_array($stats)) {
            return false;
        }

        $synced   = isset($stats['synced_records']) ? (int) $stats['synced_records'] : 0;
        $unsynced = isset($stats['unsynced_records']) ? (int) $stats['unsynced_records'] : 0;
        if ($synced < 1 || $unsynced > 0) {
            return false;
        }

        // A store with pages indexed and no products would pass the counts
        // above while an assistant still finds nothing to buy.
        if (isset($stats['record_types']) && is_array($stats['record_types'])) {
            foreach ($stats['record_types'] as $row) {
                if (is_array($row) && isset($row['type'], $row['count'])
                    && 'product' === $row['type'] && (int) $row['count'] > 0) {
                    return true;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Whether a shopper could buy anything here at all.
     *
     * Sampled, not counted: a catalogue of fifty thousand products must not be
     * walked because somebody opened a settings page. One purchasable product
     * in the sample is enough to say the store is a shop rather than a
     * catalogue, which is the question this step is really asking.
     *
     * @param bool $fresh Skip the cached answer.
     * @return bool
     */
    public static function products_can_be_bought($fresh = false) {
        if (!$fresh) {
            $cached = get_transient(self::BUY_TRANSIENT);
            if ('yes' === $cached) {
                return true;
            }
            if ('no' === $cached) {
                return false;
            }
        }

        if (!function_exists('wc_get_product')) {
            return false;
        }

        $ids = get_posts(array(
            'post_type'              => 'product',
            'post_status'            => 'publish',
            'posts_per_page'         => self::BUY_SAMPLE,
            'fields'                 => 'ids',
            'orderby'                => 'ID',
            'order'                  => 'DESC',
            'no_found_rows'          => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ));

        $can = false;
        foreach ((array) $ids as $id) {
            $product = wc_get_product($id);
            if ($product && $product->is_purchasable()) {
                $can = true;
                break;
            }
        }

        set_transient(self::BUY_TRANSIENT, $can ? 'yes' : 'no', HOUR_IN_SECONDS);

        return $can;
    }

    /**
     * Whether the three pages WooCommerce asks for are chosen and published.
     *
     * Privacy, terms, and refunds and returns. WooCommerce marks its shipping
     * policy field optional, so it is not required here either.
     *
     * @return bool
     */
    public static function policies_published() {
        $options = array(
            'wp_page_for_privacy_policy',
            'woocommerce_terms_page_id',
            'woocommerce_refund_returns_page_id',
        );

        foreach ($options as $option) {
            $page_id = (int) get_option($option);
            if ($page_id < 1 || 'publish' !== get_post_status($page_id)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The address assistants discover this store at.
     *
     * @return string
     */
    public static function connection_url() {
        return home_url('/.well-known/ucp');
    }

    /**
     * The last answer "Check now" got, or null if it has never been asked.
     *
     * @return array|null
     */
    public static function last_reach_check() {
        $saved = get_option(self::REACH_OPTION);

        return is_array($saved) && isset($saved['ok']) ? $saved : null;
    }

    /**
     * The whole list, as data, so a test can hold it still.
     *
     * Each step: id, title, done (true, false, or null for "not asked yet"),
     * text shown when it is not done, and the button that answers it.
     *
     * @return array
     */
    public static function steps() {
        $ucp_on    = class_exists('Queryra_UCP') && Queryra_UCP::is_enabled();
        $ucp_avail = class_exists('Queryra_UCP') && Queryra_UCP::available();
        $ai_live   = class_exists('Queryra_Search_Integration')
            && Queryra_Search_Integration::ai_search_is_live();
        $current   = self::wc_is_current();
        $reach     = self::last_reach_check();

        $steps = array();

        $steps[] = array(
            'id'     => 'wc-version',
            'title'  => __('WooCommerce 11.4 or newer', 'queryra-ai-search'),
            'done'   => $current,
            'text'   => sprintf(
                /* translators: %s is the WooCommerce version installed on this store, for example 11.2.1. */
                __('You have %s. AI shopping needs WooCommerce 11.4 or newer.', 'queryra-ai-search'),
                self::wc_version()
            ),
            'label'  => __('Update WooCommerce', 'queryra-ai-search'),
            'url'    => admin_url('update-core.php'),
        );

        $steps[] = array(
            'id'     => 'ai-search',
            'title'  => __('AI search is on and products are synced', 'queryra-ai-search'),
            'done'   => $ai_live && self::products_are_synced(),
            'text'   => __('Assistants get the same results as your search box, so set that up first.', 'queryra-ai-search'),
            'label'  => __('Open sync', 'queryra-ai-search'),
            'url'    => admin_url('admin.php?page=queryra-search&tab=sync'),
        );

        // Steps 3 and 4 are about a screen that does not exist on an older
        // WooCommerce. Sending an owner there would be sending them nowhere,
        // so on an old version the list stops after step 1's answer.
        if ($current) {
            $steps[] = array(
                'id'     => 'wc-ai-shopping',
                'title'  => __('AI shopping is on in WooCommerce', 'queryra-ai-search'),
                'done'   => $ucp_avail,
                'text'   => __('Turn on “Allow AI assistants to shop your store”.', 'queryra-ai-search'),
                'label'  => __('Open AI shopping', 'queryra-ai-search'),
                'url'    => admin_url('admin.php?page=wc-settings&tab=ai-tools&section=shopping'),
            );
        }

        $steps[] = array(
            'id'     => 'queryra-results',
            'title'  => __('Queryra results are on', 'queryra-ai-search'),
            'done'   => $ucp_on,
            // No button: the switch it asks for is on this very page.
            'text'   => __('The switch is on this page, just below.', 'queryra-ai-search'),
            'label'  => '',
            'url'    => '',
        );

        $steps[] = array(
            'id'     => 'purchasable',
            'title'  => __('Shoppers can buy your products', 'queryra-ai-search'),
            'done'   => self::products_can_be_bought(),
            'text'   => __('Buying is off for your products, so assistants will call them out of stock.', 'queryra-ai-search'),
            'label'  => __('View products', 'queryra-ai-search'),
            'url'    => admin_url('edit.php?post_type=product'),
        );

        $steps[] = array(
            'id'     => 'policies',
            'title'  => __('Store policies are published (optional)', 'queryra-ai-search'),
            'done'   => self::policies_published(),
            // Search works without it, so a missing page is not shown in red.
            'optional' => true,
            'text'   => __('Assistants read your return and privacy policies from these pages. Search works without them.', 'queryra-ai-search'),
            'label'  => __('Choose pages', 'queryra-ai-search'),
            'url'    => admin_url('admin.php?page=wc-settings&tab=ai-tools&section=shopping'),
        );

        $steps[] = array(
            'id'     => 'reach',
            'title'  => __('Assistants can reach your store', 'queryra-ai-search'),
            // null until the owner asks. This one costs a request, so it is
            // never answered by opening a page.
            'done'   => null === $reach ? null : (bool) $reach['ok'],
            'text'   => __('We couldn’t open your connection URL. A firewall or cache can block it.', 'queryra-ai-search'),
            'label'  => null === $reach
                ? __('Check now', 'queryra-ai-search')
                : __('Check again', 'queryra-ai-search'),
            'url'    => '',
            'ajax'   => 'reach',
        );

        return $steps;
    }

    /**
     * Whether every step that is needed is answered and answered yes.
     *
     * A step that has never been asked is not done: the list stays open until
     * the owner has actually seen an assistant reach the store. An optional
     * step never holds the store back.
     *
     * @param array $steps Steps from steps().
     * @return bool
     */
    public static function all_done($steps) {
        foreach ($steps as $step) {
            if (true !== $step['done'] && empty($step['optional'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * The list, and under it the two things an owner can try for themselves.
     *
     * @return void
     */
    public static function render() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $steps = self::steps();
        $ready = self::all_done($steps);
        // Ready: only an optional step can still be open, and only that is listed.
        $shown = $ready
            ? array_filter($steps, function ($step) { return true !== $step['done']; })
            : $steps;
        $url   = self::connection_url();
        $nonce = wp_create_nonce('queryra_ucp');
        ?>
        <div class="queryra-card" id="queryra-ucp-checklist">
            <h2>
                <span class="dashicons dashicons-yes-alt" style="font-size: 24px; width: 24px; height: 24px; margin-right: 8px;"></span>
                <?php esc_html_e('Get your store ready for AI assistants', 'queryra-ai-search'); ?>
            </h2>

            <p style="margin: 0 0 12px; color: #646970;">
                <?php esc_html_e('WooCommerce lets AI assistants search your store and fill a cart.', 'queryra-ai-search'); ?>
                <?php if (!$ready): ?>
                    <?php esc_html_e('This list shows if yours is ready.', 'queryra-ai-search'); ?>
                <?php endif; ?>
            </p>

            <?php if ($ready): ?>
                <p style="margin: 0 0 12px; font-size: 14px;">
                    <span class="dashicons dashicons-yes-alt" style="color: #00a32a;"></span>
                    <?php esc_html_e('Your store is ready for AI assistants.', 'queryra-ai-search'); ?>
                </p>
            <?php endif; ?>

            <?php if ($shown): ?>
                <ol style="margin: 0; padding: 0; list-style: none;">
                    <?php foreach ($shown as $step): ?>
                        <?php
                        $done    = $step['done'];
                        $icon    = true === $done ? 'dashicons-yes-alt' : (false === $done ? 'dashicons-marker' : 'dashicons-clock');
                        $colour  = true === $done ? '#00a32a' : (false === $done && empty($step['optional']) ? '#d63638' : '#8c8f94');
                        $is_ajax = !empty($step['ajax']);
                        ?>
                        <li style="padding: 10px 0; border-top: 1px solid #f0f0f1;" data-step="<?php echo esc_attr($step['id']); ?>">
                            <span class="dashicons <?php echo esc_attr($icon); ?>" style="color: <?php echo esc_attr($colour); ?>; margin-right: 6px;"></span>
                            <strong style="<?php echo true === $done ? 'font-weight: 400; color: #50575e;' : ''; ?>"><?php echo esc_html($step['title']); ?></strong>

                            <?php if (true !== $done): ?>
                                <div style="margin: 6px 0 0 26px;">
                                    <?php if (false === $done && '' !== $step['text']): ?>
                                        <p class="description" style="margin: 0 0 8px;"><?php echo esc_html($step['text']); ?></p>
                                    <?php endif; ?>

                                    <?php if ($is_ajax): ?>
                                        <button type="button" class="button button-secondary" id="queryra-ucp-reach">
                                            <?php echo esc_html($step['label']); ?>
                                        </button>
                                        <span id="queryra-ucp-reach-said" class="description" style="margin-left: 8px;"></span>
                                    <?php elseif ('' !== $step['label'] && '' !== $step['url']): ?>
                                        <a href="<?php echo esc_url($step['url']); ?>" class="button button-secondary"><?php echo esc_html($step['label']); ?></a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>

            <hr style="margin: 20px 0; border: 0; border-top: 1px solid #f0f0f1;">

            <p style="margin: 0 0 6px;">
                <strong><?php esc_html_e('Your connection URL', 'queryra-ai-search'); ?></strong>
            </p>
            <p class="description" style="margin: 0 0 8px;">
                <?php esc_html_e('Assistants find this address by themselves. There is nothing you need to do with it.', 'queryra-ai-search'); ?>
            </p>
            <p style="margin: 0 0 16px;">
                <input type="text" readonly value="<?php echo esc_attr($url); ?>" id="queryra-ucp-url"
                       class="regular-text" style="width: 380px; max-width: 100%; background: #f6f7f7;"
                       onclick="this.select();">
                <button type="button" class="button button-secondary" id="queryra-ucp-copy"><?php esc_html_e('Copy', 'queryra-ai-search'); ?></button>
                <a href="https://ucpplayground.com/" target="_blank" rel="noopener noreferrer" style="margin-left: 8px;">
                    <?php esc_html_e('Test in UCP Playground', 'queryra-ai-search'); ?>
                </a>
            </p>

            <p style="margin: 0 0 6px;">
                <strong><?php esc_html_e('Try it as an assistant', 'queryra-ai-search'); ?></strong>
            </p>
            <p style="margin: 0 0 8px;">
                <input type="text" id="queryra-ucp-try" class="regular-text" style="width: 380px; max-width: 100%;"
                       placeholder="<?php echo esc_attr__('something for dry lips', 'queryra-ai-search'); ?>">
                <button type="button" class="button button-secondary" id="queryra-ucp-try-go"><?php esc_html_e('Search', 'queryra-ai-search'); ?></button>
            </p>
            <div id="queryra-ucp-try-out" style="margin: 0 0 8px;"></div>
            <p class="description" style="margin: 0;"><?php esc_html_e('Uses one search from your plan.', 'queryra-ai-search'); ?></p>
        </div>

        <script>
        (function () {
            var ajax  = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            var nonce = <?php echo wp_json_encode($nonce); ?>;
            var post  = function (action, extra, done) {
                var body = 'action=' + action + '&nonce=' + encodeURIComponent(nonce) + (extra || '');
                var r = new XMLHttpRequest();
                r.open('POST', ajax, true);
                r.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                r.onload = function () {
                    var parsed = null;
                    try { parsed = JSON.parse(r.responseText); } catch (e) { parsed = null; }
                    done(parsed);
                };
                r.onerror = function () { done(null); };
                r.send(body);
            };

            var copy = document.getElementById('queryra-ucp-copy');
            if (copy) {
                copy.addEventListener('click', function () {
                    var field = document.getElementById('queryra-ucp-url');
                    field.select();
                    try { document.execCommand('copy'); } catch (e) {}
                    var was = copy.textContent;
                    copy.textContent = <?php echo wp_json_encode(__('Copied', 'queryra-ai-search')); ?>;
                    setTimeout(function () { copy.textContent = was; }, 1500);
                });
            }

            var reach = document.getElementById('queryra-ucp-reach');
            if (reach) {
                reach.addEventListener('click', function () {
                    var said = document.getElementById('queryra-ucp-reach-said');
                    reach.disabled = true;
                    said.textContent = <?php echo wp_json_encode(__('Checking…', 'queryra-ai-search')); ?>;
                    post('queryra_ucp_check_reach', '', function (res) {
                        reach.disabled = false;
                        if (res && res.success && res.data && res.data.message) {
                            said.textContent = res.data.message;
                            if (res.data.ok) { window.location.reload(); }
                        } else {
                            said.textContent = <?php echo wp_json_encode(__('The check could not be completed.', 'queryra-ai-search')); ?>;
                        }
                    });
                });
            }

            var go = document.getElementById('queryra-ucp-try-go');
            if (go) {
                var run = function () {
                    var field = document.getElementById('queryra-ucp-try');
                    var out   = document.getElementById('queryra-ucp-try-out');
                    var q     = (field.value || '').trim();
                    if (!q) { field.focus(); return; }
                    go.disabled = true;
                    out.textContent = <?php echo wp_json_encode(__('Searching…', 'queryra-ai-search')); ?>;
                    post('queryra_ucp_try_search', '&query=' + encodeURIComponent(q), function (res) {
                        go.disabled = false;
                        out.textContent = '';
                        if (!res || !res.success) {
                            out.textContent = (res && res.data && res.data.message)
                                ? res.data.message
                                : <?php echo wp_json_encode(__('The search could not be completed.', 'queryra-ai-search')); ?>;
                            return;
                        }
                        if (!res.data.rows.length) {
                            out.textContent = res.data.empty;
                            return;
                        }
                        var table = document.createElement('table');
                        table.className = 'widefat striped';
                        table.style.maxWidth = '620px';
                        res.data.rows.forEach(function (row) {
                            var tr = table.insertRow();
                            tr.insertCell().textContent = row.name;
                            var price = tr.insertCell();
                            price.textContent = row.price;
                            price.style.width = '110px';
                            var av = tr.insertCell();
                            av.textContent = row.available_text;
                            av.style.width = '130px';
                            av.style.color = row.available ? '#00a32a' : '#d63638';
                        });
                        out.appendChild(table);
                    });
                };
                go.addEventListener('click', run);
                document.getElementById('queryra-ucp-try').addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') { e.preventDefault(); run(); }
                });
            }
        }());
        </script>
        <?php
    }

    /**
     * Ask this store's own connection URL whether an assistant could open it.
     *
     * Only ever from a click. A settings page that fetches its own site on
     * every load would make an owner's slow host look like Queryra being slow.
     *
     * @return void
     */
    public static function ajax_check_reach() {
        check_ajax_referer('queryra_ucp', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have permission to do that.', 'queryra-ai-search')));
            return;
        }

        $response = wp_remote_get(self::connection_url(), array(
            'timeout'   => 10,
            'headers'   => array('Accept' => 'application/json'),
            'sslverify' => true,
        ));

        $ok   = false;
        $code = 0;
        if (!is_wp_error($response)) {
            $code = (int) wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $json = json_decode($body, true);
            $ok   = (200 === $code) && is_array($json) && !empty($json);
        }

        update_option(self::REACH_OPTION, array(
            'ok'   => $ok,
            'code' => $code,
            'time' => time(),
        ), false);

        wp_send_json_success(array(
            'ok'      => $ok,
            'message' => $ok
                ? __('Your store answered.', 'queryra-ai-search')
                : __('We couldn’t open your connection URL. A firewall or cache can block it.', 'queryra-ai-search'),
        ));
    }

    /**
     * One search, shown the way an assistant is shown it.
     *
     * The availability column is WooCommerce's own rule for what it tells an
     * assistant — purchasable AND in stock — so a catalogue store sees here,
     * in one search, the answer its shoppers' assistants are getting.
     *
     * The search is not marked as coming from an assistant: the owner typing
     * into their own settings page is not one, and the panel's assistant count
     * should stay a count of real ones.
     *
     * @return void
     */
    public static function ajax_try_search() {
        check_ajax_referer('queryra_ucp', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have permission to do that.', 'queryra-ai-search')));
            return;
        }

        $query = isset($_POST['query']) ? sanitize_text_field(wp_unslash($_POST['query'])) : '';
        if ('' === $query) {
            wp_send_json_error(array('message' => __('Type something to search for.', 'queryra-ai-search')));
            return;
        }

        if (!class_exists('Queryra_API') || !function_exists('wc_get_product')) {
            wp_send_json_error(array('message' => __('The search could not be completed.', 'queryra-ai-search')));
            return;
        }

        $api = new Queryra_API();
        // More than five, because the answer can hold pages and posts too and
        // this panel is about products.
        $result = $api->search($query, 25);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => __('The search could not be completed — Queryra did not answer as expected.', 'queryra-ai-search')));
            return;
        }

        $items = (is_array($result) && isset($result['results']) && is_array($result['results']))
            ? $result['results']
            : array();

        $rows = array();
        foreach ($items as $item) {
            if (count($rows) >= 5) {
                break;
            }
            if (empty($item['id']) || 0 !== strpos($item['id'], 'wp-')) {
                continue;
            }

            $product = wc_get_product((int) str_replace('wp-', '', $item['id']));
            if (!$product) {
                continue;
            }

            // WooCommerce's own rule, from ProductFeed/Mapping/UcpProductMapper.
            $available = $product->is_purchasable() && $product->is_in_stock();

            $rows[] = array(
                // Written as text by the screen, so an entity in the name would
                // show as "&amp;".
                'name'           => html_entity_decode(
                    $product->get_name(),
                    ENT_QUOTES,
                    get_bloginfo('charset')
                ),
                // wc_price() returns markup, and the currency symbol inside
                // it is an entity. Stripping tags alone would put a literal
                // "&#36;" on the screen, because the column is written as text.
                'price'          => html_entity_decode(
                    wp_strip_all_tags(wc_price($product->get_price())),
                    ENT_QUOTES,
                    get_bloginfo('charset')
                ),
                'available'      => $available,
                'available_text' => $available
                    ? __('Available', 'queryra-ai-search')
                    : __('Unavailable', 'queryra-ai-search'),
            );
        }

        wp_send_json_success(array(
            'rows'  => $rows,
            'empty' => __('No products came back for that.', 'queryra-ai-search'),
        ));
    }
}
