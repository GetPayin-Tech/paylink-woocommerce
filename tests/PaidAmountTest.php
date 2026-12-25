<?php
/**
 * A saved card order is completed only when the amount and currency GetPayIn reports match it.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The charge answer and the answer that finishes 3-D Secure name the invoice total and
 * currency. The status check, the browser return and the webhooks name neither.
 */
class PaidAmountTest extends GatewayTestCase {

    /**
     * The gateway with Let shoppers save a card on.
     *
     * @return WC_Gateway_Paylink
     */
    private function card_gateway() {
        $gateway                = $this->gateway();
        $gateway->saved_cards   = true;
        $gateway->send_own_urls = false;

        return $gateway;
    }

    /**
     * An order of user 42 with a saved card chosen, total 100.00 EGP.
     *
     * @return WC_Order
     */
    private function order_with_saved_card() {
        $order              = new WC_Order(7);
        $order->customer_id = 42;
        $GLOBALS['paylink_test']['orders'][] = $order;

        $token = new WC_Payment_Token_CC();
        $token->set_id(3);
        $token->set_token('tok_abc');
        $token->set_gateway_id('paylink');
        $token->set_user_id(42);
        $token->save();
        $_POST['wc-paylink-payment-token'] = '3';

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
     * Pay order 7 with the saved card and have GetPayIn answer 201 with the given fields.
     *
     * @param array $answer Fields of the answer's data besides invoice_id and paid_status.
     * @return WC_Order
     */
    private function charge_answered(array $answer) {
        $order = $this->order_with_saved_card();
        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $this->queue(201, array('success' => true, 'data' => array('invoice_id' => 900, 'paid_status' => 'PAID') + $answer));
        $this->card_gateway()->process_payment(7);

        return $order;
    }

    /**
     * Finish 3-D Secure for order 7 and have GetPayIn answer with the given fields.
     *
     * @param array $answer Fields of the answer's data besides invoice_id and paid_status.
     * @return WC_Order
     */
    private function completion_answered(array $answer) {
        $order = new WC_Order(7);
        $order->customer_id = 42;
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_AUTH, json_encode(array('invoice_id' => '321', 'step_up_url' => '', 'access_token' => '', 'authentication_transaction_id' => 'txn-5', 'card_token' => 'tok_abc', 'state' => 'ST4TE')));
        $GLOBALS['paylink_test']['orders'][] = $order;
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID') + $answer));
        $_GET = array('order' => '7', 'state' => 'ST4TE');

        try {
            $this->card_gateway()->handle_card_return();
        } catch (Paylink_Test_Redirect $redirect) {
            return $order;
        }

        $this->fail('The card return did not redirect.');
    }

    /**
     * A charge paid for the order's amount and currency completes the order. The server sends
     * the total in hundredths: 100.00 is 10000.
     */
    public function test_a_charge_for_the_order_total_completes_the_order() {
        $order = $this->charge_answered(array('amount' => 10000, 'currency' => 'EGP'));

        $this->assertSame('processing', $order->get_status());
    }

    /**
     * A paid charge for another amount puts the order on hold with a note and does not
     * complete it.
     */
    public function test_a_charge_for_another_amount_holds_the_order() {
        foreach (array(9000, 100, '10001', 'abc') as $amount) {
            paylink_test_reset();
            $order = $this->charge_answered(array('amount' => $amount, 'currency' => 'EGP'));

            $this->assertSame('on-hold', $order->get_status(), (string) $amount);
            $this->assertFalse($order->is_paid());
            $this->assertTrue($order->has_note('Check invoice 900'));
        }
    }

    /**
     * A paid charge in another currency holds the order.
     */
    public function test_a_charge_in_another_currency_holds_the_order() {
        $order = $this->charge_answered(array('amount' => 10000, 'currency' => 'USD'));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertFalse($order->is_paid());
    }

    /**
     * An answer without an amount cannot be compared, so the order completes as before.
     */
    public function test_an_answer_without_an_amount_completes_the_order() {
        $order = $this->charge_answered(array());

        $this->assertSame('processing', $order->get_status());
    }

    /**
     * The answer that finishes 3-D Secure is compared the same way.
     */
    public function test_the_completion_answer_is_compared_with_the_order() {
        $good = $this->completion_answered(array('amount' => 10000, 'currency' => 'EGP'));
        $this->assertSame('processing', $good->get_status());

        paylink_test_reset();
        $bad = $this->completion_answered(array('amount' => 5000, 'currency' => 'EGP'));
        $this->assertSame('on-hold', $bad->get_status());
        $this->assertFalse($bad->is_paid());
        $this->assertTrue($bad->has_note('Check invoice 321'));
    }

    /**
     * The background resend is compared the same way.
     */
    public function test_the_background_resend_is_compared_with_the_order() {
        $order   = $this->order_with_saved_card();
        $gateway = $this->card_gateway();
        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('http_request_failed', 'timeout');
        $gateway->process_payment(7);
        $this->queue(201, array('success' => true, 'data' => array('invoice_id' => 900, 'paid_status' => 'PAID', 'amount' => 1, 'currency' => 'EGP')));
        $gateway->run_card_resend(7);

        $this->assertSame('on-hold', $order->get_status());
        $this->assertFalse($order->is_paid());
    }
}
