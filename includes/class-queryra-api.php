<?php
/**
 * Queryra API Client
 *
 * Handles communication with Queryra API
 */

if (!defined('ABSPATH')) {
    exit;
}

class Queryra_API {

    /**
     * API error codes meaning "this account's plan will not serve the request
     * right now" — a business state, not a malfunction.
     *
     * Read by error_code() below, which knows both shapes the API uses. The
     * codes go here and nowhere else, because the alternative is what this list
     * replaced: matching words in the API's prose. That coupling broke
     * silently the moment the free tier was renamed, since the message stopped
     * containing the phrase the plugin was looking for.
     *
     * SEARCH_LIMIT_EXCEEDED closes the gap this list used to admit to: the
     * monthly allowance refusal was filed as an outage, which cost the owner
     * error telemetry and a retry backoff for a business state. The API team
     * confirmed on 2026-11-24 that it arrives as HTTP 429 with the same
     * `detail` string as today plus a TOP-LEVEL `error` field.
     */
    const PLAN_LIMIT_ERROR_CODES = array(
        'FREE_PLAN_WINDOW_CLOSED',
        'SEARCH_LIMIT_EXCEEDED',
    );

    /**
     * Characters an API key is built from. Anything outside this set means the
     * value is not a key — see looks_like_mask().
     */
    const KEY_CHARSET = '/^[A-Za-z0-9_\-:=.]+$/';

    /**
     * The API's own error code, wherever this response put it.
     *
     * Two shapes are in use and both have to keep working, because the plugin
     * and the API ship separately and old installs stay on sites for years:
     *
     *   {"error": "SEARCH_LIMIT_EXCEEDED", "detail": "…"}        top level (429)
     *   {"errors": {"api_error": [{"error": "FREE_PLAN_…"}]}}    nested
     *
     * The top level is checked first: it is the shape the API is moving to.
     * Reading both in ONE place is the point — the search path and the setup
     * wizard each used to dig into the payload themselves, so a new shape meant
     * two edits and a silent miss if only one was made.
     *
     * @param mixed $data Decoded response body, or anything else.
     * @return string The code, or '' when the response carries none.
     */
    public static function error_code($data) {
        if (!is_array($data)) {
            return '';
        }

        if (isset($data['error']) && is_string($data['error'])) {
            return $data['error'];
        }

        if (isset($data['errors']['api_error'][0]['error'])
            && is_string($data['errors']['api_error'][0]['error'])) {
            return $data['errors']['api_error'][0]['error'];
        }

        return '';
    }

    /**
     * Did the API refuse because of the account's plan or allowance?
     *
     * A business state, not a malfunction: the caller must not report it as an
     * error and must not arm the outage backoff with it.
     *
     * @param mixed $data Decoded response body.
     * @return bool
     */
    public static function is_plan_limit($data) {
        $code = self::error_code($data);

        return $code !== '' && in_array($code, self::PLAN_LIMIT_ERROR_CODES, true);
    }

    /**
     * Header the key travels in once the API accepts it.
     *
     * Not `Authorization: Bearer`: a Bearer credential is RFC 7235 `token68`,
     * which has no colon at all and allows `=` only as trailing padding.
     * Partner keys look like `sk_live_...:ref=partner123`, so Bearer would be
     * formally malformed for keys that are in use today, and a strict gateway
     * would be within its rights to reject or truncate them. The cost of a
     * custom name is that it is not redacted by convention the way
     * `Authorization` is — the API side has to add it to its redaction list.
     */
    const KEY_HEADER = 'X-Queryra-Key';

    /**
     * Where the key rides when nothing overrides it: the query string (true)
     * or the KEY_HEADER above (false).
     *
     * false since 2026-11-24, when the API confirmed on production that all
     * eight authenticated endpoints accept the header — `/records/search-stats`
     * among them, which is the one the public spec does not document and which
     * a spec-driven rollout would have missed. The key therefore stops being
     * part of the request address, and our access logs stop collecting every
     * client's credential.
     *
     * The API keeps accepting `?key=` with no end date, because old plugin
     * versions stay on sites for years and because QUERYRA_SEND_KEY_IN_QUERY
     * in wp-config.php can force the query string back for one site — the
     * manual escape hatch for a host or WAF that strips unknown `X-` headers.
     */
    const SEND_KEY_IN_QUERY_DEFAULT = false;

