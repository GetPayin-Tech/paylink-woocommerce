<?php
/**
 * A late or repeated `invoice.authorized` does not put a cancelled or released order back on hold.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Stale authorization notifications.
 */
class LateAuthorizedTest extends GatewayTestCase {

    /**
     * Deliver a signed webhook for invoice 501.
     *
     * @param string $event  Event name.
     * @param string $status invoice_status.
     * @return void
     */
    private function deliver($event, $status) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => $status, 'message' => 'm');
        $body   = array('event' => $event) + $fields;
        $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => $event), self::HASH_TOKEN);

        $gateway = $this->gateway();
        $this->call($gateway, 'process_webhook_payment', array($this->call($gateway, 'verified_callback', array($body, 'webhook'))));
    }

    /**
     * A held order that the merchant cancels, which releases the hold.
     *
     * @return WC_Order
     */
    private function released_order() {
        $order = $this->order_with_invoice(10, '501', 'on-hold');
        $order->update_meta_data(WC_Gateway_Paylink::META_AUTHORIZED, '501');
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => '{"success":true,"data":{}}');
        $order->status = 'cancelled';
        $this->gateway()->handle_status_change(10, 'on-hold', 'cancelled', $order);

        return $order;
    }

    /**
     * A redelivered authorization after the release leaves the cancelled order cancelled.
     */
    public function test_a_late_authorized_does_not_revive_a_released_order() {
        $order = $this->released_order();

        $this->deliver('invoice.authorization_reversed', 'UNPAID');
        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('cancelled', $order->get_status());
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * The release alone is enough to remember the invoice.
     */
    public function test_an_authorized_after_the_release_is_ignored_without_the_reversal_webhook() {
        $order = $this->released_order();

        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('cancelled', $order->get_status());
    }

    /**
     * An authorization that arrives for a cancelled order is not acted on, and the merchant is told.
     */
    public function test_an_authorized_for_a_cancelled_order_is_ignored_with_a_note() {
        $order = $this->order_with_invoice(10, '501', 'cancelled');

        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('cancelled', $order->get_status());
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
        $this->assertTrue($order->has_note('may still be held'));
    }

    /**
     * An authorization on a live pending order still holds it.
     */
    public function test_an_authorized_for_a_pending_order_still_holds_it() {
        $order = $this->order_with_invoice(10, '501', 'pending');

        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('on-hold', $order->get_status());
        $this->assertSame('501', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * The shopper who comes back from a bank page after the order was cancelled reads a neutral
     * notice, not "Payment failed. Please try again".
     */
    public function test_a_late_authorization_on_return_shows_a_neutral_notice() {
        $order  = $this->order_with_invoice(10, '501', 'cancelled');
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'AUTHORIZED', 'message' => 'ok');
        $params = $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN));

        $redirect = $this->run_return($this->gateway(), $params);
        $notices  = implode(' | ', array_column($GLOBALS['paylink_test']['notices'], 1));

        $this->assertSame('cancelled', $order->get_status());
        $this->assertStringContainsString('cancelled before your payment arrived', $notices);
        $this->assertStringNotContainsString('Payment failed', $notices);
        $this->assertSame('https://shop.test/checkout/', $redirect);
    }
}
