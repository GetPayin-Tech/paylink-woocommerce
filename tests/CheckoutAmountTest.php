<?php
/**
 * The order total decides which checkout request is a retry: a changed total is a new
 * request, never a repeat of the first one.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The Idempotency-Key follows the order total.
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
}
