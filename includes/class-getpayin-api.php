<?php
/**
 * GetPayIn API client.
 *
 * Thin wrapper around the GetPayIn v2 integration endpoints. Encapsulates the
 * one place the request-signing contract lives so the one-off gateway and the
 * recurring/subscriptions layer can never drift apart.
 *
 * Signing contract (must mirror GetPayIn's, see Paylink_Signature):
 *   signature    = base64( hmac_sha256( implode('', $signed_values), hash_token ) )
 *   signature_v2 = base64( hmac_sha256( "request:<operation name>\n<field>=<value>...", hash_token ) )
 * where $signed_values are the SIGNED fields only, trimmed, in the documented field
 * order, concatenated with no separator for version 1, and sorted by field name for
 * version 2. Every request carries both: GetPayIn checks version 2 first and accepts
 * version 1 only for an integration that has not retired it. Unsigned fields (token,
 * payment_mode, installments_enabled, installments, external_reference on a one-off
 * checkout, return_state) travel in the body but are excluded from both signatures.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GetPayIn v2 integration API client.
 */
class Paylink_Api {

    const INIT_ENDPOINT            = '/api/v2/integration/init';
    const RECURRING_INIT_ENDPOINT  = '/api/v2/integration/recurring/init';
    const RECURRING_BASE_ENDPOINT  = '/api/v2/integration/recurring/';

    /**
     * Operation names of the endpoints, the operation a version 2 request signature names.
     */
    const OPERATION_INIT           = 'integration.v2.init';
    const OPERATION_RECURRING_INIT = 'integration.v2.recurring.init';
    const OPERATION_MANDATE_PREFIX = 'integration.v2.recurring.';
    /**
     * The language every request asks GetPayIn to answer in. GetPayIn words its messages by the
     * language of the request, and the plugin matches a few of them ("in progress", "could not
     * be confirmed", "already submitted"), so the language must not depend on GetPayIn's settings.
     */
    const LANGUAGE                 = 'en';
    const CHECK_STATUS_ENDPOINT    = '/api/integration/check-status';
    const OPERATION_CHECK_STATUS   = 'integration.check-status';
    /**
     * Seconds an answer of the status check is kept per invoice, so a return or a notification
     * that is sent again many times cannot drive the store into GetPayIn's rate limit.
     */
    const CHECK_STATUS_CACHE_TTL   = 60;
    const SETTLE_ENDPOINT          = '/api/integration/settle';
    const OPERATION_SETTLE         = 'integration.settle';
    const REVERSE_ENDPOINT         = '/api/integration/reverse-authorization';
    const OPERATION_REVERSE        = 'integration.reverse-authorization';
    const REFUND_ENDPOINT          = '/api/integration/refund';
    const OPERATION_REFUND         = 'integration.refund';

    /**
     * Saved card (token) endpoints, with the route name each one signs.
     */
    const TOKEN_SETUP_ENDPOINT      = '/api/v2/integration/tokens/authentication/setup';
    const OPERATION_TOKEN_SETUP     = 'integration.v2.tokens.authentication.setup';
    const TOKEN_CHARGE_ENDPOINT     = '/api/v2/integration/tokens/charge';
    const OPERATION_TOKEN_CHARGE    = 'integration.v2.tokens.charge';
    const TOKEN_COMPLETE_ENDPOINT   = '/api/v2/integration/tokens/authentication/complete';
    const OPERATION_TOKEN_COMPLETE  = 'integration.v2.tokens.authentication.complete';
    const TOKEN_REVOKE_ENDPOINT     = '/api/v2/integration/tokens/revoke';
    const OPERATION_TOKEN_REVOKE    = 'integration.v2.tokens.revoke';

    /**
     * Customer endpoints (version 2 signature only), with the operation name each one signs.
     */
    const CUSTOMERS_ENDPOINT         = '/api/v2/integration/customers';
    const OPERATION_CUSTOMERS_INDEX  = 'integration.v2.customers.index';
    const OPERATION_CUSTOMERS_STORE  = 'integration.v2.customers.store';
    const OPERATION_CUSTOMERS_UPDATE = 'integration.v2.customers.update';

    /**
     * Product endpoints (version 2 signature only), with the operation name each one signs.
     */
    const PRODUCTS_ENDPOINT          = '/api/v2/integration/products';
    const OPERATION_PRODUCTS_INDEX   = 'integration.v2.products.index';
    const OPERATION_PRODUCTS_STORE   = 'integration.v2.products.store';
    const OPERATION_PRODUCTS_UPDATE  = 'integration.v2.products.update';
    const OPERATION_PRODUCTS_SHOW    = 'integration.v2.products.show';

    /**
     * Resolved API base URL (no trailing slash).
     *
     * @var string
     */
    private $base_url;

