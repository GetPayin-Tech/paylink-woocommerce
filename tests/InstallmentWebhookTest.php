<?php
/**
 * Webhooks of an installment plan opened at checkout carry a mandate id and reach the order.
 *
 * GetPayIn sends `installment.plan_activated`, `installment.charged`,
 * `installment.payment_failed`, `installment.plan_suspended` and `installment.plan_completed`
 * with mandate_id, external_reference and subscription_status inside both signatures. The
 * invoice is PARTIALLY_PAID until the plan is paid in full, and only then does `invoice.paid`
 * fire.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Installment plan webhooks.
 */
class InstallmentWebhookTest extends GatewayTestCase {

    /**
     * A verified webhook body carrying the mandate block.
     *
     * @param string $event  Event name.
     * @param string $status invoice_status.
     * @return array
     */
    private function body($event, $status) {
        $fields = array(
            'success'             => 1,
            'invoice_id'          => '501',
            'invoice_status'      => $status,
            'message'             => 'm',
            'mandate_id'          => 'mnd_1',
            'external_reference'  => '10',
            'subscription_status' => 'active',
        );

        return array('event' => $event) + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $fields + array('event' => $event), self::HASH_TOKEN),
        );
    }

    /**
     * Run the body the way the webhook handler does, with the subscriptions filter in place.
     *
     * @param array $body Webhook body.
     * @return void
     */
    private function deliver(array $body) {
        $gateway       = $this->gateway();
        $subscriptions = (new ReflectionClass('Paylink_Subscriptions'))->newInstanceWithoutConstructor();
        $normalized    = $this->call($gateway, 'verified_callback', array($body, 'webhook'));

        $this->assertNotNull($normalized);

        if (!$subscriptions->handle_subscription_webhook(false, $body, $normalized, $gateway)) {
            $this->call($gateway, 'process_webhook_payment', array($normalized));
        }
    }

    /**
     * A plan opened at checkout is not swallowed: its first installment holds the order.
     */
    public function test_an_activated_plan_reaches_the_order_and_holds_it() {
        $order = $this->order_with_invoice(10, '501');

        $this->deliver($this->body('installment.plan_activated', 'PARTIALLY_PAID'));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertFalse($order->is_paid());
    }

    /**
     * Paying the plan in full completes the order, by invoice.paid or plan_completed.
     */
    public function test_a_plan_paid_in_full_pays_the_order() {
        $order = $this->order_with_invoice(10, '501', 'on-hold');

        $this->deliver($this->body('invoice.paid', 'PAID'));

        $this->assertTrue($order->is_paid());

        $other = $this->order_with_invoice(11, '502', 'on-hold');
        $body  = $this->body('installment.plan_completed', 'PAID');
        $body['invoice_id'] = '502';
        $body['external_reference'] = '11';
        $fields = array('success' => 1, 'invoice_id' => '502', 'invoice_status' => 'PAID', 'message' => 'm', 'mandate_id' => 'mnd_1', 'external_reference' => '11', 'subscription_status' => 'active');
        $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => 'installment.plan_completed'), self::HASH_TOKEN);
        $this->deliver($body);

        $this->assertTrue($other->is_paid());
    }

    /**
     * A plan_completed event whose invoice is not PAID does not pay the order: the invoice
     * status decides, so a plan still running keeps the order on hold.
     */
    public function test_a_plan_completed_event_without_a_paid_invoice_does_not_pay_the_order() {
        $order = $this->order_with_invoice(10, '501', 'on-hold');

        $this->deliver($this->body('installment.plan_completed', 'PARTIALLY_PAID'));

        $this->assertFalse($order->is_paid());
        $this->assertSame('on-hold', $order->get_status());

        $this->deliver($this->body('installment.plan_completed', 'UNPAID'));

        $this->assertFalse($order->is_paid());
    }

    /**
     * A failed installment leaves a note and does not fail the order.
     */
    public function test_a_failed_installment_adds_a_note_only() {
        $order = $this->order_with_invoice(10, '501', 'on-hold');

        $this->deliver($this->body('installment.payment_failed', 'PARTIALLY_PAID'));

        $this->assertSame('on-hold', $order->get_status());
        $this->assertTrue($order->has_note('installment payment failed'));
    }

    /**
     * A suspended plan holds an unpaid order but never touches a paid one.
     */
    public function test_a_suspended_plan_holds_an_unpaid_order_only() {
        $order = $this->order_with_invoice(10, '501');
        $this->deliver($this->body('installment.plan_suspended', 'PARTIALLY_PAID'));
        $this->assertSame('on-hold', $order->get_status());

        $GLOBALS['paylink_test']['orders'] = array();
        $paid = $this->order_with_invoice(11, '501', 'processing');
        $this->deliver($this->body('installment.plan_suspended', 'PARTIALLY_PAID'));
        $this->assertSame('processing', $paid->get_status());
    }

    /**
     * A subscription event for a mandate that names no subscription is still acknowledged.
     */
    public function test_an_unknown_subscription_event_is_acknowledged_not_applied() {
        $order = $this->order_with_invoice(10, '501');

        $this->deliver($this->body('subscription.charged', 'PAID'));

        $this->assertFalse($order->is_paid());
    }
}