    /**
     * API Key
     */
    private $api_key;

    /**
     * API URL
     */
    private $api_url;

    /**
     * Constructor
     */
    public function __construct() {
        $this->api_key = get_option('queryra_api_key', '');
        $this->api_url = get_option('queryra_api_url', 'https://queryra.com');
    }

    /**
     * Does the key go in the query string on this site?
     *
     * One switch, read at request time, with no state anywhere: no option, no
     * transient, nothing to invalidate. QUERYRA_SEND_KEY_IN_QUERY in
     * wp-config.php overrides the default in both directions — any truthy
     * value forces the query string, false forces the header.
     *
     * The truthy direction is the manual escape hatch: a host or WAF that
     * strips unknown `X-` headers would otherwise send every request without a
     * credential and answer the owner with "invalid key" on a perfectly good
     * key. One line in wp-config.php puts that site back to work without
     * waiting for a plugin release. The false direction is how the header gets
     * exercised against the real API before the default moves.
     *
     * @return bool
     */
    public static function send_key_in_query() {
        if (defined('QUERYRA_SEND_KEY_IN_QUERY')) {
            return (bool) QUERYRA_SEND_KEY_IN_QUERY;
        }

        return (bool) self::SEND_KEY_IN_QUERY_DEFAULT;
    }

    /**
     * Is this stored value a masked placeholder rather than a key?
     *
     * Tested by character set, not by matching a particular mask: the bullet a
     * credential screen prints is a styling choice and the next screen may use
     * a different one. A key is made of the characters below and nothing else,
     * so anything carrying a bullet, an asterisk or a space fails here no
     * matter which UI produced it — and a future key format stays safe as long
     * as it keeps to these characters.
     *
     * Empty is NOT masked: an unconfigured site is a different state, handled
     * elsewhere, and reporting it as corruption would be wrong.
     *
     * @param string $key Stored key value.
     * @return bool
     */
    public static function looks_like_mask($key) {
        $key = (string) $key;

        if ($key === '') {
            return false;
        }

        return !preg_match(self::KEY_CHARSET, $key);
    }

    /**
     * Test API connection
     *
     * @return array Response with success status and message
     */
    public function test_connection($timeout = 30) {
        if (empty($this->api_key)) {
            return array(
                'success' => false,
                'message' => 'API key is required'
            );
        }

        $response = $this->request('GET', '/api/v1/status', $this->build_status_params(), null, $timeout);

        if (is_wp_error($response)) {
            return array(
                'success' => false,
                'message' => $response->get_error_message()
            );
        }

        // A 2xx body that is not JSON is not a working connection.
        //
        // request() hands back whatever json_decode() made of the body, and
        // plenty of things answer 200 with HTML: a host error page, a WAF
        // block page, a captive portal on a staging box. That decodes to null,
        // which arrived here as "success" — so a key the API never saw could be
        // stored as valid with level = success, the notice would say the
        // account is connected, and since point 21 it would also open the
        // telemetry latch for an install that has never had a working key.
        //
        // This check belongs here and not in request(): an empty 2xx body is a
        // legitimate answer to DELETE, where there is nothing to parse and
        // nothing to be wrong about.
        if (!is_array($response)) {
            return array(
                'success' => false,
                'message' => __('The API did not answer with JSON. A firewall, a captive portal or a host error page may be answering in its place.', 'queryra-ai-search')
            );
        }

        return array(
            'success' => true,
            'message' => 'Connection successful',
            'data' => $response
        );
    }