    /**
     * Public (authentication) token sent as `token`.
     *
     * @var string
     */
    private $public_token;

    /**
     * Hash token — the HMAC secret shared with the server.
     *
     * @var string
     */
    private $hash_token;

    /**
     * Optional logger: callable( string $message, string $level ).
     *
     * @var callable|null
     */
    private $logger;

    /**
     * @param string        $base_url     API base URL, e.g. https://pay.getpayin.com
     * @param string        $public_token Public/authentication token.
     * @param string        $hash_token   Hash token (HMAC secret).
     * @param callable|null $logger       Optional logger callback.
     */
    public function __construct($base_url, $public_token, $hash_token, $logger = null) {
        $this->base_url     = rtrim((string) $base_url, '/');
        $this->public_token = (string) $public_token;
        $this->hash_token   = (string) $hash_token;
        $this->logger       = is_callable($logger) ? $logger : null;
    }

    /**
     * Sign an ordered list of already-stringified field values (version 1).
     *
     * @param array $ordered_values Signed values in server-validation order.
     * @return string Base64 HMAC-SHA256 signature.
     */
    public function sign(array $ordered_values) {
        return Paylink_Signature::v1($ordered_values, $this->hash_token);
    }

    /**
     * Create a one-off checkout invoice (`/init`).
     *
     * @param array       $signed          Ordered map of SIGNED fields (server order).
     * @param array       $unsigned        Map of unsigned passthrough fields (payment_mode, installments_*).
     * @param string|null $idempotency_key Optional Idempotency-Key header value.
     * @return array {
     *     @type bool        $ok
     *     @type string      $checkout_url
     *     @type string      $invoice_id
     *     @type string      $expires_at
     *     @type string      $error   Present when ok is false.
     * }
     */
    public function create_checkout(array $signed, array $unsigned = array(), $idempotency_key = null) {
        return $this->post_checkout(self::INIT_ENDPOINT, $signed, $unsigned, $idempotency_key, 'invoice_id');
    }

    /**
     * Create a recurring mandate + setup checkout (`/recurring/init`).
     *
     * @param array       $signed          Ordered map of SIGNED fields (server order).
     * @param string|null $idempotency_key Optional Idempotency-Key header value.
     * @return array Same shape as create_checkout(), plus `mandate_id` when ok.
     */
    public function create_recurring(array $signed, $idempotency_key = null) {
        return $this->post_checkout(self::RECURRING_INIT_ENDPOINT, $signed, array(), $idempotency_key, 'mandate_id');
    }

    /**
     * Ask GetPayIn for the current status of an invoice (`/check-status`). It is a question, not
     * an instruction: an invoice that is not paid is an ordinary answer, `paid_status` UNPAID.
     * An answer that was lost on the way may come back as PAID.
     *
     * A successful answer is kept for CHECK_STATUS_CACHE_TTL seconds per invoice, and asking
     * again within that time returns it without a request. An answer that failed is never kept.
     *
     * @param string $invoice_id GetPayIn invoice id.
     * @return array { @type bool $ok, @type array $data (invoice_id, paid_status, auth_code, external_reference), @type string $message, @type string $error }
     */
    public function check_status($invoice_id) {
        $cache_key = 'paylink_status_' . substr(hash('sha256', $this->base_url . '|' . $this->public_token . '|' . (string) $invoice_id), 0, 32);
        $cached    = get_transient($cache_key);

        if (is_array($cached) && !empty($cached['ok'])) {
            return $cached;
        }

        $result = $this->post_signed(
            self::CHECK_STATUS_ENDPOINT,
            self::OPERATION_CHECK_STATUS,
            array('invoice_id' => (string) $invoice_id)
        );

        if (!empty($result['ok'])) {
            set_transient($cache_key, $result, self::CHECK_STATUS_CACHE_TTL);
        }

        return $result;
    }

    /**
     * Capture an authorized invoice (`/settle`). The amount is in the invoice currency, in major
     * units (100.00 is one hundred pounds), as a decimal string; GetPayIn refuses an amount
     * that is more than is due.
     *
     * @param string $invoice_id GetPayIn invoice id.
     * @param string $amount     Amount to capture, major units, for example "100.00".
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error }
     */
    public function settle($invoice_id, $amount) {
        return $this->post_signed(
            self::SETTLE_ENDPOINT,
            self::OPERATION_SETTLE,
            array('invoice_id' => (string) $invoice_id, 'amount' => (string) $amount)
        );
    }

