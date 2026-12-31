<?php
/**
 * The webhook endpoint accepts only payloads verified by signature_v2, and an unpaid webhook
 * moves an order to Pending only from Pending or Failed.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Webhook endpoint rules.
 */
class WebhookRulesTest extends GatewayTestCase {

    /**
     * Run the real webhook handler with a body and report its answer and the order status.
     *
     * @param array $body Webhook body.
     * @return array
     */
    private function run_handler(array $body) {
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Support/run_webhook.php') . ' ' . escapeshellarg(json_encode($body)));
        $result = json_decode((string) $output, true);

        $this->assertIsArray($result, (string) $output);

        return $result;
    }

    /**
     * Core fields of a webhook for invoice 501.
     *
     * @param string $status invoice_status.
     * @return array
     */
    private function fields($status) {
        return array('success' => 1, 'invoice_id' => '501', 'invoice_status' => $status, 'message' => 'm');
    }

    /**
     * A webhook that carries only the version 1 signature is answered 401 and changes nothing.
     */
    public function test_a_webhook_with_only_a_version_one_signature_is_answered_401() {
        $fields = $this->fields('PAID');
        $body   = array('event' => 'invoice.paid') + $fields + array('signature' => Paylink_Signature::v1(array_values($fields), self::HASH_TOKEN));

        $result = $this->run_handler($body);

        $this->assertSame(401, $result['status']);
        $this->assertSame('pending', $result['order']);
    }

    /**
     * A webhook whose signature_v2 verifies is answered 200.
     */
    public function test_a_webhook_with_a_verified_signature_v2_is_answered_200() {
        $fields = $this->fields('UNPAID');
        $body   = array('event' => 'invoice.not_paid') + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.not_paid'), self::HASH_TOKEN),
        );

        $result = $this->run_handler($body);

        $this->assertSame(200, $result['status']);
        $this->assertSame('pending', $result['order']);
    }

    /**
     * A webhook whose signature_v2 does not verify is answered 401.
     */
    public function test_a_webhook_with_a_wrong_signature_v2_is_answered_401() {
        $body = array('event' => 'invoice.paid') + $this->fields('PAID') + array('signature_v2' => 'AAAA');

        $result = $this->run_handler($body);

        $this->assertSame(401, $result['status']);
        $this->assertSame('pending', $result['order']);
    }

    /**
     * An unpaid webhook moves a Pending or Failed order to Pending.
     */
    public function test_an_unpaid_webhook_moves_a_pending_or_failed_order_to_pending() {
        foreach (array('pending', 'failed') as $status) {
            $order = new WC_Order(10, $status);
            $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, 'unpaid', 'webhook', '501'));

            $this->assertSame('pending', $order->get_status(), $status);
        }
    }

    /**
     * An unpaid webhook leaves an order in any other status as it is.
     */
    public function test_an_unpaid_webhook_leaves_other_statuses_as_they_are() {
        foreach (array('on-hold', 'cancelled', 'refunded', 'processing', 'completed') as $status) {
            $order = new WC_Order(10, $status);
            $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, 'unpaid', 'webhook', '501'));

            $this->assertSame($status, $order->get_status(), $status);
        }
    }

    /**
     * The browser return keeps its rules: an unpaid result still moves an on-hold order to Pending.
     */
    public function test_an_unpaid_browser_return_keeps_its_rules() {
        $order = new WC_Order(10, 'on-hold');
        $this->call($this->gateway(), 'update_order_status_from_gateway', array($order, 'unpaid', 'redirect', '501'));

        $this->assertSame('pending', $order->get_status());
    }
}
