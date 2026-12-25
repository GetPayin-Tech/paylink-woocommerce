<?php
/**
 * An order whose payment GetPayIn has not confirmed stays Pending: nothing puts it on hold.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * WooCommerce resumes only a pending or failed order at checkout and never an on-hold one, so
 * an unconfirmed order that stays Pending gets the same order, key and kept request on a retry.
 */
class UnconfirmedOrderTest extends GatewayTestCase {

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
     * Pay an order with the saved card and lose the answer.
     *
     * @param WC_Gateway_Paylink $gateway Gateway.
     * @param int                $id      Order id.
     * @return array process_payment result.
     */
    private function pay_and_lose_the_answer($gateway, $id) {
        $token = new WC_Payment_Token_CC();
        $token->set_id(3);
        $token->set_token('tok_abc');
        $token->set_gateway_id('paylink');
        $token->set_user_id(42);
        $token->save();
        $_POST['wc-paylink-payment-token'] = '3';

        $this->queue(200, array('data' => array('reference_id' => 'ref-' . $id)));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('http_request_failed', 'Could not resolve host');

        return $gateway->process_payment($id);
    }

    /**
     * The saved card behind a lost answer, with the order, the gateway and the first result.
     *
     * @return array { WC_Order, WC_Gateway_Paylink, array }
     */
    private function lost_answer() {
        $order   = $this->order_of_user();
        $gateway = $this->card_gateway();
        $result  = $this->pay_and_lose_the_answer($gateway, 7);

        return array($order, $gateway, $result);
    }

