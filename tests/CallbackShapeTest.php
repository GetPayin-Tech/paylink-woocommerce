<?php
/**
 * A version 1 callback is accepted only with the fixed shape the server sends.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Field shape rules of the version 1 fallback.
 */
class CallbackShapeTest extends GatewayTestCase {

    /**
     * Run a webhook through the verify and process steps.
     *
     * @param array $body Webhook body.
     * @return array|null The verified view, or null when refused.
     */
    private function deliver(array $body) {
        $gateway    = $this->gateway();
        $normalized = $this->call($gateway, 'verified_callback', array($body, 'webhook'));

        if ($normalized !== null) {
            $this->call($gateway, 'process_webhook_payment', array($normalized));
        }

        return $normalized;
    }

    /**
     * A version 1 callback whose core fields do not have the fixed shape is refused.
     */
    public function test_a_version_one_callback_without_success_is_refused() {
        $first  = $this->order_with_invoice(1057, '4512');
        $second = $this->order_with_invoice(2000, '7001');

        $normalized = $this->deliver(array(
            'event'          => 'invoice.paid',
            'invoice_id'     => '4512',
            'invoice_status' => 'PAID',
            'message'        => 'Payment successful',
            'signature'      => $this->v1(array('4512', 'PAID', 'Payment successful')),
        ));

        $this->assertNull($normalized);
        $this->assertFalse($first->is_paid());
        $this->assertFalse($second->is_paid());
    }

    /**
     * Success must be there and be 0 or 1; the invoice id must be digits; the status must be known.
     *
     * @dataProvider bad_shapes
     *
     * @param array $override Fields to replace.
     */
    public function test_a_version_one_callback_with_a_wrong_shape_is_refused(array $override) {
        $fields = array_merge(array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm'), $override);
        $fields = array_filter($fields, static function ($value) {
            return $value !== null;
        });

        $params = $fields + array('signature' => $this->v1(array_values($fields)));

        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $params, self::HASH_TOKEN));
    }

    /**
     * Shapes the server never sends.
     *
     * @return array
     */
    public function bad_shapes() {
        return array(
            'success missing'        => array(array('success' => null)),
            'success is 2'           => array(array('success' => '2')),
            'success is 11'          => array(array('success' => '11')),
            'success is empty'       => array(array('success' => '')),
            'invoice id with a dot'  => array(array('invoice_id' => '5.1')),
            'invoice id empty'       => array(array('invoice_id' => '')),
            'invoice id with a sign' => array(array('invoice_id' => '-501')),
            'status unknown'         => array(array('invoice_status' => 'PAI')),
            'status in lower case'   => array(array('invoice_status' => 'paid')),
        );
    }

    /**
     * The extras of a version 1 only webhook are not trusted, only its four core fields.
     */
    public function test_a_version_one_only_webhook_is_not_trusted_for_extras() {
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm', 'external_reference' => '2000', 'card_token' => 'tok_1');
        $body   = $fields + array('event' => 'invoice.paid', 'signature' => $this->v1(array_values($fields)));

        $normalized = $this->call($this->gateway(), 'verified_callback', array($body, 'webhook'));

        $this->assertNotNull($normalized);
        $this->assertSame('', $normalized['external_reference']);
        $this->assertArrayNotHasKey('card_token', $normalized['raw']);
        $this->assertSame('', $normalized['event']);
    }
}