    /**
     * Refund a paid invoice, in full or in part (`/refund`). The amount is in the invoice
     * currency, in major units, as a decimal string ("10.50" is ten and a half pounds); GetPayIn
     * refuses less than 0.01 and more than is left to refund. The Idempotency-Key makes a repeat of the same request safe.
     *
     * @param string $invoice_id      GetPayIn invoice id.
     * @param string $amount          Amount to refund, major units, for example "10.50".
     * @param string $idempotency_key Idempotency-Key header value.
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error }
     */
    public function refund($invoice_id, $amount, $idempotency_key) {
        return $this->post_signed(
            self::REFUND_ENDPOINT,
            self::OPERATION_REFUND,
            array('invoice_id' => (string) $invoice_id, 'amount' => (string) $amount),
            array('Idempotency-Key' => (string) $idempotency_key)
        );
    }

    /**
     * Release the hold of an authorized invoice (`/reverse-authorization`).
     *
     * @param string $invoice_id GetPayIn invoice id.
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error }
     */
    public function reverse_authorization($invoice_id) {
        return $this->post_signed(
            self::REVERSE_ENDPOINT,
            self::OPERATION_REVERSE,
            array('invoice_id' => (string) $invoice_id)
        );
    }

    /**
     * POST a signed JSON request to an integration endpoint: the fields are trimmed and signed
     * with both versions under the endpoint's operation name, and `token` is added.
     *
     * @param string $endpoint  API path.
     * @param string $operation Operation name of the endpoint.
     * @param array  $signed    Signed fields in the documented field order.
     * @param array  $headers   Extra request headers (for example Idempotency-Key).
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error }
     */
    private function post_signed($endpoint, $operation, array $signed, array $headers = array()) {
        return $this->send_signed($endpoint, $operation, $this->signed_request($operation, $signed, $headers));
    }

    /**
     * Sign a request and keep it as it goes on the wire: the JSON body and the headers.
     *
     * @param string $operation Operation name of the endpoint.
     * @param array  $signed    Signed fields in the documented field order.
     * @param array  $headers   Extra request headers (for example Idempotency-Key).
     * @return array { @type string $body, @type array $headers }
     */
    private function signed_request($operation, array $signed, array $headers = array()) {
        $signature = Paylink_Signature::sign_request($signed, $this->hash_token, $operation);

        $payload                 = $signature['fields'];
        $payload['token']        = $this->public_token;
        $payload['signature']    = $signature['signature'];
        $payload['signature_v2'] = $signature['signature_v2'];

        return array(
            'body'    => (string) wp_json_encode($payload),
            'headers' => array_merge(array('Accept' => 'application/json', 'Accept-Language' => self::LANGUAGE, 'Content-Type' => 'application/json'), $headers),
        );
    }

    /**
     * POST a request made by signed_request(), the same bytes every time it is sent.
     *
     * @param string $endpoint  API path.
     * @param string $operation Operation name of the endpoint.
     * @param array  $request   Request from signed_request().
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error }
     */
    private function send_signed($endpoint, $operation, array $request) {
        $url     = $this->base_url . $endpoint;
        $payload = json_decode($request['body'], true);
        $this->log(sprintf('POST %s payload: %s', $url, $this->redact_for_log(is_array($payload) ? $payload : array())));

        $response = wp_remote_post($url, array(
            'method'  => 'POST',
            'headers' => $request['headers'],
            'body'    => $request['body'],
            'timeout' => 30,
        ));

        return $this->normalize_json_response($response, $operation);
    }

    /**
     * Start 3-D Secure for a saved card (`tokens/authentication/setup`). Nothing is charged. The
     * answer carries the `reference_id` that ties the charge to the device profiling.
     *
     * @param string $card_token The saved card's token.
     * @param string $reference  The store's own reference for the attempt, for the gateway's records.
     * @return array { @type bool $ok, @type array $data (card_token, reference_id, access_token, device_data_collection_url), @type string $error }
     */
    public function token_authentication_setup($card_token, $reference) {
        return $this->post_signed(
            self::TOKEN_SETUP_ENDPOINT,
            self::OPERATION_TOKEN_SETUP,
            array('card_token' => (string) $card_token, 'reference' => (string) $reference)
        );
    }

    /**
     * Create a product (`products.store`). The price is an integer in minor units and `images`
     * is a list of up to eight https URLs. The Idempotency-Key makes a repeat of the same
     * request return the first product.
     *
     * @param array  $fields          Product fields: name, price, currency, images, external_reference.
     * @param string $idempotency_key Idempotency-Key header value, at most 64 characters.
     * @return array { @type bool $ok, @type array $data (the product), @type string $error, @type array $errors }
     */
    public function create_product(array $fields, $idempotency_key) {
        return $this->request_v2(
            'POST',
            self::PRODUCTS_ENDPOINT,
            self::OPERATION_PRODUCTS_STORE,
            $fields,
            array(),
            array('Idempotency-Key' => (string) $idempotency_key),
            array('price')
        );
    }