    /**
     * A lost saved card answer leaves the order Pending with the open attempt, the kept request
     * and a background resend, and tells the shopper the payment is being confirmed.
     */
    public function test_a_lost_card_answer_leaves_the_order_pending() {
        list($order, , $result) = $this->lost_answer();

        $this->assertSame('pending', $order->get_status());
        $this->assertTrue($order->needs_payment());
        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertNotSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_REQUEST));
        $this->assertCount(1, $GLOBALS['paylink_test']['cron']);
        $this->assertSame('failure', $result['result']);
        $this->assertStringContainsString('being confirmed', $result['messages']);
        $this->assertStringContainsString('try again with the same card', $result['messages']);
        $this->assertStringNotContainsString('another payment method', $result['messages']);
    }

    /**
     * A retry at checkout reuses the same order, so the charge goes out again under the same
     * Idempotency-Key and the request is the kept one.
     */
    public function test_a_retry_reuses_the_order_and_the_idempotency_key() {
        list($order, $gateway) = $this->lost_answer();
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));

        $result  = $this->resume_checkout($gateway, $order);
        $charges = $this->charges();

        $this->assertSame('success', $result['result']);
        $this->assertCount(2, $charges);
        $this->assertSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[1]['args']['headers']['Idempotency-Key']);
        $this->assertSame($charges[0]['args']['body'], $charges[1]['args']['body']);
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * Another way to pay on that same order marks the open attempt, so the background resend
     * does not charge the card on top of it.
     */
    public function test_another_method_on_the_same_order_supersedes_the_attempt() {
        list($order, $gateway) = $this->lost_answer();
        $_POST['wc-paylink-payment-token'] = 'new';
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => '2099-01-01 00:00:00')));

        $this->resume_checkout($gateway, $order);
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertSame('1', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_SUPERSEDED));
        $this->assertCount(1, $this->charges());
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A new order for the same customer, such as one made after a cart change, supersedes the
     * open attempt on the earlier order whatever way it is paid, so the background resend on
     * the earlier order sends nothing and leaves a note.
     */
    public function test_a_newer_order_of_the_customer_stops_the_background_resend() {
        list($old, $gateway) = $this->lost_answer();
        $new                 = $this->order_of_user(8);

        $_POST['wc-paylink-payment-token'] = 'new';
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/2', 'invoice_id' => 56, 'expires_at' => '2099-01-01 00:00:00')));
        $gateway->process_payment(8);

        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-8')));
        $this->queue(201, array('data' => array('invoice_id' => 901, 'paid_status' => 'PAID')));
        $gateway->process_payment(8);

        $before = count($this->charges());
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertSame('1', (string) $old->get_meta(WC_Gateway_Paylink::META_CARD_SUPERSEDED));
        $this->assertCount($before, $this->charges());
        $this->assertSame('pending', $old->get_status());
        $this->assertTrue($old->has_note('Look at this order in GetPayIn'));
        $this->assertTrue($old->has_note('opened another way to pay'));
        $this->assertSame('', (string) $new->get_meta(WC_Gateway_Paylink::META_CARD_SUPERSEDED));
    }

    /**
     * Another customer's open attempt is left alone when a customer starts paying a new order.
     */
    public function test_another_customers_open_attempt_is_untouched() {
        list($old, $gateway) = $this->lost_answer();
        $other               = new WC_Order(9);
        $other->customer_id  = 43;
        $GLOBALS['paylink_test']['orders'][] = $other;
        $other->update_meta_data(WC_Gateway_Paylink::META_CARD_OPEN, '1');

        $this->order_of_user(8);
        $_POST['wc-paylink-payment-token'] = 'new';
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/2', 'invoice_id' => 56, 'expires_at' => '2099-01-01 00:00:00')));
        $gateway->process_payment(8);

        $this->assertSame('1', (string) $old->get_meta(WC_Gateway_Paylink::META_CARD_SUPERSEDED));
        $this->assertSame('', (string) $other->get_meta(WC_Gateway_Paylink::META_CARD_SUPERSEDED));
        $this->assertFalse($other->has_note('Look at this order in GetPayIn'));
    }

    /**
     * The background resend completes a Pending order when GetPayIn answers paid.
     */
    public function test_the_background_resend_completes_the_pending_order() {
        list($order, $gateway) = $this->lost_answer();
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(2, $this->charges());
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * The background resend never charges an order that is cancelled, refunded or paid, and a
     * note asks the merchant to look at GetPayIn when the order is not paid.
     */
    public function test_the_background_resend_skips_orders_that_do_not_need_payment() {
        foreach (array('cancelled', 'refunded', 'processing', 'completed') as $status) {
            paylink_test_reset();
            list($order, $gateway) = $this->lost_answer();
            $order->status = $status;
            $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
            $gateway->run_card_resend(7);

            $this->assertCount(1, $this->charges(), $status . ' order is not charged in the background');
            $this->assertSame($status, $order->get_status());
        }
    }

    /**
     * The background resend never charges an order after another method was picked on it.
     */
    public function test_the_background_resend_skips_an_order_with_another_method_picked() {
        list($order, $gateway) = $this->lost_answer();
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_SUPERSEDED, '1');
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(1, $this->charges());
        $this->assertTrue($order->has_note('opened another way to pay'));
    }

    /**
     * When the background resend gives up, the order stays Pending with a note for the
     * merchant and no further resend is scheduled.
     */
    public function test_a_resend_that_gives_up_leaves_the_order_pending_with_a_note() {
        list($order, $gateway) = $this->lost_answer();

        for ($try = 1; $try <= WC_Gateway_Paylink::CARD_RESEND_MAX; $try++) {
            $scheduled = count($GLOBALS['paylink_test']['cron']);
            $this->queue(422, array('success' => false, 'message' => 'This charge was already submitted with the same idempotency key.', 'reason_code' => null));
            $gateway->run_card_resend(7);
        }

        $this->assertSame('pending', $order->get_status());
        $this->assertTrue($order->needs_payment());
        $this->assertTrue($order->has_note('Look at the order in GetPayIn'));
        $this->assertCount($scheduled, $GLOBALS['paylink_test']['cron']);
    }

    /**
     * A new order, as WooCommerce makes when the old one cannot be resumed, gets a new key.
     */
    public function test_the_same_card_on_a_new_order_uses_a_new_key() {
        list(, $gateway) = $this->lost_answer();
        $this->order_of_user(8);
        $this->queue(200, array('data' => array('reference_id' => 'ref-8')));
        $this->queue(201, array('data' => array('invoice_id' => 901, 'paid_status' => 'PAID')));

        $gateway->process_payment(8);
        $charges = $this->charges();

        $this->assertNotSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[1]['args']['headers']['Idempotency-Key']);
    }

    /**
     * An on-hold order is never reused, so no unconfirmed path may leave an order on hold: the
     * shopper would get a new order and the old one would stay open. Every path that used to
     * hold now leaves the order as WooCommerce can resume it.
     */
    public function test_no_unconfirmed_path_puts_an_order_on_hold() {
        list($lost) = $this->lost_answer();
        $this->assertTrue($lost->has_status(array('pending', 'failed')));

        $gateway = $this->card_gateway();
        $pending = $this->order_of_user(9);
        $this->call($gateway, 'update_order_status_from_gateway', array($pending, 'pending', 'saved card', '501'));
        $this->assertSame('pending', $pending->get_status());

        $hosted = $this->order_with_invoice(10, '501');
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 501, 'paid_status' => 'UNPAID')));
        $fields = array('success' => '0', 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'Payment failed');
        $redirect = $this->run_return($gateway, $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN)));
        $this->assertSame('pending', $hosted->get_status());
        $this->assertSame($hosted->get_checkout_payment_url(true), $redirect);
        $this->assertTrue($hosted->needs_payment());
    }

    /**
     * A decline notification that arrives before the browser return leaves the order Pending,
     * and the unconfirmed return then sends the shopper back to the pay page.
     */
    public function test_a_decline_before_the_return_leaves_the_order_pending() {
        $order   = $this->order_with_invoice(10, '501');
        $gateway = $this->gateway();
        $fields  = array('success' => 0, 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'Payment failed');
        $body    = array('event' => 'invoice.not_paid') + $fields + array('signature_v2' => Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.not_paid'), self::HASH_TOKEN));
        $parsed  = $this->call($gateway, 'verified_callback', array($body, 'webhook'));
        $this->call($gateway, 'process_webhook_payment', array($parsed));

        $this->assertSame('pending', $order->get_status());

        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 501, 'paid_status' => 'UNPAID')));
        $return   = array('success' => '0', 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'Payment failed');
        $redirect = $this->run_return($gateway, $return + array('signature_v2' => Paylink_Signature::v2('redirect', $return, self::HASH_TOKEN)));

        $this->assertSame('pending', $order->get_status());
        $this->assertTrue($order->needs_payment());
        $this->assertSame($order->get_checkout_payment_url(true), $redirect);
    }
}
