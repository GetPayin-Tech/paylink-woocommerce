<?php
/**
 * The first answer "could not be confirmed" is unknown, not a refusal.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Unconfirmed refund on the first call.
 */
class UnconfirmedRefundTest extends GatewayTestCase {

    /**
     * A paid order with invoice 501.
     *
     * @return WC_Order
     */
    private function paid_order() {
        $order      = $this->order_with_invoice(10, '501', 'processing');
        $order->txn = '501';

        return $order;
    }

    /**
     * Deliver a verified `invoice.refunded` webhook.
     *
     * @param string $amount       Refund amount.
     * @param string $triggered_at Trigger time.
     * @return void
     */
    private function refunded($amount, $triggered_at) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PARTIALLY_REFUNDED', 'message' => 'Refunded');
        $body   = array('event' => 'invoice.refunded', 'event_triggered_at' => $triggered_at, 'refund_amount' => $amount) + $fields;

        $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.refunded'), self::HASH_TOKEN);

        $gateway = $this->gateway();
        $this->call($gateway, 'process_webhook_payment', array($this->call($gateway, 'verified_callback', array($body, 'webhook'))));
    }

    /**
     * The 422 keeps the key and the marker, so the later webhook is matched to this refund and a
     * retry answered "Refund already processed." does not leave a second WooCommerce refund.
     */
    public function test_first_time_unconfirmed_422_then_reconciled_webhook_then_retry() {
        $order = $this->paid_order();
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 422, 'body' => json_encode(array('success' => false, 'message' => 'This refund was already sent to the bank but could not be confirmed, so the customer may already have it. Check the pay request before refunding again.')));

        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 50, ''));
        $this->assertCount(1, $order->meta_values(WC_Gateway_Paylink::META_OWN_REFUNDS));
        $this->assertCount(1, $order->meta_values(WC_Gateway_Paylink::META_PENDING_REFUNDS));

        $this->refunded('50.00', '2026-01-01T12:00:00+00:00');

        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'message' => 'Refund already processed.', 'data' => array('invoice_id' => 501))));

        $this->assertNotTrue($this->gateway()->process_refund(10, 50, ''));
    }
}
