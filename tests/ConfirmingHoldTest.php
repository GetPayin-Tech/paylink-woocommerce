<?php
/**
 * An order whose payment GetPayIn is still confirming is on hold, so it cannot be paid again.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The hold of an order while GetPayIn decides, and how it ends.
 */
class ConfirmingHoldTest extends GatewayTestCase {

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
     * @return WC_Order
     */
    private function held_candidate() {
        $order              = new WC_Order(7);
        $order->customer_id = 42;
        $GLOBALS['paylink_test']['orders'][] = $order;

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
     * A saved card charge whose answer was lost.
     *
     * @return WC_Gateway_Paylink
     */
    private function lost_first_charge() {
        $token = new WC_Payment_Token_CC();
        $token->set_id(3);
        $token->set_token('tok_abc');
        $token->set_gateway_id('paylink');
        $token->set_user_id(42);
        $token->save();
        $_POST['wc-paylink-payment-token'] = '3';
        $gateway = $this->card_gateway();

        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('http_request_failed', 'Could not resolve host');
        $gateway->process_payment(7);

        return $gateway;
    }

    /**
     * A lost saved card answer holds the order, and a held order does not need payment, so
     * My account offers no Pay button for it.
     */
    public function test_a_lost_card_answer_holds_the_order() {
        $order = $this->held_candidate();
        $this->lost_first_charge();

        $this->assertSame('on-hold', $order->get_status());
        $this->assertFalse($order->needs_payment());
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CONFIRMING));
    }

    /**
     * The background resend still runs for an order held by a lost answer, and a paid answer
     * completes it.
     */
    public function test_the_background_resend_completes_a_held_order() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(2, $this->charges());
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * An on-hold order that is not held for confirmation (an authorization, say) is not charged
     * in the background.
     */
    public function test_the_background_resend_skips_an_order_held_for_another_reason() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $order->delete_meta_data(WC_Gateway_Paylink::META_CONFIRMING);
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(1, $this->charges());
    }

    /**
     * A decline in the background opens the order for payment again.
     */
    public function test_a_background_decline_releases_the_hold() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.', 'reason_code' => '51'));
        $gateway->run_card_resend(7);

        $this->assertSame('pending', $order->get_status());
        $this->assertTrue($order->needs_payment());
    }

    /**
     * A 202 in the background asks the shopper to pay again, so the order is opened for payment.
     */
    public function test_a_background_202_releases_the_hold() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'data' => array('invoice_id' => 321)));
        $gateway->run_card_resend(7);

        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A paid notification moves a held order to processing.
     */
    public function test_a_paid_notification_moves_a_held_order_on() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->call($gateway, 'update_order_status_from_gateway', array($order, 'PAID', 'webhook', '501'));

        $this->assertSame('processing', $order->get_status());
        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CONFIRMING));
    }

    /**
     * A declined notification fails a held order, so it can be paid again.
     */
    public function test_a_declined_notification_moves_a_held_order_on() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->call($gateway, 'update_order_status_from_gateway', array($order, 'failed', 'webhook', '501'));

        $this->assertSame('failed', $order->get_status());
        $this->assertTrue($order->needs_payment());
    }

    /**
     * A pending notification does not drop a held order back to pending.
     */
    public function test_a_pending_notification_keeps_the_order_on_hold() {
        $order   = $this->held_candidate();
        $gateway = $this->lost_first_charge();
        $this->call($gateway, 'update_order_status_from_gateway', array($order, 'pending', 'webhook', '501'));

        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * A saved card answered 201 with a status that is not PAID is held, not left pending.
     */
    public function test_a_saved_card_answer_that_is_not_paid_holds_the_order() {
        $order   = $this->held_candidate();
        $gateway = $this->card_gateway();
        $this->call($gateway, 'update_order_status_from_gateway', array($order, 'pending', 'saved card', '501'));

        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * A paid or cancelled order is never put on hold.
     */
    public function test_a_paid_or_cancelled_order_is_not_held() {
        foreach (array('processing', 'cancelled') as $status) {
            $order = new WC_Order(8, $status);

            $this->assertFalse($this->call($this->gateway(), 'hold_for_confirmation', array($order, 'note')));
            $this->assertSame($status, $order->get_status());
        }
    }
}
