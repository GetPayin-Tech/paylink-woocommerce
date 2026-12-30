<?php
/**
 * Authorize mode: the invoice.authorized webhook holds the order, and the merchant's own order
 * actions capture or release the payment through GetPayIn's integration endpoints.
 *
 * An `invoice.authorized` webhook carries invoice_status UNPAID, because the invoice is not paid
 * yet. The capture sends `invoice_id` and `amount` in the invoice currency in major units.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Authorize, capture and release.
 */
class AuthorizeModeTest extends GatewayTestCase {

    /**
     * Run a webhook body through the signature check and the order update, as the handler does.
     *
     * @param string $event      Event name.
     * @param string $status     invoice_status.
     * @param bool   $with_v2    Whether the webhook carries signature_v2.
     * @return void
     */
    private function deliver($event, $status, $with_v2 = true) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => $status, 'message' => 'm');
        $body   = array('event' => $event) + $fields;

        if ($with_v2) {
            $body['signature_v2'] = Paylink_Signature::v2('webhook', $fields + array('event' => $event), self::HASH_TOKEN);
        } else {
            $body['signature'] = Paylink_Signature::v1(array_values($fields), self::HASH_TOKEN);
        }

        $gateway    = $this->gateway();
        $normalized = $this->call($gateway, 'verified_callback', array($body, 'webhook'));
        $this->assertNotNull($normalized);
        $this->call($gateway, 'process_webhook_payment', array($normalized));
    }

    /**
     * Queue an answer of the settle or reverse call.
     *
     * @param int    $code HTTP status.
     * @param string $body Body.
     * @return void
     */
    private function api_answers($code, $body = '{"success":true,"data":{}}') {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => $body);
    }

    /**
     * An order waiting on hold with an authorized invoice.
     *
     * @return WC_Order
     */
    private function held_order() {
        $order = $this->order_with_invoice(10, '501', 'on-hold');
        $order->update_meta_data(WC_Gateway_Paylink::META_AUTHORIZED, '501');
        $order->total = '250.50';

        return $order;
    }

    /**
     * The authorized webhook, UNPAID as it is, puts the order on hold.
     */
    public function test_an_authorized_webhook_puts_the_order_on_hold() {
        $order = $this->order_with_invoice(10, '501');

        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('on-hold', $order->get_status());
        $this->assertSame('501', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * The authorized webhook keeps an order that is already on hold on hold.
     */
    public function test_an_authorized_webhook_keeps_an_order_on_hold() {
        $order = $this->held_order();

        $this->deliver('invoice.authorized', 'UNPAID');

        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * A later unpaid or pending notice does not drop a held order to pending.
     */
    public function test_an_unpaid_or_pending_notice_does_not_drop_a_held_order() {
        $order = $this->held_order();

        $this->deliver('invoice.not_paid', 'UNPAID');
        $this->assertSame('on-hold', $order->get_status());

        $gateway = $this->gateway();
        $this->call($gateway, 'update_order_status_from_gateway', array($order, 'pending', 'webhook', '501'));
        $this->assertSame('on-hold', $order->get_status());
    }

    /**
     * The event name is not believed under version 1 alone, which leaves it out of the signature.
     */
    public function test_an_event_name_is_not_believed_without_version_two() {
        $order = $this->order_with_invoice(10, '501');

        $this->deliver('invoice.authorized', 'UNPAID', false);

        $this->assertSame('pending', $order->get_status());
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * A reversed authorization cancels the order, though its invoice_status is UNPAID.
     */
    public function test_a_reversed_authorization_cancels_the_order() {
        $order = $this->held_order();

        $this->deliver('invoice.authorization_reversed', 'UNPAID');

        $this->assertSame('cancelled', $order->get_status());
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * Completing a held order captures the order total, in major units, signed under settle.
     */
    public function test_completing_a_held_order_captures_the_total_in_major_units() {
        $order = $this->held_order();
        $this->api_answers(200);

        $order->status = 'completed';
        $this->gateway()->handle_status_change(10, 'on-hold', 'completed', $order);

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertSame('https://pay.example.test/api/integration/settle', $sent['url']);
        $this->assertSame('501', $body['invoice_id']);
        $this->assertSame('250.50', $body['amount']);
        $this->assertSame(Paylink_Signature::v1(array('501', '250.50'), self::HASH_TOKEN), $body['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('invoice_id' => '501', 'amount' => '250.50'), self::HASH_TOKEN, 'integration.settle'), $body['signature_v2']);
        $this->assertSame('completed', $order->get_status());
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
        $this->assertSame('501', $order->get_transaction_id());
    }

    /**
     * A capture GetPayIn refuses puts the order back on hold.
     */
    public function test_a_refused_capture_puts_the_order_back_on_hold() {
        $order = $this->held_order();
        $this->api_answers(422, '{"success":false,"message":"Invoice is not in an authorized state."}');

        $order->status = 'processing';
        $this->gateway()->handle_status_change(10, 'on-hold', 'processing', $order);

        $this->assertSame('on-hold', $order->get_status());
        $this->assertTrue($order->has_note('not in an authorized state'));
        $this->assertSame('501', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * Cancelling a held order releases the hold, signed under reverse-authorization.
     */
    public function test_cancelling_a_held_order_releases_the_hold() {
        $order = $this->held_order();
        $this->api_answers(200);

        $order->status = 'cancelled';
        $this->gateway()->handle_status_change(10, 'on-hold', 'cancelled', $order);

        $sent = $GLOBALS['paylink_test']['http'][0];
        $body = json_decode($sent['args']['body'], true);

        $this->assertSame('https://pay.example.test/api/integration/reverse-authorization', $sent['url']);
        $this->assertSame(Paylink_Signature::v1(array('501'), self::HASH_TOKEN), $body['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('invoice_id' => '501'), self::HASH_TOKEN, 'integration.reverse-authorization'), $body['signature_v2']);
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_AUTHORIZED));
    }

    /**
     * An order that holds no authorization is never captured or released by a status change.
     */
    public function test_an_order_without_an_authorization_is_left_alone() {
        $order         = $this->order_with_invoice(10, '501', 'on-hold');
        $order->status = 'completed';

        $this->gateway()->handle_status_change(10, 'on-hold', 'completed', $order);

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * A payment captured elsewhere completes the order without a second capture request.
     */
    public function test_a_paid_webhook_for_a_held_order_does_not_trigger_a_capture() {
        $order = $this->held_order();

        $this->deliver('invoice.paid', 'PAID');
        $this->gateway()->handle_status_change(10, 'on-hold', 'processing', $order);

        $this->assertTrue($order->is_paid());
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * Amounts are sent as decimal strings and signed exactly as sent, so a value such as 100.00
     * is signed as "100.00" under both versions and the server, which reads the string
     * unchanged, computes the same text. (A JSON number would be read as 100 and sign
     * differently, which is why the plugin never sends one.)
     */
    public function test_amounts_are_signed_as_the_strings_sent() {
        foreach (array('100.00', '99.50', '0.10') as $amount) {
            $signed = Paylink_Signature::sign_request(array('invoice_id' => '501', 'amount' => $amount), self::HASH_TOKEN, 'integration.settle');

            $this->assertSame($amount, $signed['fields']['amount']);
            $this->assertSame(Paylink_Signature::v1(array('501', $amount), self::HASH_TOKEN), $signed['signature']);
            $this->assertSame(
                base64_encode(hash_hmac('sha256', "request:integration.settle\namount=" . $amount . "\ninvoice_id=501", self::HASH_TOKEN, true)),
                $signed['signature_v2']
            );
        }
    }
}
