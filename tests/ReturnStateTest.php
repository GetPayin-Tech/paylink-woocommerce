<?php
/**
 * A random per-order return_state goes out, and a browser return that does not bring it back is
 * refused. The value is not signed, so this is an extra check on the link, never a replacement
 * for the signature. It is made of letters, digits, dash and underscore, 128 characters at most,
 * and comes back as `state`.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The return state on the way out and on the way back.
 */
class ReturnStateTest extends GatewayTestCase {

    /**
     * Return parameters for invoice 501 with an unsigned state.
     *
     * @param string|null $state Unsigned state, or null for none.
     * @return array
     */
    private function return_params($state = null) {
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm');
        $params = $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN));

        if ($state !== null) {
            $params['state'] = $state;
        }

        return $params;
    }

    /**
     * Order 10 with invoice 501 issued with a state.
     *
     * @param string $state State kept for the invoice, or '' for none.
     * @return WC_Order
     */
    private function issued_order($state = 'S3cretState') {
        $order = $this->order_with_invoice(10, '501');
        $this->call($this->gateway(), 'remember_checkout_identity', array($order, '501', array('return_state' => $state)));

        return $order;
    }

    /**
     * The checkout sends a state made of letters and digits, outside the signed fields.
     */
    public function test_the_checkout_sends_a_valid_state_unsigned() {
        $order  = new WC_Order(1057);
        $fields = $this->call($this->gateway(array('send_own_urls' => 'no')), 'build_checkout_fields', array($order));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{1,128}$/', $fields['unsigned']['return_state']);
        $this->assertArrayNotHasKey('return_state', $fields['signed']);
        $this->assertSame($fields['unsigned']['return_state'], $order->get_meta(WC_Gateway_Paylink::META_RETURN_STATE));
    }

    /**
     * The state is saved when it is made, before the init request, so a failed init and a retry
     * keep the same state and the same Idempotency-Key.
     */
    public function test_the_state_is_saved_before_the_init_request_and_survives_a_failed_init() {
        $order = new WC_Order(7);
        $GLOBALS['paylink_test']['orders'][] = $order;
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 503, 'body' => '');
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 503, 'body' => '');
        $gateway = $this->gateway(array('send_own_urls' => 'no'));
        $gateway->send_own_urls = false;

        $result = $gateway->process_payment(7);
        $state  = $order->get_meta(WC_Gateway_Paylink::META_RETURN_STATE);
        $saved  = $order->saved;
        $gateway->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertNotSame('', $state);
        $this->assertGreaterThanOrEqual(1, $saved);
        $this->assertSame($state, $order->get_meta(WC_Gateway_Paylink::META_RETURN_STATE));
        $this->assertSame(
            $GLOBALS['paylink_test']['http'][0]['args']['headers']['Idempotency-Key'],
            $GLOBALS['paylink_test']['http'][1]['args']['headers']['Idempotency-Key']
        );
    }

    /**
     * A second checkout for the same order reuses its state, so a retry keeps its Idempotency-Key.
     */
    public function test_the_state_is_made_once_per_order() {
        $order   = new WC_Order(7);
        $gateway = $this->gateway(array('send_own_urls' => 'no'));

        $first  = $this->call($gateway, 'build_checkout_fields', array($order));
        $second = $this->call($gateway, 'build_checkout_fields', array($order));
        $other  = $this->call($gateway, 'build_checkout_fields', array(new WC_Order(8)));

        $this->assertSame($first['unsigned']['return_state'], $second['unsigned']['return_state']);
        $this->assertSame(
            $this->call($gateway, 'build_idempotency_key', array($order, $first['signed'], $first['unsigned'])),
            $this->call($gateway, 'build_idempotency_key', array($order, $second['signed'], $second['unsigned']))
        );
        $this->assertNotSame($other['unsigned']['return_state'], $first['unsigned']['return_state']);
    }

    /**
     * A return that brings the state back pays the order.
     */
    public function test_a_return_with_its_state_pays_the_order() {
        $order = $this->issued_order();

        $this->run_return($this->gateway(), $this->return_params('S3cretState'));

        $this->assertTrue($order->is_paid());
    }

    /**
     * A return with a different state is refused, though its signature verifies.
     */
    public function test_a_return_with_a_different_state_is_refused() {
        $order = $this->issued_order();

        $this->run_return($this->gateway(), $this->return_params('guess'));

        $this->assertFalse($order->is_paid());
    }

    /**
     * A return that lost its state is refused when the invoice was issued with one.
     */
    public function test_a_return_without_its_state_is_refused() {
        $order = $this->issued_order();

        $this->run_return($this->gateway(), $this->return_params());

        $this->assertFalse($order->is_paid());
    }

    /**
     * A valid state cannot make up for a signature that does not verify.
     */
    public function test_the_state_does_not_replace_the_signature() {
        $order  = $this->issued_order();
        $params = $this->return_params('S3cretState');
        $params['invoice_status'] = 'UNPAID';

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * An earlier invoice of the order, issued before a state was sent, still returns.
     */
    public function test_an_invoice_issued_without_a_state_still_returns() {
        $order = $this->order_with_invoice(10, '501');

        $this->run_return($this->gateway(), $this->return_params());

        $this->assertTrue($order->is_paid());
    }

    /**
     * A webhook is not checked against the state, which only a browser return brings.
     */
    public function test_a_webhook_is_applied_without_a_state() {
        $order = $this->issued_order();

        $this->call($this->gateway(), 'process_webhook_payment', array(array('invoice_id' => '501', 'status' => 'PAID', 'external_reference' => '')));

        $this->assertTrue($order->is_paid());
    }
}