    /**
     * Create a customer (`customers.store`). The Idempotency-Key makes a repeat of the same
     * request return the first customer.
     *
     * @param array  $fields          Customer fields: first_name, last_name, email, phone, external_reference.
     * @param string $idempotency_key Idempotency-Key header value, at most 64 characters.
     * @return array { @type bool $ok, @type array $data (the customer), @type string $error, @type array $errors }
     */
    public function create_customer(array $fields, $idempotency_key) {
        return $this->request_v2(
            'POST',
            self::CUSTOMERS_ENDPOINT,
            self::OPERATION_CUSTOMERS_STORE,
            $fields,
            array(),
            array('Idempotency-Key' => (string) $idempotency_key)
        );
    }

    /**
     * Send a charge made by prepare_token_charge(), byte for byte as it was made.
     *
     * @param array $request Request from prepare_token_charge().
     * @return array Same result as token_charge().
     */
    public function send_token_charge(array $request) {
        return $this->send_signed(self::TOKEN_CHARGE_ENDPOINT, self::OPERATION_TOKEN_CHARGE, $request);
    }

    /**
     * Finish a charge the issuer paused to challenge (`tokens/authentication/complete`), once
     * the shopper has confirmed.
     *
     * @param string $card_token                    The saved card's token.
     * @param string $invoice_id                    The invoice the charge answered with.
     * @param string $authentication_transaction_id The transaction id the charge answered with.
     * @return array { @type bool $ok, @type array $data (invoice_id, paid_status, ...), @type string $error }
     */
    public function token_authentication_complete($card_token, $invoice_id, $authentication_transaction_id) {
        return $this->post_signed(
            self::TOKEN_COMPLETE_ENDPOINT,
            self::OPERATION_TOKEN_COMPLETE,
            array(
                'card_token'                    => (string) $card_token,
                'invoice_id'                    => (string) $invoice_id,
                'authentication_transaction_id' => (string) $authentication_transaction_id,
            )
        );
    }

    /**
     * Revoke a saved card (`tokens/revoke`), so it can no longer be charged.
     *
     * @param string $card_token The saved card's token.
     * @return array { @type bool $ok, @type string $error }
     */
    public function revoke_token($card_token) {
        return $this->post_signed(
            self::TOKEN_REVOKE_ENDPOINT,
            self::OPERATION_TOKEN_REVOKE,
            array('card_token' => (string) $card_token)
        );
    }

    /**
     * Look a customer up by the store's own reference (`customers.index`, exact match).
     *
     * @param string $external_reference The reference the customer was created with.
     * @return array { @type bool $ok, @type array $data (list of customers), @type string $error }
     */
    public function find_customers($external_reference) {
        return $this->request_v2(
            'GET',
            self::CUSTOMERS_ENDPOINT,
            self::OPERATION_CUSTOMERS_INDEX,
            array('page' => '1', 'external_reference' => (string) $external_reference)
        );
    }

    /**
     * Create a customer (`customers.store`). The Idempotency-Key makes a repeat of the same
     * request return the first customer.
     *
     * @param array  $fields          Customer fields: first_name, last_name, email, phone, external_reference.
     * @param string $idempotency_key Idempotency-Key header value, at most 64 characters.
     * @return array { @type bool $ok, @type array $data (the customer), @type string $error, @type array $errors }
     */
    public function create_customer(array $fields, $idempotency_key) {
        return $this->request_v2(
            'POST',
            self::CUSTOMERS_ENDPOINT,
            self::OPERATION_CUSTOMERS_STORE,
            $fields,
            array(),
            array('Idempotency-Key' => (string) $idempotency_key)
        );
    }

    /**
     * Change some fields of a customer (`customers.update`). The id of the customer is signed
     * as `customer` and travels in the URL.
     *
     * @param string $customer_id GetPayIn customer id.
     * @param array  $fields      The fields to change.
     * @return array { @type bool $ok, @type array $data (the customer), @type string $error, @type array $errors }
     */
    public function update_customer($customer_id, array $fields) {
        $customer_id = (string) $customer_id;

        return $this->request_v2(
            'PATCH',
            self::CUSTOMERS_ENDPOINT . '/' . rawurlencode($customer_id),
            self::OPERATION_CUSTOMERS_UPDATE,
            array_merge($fields, array('customer' => $customer_id)),
            array('customer')
        );
    }

    /**
     * Look a product up by the store's own reference (`products.index`, exact match).
     *
     * @param string $external_reference The reference the product was created with.
     * @return array { @type bool $ok, @type array $data (list of products), @type string $error }
     */
    public function find_products($external_reference) {
        return $this->request_v2(
            'GET',
            self::PRODUCTS_ENDPOINT,
            self::OPERATION_PRODUCTS_INDEX,
            array('page' => '1', 'external_reference' => (string) $external_reference)
        );
    }

