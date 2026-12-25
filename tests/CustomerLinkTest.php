<?php
/**
 * Orders of logged-in shoppers are linked to GetPayIn customers, and every failure falls back
 * to the billing name and email.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The customer link of the checkout request.
 */
class CustomerLinkTest extends GatewayTestCase {

    const CUSTOMER = '8a2b4c6d8e0f1';

    /**
     * The gateway with the setting on.
     *
     * @param bool $enabled Whether Link orders to GetPayIn customers is on.
     * @return WC_Gateway_Paylink
     */
    private function linked_gateway($enabled = true) {
        $gateway                 = $this->gateway(array('send_own_urls' => 'no'));
        $gateway->link_customers = $enabled;
        $gateway->send_own_urls  = false;

        return $gateway;
    }

    /**
     * An order of user 42.
     *
     * @param int $user_id User id, 0 for a guest.
     * @return WC_Order
     */
    private function order_of($user_id = 42) {
        $order              = new WC_Order(7);
        $order->customer_id = $user_id;
        $order->billing     = array_merge($order->billing, array('first_name' => 'Ada', 'phone' => '+201000000000'));

        return $order;
    }

    /**
     * A queued API answer.
     *
     * @param int   $code HTTP status.
     * @param array $body Decoded JSON body.
     * @return void
     */
    private function queue($code, array $body) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => json_encode($body));
    }

    /**
     * A customer record as GetPayIn returns it.
     *
     * @param array $override Fields that differ.
     * @return array
     */
    private function record(array $override = array()) {
        return array_merge(array('id' => self::CUSTOMER, 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000', 'external_reference' => Paylink_Customers::reference(42)), $override);
    }

    /**
     * The cache key of the test environment.
     *
     * @return string
     */
    private function meta_key() {
        return Paylink_Customers::META_PREFIX . substr(hash('sha256', 'test-public-token'), 0, 10);
    }

    /**
     * Requests recorded so far, as method and path.
     *
     * @return string[]
     */
    private function calls() {
        return array_map(static function ($call) {
            return $call['method'] . ' ' . parse_url($call['url'], PHP_URL_PATH);
        }, $GLOBALS['paylink_test']['http']);
    }

    /**
     * With the setting off nothing changes: no request, the billing details go out.
     */
    public function test_the_setting_is_off_by_default() {
        $fields = $this->call($this->linked_gateway(false), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame('Ada', $fields['signed']['first_name']);
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
    }

    /**
     * A guest keeps the billing details and makes no request.
     */
    public function test_a_guest_keeps_the_billing_details() {
        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of(0)));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame('ada@example.test', $fields['signed']['email']);
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
    }

    /**
     * A new shopper is looked up, created with an Idempotency-Key, cached, and sent as customer_id
     * after webhook_url in place of first_name, last_name and email.
     */
    public function test_a_new_shopper_is_created_and_sent_as_customer_id() {
        $this->queue(200, array('success' => true, 'data' => array(), 'meta' => array()));
        $this->queue(201, array('success' => true, 'data' => $this->record()));

        $gateway = $this->linked_gateway();
        $gateway->send_own_urls = true;
        $fields = $this->call($gateway, 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array('GET /api/v2/integration/customers', 'POST /api/v2/integration/customers'), $this->calls());
        $this->assertSame(self::CUSTOMER, $fields['signed']['customer_id']);
        $this->assertSame(array('order_title', 'order_amount', 'address', 'city', 'country', 'currency', 'redirection_url', 'webhook_url', 'customer_id'), array_keys($fields['signed']));

        $create = $GLOBALS['paylink_test']['http'][1];
        $body   = json_decode($create['args']['body'], true);
        $key    = $create['args']['headers']['Idempotency-Key'];

        $this->assertSame(Paylink_Customers::reference(42), $body['external_reference']);
        $this->assertSame('Ada', $body['first_name']);
        $this->assertLessThanOrEqual(64, strlen($key));
        $this->assertStringStartsWith('wc_customer_42_', $key);
        $this->assertSame(self::CUSTOMER, get_user_meta(42, $this->meta_key(), true)['id']);
    }

    /**
     * A cached customer with nothing changed costs no request.
     */
    public function test_a_cached_unchanged_customer_makes_no_request() {
        update_user_meta(42, $this->meta_key(), array('id' => self::CUSTOMER, 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000')));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame(self::CUSTOMER, $fields['signed']['customer_id']);
    }

    /**
     * A changed email is sent with PATCH, and only that field.
     */
    public function test_a_changed_email_is_patched() {
        update_user_meta(42, $this->meta_key(), array('id' => self::CUSTOMER, 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'old@example.test', 'phone' => '+201000000000')));
        $this->queue(200, array('success' => true, 'data' => $this->record()));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));
        $sent   = $GLOBALS['paylink_test']['http'][0];
        $body   = json_decode($sent['args']['body'], true);

        $this->assertSame('PATCH', $sent['method']);
        $this->assertSame('ada@example.test', $body['email']);
        $this->assertArrayNotHasKey('first_name', $body);
        $this->assertSame(self::CUSTOMER, $fields['signed']['customer_id']);
        $this->assertSame('ada@example.test', get_user_meta(42, $this->meta_key(), true)['fields']['email']);
    }

    /**
     * A removed phone number is cleared with an empty value.
     */
    public function test_a_removed_phone_is_cleared() {
        update_user_meta(42, $this->meta_key(), array('id' => self::CUSTOMER, 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000')));
        $this->queue(200, array('success' => true, 'data' => $this->record()));

        $order                   = $this->order_of();
        $order->billing['phone'] = '';
        $this->call($this->linked_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('phone' => ''), array_diff_key(json_decode($GLOBALS['paylink_test']['http'][0]['args']['body'], true), array('token' => 1, 'signature_v2' => 1)));
    }

    /**
     * A lost cache is rebuilt from the lookup: the customer is not created a second time.
     */
    public function test_a_lost_cache_finds_the_customer_by_reference() {
        $this->queue(200, array('success' => true, 'data' => array($this->record())));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array('GET /api/v2/integration/customers'), $this->calls());
        $this->assertSame(self::CUSTOMER, $fields['signed']['customer_id']);
        $this->assertSame(self::CUSTOMER, get_user_meta(42, $this->meta_key(), true)['id']);
    }

    /**
     * A found customer whose email differs is updated.
     */
    public function test_a_found_customer_with_other_details_is_updated() {
        $this->queue(200, array('success' => true, 'data' => array($this->record(array('email' => 'old@example.test')))));
        $this->queue(200, array('success' => true, 'data' => $this->record()));

        $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array('GET /api/v2/integration/customers', 'PATCH /api/v2/integration/customers/' . self::CUSTOMER), $this->calls());
    }

    /**
     * Names the server refuses (letters and spaces only) fall back without a request.
     *
     * @dataProvider refused_names
     * @param string $first First name.
     * @param string $last  Last name.
     */
    public function test_names_the_server_would_refuse_fall_back($first, $last) {
        $order                     = $this->order_of();
        $order->billing['first_name'] = $first;
        $order->billing['last_name']  = $last;

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame($first, $fields['signed']['first_name']);
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
    }

    /**
     * Names that fail the server's rule.
     *
     * @return array
     */
    public function refused_names() {
        return array(
            'digit'         => array('Ada2', 'Lovelace'),
            'hyphen'        => array('Ada', 'Smith-Jones'),
            'apostrophe'    => array('Ada', "O'Brien"),
            'empty'         => array('', 'Lovelace'),
            'over 95'       => array(str_repeat('a', 96), 'Lovelace'),
        );
    }

    /**
     * Letters of any script and spaces are accepted, as the server accepts them.
     */
    public function test_unicode_letters_and_spaces_are_accepted() {
        $order                        = $this->order_of();
        $order->billing['first_name'] = 'Mohamed Ali';
        $order->billing['last_name']  = 'محمد';

        $this->assertSame('محمد', Paylink_Customers::fields_for_order($order)['last_name']);
        $this->assertSame('Mohamed Ali', Paylink_Customers::fields_for_order($order)['first_name']);
    }

    /**
     * A refused create (for example an email another customer has) falls back to the billing
     * details instead of failing the checkout.
     */
    public function test_a_refused_create_falls_back() {
        $this->queue(200, array('success' => true, 'data' => array()));
        $this->queue(422, array('message' => 'invalid', 'errors' => array('email' => array('Customer with this email already exists.'))));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame('Ada', $fields['signed']['first_name']);
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
        $this->assertSame('', get_user_meta(42, $this->meta_key(), true));
    }

    /**
     * An unreachable GetPayIn falls back as well.
     */
    public function test_a_failed_lookup_falls_back() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 500, 'body' => '');

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame('ada@example.test', $fields['signed']['email']);
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
    }

    /**
     * A refused update (anything but 404) sends the order with the billing details and makes no
     * further request: the customer is not used with details GetPayIn did not take.
     */
    public function test_a_refused_customer_update_falls_back_to_the_billing_details() {
        update_user_meta(42, $this->meta_key(), array('id' => self::CUSTOMER, 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'old@example.test', 'phone' => '+201000000000')));
        $this->queue(422, array('success' => false, 'message' => 'invalid', 'errors' => array('email' => array('The email must be valid.'))));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array('PATCH /api/v2/integration/customers/' . self::CUSTOMER), $this->calls());
        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
        $this->assertSame('ada@example.test', $fields['signed']['email']);
    }

    /**
     * A found customer whose update is refused is not used either.
     */
    public function test_a_found_customer_whose_update_is_refused_is_not_used() {
        $this->queue(200, array('success' => true, 'data' => array($this->record(array('email' => 'old@example.test')))));
        $this->queue(500, array('success' => false));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertArrayNotHasKey('customer_id', $fields['signed']);
        $this->assertSame('ada@example.test', $fields['signed']['email']);
    }

    /**
     * A customer deleted in GetPayIn (PATCH answers 404) is looked up again, and created when gone.
     */
    public function test_a_customer_deleted_in_getpayin_is_created_again() {
        update_user_meta(42, $this->meta_key(), array('id' => 'gone', 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'old@example.test', 'phone' => '+201000000000')));
        $this->queue(404, array('success' => false, 'data' => array('message' => 'Customer not found.')));
        $this->queue(200, array('success' => true, 'data' => array()));
        $this->queue(201, array('success' => true, 'data' => $this->record()));

        $fields = $this->call($this->linked_gateway(), 'build_checkout_fields', array($this->order_of()));

        $this->assertSame(array('PATCH /api/v2/integration/customers/gone', 'GET /api/v2/integration/customers', 'POST /api/v2/integration/customers'), $this->calls());
        $this->assertSame(self::CUSTOMER, $fields['signed']['customer_id']);
    }

    /**
     * When GetPayIn refuses the customer_id on init, the checkout is sent again with the
     * billing details and the cached id is dropped.
     */
    public function test_a_refused_customer_id_is_retried_with_the_billing_details() {
        update_user_meta(42, $this->meta_key(), array('id' => 'gone', 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000')));
        $this->queue(422, array('message' => 'invalid', 'errors' => array('customer_id' => array('Customer not found for this integration.'))));
        $this->queue(200, array('success' => true, 'data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => 'x')));

        $order = $this->order_of();
        $GLOBALS['paylink_test']['orders'][] = $order;

        $result = $this->linked_gateway()->process_payment(7);

        $this->assertSame('success', $result['result']);
        $this->assertCount(2, $GLOBALS['paylink_test']['http']);
        $this->assertStringContainsString('name="customer_id"', $GLOBALS['paylink_test']['http'][0]['args']['body']);
        $this->assertStringNotContainsString('name="customer_id"', $GLOBALS['paylink_test']['http'][1]['args']['body']);
        $this->assertStringContainsString('name="first_name"', $GLOBALS['paylink_test']['http'][1]['args']['body']);
        $this->assertSame('', get_user_meta(42, $this->meta_key(), true));
    }
}
