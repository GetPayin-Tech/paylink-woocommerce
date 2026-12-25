<?php
/**
 * Requests the plugin sends carry both signatures, signed over trimmed values.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Outgoing signatures of the API client.
 */
class RequestSigningTest extends TestCase {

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
     * Parse a multipart/form-data body into a field map.
     *
     * @param string $body Multipart body.
     * @return array
     */
    private function multipart_fields($body) {
        preg_match_all('/name="([^"]+)"\r\n\r\n(.*?)\r\n--/s', $body, $matches, PREG_SET_ORDER);

        $fields = array();
        foreach ($matches as $match) {
            $fields[$match[1]] = $match[2];
        }

        return $fields;
    }

    /**
     * The checkout request carries signature and signature_v2, the v2 one under integration.v2.init.
     */
    public function test_init_carries_both_signatures_over_trimmed_values() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('data' => array('checkout_url' => 'https://pay.example.test/c', 'invoice_id' => 5, 'expires_at' => 'x'))));

        $api = new Paylink_Api('https://pay.example.test', 'pub', self::KEY);
        $api->create_checkout(
            array('first_name' => ' Ada ', 'last_name' => 'L', 'email' => 'a@b.test', 'order_title' => 'Order #5', 'order_amount' => '100.00', 'address' => '', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'),
            array('payment_mode' => 'authorize')
        );

        $sent   = $GLOBALS['paylink_test']['http'][0];
        $fields = $this->multipart_fields($sent['args']['body']);

        $this->assertSame('https://pay.example.test/api/v2/integration/init', $sent['url']);
        $this->assertSame('Ada', $fields['first_name']);
        $this->assertSame('authorize', $fields['payment_mode']);
        $this->assertSame('pub', $fields['token']);
        $this->assertSame(
            Paylink_Signature::v1(array('Ada', 'L', 'a@b.test', 'Order #5', '100.00', '', 'Cairo', 'EG', 'EGP'), self::KEY),
            $fields['signature']
        );
        $this->assertSame(
            Paylink_Signature::v2('request', array('first_name' => 'Ada', 'last_name' => 'L', 'email' => 'a@b.test', 'order_title' => 'Order #5', 'order_amount' => '100.00', 'address' => '', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'), self::KEY, 'integration.v2.init'),
            $fields['signature_v2']
        );
        $this->assertArrayNotHasKey('external_reference', $fields);
    }

    /**
     * Recurring init signs under its own operation name, with its reference inside the signature.
     */
    public function test_recurring_init_signs_under_its_own_operation() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => '{}');

        $signed = array('first_name' => 'Ada', 'external_reference' => 'wc_sub_9');
        $api    = new Paylink_Api('https://pay.example.test', 'pub', self::KEY);
        $api->create_recurring($signed);

        $fields = $this->multipart_fields($GLOBALS['paylink_test']['http'][0]['args']['body']);

        $this->assertSame(Paylink_Signature::v2('request', $signed, self::KEY, 'integration.v2.recurring.init'), $fields['signature_v2']);
    }

    /**
     * A mandate action signs the uid in version 1 and the field mandate under its operation name in version 2.
     */
    public function test_a_mandate_action_signs_with_both_versions() {
        $api = new Paylink_Api('https://pay.example.test', 'pub', self::KEY);
        $api->mandate_action('mnd_1', 'cancel');

        $body = $GLOBALS['paylink_test']['http'][0]['args']['body'];

        $this->assertSame('https://pay.example.test/api/v2/integration/recurring/mnd_1/cancel', $GLOBALS['paylink_test']['http'][0]['url']);
        $this->assertSame(Paylink_Signature::v1(array('mnd_1'), self::KEY), $body['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('mandate' => 'mnd_1'), self::KEY, 'integration.v2.recurring.cancel'), $body['signature_v2']);
    }
}
