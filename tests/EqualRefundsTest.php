<?php
/**
 * Two refunds of the same amount sent before the first webhook arrives.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Own-refund markers for equal amounts.
 */
class EqualRefundsTest extends GatewayTestCase {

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
     * Queue the answer of the next refund call.
     *
     * @param int $code HTTP status code.
     * @return void
     */
    private function answers($code) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => $code === 200 ? '{"success":true,"data":{"invoice_id":501}}' : '{"success":false,"message":"Refused."}');
    }

    /**
     * Deliver a verified `invoice.refunded` webhook.
     *
     * @param string $amount       Refund amount.
     * @param string $triggered_at Trigger time.
     * @return void
     */
    public function deliver($amount, $triggered_at) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PARTIALLY_REFUNDED', 'message' => 'Refunded');
        $body   = array('event' => 'invoice.refunded', 'event_triggered_at' => $triggered_at, 'refund_amount' => $amount) + $fields;

        $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.refunded'), self::HASH_TOKEN);

        $gateway = $this->gateway();
        $this->call($gateway, 'process_webhook_payment', array($this->call($gateway, 'verified_callback', array($body, 'webhook'))));
    }

    /**
     * Two successful refunds of 10 sent before the first webhook: neither webhook is a dashboard refund.
     */
    public function test_two_equal_successful_refunds_before_webhooks() {
        $order = $this->paid_order();
        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 10, ''));
        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 10, ''));

        $this->assertCount(2, $order->meta_values(WC_Gateway_Paylink::META_OWN_REFUNDS));

        $this->deliver('10.00', '2026-01-01T10:00:00+00:00');
        $this->deliver('10.00', '2026-01-01T10:00:05+00:00');

        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds']);
    }

    /**
     * The first refund's webhook arrives while the second call is lost: the second refund never
     * reached GetPayIn, so WooCommerce must not keep it.
     */
    public function test_first_webhook_during_second_lost_call() {
        $this->paid_order();
        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 10, ''));

        $test                                  = $this;
        $GLOBALS['paylink_test']['http_next'][] = static function () use ($test) {
            $test->deliver('10.00', '2026-01-01T10:00:00+00:00');

            return new WP_Error('http_request_failed', 'Could not resolve host');
        };

        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 10, ''));
    }
}