    /**
     * Validate an arbitrary API key (without saving it).
     *
     * Reuses the existing test_connection() round-trip so the validation
     * path is identical to what the plugin uses internally. Stateless:
     * the current $this->api_key is preserved across the call.
     *
     * @param string $key Candidate API key to verify.
     * @return true|WP_Error true on success, WP_Error with details on failure.
     */
    public function validate_key($key, $timeout = 30) {
        if (class_exists('Queryra_Search')) {
            Queryra_Search::log('validate_key() ENTER — key_len=' . strlen((string)$key));
        }

        if (empty($key) || !is_string($key)) {
            if (class_exists('Queryra_Search')) {
                Queryra_Search::log('validate_key — empty/invalid key argument');
            }
            return new WP_Error('queryra_empty_key', __('API key is required.', 'queryra-ai-search'));
        }

        $previous_key  = $this->api_key;
        $this->api_key = trim($key);

        if (class_exists('Queryra_Search')) {
            Queryra_Search::log('validate_key — calling test_connection() against ' . $this->api_url);
        }
        $result = $this->test_connection($timeout);
        if (class_exists('Queryra_Search')) {
            Queryra_Search::log('validate_key — test_connection returned: success=' . (!empty($result['success']) ? 'true' : 'false') . ' msg="' . (isset($result['message']) ? $result['message'] : '') . '"');
        }

        // Restore previous state — never mutate due to a validation call.
        $this->api_key = $previous_key;

        if (!empty($result['success'])) {
            return true;
        }

        return new WP_Error(
            'queryra_invalid_key',
            isset($result['message']) ? $result['message'] : __('API key validation failed.', 'queryra-ai-search')
        );
    }

    /**
     * Sync records (bulk)
     *
     * @param array $records Array of records to sync
     * @return array Response
     */
    public function sync_records($records) {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        if (empty($records)) {
            return new WP_Error('no_records', 'No records to sync');
        }

        $response = $this->request('POST', '/api/v1/records/bulk', array(), array(
            'products' => $records
        ));

        return $response;
    }

    /**
     * Delete record
     *
     * @param string $record_id Record ID to delete
     * @return array Response
     */
    public function delete_record($record_id) {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        $response = $this->request('DELETE', '/api/v1/records/' . $record_id);

        return $response;
    }