    /**
     * Fetch one product as GetPayIn has it now (`products.show`). The id of the product is
     * signed as `product` and travels in the URL. A product that is not the account's, or was
     * deleted, answers 404.
     *
     * @param string $product_id GetPayIn product id.
     * @return array { @type bool $ok, @type array $data (the product), @type string $error, @type int $status }
     */
    public function get_product($product_id) {
        $product_id = (string) $product_id;

        return $this->request_v2(
            'GET',
            self::PRODUCTS_ENDPOINT . '/' . rawurlencode($product_id),
            self::OPERATION_PRODUCTS_SHOW,
            array('product' => $product_id),
            array('product')
        );
    }

    /**
     * Create a product (`products.store`). The price is an integer in minor units and `images`
     * is a list of up to eight https URLs. The Idempotency-Key makes a repeat of the same
     * request return the first product.
     *
     * @param array  $fields          Product fields: name, price, currency, images, external_reference.
     * @param string $idempotency_key Idempotency-Key header value, at most 64 characters.
     * @return array { @type bool $ok, @type array $data (the product), @type string $error, @type array $errors }
     */
    public function create_product(array $fields, $idempotency_key) {
        return $this->request_v2(
            'POST',
            self::PRODUCTS_ENDPOINT,
            self::OPERATION_PRODUCTS_STORE,
            $fields,
            array(),
            array('Idempotency-Key' => (string) $idempotency_key),
            array('price')
        );
    }

    /**
     * Change some fields of a product (`products.update`). The id of the product is signed as
     * `product` and travels in the URL. An empty `images` list clears the images.
     *
     * @param string $product_id GetPayIn product id.
     * @param array  $fields     The fields to change.
     * @return array { @type bool $ok, @type array $data (the product), @type string $error, @type array $errors }
     */
    public function update_product($product_id, array $fields) {
        $product_id = (string) $product_id;

        return $this->request_v2(
            'PATCH',
            self::PRODUCTS_ENDPOINT . '/' . rawurlencode($product_id),
            self::OPERATION_PRODUCTS_UPDATE,
            array_merge($fields, array('product' => $product_id)),
            array('product'),
            array(),
            array('price')
        );
    }

    /**
     * Send a request to an endpoint that accepts only the version 2 signature. The fields are
     * trimmed and signed under the operation name. GET and DELETE carry the fields, the token and
     * the signature in the query string, POST and PATCH in a JSON body.
     *
     * @param string $method       GET, POST, PATCH or DELETE.
     * @param string $path         API path, with any id already in it.
     * @param string $operation    Operation name of the endpoint.
     * @param array  $signed       Signed fields; a value may be a list (`images`).
     * @param array  $path_fields  Signed fields that live in the URL and are not sent again.
     * @param array  $headers      Extra request headers (for example Idempotency-Key).
     * @param array  $integers     Names of fields sent as JSON integers.
     * @return array { @type bool $ok, @type array $data, @type string $message, @type string $error, @type array $errors, @type int $status }
     */
    private function request_v2($method, $path, $operation, array $signed, array $path_fields = array(), array $headers = array(), array $integers = array()) {
        $signature = Paylink_Signature::sign_request($signed, $this->hash_token, $operation);
        $fields    = array_diff_key($signature['fields'], array_flip($path_fields));
        $url       = $this->base_url . $path;
        $args      = array(
            'method'  => $method,
            'headers' => array_merge(array('Accept' => 'application/json', 'Accept-Language' => self::LANGUAGE), $headers),
            'timeout' => 30,
        );
        $auth = array('token' => $this->public_token, 'signature_v2' => $signature['signature_v2']);

        if ($method === 'GET' || $method === 'DELETE') {
            $url = $this->url_with_query($url, array_merge($fields, $auth));
            $this->log(sprintf('%s %s query: %s', $method, $path, $this->redact_for_log($fields)));
        } else {
            $body                            = array_merge(Paylink_Signature::nest_fields($fields, $integers), $auth);
            $args['headers']['Content-Type'] = 'application/json';
            $args['body']                    = wp_json_encode($body);
            $this->log(sprintf('%s %s payload: %s', $method, $path, $this->redact_for_log($body)));
        }

        return $this->normalize_json_response(wp_remote_request($url, $args), $operation);
    }

    /**
     * Append a query string with every key and value percent-encoded.
     *
     * WordPress `add_query_arg()` does not encode the values it adds and drops a trailing `=`,
     * so a base64 signature would lose its padding and a `+` in it would be read as a space.
     *
     * @param string $url    URL without a query string.
     * @param array  $params Query fields.
     * @return string
     */
    private function url_with_query($url, array $params) {
        $pairs = array();

        foreach ($params as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }

        return $url . (strpos($url, '?') === false ? '?' : '&') . implode('&', $pairs);
    }

