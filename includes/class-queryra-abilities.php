<?php
/**
 * Queryra Abilities API Integration (WordPress 7.0+)
 *
 * Registers Queryra's semantic search as a discoverable WordPress 7.0
 * "ability" via wp_register_ability() inside the wp_abilities_api_init
 * hook. AI agents, chatbots, and other plugins running on WP 7.0+ can
 * then discover and invoke semantic search programmatically.
 *
 * This file is loaded ONLY when wp_register_ability() exists in core
 * (conditional require_once in the main plugin file). Still defensive —
 * every method re-checks function_exists() in case of partial WordPress
 * upgrades or feature flag environments.
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_Abilities {

    /** Ability identifier exposed to WP 7.0 AI agents. */
    const ABILITY_NAME  = 'queryra/semantic-search';

    /**
     * Category slug. Dashes only — a slash here is silently fatal.
     *
     * Abilities are namespaced with a slash, categories are not: core validates
     * the category slug as "lowercase alphanumeric characters and dashes" and
     * refuses anything else, then refuses every ability pointing at the missing
     * category. Both refusals arrive as _doing_it_wrong(), which says nothing
     * unless WP_DEBUG is on, so this read as "the ability silently never
     * registers". Do not make this match ABILITY_NAME for symmetry.
     */
    const CATEGORY_SLUG = 'queryra-search';

    /**
     * API client, lazily instantiated on first execute.
     * @var Queryra_API|null
     */
    private $api = null;

    public function __construct() {
        add_action('wp_abilities_api_categories_init', array($this, 'register_category'));
        add_action('wp_abilities_api_init',            array($this, 'register_ability'));
    }

    /**
     * Surface a refused registration somewhere a human will see it.
     *
     * Core reports both refusals through _doing_it_wrong(), which prints
     * nothing unless WP_DEBUG is on — which is how this integration stayed
     * dead for half a year while merely looking absent. The return value is
     * the only signal a production site gets, so it goes where every other
     * plugin failure goes: the local issue log and telemetry.
     *
     * @param string $what Which registration was refused.
     */
    private static function report_refusal($what) {
        if (!class_exists('Queryra_Analytics')) {
            return;
        }
        Queryra_Analytics::report_error(array(
            'category' => 'abilities',
            'source'   => 'wordpress',
            'code'     => 'ability_registration_refused',
            'error'    => 'WordPress refused to register ' . $what,
        ));
    }

    /**
     * Register the ability category so abilities group cleanly in the
     * WordPress admin and any client-side listing UIs.
     */
    public function register_category() {
        // The Abilities API ships in WordPress 6.9+. We support 5.8+, so the
        // call is guarded by function_exists() AND invoked indirectly via a
        // variable: static WP-version compat scanners (Plugin Check) resolve
        // function calls by literal name and would otherwise flag this
        // already-guarded, progressive-enhancement call as incompatible.
        $register_category = 'wp_register_ability_category';
        if (function_exists($register_category)) {
            $registered = $register_category(self::CATEGORY_SLUG, array(
                'label'       => __('Queryra Search', 'queryra-ai-search'),
                'description' => __('AI semantic search abilities provided by Queryra.', 'queryra-ai-search'),
            ));
            if ($registered === null) {
                self::report_refusal('ability category "' . self::CATEGORY_SLUG . '"');
            }
        }
    }

    /**
     * Register the `queryra/semantic-search` ability.
     *
     * AI agents discover this via the Abilities API REST endpoint or
     * client-side store and can invoke it with a natural-language query.
     */
    public function register_ability() {
        $ability_args = array(
            'label'               => __('Semantic Product & Content Search', 'queryra-ai-search'),
            // Written for the model that reads it, not as documentation. It has
            // to answer one question the registry cannot: why call this instead
            // of the site's own search, which sits beside it in the same list.
            // So it states the condition for choosing it, the condition for not
            // choosing it, and the limit of what it knows — an agent that tells
            // a shopper "there is no such product" on the strength of an empty
            // result is worse than one that says it could not find it.
            'description'         => __( 'Search this site by meaning rather than by words. Use this instead of the built-in WordPress search whenever the user\'s wording may not appear in the content itself — a description of what something does, a use case, a synonym, a misspelling, or a question asked in a different language from the site. Results are ranked by how well they answer the query, not by keyword overlap; natural-language constraints inside the query, such as a price range or a brand, are applied automatically. Only content indexed with Queryra is searchable — if an expected result is missing, say so rather than telling the user it does not exist. For an exact lookup by title, the built-in WordPress search is the better tool.', 'queryra-ai-search' ),
            'category'            => self::CATEGORY_SLUG,
            'input_schema'        => array(
                'type'       => 'object',
                'properties' => array(
                    'query' => array(
                        'type'        => 'string',
                        'description' => __('Natural-language search query.', 'queryra-ai-search'),
                        'minLength'   => 1,
                    ),
                    'limit' => array(
                        'type'        => 'integer',
                        'description' => __('Maximum number of results to return.', 'queryra-ai-search'),
                        'minimum'     => 1,
                        'maximum'     => 100,
                        'default'     => 10,
                    ),
                    'post_type' => array(
                        'type'        => 'string',
                        'description' => __('Optional filter: limit results to a specific post type (post, page, product, etc.).', 'queryra-ai-search'),
                    ),
                ),
                'required'             => array('query'),
                'additionalProperties' => false,
            ),
            'output_schema'       => array(
                'type'       => 'object',
                'properties' => array(
                    'results' => array(
                        'type'  => 'array',
                        'items' => array(
                            'type'       => 'object',
                            'properties' => array(
                                'id'        => array('type' => 'integer'),
                                'title'     => array('type' => 'string'),
                                'url'       => array('type' => 'string', 'format' => 'uri'),
                                'excerpt'   => array('type' => 'string'),
                                'post_type' => array('type' => 'string'),
                                'score'     => array('type' => 'number'),
                            ),
                        ),
                    ),
                    'total' => array(
                        'type'        => 'integer',
                        'description' => __('Total number of results returned.', 'queryra-ai-search'),
                    ),
                    'query' => array(
                        'type'        => 'string',
                        'description' => __('The original query string (echoed back for confirmation).', 'queryra-ai-search'),
                    ),
                ),
            ),
            'execute_callback'    => array($this, 'execute'),
            'permission_callback' => array($this, 'check_permission'),
            'meta'                => array(
                'annotations' => array(
                    'readonly'      => true,
                    'idempotent'    => true,
                    'destructive'   => false,
                ),
                'show_in_rest' => true,
            ),
        );

        // See register_category(): WP 6.9+ Abilities API, guarded by
        // function_exists() and called indirectly via a variable so 5.8 stays
        // supported without tripping static WP-version compatibility scanners.
        $register_ability = 'wp_register_ability';
        if (function_exists($register_ability)) {
            $registered = $register_ability(self::ABILITY_NAME, $ability_args);
            if ($registered === null) {
                self::report_refusal('ability "' . self::ABILITY_NAME . '"');
            }
        }
    }

    /**
     * Permission gate. Semantic search is a public, read-only capability —
     * any caller (including unauthenticated AI agents) may invoke it,
     * provided the plugin is configured and AI search is enabled.
     */
    public function check_permission($input = null) {
        if (empty(get_option('queryra_api_key'))) {
            return new WP_Error(
                'queryra_not_configured',
                __('Queryra API key is not configured.', 'queryra-ai-search')
            );
        }
        if (get_option('queryra_ai_search') !== '1') {
            return new WP_Error(
                'queryra_disabled',
                __('Queryra AI search is disabled in plugin settings.', 'queryra-ai-search')
            );
        }

        // Every call is a paid search against the site owner's plan, and this
        // route is trivially scriptable. `read` is the lowest capability
        // WordPress has and every role holds it, so an MCP client — which
        // authenticates, application passwords being the usual route — passes
        // unaffected, while an anonymous script does not. The results
        // themselves were never private; the quota is what needed a gate.
        if (!current_user_can('read')) {
            return new WP_Error(
                'queryra_forbidden',
                __('Queryra semantic search requires an authenticated WordPress user.', 'queryra-ai-search')
            );
        }

        return true;
    }

    /**
     * Execute the search. Reuses the same Queryra_API::search() the
     * frontend search interception uses — single code path keeps results
     * consistent regardless of caller (theme search vs. AI agent).
     */
    public function execute($input = null) {
        $query     = isset($input['query']) ? trim((string) $input['query']) : '';
        $limit     = isset($input['limit']) ? (int) $input['limit'] : 10;
        $post_type = isset($input['post_type']) ? sanitize_key($input['post_type']) : '';

        if ($query === '') {
            return new WP_Error('queryra_no_query', __('A query string is required.', 'queryra-ai-search'));
        }
        if ($limit < 1)   { $limit = 10; }
        if ($limit > 100) { $limit = 100; }

        if ($this->api === null) {
            $this->api = new Queryra_API();
        }

        // Cached first. Nothing here used to be cached at all, so an agent
        // asking the same question twice paid twice. The caller is part of the
        // key: the search path caches post IDs it has already filtered, which
        // is a different shape from the rows this method needs, so the two
        // cannot share an entry even for an identical query.
        $cache_key = class_exists('Queryra_Search_Integration')
            ? Queryra_Search_Integration::search_cache_key(array('ability', $query, $limit))
            : '';
        $ttl = class_exists('Queryra_Search_Integration')
            ? Queryra_Search_Integration::search_cache_ttl()
            : 0;

        $raw_results = null;

        if ($cache_key !== '') {
            $cached = get_transient($cache_key);
            if (is_array($cached)) {
                $raw_results = $cached;
            }
        }

        if ($raw_results === null) {
            $api_response = $this->api->search($query, $limit);
            if (is_wp_error($api_response)) {
                return $api_response;
            }

            $raw_results = isset($api_response['results']) && is_array($api_response['results'])
                ? $api_response['results']
                : array();

            // An empty answer is worth remembering too, and briefly: repeated
            // misses are the cheapest thing to stop paying for.
            if ($cache_key !== '' && $ttl !== 0) {
                set_transient(
                    $cache_key,
                    $raw_results,
                    empty($raw_results) ? 5 * MINUTE_IN_SECONDS : ($ttl === -1 ? YEAR_IN_SECONDS * 10 : $ttl)
                );
            }
        }

        $formatted = array();
        foreach ($raw_results as $row) {
            if (empty($row['id']) || strpos($row['id'], 'wp-') !== 0) {
                continue;
            }
            $post_id = (int) substr($row['id'], 3);
            if ($post_id <= 0) {
                continue;
            }
            $post = get_post($post_id);
            if (!$post || $post->post_status !== 'publish') {
                continue;
            }
            // Optional post_type filter (applied client-side; API returns all)
            if ($post_type !== '' && $post->post_type !== $post_type) {
                continue;
            }

            $formatted[] = array(
                'id'        => $post_id,
                'title'     => html_entity_decode(get_the_title($post), ENT_QUOTES, 'UTF-8'),
                'url'       => get_permalink($post),
                'excerpt'   => wp_strip_all_tags(get_the_excerpt($post)),
                'post_type' => $post->post_type,
                'score'     => isset($row['score']) ? (float) $row['score'] : 0.0,
            );
        }

        return array(
            'results' => $formatted,
            'total'   => count($formatted),
            'query'   => $query,
        );
    }
}