    /**
     * Make API request
     *
     * @param string $method HTTP method (GET, POST, DELETE)
     * @param string $endpoint API endpoint
     * @param array $query_params Query parameters
     * @param array $body Request body (for POST)
     * @param int $timeout Request timeout in seconds. Default 30 suits
     *                     admin-initiated calls (bulk sync); latency-sensitive
     *                     paths (frontend search) must pass a short value —
     *                     a hung API call inside pre_get_posts holds a PHP
     *                     worker for the full duration.
     * @return mixed Response or WP_Error
     */
    private function request($method, $endpoint, $query_params = array(), $body = null, $timeout = 30) {
        // Refuse to send a stored value that cannot be a key.
        //
        // Credential screens mask what they display, and more than one writes
        // that masked display straight back to storage — the WordPress 7.0
        // Connectors UI does it with raw $wpdb, so no update_option filter of
        // ours ever sees the write. The result is a row of bullets sitting in
        // the option, sent on every call, answered with 401 every time, for as
        // long as nobody notices. Checking here rather than at the call sites
        // covers every endpoint at once and costs one regex per request.
        if (self::looks_like_mask($this->api_key)) {
            return new WP_Error(
                'queryra_key_masked',
                __('The stored API key is a masked placeholder, not a key. Re-enter it in Settings.', 'queryra-ai-search')
            );
        }

        // Build URL
        $url = rtrim($this->api_url, '/') . $endpoint;

        $headers = array(
            'Content-Type' => 'application/json',
            'User-Agent' => 'Queryra-WordPress/' . QUERYRA_VERSION
        );

        // The ONE place that attaches the credential.
        //
        // It used to be six: every endpoint method put `key` into its own
        // query parameters, which meant a seventh endpoint could be added
        // without one. Here it sits next to looks_like_mask() above, so the
        // guard and the sender are the same few lines and cannot drift apart.
        //
        // Why move it out of the URL at all: our own access logs record the
        // full query string, so today every client's key sits in our text
        // files and their backups, in APM transaction names, and in whatever
        // URL somebody pastes into a support ticket. It is NOT about the wire
        // — over HTTPS the path and query are encrypted — and it is NOT a
        // boundary against other plugins on the same site, which receive both
        // the URL and these headers through pre_http_request/http_api_debug.
        //
        // Empty stays empty: no header and no parameter, so "no key" cannot
        // reach the API looking like "key is blank".
        $key = (string) $this->api_key;

        if ($key !== '') {
            if (self::send_key_in_query()) {
                $query_params['key'] = $key;
            } else {
                $headers[self::KEY_HEADER] = $key;
            }
        }

        if (!empty($query_params)) {
            $url .= '?' . http_build_query($query_params);
        }

        // Request args
        $args = array(
            'method' => $method,
            'timeout' => $timeout,
            // Do not follow redirects (the default is 5 hops).
            //
            // wp_safe_remote_request() carries custom headers across every hop,
            // so one misconfigured 301 on our side would hand the key — now a
            // header — to whatever host the Location points at. The API team
            // confirmed on 2026-11-24 that none of the plugin's six endpoints
            // answers 3xx, so there is nothing legitimate to follow: a redirect
            // here means a misconfiguration or an interception, and both are
            // better surfaced than followed.
            //
            // The base address is an option rather than a constant, so a site
            // pointed at a host that normalises http -> https or adds a trailing
            // slash will now get the explicit error below instead of a silent
            // hop. That is the intended trade: the cause is visible.
            'redirection' => 0,
            // The only ceiling that sits ABOVE json_decode(). Without it a 200 MB body
            // is pulled into memory and decoded before a single line of the plugin's own
            // validation exists, which is a shape of exposure older than the notices
            // channel: it applies to every call this client makes.
            'limit_response_size' => 262144,
            'headers' => $headers
        );

        // Add body for POST requests
        if ($method === 'POST' && !empty($body)) {
            $args['body'] = json_encode($body);
        }

        // The safe_ variant, deliberately: it sets reject_unsafe_urls, so
        // WordPress validates the destination on the first request and again on
        // every redirect hop. The base address is not a constant, so this call
        // cannot assume where it is going. The plain variant validates nothing,
        // at any hop. Keep this as safe_remote_request.
        $response = wp_safe_remote_request($url, $args);

        // Check for errors
        if (is_wp_error($response)) {
            return $response;
        }

        // Get response code
        $code = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        // Parse JSON
        $data = json_decode($body, true);

        // A redirect is now an answer, not a hop — and it must be an error.
        //
        // Without this branch a 3xx falls past the `$code >= 400` check below
        // and returns json_decode() of a redirect body, i.e. null, which no
        // caller recognises as a failure. The visitor is fine — the search path
        // bails at `empty($results['results'])` and WordPress answers — but the
        // plugin is not: it first RESETS the consecutive-failure counter,
        // because the call looked like a success, and then caches "no results"
        // for that term for five minutes. So every redirect degrades search
        // silently, the outage backoff never escalates, and nothing is ever
        // reported. Nothing would ever point at the cause.
        //
        // This also closes a hole that predates the change: WordPress's HTTP
        // client does not treat 304, 305 and 306 as redirects, so those already
        // arrived here unfollowed and took exactly that silent path.
        if ($code >= 300 && $code < 400) {
            return new WP_Error(
                'queryra_unexpected_redirect',
                __('The API answered with a redirect, which it should never do. Check the API address in your configuration.', 'queryra-ai-search'),
                array('status' => $code)
            );
        }

        // A 2xx body that does not decode is a failure, not an empty answer.
        //
        // Two ways to get one, both real: a host error page or WAF block page
        // answered with 200 and HTML, and a body cut off by the
        // limit_response_size ceiling above — WordPress's HTTP transport stops
        // storing at the limit and still reports 200, so a large search result
        // arrives as truncated JSON. Either way json_decode() returns null, and
        // null used to travel on as success: the search path read it as "the API
        // answered, nothing matched", reset the consecutive-failure counter and
        // cached that emptiness for five minutes. Silent, and nothing pointed at
        // the cause.
        //
        // An EMPTY body stays a success: 204 on DELETE has nothing to decode and
        // nothing to be wrong about.
        if ($code < 400 && $data === null && trim((string) $body) !== '') {
            return new WP_Error(
                'queryra_bad_json',
                __('The API answered with something this plugin could not read. The response may have been cut short or replaced by another server.', 'queryra-ai-search'),
                array('status' => $code, 'bytes' => strlen((string) $body))
            );
        }

        // Check for API errors
        if ($code >= 400) {
            // Try different error formats
            $message = 'API request failed';

            if (isset($data['detail'])) {
                // An array detail used to be json_encode()d straight into a message the
                // owner reads, so a validation error arrived in the admin as raw JSON.
                // Take the first usable string instead and leave the generic line alone
                // when there is none.
                if (is_array($data['detail'])) {
                    foreach ($data['detail'] as $entry) {
                        if (is_string($entry) && trim($entry) !== '') {
                            $message = $entry;
                            break;
                        }
                        if (is_array($entry) && isset($entry['msg']) && is_string($entry['msg'])) {
                            $message = $entry['msg'];
                            break;
                        }
                    }
                } elseif (is_string($data['detail'])) {
                    $message = $data['detail'];
                }
            } elseif (isset($data['errors']['api_error'][0]['message'])) {
                // FREE_PLAN_WINDOW_CLOSED format
                $message = $data['errors']['api_error'][0]['message'];
            } elseif (isset($data['message'])) {
                $message = $data['message'];
            }

            return new WP_Error('api_error', $message, array('status' => $code, 'data' => $data));
        }

        return $data;
    }

