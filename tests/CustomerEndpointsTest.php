<?php
/**
 * The customer endpoints: golden version 2 signatures and the shape of each request.
 *
 * The expected signatures are not produced by the plugin. Each is the HMAC-SHA256 of the text
 * GetPayIn signs for the operation, computed
 * with a separate script over hand-written text.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Customer requests of the API client.
 */
class CustomerEndpointsTest extends TestCase {

    const KEY = 'test-hash-token';

    /**
     * Reset the recorded calls.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
    }

    /**
     * An API client for the tests.
     *
     * @return Paylink_Api
     */
    private function api() {
        return new Paylink_Api('https://pay.example.test', 'pub', self::KEY);
    }

    /**
     * The query string of a recorded URL as a map.
     *
     * @param string $url Recorded URL.
     * @return array
     */
    private function query($url) {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * The index sends its fields, the token and only signature_v2 in the query string.
     */
    public function test_customers_index_is_a_signed_get_with_the_reference() {
        $this->api()->find_customers('wc_user_42');

        $sent  = $GLOBALS['paylink_test']['http'][0];
        $query = $this->query($sent['url']);

        $this->assertSame('GET', $sent['method']);
        $this->assertSame('/api/v2/integration/customers', parse_url($sent['url'], PHP_URL_PATH));
        $this->assertSame('wc_user_42', $query['external_reference']);
        $this->assertSame('1', $query['page']);
        $this->assertSame('pub', $query['token']);
        $this->assertSame('+yGi/77Rsm1OhOZek+lC2USCxIs0wDCL9Hdia8jvdoQ=', $query['signature_v2']);
        $this->assertArrayNotHasKey('signature', $query);
    }

    /**
     * The signature keeps its `+`, `/` and trailing `=` through the built URL and `parse_str`.
     */
    public function test_a_signature_with_plus_slash_and_padding_survives_the_query_string() {
        $this->api()->find_customers('wc_user_42');

        $url   = $GLOBALS['paylink_test']['http'][0]['url'];
        $query = $this->query($url);

        $this->assertStringNotContainsString('+yGi', $url);
        $this->assertStringEndsNotWith('=', $url);
        $this->assertSame('+yGi/77Rsm1OhOZek+lC2USCxIs0wDCL9Hdia8jvdoQ=', $query['signature_v2']);
    }

    /**
     * The mandate status query carries its signature the same way.
     */
    public function test_the_mandate_status_query_keeps_the_signature_intact() {
        $this->api()->mandate_status('mnd_1');

        $query    = $this->query($GLOBALS['paylink_test']['http'][0]['url']);
        $expected = Paylink_Signature::v2('request', array('mandate' => 'mnd_1'), self::KEY, 'integration.v2.recurring.status');

        $this->assertSame($expected, $query['signature_v2']);
    }

    /**
     * The create is a JSON POST signed over every field sent, with the Idempotency-Key header.
     */
    public function test_customers_store_signs_every_field_and_carries_the_key() {
        $this->api()->create_customer(
            array('first_name' => 'Ada', 'last_name' => ' Lovelace ', 'email' => 'ada@example.test', 'phone' => '+201000000000', 'external_reference' => 'wc_user_42'),
            'wc_customer_42_abc'
        );

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertSame('POST', $sent['method']);
        $this->assertSame('https://pay.example.test/api/v2/integration/customers', $sent['url']);
        $this->assertSame('wc_customer_42_abc', $sent['args']['headers']['Idempotency-Key']);
        $this->assertSame('application/json', $sent['args']['headers']['Content-Type']);
        $this->assertSame('Lovelace', $body['last_name']);
        $this->assertSame('pub', $body['token']);
        $this->assertSame('OVirkciD8ijUnHZFWInnz1qn8mlBqwPCRklm9p4lOhk=', $body['signature_v2']);
        $this->assertArrayNotHasKey('signature', $body);
    }

    /**
     * The update signs the customer id and the changed fields, a cleared field as empty, and
     * puts the id in the URL only.
     */
    public function test_customers_update_signs_the_id_and_sends_it_in_the_url() {
        $this->api()->update_customer('8a2b4c6d8e0f1', array('email' => 'ada.new@example.test', 'phone' => ''));

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertSame('PATCH', $sent['method']);
        $this->assertSame('https://pay.example.test/api/v2/integration/customers/8a2b4c6d8e0f1', $sent['url']);
        $this->assertSame('', $body['phone']);
        $this->assertArrayNotHasKey('customer', $body);
        $this->assertSame('FdHVihLKZ0b54Lg8ZM5DPTpZIDuKaxi+qsCPIxTBoDU=', $body['signature_v2']);
    }

    /**
     * A validation answer keeps its field errors and the HTTP status for the caller.
     */
    public function test_a_validation_answer_exposes_status_and_field_errors() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 422, 'body' => json_encode(array('message' => 'The given data was invalid.', 'errors' => array('email' => array('Customer with this email already exists.')))));

        $result = $this->api()->create_customer(array('first_name' => 'Ada'), 'k');

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertSame(array('email' => array('Customer with this email already exists.')), $result['errors']);
    }

    /**
     * Init with customer_id signs it after the webhook URL in version 1 and by name in version 2.
     */
    public function test_init_with_customer_id_signs_it_last_in_version_1() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => '{}');

        $urls = array('redirection_url' => 'https://shop.test/?wc-api=paylink_return', 'webhook_url' => 'https://shop.test/?wc-api=paylink_webhook');
        $this->api()->create_checkout(
            array_merge(
                array('order_title' => 'Order #7', 'order_amount' => '100.00', 'address' => '1 Main St', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'),
                $urls,
                array('customer_id' => '8a2b4c6d8e0f1')
            )
        );

        preg_match_all('/name="([^"]+)"\r\n\r\n(.*?)\r\n--/s', $GLOBALS['paylink_test']['http'][0]['args']['body'], $matches, PREG_SET_ORDER);
        $fields = array();
        foreach ($matches as $match) {
            $fields[$match[1]] = $match[2];
        }

        $this->assertSame('8a2b4c6d8e0f1', $fields['customer_id']);
        $this->assertSame('fR4QOMTJWwASjmkutoSLura+rsfSK9jROIwN21xOj+I=', $fields['signature']);
        $this->assertSame('GdmacYj+MXRX3GljqkhAAeVdZewe8Dpg8BOoGGdgKww=', $fields['signature_v2']);
    }
}
