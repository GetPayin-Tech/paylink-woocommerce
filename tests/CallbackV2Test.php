<?php
/**
 * The gateway verifies signature_v2 on a browser return, and holds it to the same rule as the webhook.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Version 2 on the return handler and the webhook check.
 */
class CallbackV2Test extends GatewayTestCase {

    /**
     * Return parameters for invoice 501 with both signatures.
     *
     * @param string $status  Invoice status.
     * @param string $success Success flag.
     * @return array
     */
    private function both($status = 'PAID', $success = '1') {
        $fields = array('success' => $success, 'invoice_id' => '501', 'invoice_status' => $status, 'message' => 'm');

        return $fields + array(
            'signature'    => Paylink_Signature::v1(array_values($fields), self::HASH_TOKEN),
            'signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN),
        );
    }

    /**
     * A return with both signatures valid pays the order.
     */
    public function test_a_return_with_both_signatures_pays_the_order() {
        $order = $this->order_with_invoice(10, '501');

        $this->run_return($this->gateway(), $this->both());

        $this->assertTrue($order->is_paid());
    }

    /**
     * A bad signature_v2 is not rescued by a good signature.
     */
    public function test_a_bad_version_two_return_is_refused_though_version_one_is_good() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->both();
        $params['signature_v2'] = 'AAAA';

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * A return that carries only the old signature is still accepted.
     */
    public function test_a_return_with_version_one_only_still_pays_the_order() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->both();
        unset($params['signature_v2']);

        $this->run_return($this->gateway(), $params);

        $this->assertTrue($order->is_paid());
    }

    /**
     * A changed status fails both versions.
     */
    public function test_a_changed_status_fails_version_two() {
        $order  = $this->order_with_invoice(10, '501');
        $params = $this->both('UNPAID', '0');
        $params['invoice_status'] = 'PAID';
        unset($params['signature']);

        $this->run_return($this->gateway(), $params);

        $this->assertFalse($order->is_paid());
    }

    /**
     * A signed return link that is sent as an invoice.paid webhook is refused.
     */
    public function test_a_return_link_sent_as_a_paid_webhook_is_refused() {
        $params = $this->both('PAID', '1') + array('event' => 'invoice.paid');

        $this->assertNull($this->call($this->gateway(), 'verified_callback', array($params, 'webhook')));
    }

    /**
     * A webhook with a valid version 2 signature, including its event, verifies.
     */
    public function test_a_genuine_webhook_verifies() {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm');
        $body   = array('event' => 'invoice.paid') + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.paid'), self::HASH_TOKEN),
        );

        $normalized = $this->call($this->gateway(), 'verified_callback', array($body, 'webhook'));

        $this->assertSame('501', $normalized['invoice_id']);
        $this->assertSame('PAID', $normalized['status']);
    }
}
