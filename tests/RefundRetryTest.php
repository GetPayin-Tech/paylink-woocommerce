<?php
/**
 * A refund retried after a lost answer reuses its Idempotency-Key, so it is never taken twice,
 * and the plugin's own refund webhook is told from a dashboard refund.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Pending refund records.
 */
class RefundRetryTest extends GatewayTestCase {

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
     * @param mixed $answer HTTP status code of a JSON answer, or a WP_Error for a lost connection.
     * @return void
     */
    private function answers($answer) {
        if ($answer instanceof WP_Error) {
            $GLOBALS['paylink_test']['http_next'][] = $answer;

            return;
        }

        $GLOBALS['paylink_test']['http_next'][] = array('code' => $answer, 'body' => $answer === 200 ? '{"success":true,"data":{"invoice_id":501}}' : '{"success":false,"message":"Refused."}');
    }

    /**
     * The Idempotency-Key of the nth request sent.
     *
     * @param int $n Request position.
     * @return string
     */
    private function key($n) {
        return $GLOBALS['paylink_test']['http'][$n]['args']['headers']['Idempotency-Key'];
    }

    /**
     * Deliver a verified invoice.refunded webhook.
     *
     * @param string $amount       refund_amount.
     * @param string $triggered_at event_triggered_at.
     * @return void
     */
    private function refunded($amount, $triggered_at = '2026-01-01T10:00:00+00:00') {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PARTIALLY_REFUNDED', 'message' => 'Refunded');
        $body   = array('event' => 'invoice.refunded', 'event_triggered_at' => $triggered_at, 'refund_amount' => $amount) + $fields;
        $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.refunded'), self::HASH_TOKEN);

        $gateway = $this->gateway();
        $this->call($gateway, 'process_webhook_payment', array($this->call($gateway, 'verified_callback', array($body, 'webhook'))));
    }

    /**
     * A timed-out refund, its webhook, then the merchant's retry: the retry carries the first key.
     */
    public function test_a_retry_after_a_lost_answer_and_its_webhook_reuses_the_key() {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 50, ''));

        $this->refunded('50.00');
        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds'], 'the webhook of the plugin\'s own refund is not booked');

        $order->refunds = array('R1');
        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 50, ''));

        $this->assertSame($this->key(0), $this->key(1));
    }

    /**
     * A server error is not a definite answer either.
     */
    public function test_a_server_error_keeps_the_key() {
        $this->paid_order();
        $this->answers(502);
        $this->gateway()->process_refund(10, 50, '');
        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');

        $this->assertSame($this->key(0), $this->key(1));
    }

    /**
     * A refusal removes the marker, so it cannot swallow a dashboard refund of the same amount.
     * The key stays: GetPayIn left nothing behind for a refused refund, and a repeat of one that
     * went through is answered "already processed", so the next try reuses it.
     */
    public function test_a_refusal_removes_the_marker_and_keeps_the_key() {
        $order = $this->paid_order();
        $this->answers(422);
        $this->gateway()->process_refund(10, 50, '');

        $this->assertSame(array(), $order->meta_values(WC_Gateway_Paylink::META_OWN_REFUNDS));

        $this->refunded('50.00');
        $this->assertCount(1, $GLOBALS['paylink_test']['refunds'], 'a dashboard refund of the same amount is booked');

        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');

        $this->assertSame($this->key(0), $this->key(1));
        $this->assertSame(array(), $order->meta_values(WC_Gateway_Paylink::META_PENDING_REFUNDS));
    }

    /**
     * A rate limit, a conflict and the "operation in progress" refusal say nothing about the
     * refund: the key stays and the marker stays, so the retry is the same refund.
     *
     * @dataProvider unsettled_answers
     * @param int    $code    HTTP status.
     * @param string $message Message of the answer.
     */
    public function test_an_unsettled_refusal_keeps_the_key_and_the_marker($code, $message) {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28'));
        $this->gateway()->process_refund(10, 50, '');

        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => json_encode(array('success' => false, 'message' => $message)));
        $this->gateway()->process_refund(10, 50, '');

        $this->assertCount(1, $order->meta_values(WC_Gateway_Paylink::META_OWN_REFUNDS));
        $this->assertCount(1, $order->meta_values(WC_Gateway_Paylink::META_PENDING_REFUNDS));

        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');

        $this->assertSame($this->key(0), $this->key(1));
        $this->assertSame($this->key(0), $this->key(2));
    }

    /**
     * Answers that leave a refund unsettled.
     *
     * @return array
     */
    public function unsettled_answers() {
        return array(
            'rate limit'     => array(429, 'Too many requests. Please slow down and retry shortly.'),
            'unconfirmed'    => array(409, 'This refund was already sent to the bank but could not be confirmed'),
            'in progress'    => array(422, 'Another operation is in progress for this invoice.'),
        );
    }

    /**
     * A refund that succeeded retires its key: the next refund of the same amount is new.
     */
    public function test_a_second_refund_after_a_success_gets_a_new_key() {
        $this->paid_order();
        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');
        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');

        $this->assertNotSame($this->key(0), $this->key(1));
    }

    /**
     * Another amount gets its own key.
     */
    public function test_another_amount_is_a_new_refund() {
        $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'timed out'));
        $this->gateway()->process_refund(10, 50, '');
        $this->answers(200);
        $this->gateway()->process_refund(10, 20, '');

        $this->assertNotSame($this->key(0), $this->key(1));
    }

    /**
     * The expectation of an own refund webhook that never came goes stale, so a dashboard refund
     * of the same amount a day later is booked, and the old key is not reused.
     */
    public function test_stale_records_do_not_swallow_a_later_refund() {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'timed out'));
        $this->gateway()->process_refund(10, 50, '');

        $old = time() - WC_Gateway_Paylink::REFUND_MEMORY_TTL - 5;
        $order->delete_meta_data(WC_Gateway_Paylink::META_OWN_REFUNDS);
        $order->add_meta_data(WC_Gateway_Paylink::META_OWN_REFUNDS, '50.00|' . $old, false);
        $order->delete_meta_data(WC_Gateway_Paylink::META_PENDING_REFUNDS);
        $order->add_meta_data(WC_Gateway_Paylink::META_PENDING_REFUNDS, '50.00|' . $this->key(0) . '|' . $old, false);

        $this->refunded('50.00');
        $this->assertCount(1, $GLOBALS['paylink_test']['refunds']);

        $this->answers(200);
        $this->gateway()->process_refund(10, 50, '');
        $this->assertNotSame($this->key(0), $this->key(1));
    }
}
