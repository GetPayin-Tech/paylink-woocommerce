<?php
/**
 * The order and its status come only from the fields the callback signature covers.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Altered-field cases for the browser return and the webhook.
 */
class CallbackAuthenticityTest extends GatewayTestCase {

    /**
     * Signed version 1 return parameters for an invoice.
     *
     * @param string $invoice_id Invoice id.
     * @param string $status     Invoice status.
     * @param string $success    Success flag.
     * @param string $message    Message.
     * @return array
     */
    private function signed($invoice_id, $status, $success = '0', $message = 'Payment failed') {
        return array(
            'success'        => $success,
            'invoice_id'     => $invoice_id,
            'invoice_status' => $status,
            'message'        => $message,
            'signature'      => $this->v1(array($success, $invoice_id, $status, $message)),
        );
    }

    /**
     * A genuine paid return pays the order.
     */
    public function test_a_genuine_paid_return_pays_the_order() {
        $order = $this->order_with_invoice(10, '501');

        $redirect = $this->run_return($this->gateway(), $this->signed('501', 'PAID', '1', 'Payment successful'));

        $this->assertTrue($order->is_paid());
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
    }

    /**
     * An unsigned status alias cannot turn an unpaid return into a payment.
     */
    public function test_an_unsigned_status_alias_cannot_turn_an_unpaid_return_into_a_payment() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->signed('501', 'UNPAID') + array('status' => 'paid');

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * An unsigned payment status alias is ignored.
     */
    public function test_an_unsigned_payment_status_alias_is_ignored() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->signed('501', 'UNPAID') + array('payment_status' => 'completed');

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * An unsigned invoice alias cannot point the result at another order.
     */
    public function test_an_unsigned_invoice_alias_cannot_point_the_result_at_another_order() {
        $cheap  = $this->order_with_invoice(10, '501');
        $dear   = $this->order_with_invoice(11, '502');
        $params = $this->signed('501', 'PAID', '1', 'Payment successful') + array('invoiceId' => '502', 'invoice' => '502');

        $this->run_return($this->gateway(), $params);

        $this->assertTrue($cheap->is_paid());
        $this->assertFalse($dear->is_paid());
    }

    /**
     * An unsigned invoice alias does not replace a missing signed invoice.
     */
    public function test_an_unsigned_invoice_alias_does_not_replace_a_missing_signed_invoice() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->signed('', 'PAID', '1', 'Payment successful') + array('invoiceId' => '501');

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * The success flag is not turned into a status.
     */
    public function test_the_success_flag_is_not_turned_into_a_status() {
        $order     = $this->order_with_invoice(10, '501');
        $signature = $this->v1(array('1', '501', '', 'ok'));
        $params    = array(
            'success'    => '1',
            'invoice_id' => '501',
            'message'    => 'ok',
            'signature'  => $signature,
        );

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * A return without a signature changes nothing.
     */
    public function test_a_return_without_a_signature_changes_nothing() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->signed('501', 'PAID', '1', 'Payment successful');
        unset($params['signature']);

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * A return with a changed signed field changes nothing.
     */
    public function test_a_return_with_a_changed_signed_field_changes_nothing() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->signed('501', 'UNPAID');
        $params['invoice_status'] = 'PAID';

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * A return is refused when no hash token is configured.
     */
    public function test_a_return_is_refused_when_no_hash_token_is_configured() {
        $order   = $this->order_with_invoice(10, '501');
        $gateway = $this->gateway();
        $gateway->hash_token = '';

        $this->run_return($gateway, array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'x', 'signature' => 'anything'));

        $this->assertFalse($order->is_paid());
    }

    /**
     * An unverified return does not look up or name an order.
     */
    public function test_an_unverified_return_does_not_look_up_or_name_an_order() {
        $this->order_with_invoice(10, '501');

        $redirect = $this->run_return($this->gateway(), array('invoice_id' => '501', 'invoice_status' => 'PAID'));

        $this->assertSame('https://shop.test/checkout/', $redirect);
    }

    /**
     * A webhook reads the invoice and status from the signed fields only.
     */
    public function test_a_webhook_reads_the_invoice_and_status_from_the_signed_fields_only() {
        $payload = $this->signed('501', 'UNPAID') + array(
            'status'         => 'paid',
            'invoiceId'      => '502',
            'payment_status' => 'completed',
            'invoice'        => '502',
        );

        $normalized = $this->call($this->gateway(), 'verified_callback', array($payload, 'webhook'));

        $this->assertSame('501', $normalized['invoice_id']);
        $this->assertSame('UNPAID', $normalized['status']);
    }

    /**
     * A webhook whose signature does not verify yields nothing.
     */
    public function test_a_webhook_whose_signature_does_not_verify_yields_nothing() {
        $payload = $this->signed('501', 'PAID', '1', 'Payment successful');
        $payload['invoice_id'] = '502';

        $this->assertNull($this->call($this->gateway(), 'verified_callback', array($payload, 'webhook')));
    }
}
