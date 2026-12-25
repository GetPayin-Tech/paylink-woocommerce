<?php
/**
 * The background resend of a saved card charge whose answer was lost.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Regression tests for what the background resend may and may not do.
 */
class CardCronTest extends GatewayTestCase {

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
     * An order of user 42, registered so the gateway can find it.
     *
     * @param int $id Order id.
     * @return WC_Order
     */
    private function order_of_user($id = 7) {
        $order              = new WC_Order($id);
        $order->customer_id = 42;
        $GLOBALS['paylink_test']['orders'][] = $order;

        return $order;
    }

    /**
     * A saved card of user 42.
     *
     * @return WC_Payment_Token_CC
     */
    private function saved_token() {
        $token = new WC_Payment_Token_CC();
        $token->set_id(3);
        $token->set_token('tok_abc');
        $token->set_gateway_id('paylink');
        $token->set_user_id(42);
        $token->save();

        return $token;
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
     * The recorded requests to tokens/charge.
     *
     * @return array[]
     */
    private function charges() {
        return array_values(array_filter($GLOBALS['paylink_test']['http'], static function ($call) {
            return strpos($call['url'], 'tokens/charge') !== false;
        }));
    }

    /**
     * A saved card charge whose answer was lost, leaving an open attempt.
     *
     * @return WC_Gateway_Paylink
     */
    private function lost_first_charge() {
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $gateway = $this->card_gateway();

        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('http_request_failed', 'Could not resolve host');
        $gateway->process_payment(7);

        return $gateway;
    }

    /**
     * The shopper cancels the order after the lost answer: the background resend must not
     * charge it, and the merchant is asked to check GetPayIn.
     */
    public function test_cron_does_not_charge_a_cancelled_order() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $order->update_status('cancelled');
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(1, $this->charges(), 'a cancelled order is not charged in the background');
        $this->assertSame('cancelled', $order->get_status());
        $this->assertTrue($order->has_note('Look at the order in GetPayIn'));
    }

    /**
     * Answers that turn a repeat away before GetPayIn looks at the key.
     *
     * @return array
     */
    public function refused_before_the_key() {
        return array(
            'validation 422' => array(422, array('success' => false, 'message' => 'Token not found.', 'errors' => array('card_token' => array('Token not found.')))),
            'unauthorized'   => array(401, array('message' => 'Unauthenticated.')),
            'forbidden'      => array(403, array('message' => 'Forbidden.')),
            'not found'      => array(404, array('message' => 'Not found.')),
        );
    }

    /**
     * A background resend refused before the key was looked at says nothing about the first
     * charge, so the attempt stays open.
     *
     * @dataProvider refused_before_the_key
     * @param int   $status HTTP status of the answer.
     * @param array $body   Body of the answer.
     */
    public function test_cron_keeps_the_attempt_open_when_refused_before_the_key($status, array $body) {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $this->queue($status, $body);
        $gateway->run_card_resend(7);

        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
    }

    /**
     * The shopper's repeat is judged the same way.
     *
     * @dataProvider refused_before_the_key
     * @param int   $status HTTP status of the answer.
     * @param array $body   Body of the answer.
     */
    public function test_a_shopper_repeat_keeps_the_attempt_open_when_refused_before_the_key($status, array $body) {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $this->queue($status, $body);
        $result = $this->resume_checkout($gateway, $order);

        $this->assertSame('failure', $result['result']);
        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
    }

    /**
     * A 422 without `errors` is a bank decline and closes the attempt, in the background and
     * for the shopper.
     */
    public function test_a_bank_decline_on_a_repeat_closes_the_attempt() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.', 'reason_code' => '51'));
        $gateway->run_card_resend(7);

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
    }

    /**
     * The background resend is answered 202 (the bank wants the shopper): the attempt is closed
     * with a note, and the shopper's next try is a new charge under a new key that is not
     * blocked.
     */
    public function test_cron_202_closes_the_attempt_so_the_card_is_not_blocked() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'data' => array('invoice_id' => 321, 'card_token' => 'tok_abc', 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));
        $gateway->run_card_resend(7);

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
        $this->assertTrue($order->has_note('security check'));

        $this->queue(200, array('data' => array('reference_id' => 'ref-2')));
        $this->queue(201, array('data' => array('invoice_id' => 902, 'paid_status' => 'PAID')));
        $result  = $this->resume_checkout($gateway, $order);
        $charges = $this->charges();

        $this->assertSame('success', $result['result']);
        $this->assertCount(3, $charges);
        $this->assertNotSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[2]['args']['headers']['Idempotency-Key']);
    }

    /**
     * The shopper opens a hosted checkout after the lost answer: the background resend must not
     * charge the saved card as well, and leaves a note.
     */
    public function test_cron_does_not_charge_after_a_hosted_checkout_was_opened() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $_POST['wc-paylink-payment-token'] = 'new';
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => '2099-01-01 00:00:00')));
        $this->resume_checkout($gateway, $order);
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(1, $this->charges());
        $this->assertTrue($order->has_note('opened another way to pay'));
    }

    /**
     * Reusing a hosted checkout that already existed counts as opening another way to pay.
     */
    public function test_cron_does_not_charge_after_a_hosted_checkout_was_reused() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $order->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, '55');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_URL, 'https://pay.example.test/c/1');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_EXPIRES, '2099-01-01 00:00:00');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL, $this->call($gateway, 'order_total_signature', array($order)));
        $_POST['wc-paylink-payment-token'] = 'new';
        $result = $this->resume_checkout($gateway, $order);
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertSame('success', $result['result']);
        $this->assertCount(1, $this->charges());
    }

    /**
     * A repeat answered "already submitted" tells the shopper the earlier payment is still being
     * confirmed, does not send them to another payment method while the attempt is open, and
     * leaves the attempt open.
     */
    public function test_already_submitted_tells_the_shopper_it_is_still_being_confirmed() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $this->queue(422, array('success' => false, 'message' => 'This charge was already submitted with the same idempotency key.', 'reason_code' => null));
        $result = $this->resume_checkout($gateway, $order);

        $this->assertSame('failure', $result['result']);
        $this->assertStringContainsString('not been confirmed yet', $result['messages']);
        $this->assertStringNotContainsString('another payment method', $result['messages']);
        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
    }
}