    /**
     * Cancel / pause / resume a mandate. Signature is HMAC over the mandate uid.
     *
     * @param string $uid    Mandate uid.
     * @param string $action One of `cancel`, `pause`, `resume`.
     * @return array { @type bool $ok, @type array $data, @type string $error }
     */
    public function mandate_action($uid, $action) {
        $uid    = (string) $uid;
        $action = (string) $action;

        if (!in_array($action, array('cancel', 'pause', 'resume'), true)) {
            return array('ok' => false, 'error' => 'Unsupported mandate action.');
        }

        $url  = $this->base_url . self::RECURRING_BASE_ENDPOINT . rawurlencode($uid) . '/' . $action;
        $body = array_merge(
            array('token' => $this->public_token),
            $this->sign_uid($uid, $action)
        );

        $response = wp_remote_post($url, array(
            'method'  => 'POST',
            'headers' => array('Accept' => 'application/json', 'Accept-Language' => self::LANGUAGE),
            'body'    => $body,
            'timeout' => 30,
        ));

        return $this->normalize_json_response($response, $action);
    }

    /**
     * Fetch a mandate's current status (GET, uid-signed).
     *
     * @param string $uid Mandate uid.
     * @return array { @type bool $ok, @type array $data, @type string $error }
     */
    public function mandate_status($uid) {
        $uid = (string) $uid;
        $url = $this->url_with_query(
            $this->base_url . self::RECURRING_BASE_ENDPOINT . rawurlencode($uid),
            array_merge(
                array('token' => $this->public_token),
                $this->sign_uid($uid, 'status')
            )
        );

        $response = wp_remote_get($url, array(
            'headers' => array('Accept' => 'application/json', 'Accept-Language' => self::LANGUAGE),
            'timeout' => 30,
        ));

        return $this->normalize_json_response($response, 'status');
    }

    /**
     * Signatures for the mandate lifecycle endpoints. Version 1 is the HMAC over the uid itself;
     * version 2 signs the single field `mandate` under the endpoint's operation name.
     *
     * @param string $uid       Mandate uid.
     * @param string $operation cancel|pause|resume|status.
     * @return array{signature: string, signature_v2: string}
     */
    private function sign_uid($uid, $operation) {
        $signed = Paylink_Signature::sign_request(array('mandate' => $uid), $this->hash_token, self::OPERATION_MANDATE_PREFIX . $operation);

        return array(
            'signature'    => $signed['signature'],
            'signature_v2' => $signed['signature_v2'],
        );
    }

    /**
     * POST a checkout-creating request and normalize the checkout payload.
     *
     * @param string      $endpoint        API path.
     * @param array       $signed          Ordered signed fields.
     * @param array       $unsigned        Unsigned passthrough fields.
     * @param string|null $idempotency_key Optional Idempotency-Key header.
     * @param string      $id_key          Which id field to surface (invoice_id|mandate_id).
     * @return array
     */
    private function post_checkout($endpoint, array $signed, array $unsigned, $idempotency_key, $id_key) {
        $operation = $id_key === 'mandate_id' ? self::OPERATION_RECURRING_INIT : self::OPERATION_INIT;
        $signature = Paylink_Signature::sign_request($signed, $this->hash_token, $operation);

        $payload = $signature['fields'];
        foreach ($unsigned as $key => $value) {
            $payload[$key] = (string) $value;
        }
        $payload['token']        = $this->public_token;
        $payload['signature']    = $signature['signature'];
        $payload['signature_v2'] = $signature['signature_v2'];

        $url      = $this->base_url . $endpoint;
        $boundary = wp_generate_password(24, false, false);
        $headers  = array(
            'Accept'          => 'application/json',
            'Accept-Language' => self::LANGUAGE,
            'Content-Type'    => 'multipart/form-data; boundary=' . $boundary,
        );

        if (is_string($idempotency_key) && $idempotency_key !== '') {
            $headers['Idempotency-Key'] = $idempotency_key;
        }

        $this->log(sprintf('POST %s payload: %s', $url, $this->redact_for_log($payload)));

        $response = wp_remote_post($url, array(
            'method'  => 'POST',
            'headers' => $headers,
            'body'    => $this->build_multipart_body($payload, $boundary),
            'timeout' => 30,
        ));

        return $this->normalize_checkout_response($response, $id_key);
    }

