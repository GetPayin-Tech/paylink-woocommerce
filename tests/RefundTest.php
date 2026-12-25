<?php
/**
 * Refunds go through GetPayIn's refund endpoint, in major units, and a refund webhook is
 * recorded once.
 *
 * GetPayIn reads `amount` in the invoice currency, in major units, so 10.5 is ten and a
 * half pounds and must never be sent as 1050. Two partial refunds are told apart by their delivery, and a
 * redelivery of the same one is ignored.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Refund requests and refund webhooks.
 */
class RefundTest extends GatewayTestCase {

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
     * Queue an answer of the refund call.
     *
     * @param int $code HTTP status.
     * @return void
     */
    private function api_answers($code = 200) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => $code === 200 ? '{"success":true,"data":{"invoice_id":501}}' : '{"success":false,"message":"Amount exceeds maximum refundable: 5."}');
    }

    /**
     * Deliver a verified invoice.refunded webhook.
     *
     * @param string $amount       refund_amount.
     * @param string $triggered_at event_triggered_at.
     * @param bool   $with_v2      Whether it carries signature_v2.
     * @return void
     */
    private function refunded($amount, $triggered_at = '2026-01-01T10:00:00+00:00', $with_v2 = true) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PARTIALLY_REFUNDED', 'message' => 'Refunded');
        $body   = array('event' => 'invoice.refunded', 'event_triggered_at' => $triggered_at, 'refund_amount' => $amount, 'refund_currency' => 'EGP') + $fields;

        if ($with_v2) {
            $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.refunded'), self::HASH_TOKEN);
        } else {
            $body['signature'] = Paylink_Signature::v1(array_values($fields), self::HASH_TOKEN);
        }

        $gateway    = $this->gateway();
        $normalized = $this->call($gateway, 'verified_callback', array($body, 'webhook'));
        $this->assertNotNull($normalized);
        $this->call($gateway, 'process_webhook_payment', array($normalized));
    }

    /**
     * The refund is sent in major units, as a two-decimal string, never in minor units.
     */
    public function test_the_refund_amount_is_sent_in_major_units() {
        $this->paid_order();
        $this->api_answers();

        $result = $this->gateway()->process_refund(10, 10.5, 'Damaged');

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertTrue($result);
        $this->assertSame('https://pay.example.test/api/integration/refund', $sent['url']);
        $this->assertSame('501', $body['invoice_id']);
        $this->assertSame('10.50', $body['amount']);
        $this->assertSame(Paylink_Signature::v1(array('501', '10.50'), self::HASH_TOKEN), $body['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('invoice_id' => '501', 'amount' => '10.50'), self::HASH_TOKEN, 'integration.refund'), $body['signature_v2']);
    }

    /**
     * Amounts that do not divide cleanly in binary are still sent as the shopper sees them.
     */
    public function test_refund_amounts_are_pinned_to_two_decimals() {
        $gateway = $this->gateway();

        $this->assertSame('100.00', $this->call($gateway, 'refund_amount_string', array(100)));
        $this->assertSame('99.50', $this->call($gateway, 'refund_amount_string', array('99.5')));
        $this->assertSame('0.10', $this->call($gateway, 'refund_amount_string', array(0.1)));
        $this->assertSame('0.30', $this->call($gateway, 'refund_amount_string', array(0.1 + 0.2)));
    }

    /**
     * The Idempotency-Key stays within the server's 64 characters and tells two partial refunds apart.
     */
    public function test_the_idempotency_key_is_short_and_differs_for_a_second_partial_refund() {
        $order = $this->paid_order();
        $this->api_answers();
        $this->gateway()->process_refund(10, 5, '');
        $order->refunds[] = 'refund-1';
        $this->api_answers();
        $this->gateway()->process_refund(10, 5, '');

        $first  = $GLOBALS['paylink_test']['http'][0]['args']['headers']['Idempotency-Key'];
        $second = $GLOBALS['paylink_test']['http'][1]['args']['headers']['Idempotency-Key'];

        $this->assertLessThanOrEqual(64, strlen($first));
        $this->assertNotSame($first, $second);
    }

    /**
     * A refund GetPayIn refuses comes back as an error for the merchant.
     */
    public function test_a_refused_refund_returns_an_error() {
        $this->paid_order();
        $this->api_answers(422);

        $result = $this->gateway()->process_refund(10, 500, '');

        $this->assertInstanceOf('WP_Error', $result);
        $this->assertStringContainsString('exceeds maximum refundable', $result->get_error_message());
    }

    /**
     * An amount below the server's minimum is refused before any request is made.
     */
    public function test_a_refund_below_the_minimum_is_not_sent() {
        $this->paid_order();

        $this->assertInstanceOf('WP_Error', $this->gateway()->process_refund(10, 0, ''));
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * The webhook of a refund the plugin made is not recorded a second time.
     */
    public function test_the_webhook_of_our_own_refund_is_not_recorded_again() {
        $this->paid_order();
        $this->api_answers();
        $this->gateway()->process_refund(10, 10.5, '');

        $this->refunded('10.50');

        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds']);
    }

    /**
     * A refund made in the GetPayIn dashboard is recorded on the order.
     */
    public function test_a_dashboard_refund_is_recorded() {
        $this->paid_order();

        $this->refunded('25.00');

        $this->assertCount(1, $GLOBALS['paylink_test']['refunds']);
        $this->assertSame('25.00', $GLOBALS['paylink_test']['refunds'][0]['amount']);
        $this->assertFalse($GLOBALS['paylink_test']['refunds'][0]['refund_payment']);
    }

    /**
     * Two partial refunds are both recorded; a redelivery of one is not.
     */
    public function test_two_partial_refunds_are_both_recorded_and_a_redelivery_is_not() {
        $this->paid_order();

        $this->refunded('10.00', '2026-01-01T10:00:00+00:00');
        $this->refunded('10.00', '2026-01-02T10:00:00+00:00');
        $this->refunded('10.00', '2026-01-02T10:00:00+00:00');

        $this->assertCount(2, $GLOBALS['paylink_test']['refunds']);
    }

    /**
     * A refund amount that only version 1 vouches for is not recorded.
     */
    public function test_a_refund_webhook_without_version_two_is_not_recorded() {
        $order = $this->paid_order();

        $this->refunded('25.00', '2026-01-01T10:00:00+00:00', false);

        $this->assertSame(array(), $GLOBALS['paylink_test']['refunds']);
        $this->assertTrue($order->has_note('refunded'));
    }
}
