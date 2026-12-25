<?php
/**
 * The order number goes out as external_reference, and a verified message or return that names
 * a different order is refused.
 *
 * The reference is not part of the init signature. GetPayIn returns it inside both signatures
 * on a return link and a webhook, and does not require it to be unique.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The external_reference on the way out and on the way back.
 */
class ExternalReferenceTest extends GatewayTestCase {

    /**
     * Return parameters for invoice 501 with a signed reference.
     *
     * @param string|null $reference Signed reference, or null for none.
     * @return array
     */
    private function return_params($reference = null) {
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm');

        if ($reference !== null) {
            $fields['external_reference'] = $reference;
        }

        return $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN));
    }

    /**
     * Order 10 with invoice 501 and the reference its checkout was opened with.
     *
     * @return WC_Order
     */
    private function issued_order() {
        $order = $this->order_with_invoice(10, '501');
        $this->call($this->gateway(), 'remember_checkout_identity', array($order, '501', array('external_reference' => '10')));

        return $order;
    }

    /**
     * The checkout sends the order number as an unsigned field.
     */
    public function test_the_checkout_sends_the_order_number_unsigned() {
        $fields = $this->call($this->gateway(array('send_own_urls' => 'no')), 'build_checkout_fields', array(new WC_Order(1057)));

        $this->assertSame('1057', $fields['unsigned']['external_reference']);
        $this->assertArrayNotHasKey('external_reference', $fields['signed']);
    }

    /**
     * An order number past 255 characters is cut to the server's limit.
     */
    public function test_the_reference_is_at_most_255_characters() {
        $order = new class(1) extends WC_Order {
            /**
             * A 300 character order number.
             *
             * @return string
             */
            public function get_order_number() {
                return str_repeat('9', 300);
            }
        };

        $this->assertSame(255, strlen($this->call($this->gateway(), 'order_reference', array($order))));
    }

    /**
     * A return that names this order pays it.
     */
    public function test_a_return_naming_this_order_pays_it() {
        $order = $this->issued_order();

        $this->run_return($this->gateway(), $this->return_params('10'));

        $this->assertTrue($order->is_paid());
    }

    /**
     * A verified return whose reference names another order does not touch this one.
     */
    public function test_a_verified_return_for_another_order_is_refused() {
        $order = $this->issued_order();

        $this->run_return($this->gateway(), $this->return_params('11'));

        $this->assertFalse($order->is_paid());
    }

    /**
     * An invoice issued before the plugin sent a reference carries none and still returns.
     */
    public function test_an_invoice_issued_without_a_reference_still_returns() {
        $order = $this->order_with_invoice(10, '501');

        $this->run_return($this->gateway(), $this->return_params());

        $this->assertTrue($order->is_paid());
    }

    /**
     * A webhook naming this order is applied.
     */
    public function test_a_webhook_for_this_order_is_applied() {
        $order = $this->issued_order();

        $this->call($this->gateway(), 'process_webhook_payment', array(array('invoice_id' => '501', 'status' => 'PAID', 'external_reference' => '10')));

        $this->assertTrue($order->is_paid());
    }

    /**
     * A verified webhook whose reference names another order leaves this one unchanged.
     */
    public function test_a_verified_webhook_for_another_order_is_refused() {
        $order = $this->issued_order();

        $this->call($this->gateway(), 'process_webhook_payment', array(array('invoice_id' => '501', 'status' => 'PAID', 'external_reference' => '11')));

        $this->assertFalse($order->is_paid());
    }

    /**
     * A subscription order accepts the reference its own checkout was opened with.
     */
    public function test_a_subscription_order_accepts_its_subscription_reference() {
        $order = $this->order_with_invoice(10, '501');
        $order->add_meta_data(WC_Gateway_Paylink::META_EXTERNAL_REF, 'wc_sub_55', false);

        $this->assertTrue($this->call($this->gateway(), 'reference_matches', array($order, 'wc_sub_55')));
        $this->assertFalse($this->call($this->gateway(), 'reference_matches', array($order, 'wc_sub_56')));
    }
}