    /**
     * Turn a checkout HTTP response into the normalized checkout array.
     *
     * @param array|WP_Error $response Raw wp_remote_post response.
     * @param string         $id_key   invoice_id|mandate_id.
     * @return array
     */
    private function normalize_checkout_response($response, $id_key) {
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body   = wp_remote_retrieve_body($response);
        $body   = is_string($body) ? $body : '';

        $this->log(sprintf('Checkout response (%d): %s', $status, $this->response_for_log($body)));

        $decoded = $body !== '' ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            $decoded = null;
        }

        if ($status < 200 || $status >= 300) {
            return array(
                'ok'     => false,
                'error'  => $this->extract_error_message($decoded, $body, $status),
                'errors' => $this->validation_errors($decoded),
                'code'   => $this->error_code($decoded),
                'status' => $status,
            );
        }

        $data = (isset($decoded['data']) && is_array($decoded['data'])) ? $decoded['data'] : $decoded;

        $checkout_url = $this->first_scalar($data, array('checkout_url', 'url'));
        $invoice_id   = $this->first_scalar($data, array('invoice_id', 'invoiceId'));
        $expires_at   = $this->first_scalar($data, array('expires_at', 'expires'));
        $entity_id    = $id_key === 'mandate_id'
            ? $this->first_scalar($data, array('mandate_id', 'mandateId'))
            : $invoice_id;

        if ($checkout_url === '' || !wp_http_validate_url($checkout_url)) {
            return array(
                'ok'    => false,
                'error' => $this->extract_error_message($decoded, $body, $status),
            );
        }

