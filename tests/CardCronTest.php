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
}