    /**
     * Get API stats (records count, limits, plan info)
     *
     * @return array Response
     */
    public function get_stats($timeout = 30) {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        $response = $this->request('GET', '/api/v1/records/stats', array(), null, $timeout);

        return $response;
    }

    /**
     * Get API status (search window availability for FREE plan)
     *
     * @return array Response
     */
    public function get_status($timeout = 30) {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        $response = $this->request('GET', '/api/v1/status', $this->build_status_params(), null, $timeout);

        return $response;
    }

    /**
     * Build query parameters for /api/v1/status endpoint.
     *
     * Always sends: instance_id, plugin_type.
     * Additionally sends site_url for partner referrals (key contains :ref=CODE).
     *
     * The key itself is NOT here: request() attaches it, in the query string or
     * in a header, for every endpoint at once.
     *
     * @return array Query parameters
     */
    private function build_status_params() {
        $params = array(
            'instance_id' => get_option('queryra_instance_id', ''),
            'plugin_type' => 'wp',
        );

        // Send site_url only for partner referrals (key format: ABC123:ref=CODE)
        if (strpos($this->api_key, ':ref=') !== false) {
            $params['site_url'] = get_site_url();
        }

        // NOTE: the setup survey answer is deliberately NOT sent here. Survey
        // data is not stored on the site at all — it goes out once as the
        // `site_profile` analytics event (which carries instance_id, so the
        // backend attaches it to the right install) and that is the end of it.
        // Nothing to re-send on every status ping.

        return $params;
    }

