<?php
/**
 * An UNPAID return is a decline or a payment GetPayIn is still confirming; the shopper is never
 * invited to pay again while it may yet be paid.
 *
 * GetPayIn may hold a payment it is still confirming and tell the shopper "The bank has not
 * answered yet. We are checking whether your payment went through, so please do not pay again."
 * Its return link is UNPAID with success 0, like a decline, and check-status answers with
 * `paid_status`.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Held payments on the browser return.
 */
class HeldPaymentTest extends GatewayTestCase {

    const HELD = 'The bank has not answered yet. We are checking whether your payment went through, so please do not pay again.';

    /**
     * Signed return parameters for invoice 501.
     *
     * @param string $status  Invoice status.
     * @param string $message Message.
     * @return array
     */
    private function return_params($status, $message) {
        $fields = array('success' => '0', 'invoice_id' => '501', 'invoice_status' => $status, 'message' => $message);

        return $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN));
    }

    /**
     * Queue the answer of the status check.
     *
     * @param string $paid_status Paid status the server answers with.
     * @return void
     */
    private function status_answers($paid_status) {
        $GLOBALS['paylink_test']['http_next'][] = array(
            'code' => 200,
            'body' => json_encode(array('data' => array('invoice_id' => 501, 'paid_status' => $paid_status), 'success' => true, 'message' => 'Invoice status: ' . strtolower($paid_status))),
        );
    }

    /**
     * Messages shown to the shopper.
     *
     * @return string
     */
    private function notices() {
        return implode(' | ', array_column($GLOBALS['paylink_test']['notices'], 1));
    }

    /**
     * A held payment keeps the order pending and tells the shopper not to pay again.
     */
    public function test_a_held_payment_keeps_the_order_pending_and_says_do_not_pay_again() {
        $order = $this->order_with_invoice(10, '501');
        $this->status_answers('UNPAID');

        $redirect = $this->run_return($this->gateway(), $this->return_params('UNPAID', self::HELD));

        $this->assertSame('pending', $order->get_status());
        $this->assertStringContainsString('do not pay again', $this->notices());
        $this->assertStringNotContainsString('try again', $this->notices());
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
    }

    /**
     * A real decline still sends the shopper back to try again.
     */
    public function test_a_decline_still_invites_another_try() {
        $order = $this->order_with_invoice(10, '501');
        $this->status_answers('UNPAID');

        $redirect = $this->run_return($this->gateway(), $this->return_params('UNPAID', 'Payment failed'));

        $this->assertStringContainsString('try again', $this->notices());
        $this->assertSame('https://shop.test/checkout/', $redirect);
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * When the status check shows the payment went through, the order is paid.
     */
    public function test_a_held_payment_that_the_status_check_shows_paid_pays_the_order() {
        $order = $this->order_with_invoice(10, '501');
        $this->status_answers('PAID');

        $this->run_return($this->gateway(), $this->return_params('UNPAID', self::HELD));

        $this->assertTrue($order->is_paid());
    }

    /**
     * Without an answer from the status check the payment is treated as held, not as a decline.
     */
    public function test_an_unreachable_status_check_is_treated_as_held() {
        $order = $this->order_with_invoice(10, '501');
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 503, 'body' => '');

        $redirect = $this->run_return($this->gateway(), $this->return_params('UNPAID', 'Payment failed'));

        $this->assertStringContainsString('do not pay again', $this->notices());
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
        $this->assertFalse($order->is_paid());
    }

    /**
     * A status other than UNPAID or PAID is not read as a decline either.
     */
    public function test_an_unexpected_status_is_treated_as_held() {
        $this->order_with_invoice(10, '501');
        $this->status_answers('VOIDED');

        $this->run_return($this->gateway(), $this->return_params('UNPAID', 'Payment failed'));

        $this->assertStringContainsString('do not pay again', $this->notices());
    }

    /**
     * The status request is signed with both versions under the check-status operation name.
     */
    public function test_the_status_request_is_signed_under_its_operation_name() {
        $this->order_with_invoice(10, '501');
        $this->status_answers('UNPAID');

        $this->run_return($this->gateway(), $this->return_params('UNPAID', self::HELD));

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertSame('https://pay.example.test/api/integration/check-status', $sent['url']);
        $this->assertSame('501', $body['invoice_id']);
        $this->assertSame(Paylink_Signature::v1(array('501'), self::HASH_TOKEN), $body['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('invoice_id' => '501'), self::HASH_TOKEN, 'integration.check-status'), $body['signature_v2']);
    }

    /**
     * A paid order stays paid and no status check is made.
     */
    public function test_an_already_paid_order_is_not_checked_again() {
        $order = $this->order_with_invoice(10, '501', 'processing');

        $this->run_return($this->gateway(), $this->return_params('UNPAID', self::HELD));

        $this->assertTrue($order->is_paid());
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * A paid return needs no status check.
     */
    public function test_a_paid_return_makes_no_status_check() {
        $order = $this->order_with_invoice(10, '501');
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'ok');
        $params = $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN));

        $this->run_return($this->gateway(), $params);

        $this->assertTrue($order->is_paid());
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }
}
