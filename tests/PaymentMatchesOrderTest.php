<?php
/**
 * A payment completes or authorizes an order only for the order's current invoice and the total
 * the checkout was sent for.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Invoice and total checks before an order is completed.
 */
class PaymentMatchesOrderTest extends GatewayTestCase {

    const MESSAGE = 'Payment received for invoice 501 does not match the order\'s current total or invoice. Check it in your GetPayIn dashboard.';

    const HELD_MESSAGE = 'Funds for invoice 501 are held, not taken, and do not match the order\'s current total or invoice. Capture or release them in your GetPayIn dashboard.';

    /**
     * A pending order with invoice 501 whose checkout was sent for 100.00 EGP.
     *
     * @return WC_Order
     */
    private function order() {
        $order = $this->order_with_invoice(10, '501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL, '100.00 EGP');

        return $order;
    }

    /**
     * Report the payment of an invoice for an order.
     *
     * @param WC_Order $order      Order.
     * @param string   $status     GetPayIn status.
     * @param string   $invoice_id Invoice id.
     * @return string
     */
    private function report($order, $status, $invoice_id) {
        return $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, $status, 'webhook', $invoice_id));
    }

    /**
     * The current invoice with the same total completes the order.
     */
    public function test_the_current_invoice_with_the_same_total_completes_the_order() {
        $order = $this->order();

        $this->assertSame('success', $this->report($order, 'PAID', '501'));
        $this->assertSame('processing', $order->get_status());
        $this->assertSame('501', $order->get_transaction_id());
    }

    /**
     * A payment on an earlier invoice puts the order on hold with a note and does not complete it.
     */
    public function test_a_payment_on_an_earlier_invoice_holds_the_order() {
        $order = $this->order();
        $order->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, '502');
        $order->add_meta_data(WC_Gateway_Paylink::META_INVOICE_IDS, '501');

        $this->report($order, 'PAID', '501');

        $this->assertSame('on-hold', $order->get_status());
        $this->assertSame('', $order->get_transaction_id());
        $this->assertTrue($order->has_note(self::MESSAGE));
    }

    /**
     * A payment after the order total changed puts the order on hold with a note.
     */
    public function test_a_payment_after_the_total_changed_holds_the_order() {
        $order        = $this->order();
        $order->total = '120.00';

        $this->report($order, 'PAID', '501');

        $this->assertSame('on-hold', $order->get_status());
        $this->assertTrue($order->has_note(self::MESSAGE));
    }

    /**
     * A changed currency counts as a changed total.
     */
    public function test_a_payment_after_the_currency_changed_holds_the_order() {
        $order           = $this->order();
        $order->currency = 'USD';

        $this->report($order, 'PAID', '501');

        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * An authorization on an earlier invoice or for a changed total is not recorded.
     */
    public function test_an_authorization_that_does_not_match_is_not_recorded() {
        $earlier = $this->order();
        $earlier->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, '502');
        $this->report($earlier, 'AUTHORIZED', '501');

        $changed        = $this->order();
        $changed->total = '120.00';
        $this->report($changed, 'AUTHORIZED', '501');

        foreach (array($earlier, $changed) as $order) {
            $this->assertSame('on-hold', $order->get_status());
            $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
            $this->assertTrue($order->has_note(self::HELD_MESSAGE));
            $this->assertFalse($order->has_note(self::MESSAGE));
        }
    }

    /**
     * An authorization for the current invoice and total is recorded as before.
     */
    public function test_a_matching_authorization_is_recorded() {
        $order = $this->order();

        $this->assertSame('authorized', $this->report($order, 'AUTHORIZED', '501'));
        $this->assertSame('on-hold', $order->get_status());
        $this->assertSame('501', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * A second report on a held order adds a note again but never completes it.
     */
    public function test_a_held_order_is_not_completed_by_a_repeat() {
        $order        = $this->order();
        $order->total = '120.00';

        $this->report($order, 'PAID', '501');
        $this->report($order, 'PAID', '501');

        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * After a failed payment, a later payment on that invoice for an order whose total grew is held.
     */
    public function test_a_payment_after_a_failure_and_a_larger_total_is_held() {
        $order = $this->order();

        $this->report($order, 'FAILED', '501');
        $this->assertSame('failed', $order->get_status());
        $this->assertNotSame('', $order->get_meta(WC_Gateway_Paylink::META_CHECKOUT_TOTAL));

        $order->total = '150.00';
        $this->assertSame('held', $this->report($order, 'PAID', '501'));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertTrue($order->has_note(self::MESSAGE));
    }

    /**
     * A pending, initiated or in-progress webhook moves an order to Pending only from Pending or Failed.
     */
    public function test_a_pending_webhook_moves_only_a_pending_or_failed_order() {
        foreach (array('pending', 'initiated', 'in_progress') as $notice) {
            foreach (array('pending', 'failed') as $status) {
                $order = new WC_Order(10, $status);
                $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, $notice, 'webhook', '501'));
                $this->assertSame('pending', $order->get_status(), $notice . ' ' . $status);
            }

            foreach (array('on-hold', 'cancelled', 'refunded') as $status) {
                $order = new WC_Order(10, $status);
                $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, $notice, 'webhook', '501'));
                $this->assertSame($status, $order->get_status(), $notice . ' ' . $status);
            }
        }

        $order = new WC_Order(10, 'on-hold');
        $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, 'pending', 'redirect', '501'));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A shopper return for a payment that is held shows the received notice and goes to the order page.
     */
    public function test_a_held_return_shows_the_received_notice() {
        $order        = $this->order();
        $order->total = '120.00';
        $fields       = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm');

        $redirect = $this->run_return($this->gateway(), $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN)));

        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
        $this->assertSame('on-hold', $order->get_status());
        $this->assertStringContainsString('Your payment was received. The store will confirm your order.', json_encode($GLOBALS['paylink_test']['notices']));
    }
}
