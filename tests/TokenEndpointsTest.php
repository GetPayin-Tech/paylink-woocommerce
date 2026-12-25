<?php
/**
 * The saved card endpoints: golden signatures in both versions and the shape of each request.
 *
 * The expected signatures are not produced by the plugin. Each is the HMAC-SHA256 of the text
 * GetPayIn signs (version 2: the operation and the sorted fields; version 1: the values in
 * the documented field order), computed separately over hand-written text.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Saved card requests of the API client.
 */
class TokenEndpointsTest extends TestCase {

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
     * An API client.
     *
     * @return Paylink_Api
     */
    private function api() {
        return new Paylink_Api('https://pay.example.test', 'pub', self::KEY);
    }

    /**
     * The decoded JSON body of the last request.
     *
     * @return array
     */
    private function body() {
        $calls = $GLOBALS['paylink_test']['http'];

        return json_decode(end($calls)['args']['body'], true);
    }

    /**
     * Setup signs the token and the reference.
     */
    public function test_authentication_setup_signatures() {
        $this->api()->token_authentication_setup('tok_abc', '7');

        $this->assertSame('https://pay.example.test/api/v2/integration/tokens/authentication/setup', $GLOBALS['paylink_test']['http'][0]['url']);
        $this->assertSame('PppZLTfOHOkI97ycmtzOk+uetZ5pqIBHgjdmnFN1Stw=', $this->body()['signature']);
        $this->assertSame('O7a/72SteBc9SnzfKOBFKm+GPiX1tD55RH/2VYBii64=', $this->body()['signature_v2']);
    }

    /**
     * A charge with the 3-D Secure fields signs them after the order fields, carries the
     * Idempotency-Key header, and has no items or product list.
     */
    public function test_charge_with_authentication_fields_signatures() {
        $return = 'https://shop.test/?wc-api=paylink_card_return&order=7&state=ST4TE';

        $this->api()->token_charge(array(
            'card_token'                  => 'tok_abc',
            'initiator'                   => 'customer',
            'currency'                    => 'EGP',
            'price'                       => '100.00',
            'product'                     => 'Order #7',
            'reference_number'            => '7',
            'authentication_return_url'   => $return,
            'authentication_reference_id' => 'ref-99',
        ), 'wc_charge_k_1');

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = $this->body();

        $this->assertSame('https://pay.example.test/api/v2/integration/tokens/charge', $sent['url']);
        $this->assertSame('wc_charge_k_1', $sent['args']['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('items', $body);
        $this->assertSame('100.00', $body['price']);
        $this->assertSame('MvyZUM+LXU27mvNrEyMQuVbHdEXRxjS6TJG1VR//qfg=', $body['signature']);
        $this->assertSame('r83LGH1lp+ulc8TdeaNYJYOzueAVxjYjE/eQzEkEiB8=', $body['signature_v2']);
    }

    /**
     * Without the authentication fields only the order fields are signed.
     */
    public function test_charge_without_authentication_fields_signs_version_2_over_the_order_fields() {
        $this->api()->token_charge(array(
            'card_token'       => 'tok_abc',
            'initiator'        => 'customer',
            'currency'         => 'EGP',
            'price'            => '100.00',
            'product'          => 'Order #7',
            'reference_number' => '7',
        ), 'k');

        $this->assertSame('FDJSs9AcnndGMovzDpiIVS6sXQlW16ZUWk4G+/nFzL8=', $this->body()['signature_v2']);
    }

    /**
     * Complete signs the token, the invoice and the transaction id.
     */
    public function test_authentication_complete_signatures() {
        $this->api()->token_authentication_complete('tok_abc', '321', 'txn-5');

        $this->assertSame('https://pay.example.test/api/v2/integration/tokens/authentication/complete', $GLOBALS['paylink_test']['http'][0]['url']);
        $this->assertSame('TBOynZqs9acA76ikW5JqrXjSVsOnL64jXZUkj6KQAOA=', $this->body()['signature']);
        $this->assertSame('YMBV+AOqY5fB/d3gy1VphqJPI5+UGbO7vuaJbYS8k+k=', $this->body()['signature_v2']);
    }

    /**
     * Revoke signs the token.
     */
    public function test_revoke_signatures() {
        $this->api()->revoke_token('tok_abc');

        $this->assertSame('https://pay.example.test/api/v2/integration/tokens/revoke', $GLOBALS['paylink_test']['http'][0]['url']);
        $this->assertSame('ShNm0ObpadkIfWsuHSw1n+Kh7J2uNV9QW/vsBPGsK9A=', $this->body()['signature']);
        $this->assertSame('ZDem5CxEU9I6y+VnE6P7OuIBH5Ii8uY2lltnrx6flgI=', $this->body()['signature_v2']);
    }

    /**
     * The 202 answer is a success of the request with its HTTP status, so the caller can tell
     * a paused charge from a paid one.
     */
    public function test_a_202_answer_keeps_its_status_and_data() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 202, 'body' => json_encode(array('success' => false, 'status' => 'requires_authentication', 'message' => 'Authentication required.', 'data' => array('invoice_id' => 321, 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt', 'authentication_transaction_id' => 'txn-5'))));

        $result = $this->api()->token_charge(array('card_token' => 'tok_abc'), 'k');

        $this->assertTrue($result['ok']);
        $this->assertSame(202, $result['status']);
        $this->assertSame('txn-5', $result['data']['authentication_transaction_id']);
    }

    /**
     * A 422 under idempotency_key is told apart from a decline by its errors.
     */
    public function test_a_422_under_idempotency_key_exposes_the_error_key() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 422, 'body' => json_encode(array('message' => 'invalid', 'errors' => array('idempotency_key' => array('This Idempotency-Key was used with a different request.')))));

        $result = $this->api()->token_charge(array('card_token' => 'tok_abc'), 'k');

        $this->assertFalse($result['ok']);
        $this->assertArrayHasKey('idempotency_key', $result['errors']);
    }
}
