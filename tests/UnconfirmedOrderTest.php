<?php
/**
 * An order whose payment GetPayIn has not confirmed stays Pending: nothing puts it on hold.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * WooCommerce resumes only a pending or failed order at checkout and never an on-hold one, so
 * an unconfirmed order stays Pending and a browser return sends the shopper back to its pay page.
 */
class UnconfirmedOrderTest extends GatewayTestCase {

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
     * An on-hold order is never reused, so no unconfirmed path may leave an order on hold: the
     * shopper would get a new order and the old one would stay open. An unconfirmed browser
     * return leaves the order as WooCommerce can resume it and sends the shopper to its pay page.
     */
    public function test_no_unconfirmed_path_puts_an_order_on_hold() {
        $gateway = $this->gateway();
        $hosted  = $this->order_with_invoice(10, '501');
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 501, 'paid_status' => 'UNPAID')));
        $fields   = array('success' => '0', 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'Payment failed');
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
