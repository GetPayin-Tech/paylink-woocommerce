<?php
/**
 * A subscription checkout is sent only for an order that holds one subscription whose total
 * is the order total.
 *
 * @package GetPayIn_WooCommerce
 */

require_once __DIR__ . '/Support/subscription_stubs.php';

/**
 * Subscription checkout rules.
 */
class SubscriptionCheckoutTest extends GatewayTestCase {

    /**
     * Run the checkout layer for an order and the subscriptions it holds.
     *
     * @param WC_Order $order         Order.
     * @param array    $subscriptions Subscriptions of the order.
     * @return array
     */
    private function checkout($order, array $subscriptions) {
        $GLOBALS['paylink_test']['subscriptions'] = $subscriptions;

        $layer = (new ReflectionClass('Paylink_Subscriptions'))->newInstanceWithoutConstructor();

        return $layer->maybe_process_subscription(null, $order, $this->gateway());
    }

    /**
     * An order whose total is the subscription total is sent to GetPayIn.
     */
    public function test_an_order_with_one_subscription_and_the_same_total_is_sent() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array('mandate_id' => 'mnd_1', 'invoice_id' => 501, 'checkout_url' => 'https://pay.example.test/c/1', 'expires_at' => '2030-01-01 00:00:00'))));

        $result = $this->checkout(new WC_Order(10), array(new WC_Subscription()));

        $this->assertSame('success', $result['result']);
        $this->assertCount(1, $GLOBALS['paylink_test']['http']);
    }

    /**
     * An order with an amount beyond the subscription total is refused and nothing is sent.
     */
    public function test_an_order_total_above_the_subscription_total_is_refused() {
        $order        = new WC_Order(10);
        $order->total = '125.50';

        $result = $this->checkout($order, array(new WC_Subscription()));

        $this->assertSame('failure', $result['result']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertNotSame(array(), $GLOBALS['paylink_test']['notices']);
    }

    /**
     * A subscription in another currency than the order is refused and nothing is sent.
     */
    public function test_a_subscription_in_another_currency_is_refused() {
        $subscription           = new WC_Subscription();
        $subscription->currency = 'USD';

        $result = $this->checkout(new WC_Order(10), array($subscription));

        $this->assertSame('failure', $result['result']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * An order that holds two subscriptions is refused and nothing is sent.
     */
    public function test_an_order_with_two_subscriptions_is_refused() {
        $order        = new WC_Order(10);
        $order->total = '200.00';

        $result = $this->checkout($order, array(new WC_Subscription(), new WC_Subscription()));

        $this->assertSame('failure', $result['result']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }
}
