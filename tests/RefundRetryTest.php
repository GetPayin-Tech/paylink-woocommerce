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
     * A timed-out refund, then its webhook: WooCommerce dropped its refund with the error, so
     * the webhook is booked, with a note, and the record is marked booked.
     */
    public function test_the_webhook_of_a_refund_whose_answer_was_lost_is_booked() {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 50, ''));

        $this->refunded('50.00');

        $this->assertCount(1, $GLOBALS['paylink_test']['refunds']);
        $this->assertSame('50.00', $GLOBALS['paylink_test']['refunds'][0]['amount']);
        $this->assertTrue($order->has_note('answer to the request was lost'));
        $record = $order->meta_values(WC_Gateway_Paylink::META_PENDING_REFUNDS);
        $this->assertCount(1, $record);
        $this->assertStringStartsWith('50.00|' . $this->key(0) . '|', $record[0]);
        $this->assertStringEndsWith('|booked', $record[0]);
        $this->assertSame(array(), $order->meta_values(WC_Gateway_Paylink::META_OWN_REFUNDS));

        $this->refunded('50.00');
        $this->assertCount(1, $GLOBALS['paylink_test']['refunds'], 'a redelivery is not booked twice');
    }

    /**
     * A later retry of a refund the webhook already booked is refused here and never sent.
     */
    public function test_a_retry_of_a_booked_refund_is_refused_locally() {
        $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
        $this->gateway()->process_refund(10, 50, '');
        $this->refunded('50.00');

        $result = $this->gateway()->process_refund(10, 50, '');

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertStringContainsString('already made in GetPayIn', $result->get_error_message());
        $this->assertStringContainsString('GetPayIn dashboard', $result->get_error_message());
        $this->assertCount(1, $GLOBALS['paylink_test']['http']);
    }

    /**
     * A booked record is forgotten after a day: the same amount is then a new refund.
     */
    public function test_a_booked_record_expires_after_a_day() {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
        $this->gateway()->process_refund(10, 50, '');
        $this->refunded('50.00');

        $old = time() - WC_Gateway_Paylink::REFUND_MEMORY_TTL - 5;
        $order->delete_meta_data(WC_Gateway_Paylink::META_PENDING_REFUNDS);
        $order->add_meta_data(WC_Gateway_Paylink::META_PENDING_REFUNDS, '50.00|' . $this->key(0) . '|' . $old . '|booked', false);

        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 50, ''));
        $this->assertNotSame($this->key(0), $this->key(1));
    }

    /**
     * A lost answer is retried before any webhook: the retry carries the first key.
     */
    public function test_a_retry_after_a_lost_answer_reuses_the_key_and_the_webhook_is_then_the_plugins() {
        $order = $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'cURL error 28: Operation timed out'));
        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 50, ''));

        $order->refunds = array('R1');
        $this->answers(200);
        $this->assertTrue($this->gateway()->process_refund(10, 50, ''));
        $this->assertSame($this->key(0), $this->key(1));

        $this->refunded('50.00');
        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds'], 'the webhook of the answered refund is not booked');
    }

    /**
     * The webhook comes while the call is still open and uses the marker: the lost answer then
     * ends in true, so WooCommerce keeps its refund, and nothing is booked twice.
     */
    public function test_a_webhook_that_arrives_before_the_error_keeps_the_woocommerce_refund() {
        $order = $this->paid_order();
        $test  = $this;

        $GLOBALS['paylink_test']['http_next'][] = static function () use ($test) {
            $test->deliver_refund_webhook('50.00');

            return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out');
        };

        $this->assertTrue($this->gateway()->process_refund(10, 50, ''));
        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds']);
        $this->assertSame(array(), $order->meta_values(WC_Gateway_Paylink::META_PENDING_REFUNDS));
    }

    /**
     * A refund whose request never got an answer does not swallow a dashboard refund of the
     * same amount: it is booked.
     */
    public function test_an_unreached_refund_does_not_swallow_a_dashboard_refund() {
        $this->paid_order();
        $this->answers(new WP_Error('http_request_failed', 'Could not resolve host'));
        $this->gateway()->process_refund(10, 50, '');

        $this->refunded('50.00', '2026-01-01T11:00:00+00:00');

        $this->assertCount(1, $GLOBALS['paylink_test']['refunds']);
    }

    /**
     * Deliver the webhook from a closure inside a test.
     *
     * @param string $amount refund_amount.
     * @return void
     */
    public function deliver_refund_webhook($amount) {
        $this->refunded($amount);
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
            'unconfirmed'    => array(422, 'This refund was already sent to the bank but could not be confirmed, so the customer may already have it. Check the pay request before refunding again.'),
            'conflict'       => array(409, 'This refund was already sent to the bank but could not be confirmed'),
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
