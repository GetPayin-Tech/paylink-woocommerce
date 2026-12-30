<?php
/**
 * The order total decides which checkout request is a retry and which checkout link can be
 * reused: a changed total is a new request, never a repeat of the first one.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Idempotency-Key and checkout link reuse follow the order total.
 */
class CheckoutAmountTest extends GatewayTestCase {

    /**
     * A key for an order with the given total, for an items request that carries no amount.
     *
     * @param string $total    Order total.
     * @param string $currency Order currency.
     * @return string
     */
    private function items_key($total, $currency = 'EGP') {
        $order           = new WC_Order(7);
        $order->total    = $total;
        $order->currency = $currency;
        $signed          = array('currency' => $currency, 'items' => array(array('product_id' => 'prod_a', 'quantity' => 1)));
        $unsigned        = array('external_reference' => '7', 'return_state' => 's');

        return $this->call($this->gateway(), 'build_idempotency_key', array($order, $signed, $unsigned));
    }

    /**
     * A changed total gives another key even when no amount is sent; the same total repeats it.
     */
    public function test_the_key_follows_the_total_when_items_carry_no_amount() {
        $this->assertSame($this->items_key('500.00'), $this->items_key('500.00'));
        $this->assertNotSame($this->items_key('500.00'), $this->items_key('400.00'));
        $this->assertNotSame($this->items_key('500.00', 'EGP'), $this->items_key('500.00', 'USD'));
        $this->assertLessThanOrEqual(64, strlen($this->items_key('500.00')));
    }

    /**
     * An unexpired checkout link is reused while the total and currency are the same.
     */
    public function test_a_checkout_link_is_reused_while_the_total_is_unchanged() {
        $order = $this->order_with_invoice(7, '501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_URL, 'https://pay.example.test/c/501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL, '100.00 EGP');

        $this->assertSame('https://pay.example.test/c/501', $this->call($this->gateway(), 'get_reusable_checkout_url', array($order)));
    }

    /**
     * A resumed cart with another total, another currency, or a link saved without a total does
     * not reuse the old link.
     */
    public function test_a_checkout_link_is_not_reused_after_the_total_changes() {
        $order = $this->order_with_invoice(7, '501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_URL, 'https://pay.example.test/c/501');
        $order->update_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL, '100.00 EGP');
        $gateway = $this->gateway();

        $order->total = '120.00';
        $this->assertSame('', $this->call($gateway, 'get_reusable_checkout_url', array($order)));

        $order->total    = '100.00';
        $order->currency = 'USD';
        $this->assertSame('', $this->call($gateway, 'get_reusable_checkout_url', array($order)));

        $order->currency = 'EGP';
        $order->delete_meta_data(WC_Gateway_Paylink::META_CHECKOUT_TOTAL);
        $this->assertSame('', $this->call($gateway, 'get_reusable_checkout_url', array($order)));
    }
}