        return array(
            'ok'           => true,
            'checkout_url' => $checkout_url,
            'invoice_id'   => $invoice_id,
            'mandate_id'   => $id_key === 'mandate_id' ? $entity_id : '',
            'expires_at'   => $expires_at,
        );
    }

    /**
     * Normalize a plain JSON action/status response.
     *
     * @param array|WP_Error $response Raw response.
     * @param string         $context Label for logging.
     * @return array
     */
    private function normalize_json_response($response, $context) {
        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'data' => array());
        }

        $status  = (int) wp_remote_retrieve_response_code($response);
        $body    = wp_remote_retrieve_body($response);
        $body    = is_string($body) ? $body : '';
        $decoded = $body !== '' ? json_decode($body, true) : null;
        if (!is_array($decoded)) {
            $decoded = array();
        }

        $this->log(sprintf('API %s response (%d): %s', $context, $status, $this->response_for_log($body)));

        if ($status < 200 || $status >= 300) {
            return array(
                'ok'     => false,
                'error'  => $this->extract_error_message($decoded, $body, $status),
                'data'   => isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : array(),
                'errors' => $this->validation_errors($decoded),
                'code'   => $this->error_code($decoded),
                'status' => $status,
            );
        }

        return array(
            'ok'      => true,
            'data'    => isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : $decoded,
            'message' => isset($decoded['message']) && is_scalar($decoded['message']) ? (string) $decoded['message'] : '',
            'status'  => $status,
        );
    }

    /**
     * The machine-readable `code` of an error answer (for example `tokenize_disabled`), or an
     * empty string.
     *
     * @param array|null $decoded Parsed JSON, if any.
     * @return string
     */
    private function error_code($decoded) {
        return is_array($decoded) && isset($decoded['code']) && is_string($decoded['code']) ? $decoded['code'] : '';
    }

    /**
     * The field-to-messages map of a validation error (HTTP 422), or an empty array when the
     * response carries none.
     *
     * @param array|null $decoded Parsed JSON, if any.
     * @return array<string,array>
     */
    private function validation_errors($decoded) {
        if (!is_array($decoded) || !isset($decoded['errors']) || !is_array($decoded['errors'])) {
            return array();
        }

        return $decoded['errors'];
    }

    /**
     * Convert a payload map to a multipart/form-data body.
     *
     * @param array  $fields   Field values.
     * @param string $boundary Multipart boundary.
     * @return string
     */
    private function build_multipart_body(array $fields, $boundary) {
        $eol  = "\r\n";
        $body = '';

        foreach ($fields as $name => $value) {
            $safe_name = str_replace(array("\r", "\n", '"'), '', Paylink_Signature::multipart_name($name));
            $body .= '--' . $boundary . $eol;
            $body .= 'Content-Disposition: form-data; name="' . $safe_name . '"' . $eol . $eol;
            $body .= (string) $value . $eol;
        }

        $body .= '--' . $boundary . '--' . $eol;

        return $body;
    }

    /**
     * First non-empty scalar among the given keys.
     *
     * @param array $data Source array.
     * @param array $keys Candidate keys.
     * @return string
     */
    private function first_scalar($data, array $keys) {
        if (!is_array($data)) {
            return '';
        }

        foreach ($keys as $key) {
            if (isset($data[$key]) && is_scalar($data[$key]) && (string) $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        return '';
    }

    /**
     * Pull a human-readable error out of a decoded response.
     *
     * @param array|null $decoded Parsed JSON, if any.
     * @param string     $body    Raw body fallback.
     * @param int        $status  HTTP status code.
     * @return string
     */
    private function extract_error_message($decoded, $body, $status) {
        if (is_array($decoded)) {
            foreach (array('message', 'error', 'error_message', 'description', 'detail', 'reason') as $key) {
                if (isset($decoded[$key]) && is_scalar($decoded[$key]) && (string) $decoded[$key] !== '') {
                    return (string) $decoded[$key];
                }
            }

            if (isset($decoded['errors']) && is_array($decoded['errors']) && !empty($decoded['errors'])) {
                $first = reset($decoded['errors']);
                if (is_array($first)) {
                    $first = reset($first);
                }
                if (is_scalar($first) && (string) $first !== '') {
                    return (string) $first;
                }
            }
        }

        $trimmed = is_string($body) ? trim($body) : '';
        if ($trimmed !== '') {
            return substr($trimmed, 0, 300);
        }

        return sprintf('GetPayIn returned HTTP %d.', $status);
    }

    /**
     * JSON-encode a payload for logging with sensitive keys redacted, at any depth.
     *
     * Secrets (signatures, tokens, the card token, the step-up page and its access token, the
     * auth code, the return state and the `state` of a return URL) keep only their first and
     * last four characters. For an answer from GetPayIn the personal data
     * of a customer (name, email, phone) is replaced as a whole.
     *
     * @param array $payload  Payload.
     * @param bool  $personal Whether to hide the personal data of a customer too.
     * @return string
     */
    private function redact_for_log($payload, $personal = false) {
        if (!is_array($payload)) {
            return '';
        }

        $encoded = wp_json_encode($this->redact_fields($payload, $personal));

        return is_string($encoded) ? substr($encoded, 0, 4000) : '';
    }

    /**
     * Redact the sensitive values of a payload, going into nested lists.
     *
     * @param array $payload  Payload.
     * @param bool  $personal Whether to hide the personal data of a customer too.
     * @return array
     */
    private function redact_fields(array $payload, $personal) {
        $sensitive = array('signature', 'signature_v2', 'token', 'hash_token', 'public_token', 'authorization', 'card_token', 'access_token', 'step_up_url', 'authentication_transaction_id', 'auth_code', 'state', 'return_state');
        $private   = array('first_name', 'last_name', 'email', 'phone');
        $copy      = array();

        foreach ($payload as $key => $value) {
            $name = strtolower((string) $key);

            if (is_array($value)) {
                $copy[$key] = $this->redact_fields($value, $personal);
            } elseif (in_array($name, $sensitive, true) && is_string($value) && $value !== '') {
                $copy[$key] = $this->mask_secret($value);
            } elseif ($personal && in_array($name, $private, true) && is_scalar($value) && (string) $value !== '') {
                $copy[$key] = '[redacted]';
            } elseif (is_string($value) && stripos($value, 'state=') !== false) {
                $copy[$key] = $this->mask_state_in_url($value);
            } else {
                $copy[$key] = $value;
            }
        }

        return $copy;
    }

    /**
     * A secret cut down to its first and last four characters; a short one is all stars.
     *
     * @param string $value Secret.
     * @return string
     */
    private function mask_secret($value) {
        $length = strlen($value);

        return $length <= 8
            ? str_repeat('*', $length)
            : substr($value, 0, 4) . str_repeat('*', $length - 8) . substr($value, -4);
    }

    /**
     * Mask the value of a `state` query parameter inside a URL, as the return link of a saved
     * card charge carries one.
     *
     * @param string $value Text that may hold a URL.
     * @return string
     */
    private function mask_state_in_url($value) {
        $masked = preg_replace_callback('/([?&]state=)([^&#\s"]+)/i', function ($found) {
            return $found[1] . $this->mask_secret($found[2]);
        }, $value);

        return is_string($masked) ? $masked : $value;
    }

    /**
     * An answer body for the log: JSON is logged with its secrets and the customer's personal
     * data hidden; anything else is cut short, as it is in an error message.
     *
     * @param string $body Response body.
     * @return string
     */
    private function response_for_log($body) {
        $decoded = $body !== '' ? json_decode($body, true) : null;

        return is_array($decoded) ? $this->redact_for_log($decoded, true) : substr($body, 0, 300);
    }

    /**
     * Emit a log line through the injected logger, if any.
     *
     * @param string $message Message.
     * @param string $level   Level.
     */
    private function log($message, $level = 'info') {
        if ($this->logger !== null) {
            call_user_func($this->logger, $message, $level);
        }
    }
}
