<?php
/**
 * An UNPAID return is a decline or a payment GetPayIn is still confirming. The two look the same
 * on the link and the wording that tells them apart is translated, so the message is never read:
 * the invoice is asked, PAID completes the order, anything else puts the order on hold and sends
 * the shopper to the thank-you page, so the order cannot be paid again while GetPayIn decides.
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
     * Whatever the language of the message, an unconfirmed return puts the order on hold and
     * goes to the thank-you page with the neutral message.
     */
    public function test_an_unconfirmed_return_holds_the_order_whatever_the_message() {
        foreach (array(
            self::HELD,
            'Payment failed',
            'لم يرد البنك بعد. نتحقق مما إذا كانت عملية الدفع قد تمت، لذا يرجى عدم الدفع مرة أخرى.',
            "La banque n'a pas encore répondu. Nous vérifions si votre paiement a abouti, merci de ne pas payer à nouveau.",
        ) as $message) {
            paylink_test_reset();
            $order = $this->order_with_invoice(10, '501');
            $this->status_answers('UNPAID');

            $redirect = $this->run_return($this->gateway(), $this->return_params('UNPAID', $message));

            $this->assertSame($order->get_checkout_order_received_url(), $redirect);
            $this->assertSame('on-hold', $order->get_status());
            $this->assertFalse($order->needs_payment());
            $this->assertSame('We could not confirm this payment yet. If you were charged, your order updates automatically.', $this->notices());
        }
    }

    /**
     * The pay page reuses the invoice of the unpaid order, so no second invoice is created.
     */
    public function test_the_pay_page_reuses_the_same_invoice() {
        $order = $this->order_with_invoice(10, '501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_URL, 'https://pay.example.test/c/501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL, '100.00 EGP');
        $this->status_answers('UNPAID');
        $this->run_return($this->gateway(), $this->return_params('UNPAID', self::HELD));
        $sent = count($GLOBALS['paylink_test']['http']);

        $result = $this->gateway()->process_payment(10);

        $this->assertSame('https://pay.example.test/c/501', $result['redirect']);
        $this->assertCount($sent, $GLOBALS['paylink_test']['http']);
        $this->assertSame('501', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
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
     * Without an answer from the status check the payment is not confirmed and not a decline.
     */
    public function test_an_unreachable_status_check_is_not_confirmed() {
        $order = $this->order_with_invoice(10, '501');
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 503, 'body' => '');

        $redirect = $this->run_return($this->gateway(), $this->return_params('UNPAID', 'Payment failed'));

        $this->assertStringContainsString('could not confirm', $this->notices());
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
        $this->assertFalse($order->is_paid());
        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * A status other than PAID is not confirmation.
     */
    public function test_an_unexpected_status_is_not_confirmed() {
        $order = $this->order_with_invoice(10, '501');
        $this->status_answers('VOIDED');

        $this->run_return($this->gateway(), $this->return_params('UNPAID', 'Payment failed'));

        $this->assertStringContainsString('could not confirm', $this->notices());
        $this->assertFalse($order->is_paid());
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