    /**
     * Search records using Queryra AI
     *
     * @param string $query Search query
     * @param int $limit Maximum number of results (default: 20)
     * @param array $filters Scope filters, dimension => value.
     * @param string $source 'live' or 'assistant'; anything else is dropped.
     * @param string $assistant Hostname the assistant claims, with source=assistant.
     * @return array Response with results
     */
    public function search($query, $limit = 20, $filters = array(), $source = '', $assistant = '') {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        if (empty($query)) {
            return new WP_Error('no_query', 'Search query is required');
        }

        $params = array(
            'q' => $query,
            'limit' => $limit
        );

        // Where the search came from. Two values travel and no others:
        //
        //   live       the live-search dropdown's last row, read from a URL
        //              anyone can write — which is why only the literal is
        //              forwarded and anything else is dropped rather than
        //              passed through.
        //   assistant  an AI assistant searching the shop through WooCommerce
        //              AI shopping (UCP).
        //
        // The API drops a source it does not know, so a third value here would
        // be silently ignored rather than stored. Keeping the list closed on
        // this side means that is never the way anyone finds out.
        if ($source === 'live' || $source === 'assistant') {
            $params['source'] = $source;
        }

        // Who the assistant says it is, and only alongside source=assistant.
        //
        // This is the host out of the `profile` parameter of the caller's
        // UCP-Agent header — unverified by anyone, here or at the other end:
        // an agent states it about itself and nothing proves it. It is the
        // vendor's own published profile host, never a shopper's address, and
        // it travels so the owner's Search History can say "an assistant asked
        // this" with a name next to it instead of a bare flag.
        //
        // The shape is checked here as well as at the API, because a header is
        // written by the caller: anything that is not a plain hostname is
        // dropped rather than forwarded.
        if ($source === 'assistant' && is_string($assistant) && $assistant !== '') {
            $host = self::assistant_host($assistant);

            if ($host !== '') {
                $params['assistant'] = $host;
            }
        }

        // Optional scope filters, forwarded verbatim as filter_<dimension>=<value>
        // query parameters and applied by the API BEFORE retrieval.
        //
        // Deliberately a pass-through: the plugin sanitises the SHAPE and
        // nothing else. Which dimensions exist, and what they mean, is the
        // API's business — it owns the allow-list. Translating names here
        // (say, prefixing taxonomies) would put a copy of that vocabulary in
        // the plugin and quietly mangle any dimension the API adds later.
        // Site owners get the exact parameter to use from the filters
        // reference in the plugin settings, so they never type one from memory.
        //
        // We never build a query clause — only flat pairs — so there is
        // nothing to inject. sanitize_key() re-guards the shape in case a
        // caller (e.g. an integration) passes filters directly.
        if (!empty($filters) && is_array($filters)) {
            foreach ($filters as $dimension => $value) {
                $dimension = sanitize_key((string) $dimension);
                if ($dimension !== '' && is_scalar($value)) {
                    $params['filter_' . $dimension] = (string) $value;
                }
            }
        }

        // 8s timeout — search runs on the visitor-facing request path
        // (pre_get_posts, B2BKing live search). With the default 30s, a
        // slow API would hang every uncached search page and exhaust
        // PHP workers under modest traffic; this bounds the worst case
        // before the WordPress-search fallback kicks in.
        //
        // Raised from 5s: the ranking models behind the API now take longer
        // to answer, and a limit below their real response time does not fail
        // loudly — it silently drops the visitor to keyword search while the
        // API is working correctly. Only the first search for a given term
        // pays this; results are cached from then on.
        $response = $this->request('GET', '/api/v1/search', $params, null, 8);

        return $response;
    }

    /**
     * A plain hostname, or an empty string.
     *
     * Takes either a bare host or a URL and answers with the host in lower
     * case. Everything else — a path, a port, something with a space in it, a
     * label longer than the 253 characters DNS allows, an IP address — is not
     * a hostname anyone can show in a panel next to a search, so it is
     * dropped. An address rather than a name is dropped on purpose: a number
     * identifies a machine, and this field is for saying which assistant
     * vendor asked.
     *
     * @param string $value Host or URL as the caller stated it.
     * @return string
     */
    public static function assistant_host($value) {
        $value = trim((string) $value);

        if ($value === '') {
            return '';
        }

        // One reader for every shape the caller might state: a full URL, a
        // bare host, a host with a port, a host with a path. Adding the
        // scheme-relative prefix when there is none means wp_parse_url()
        // answers with the host in all four cases — so a port and a path are
        // removed rather than making the whole value fail validation below.
        if (strpos($value, '//') !== 0 && strpos($value, '://') === false) {
            $value = '//' . $value;
        }

        $value = (string) wp_parse_url($value, PHP_URL_HOST);
        $value = strtolower(trim($value, '.'));

        if ($value === '' || strlen($value) > 253) {
            return '';
        }

        $valid = filter_var($value, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME);

        if (!is_string($valid) || strpos($valid, '.') === false) {
            return '';
        }

        // FILTER_VALIDATE_DOMAIN passes 127.0.0.1 and ::1 as hostnames.
        if (filter_var($valid, FILTER_VALIDATE_IP)) {
            return '';
        }

        return $valid;
    }

    /**
     * Get search analytics/stats
     *
     * @param string $period Time period: "7", "30", or "all"
     * @return array Response with search stats
     */
    public function get_search_stats($period = '30', $timeout = 30) {
        if (empty($this->api_key)) {
            return new WP_Error('no_api_key', 'API key is required');
        }

        $response = $this->request('GET', '/api/v1/records/search-stats', array(
            'period' => $period
        ), null, $timeout);

        return $response;
    }
}
