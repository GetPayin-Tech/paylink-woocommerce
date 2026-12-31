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

    /**
     * Run the activation of a subscription whose parent order holds invoice 501.
     *
     * @param string $invoice_id Invoice of the activation event.
     * @return array The parent order and the subscription.
     */
    private function activate($invoice_id, $stored = '501') {
        $parent = new WC_Order(10);
        if ($stored !== '') {
            $parent->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, $stored);
        }
        $subscription = new Paylink_Test_Parented_Subscription($parent);
        $layer        = $this->layer();

        $this->invoke($layer, 'activate_subscription', $subscription, $invoice_id);

        return array($parent, $subscription, $layer);
    }

    /**
     * The subscriptions layer bound to a gateway.
     *
     * @return Paylink_Subscriptions
     */
    private function layer() {
        $layer = (new ReflectionClass('Paylink_Subscriptions'))->newInstanceWithoutConstructor();
        $prop  = new ReflectionProperty('Paylink_Subscriptions', 'gateway');
        $prop->setAccessible(true);
        $prop->setValue($layer, $this->gateway());

        return $layer;
    }

    /**
     * Call a private method of the layer with a subscription and an invoice.
     *
     * @param Paylink_Subscriptions $layer        Layer.
     * @param string                $name         Method.
     * @param WC_Subscription       $subscription Subscription.
     * @param string                $invoice_id   Invoice.
     * @return void
     */
    private function invoke($layer, $name, $subscription, $invoice_id) {
        $method = new ReflectionMethod($layer, $name);
        $method->setAccessible(true);
        $method->invoke($layer, $subscription, $invoice_id);
    }

    /**
     * A normal activation followed by a charge for the same invoice creates no renewal order.
     */
    public function test_the_first_charge_after_activation_creates_no_renewal_order() {
        list($parent, $subscription, $layer) = $this->activate('501');

        $this->invoke($layer, 'record_renewal', $subscription, '501');

        $this->assertSame(array(), $GLOBALS['paylink_test']['renewals'] ?? array());
    }

    /**
     * A held activation followed by a charge for that invoice creates no renewal order.
     */
    public function test_a_charge_for_a_held_invoice_creates_no_renewal_order() {
        list($parent, $subscription, $layer) = $this->activate('999');

        $this->invoke($layer, 'record_renewal', $subscription, '999');

        $this->assertSame(array(), $GLOBALS['paylink_test']['renewals'] ?? array());
    }

    /**
     * A later charge for a new invoice creates a renewal order.
     */
    public function test_a_charge_for_a_new_invoice_creates_a_renewal_order() {
        list($parent, $subscription, $layer) = $this->activate('501');

        $this->invoke($layer, 'record_renewal', $subscription, '777');

        $this->assertCount(1, $GLOBALS['paylink_test']['renewals']);
        $this->assertSame('777', $GLOBALS['paylink_test']['renewals'][0]->get_transaction_id());
    }

    /**
     * A parent order with no stored invoice is held, not completed.
     */
    public function test_an_activation_for_a_parent_without_an_invoice_holds_the_order() {
        list($parent, $subscription) = $this->activate('501', '');

        $this->assertSame('on-hold', $parent->get_status());
        $this->assertSame('pending', $subscription->status);
    }

    /**
     * An activation for the parent order's own invoice completes the order and activates the subscription.
     */
    public function test_an_activation_for_the_order_invoice_completes_the_order() {
        list($parent, $subscription) = $this->activate('501');

        $this->assertSame('processing', $parent->get_status());
        $this->assertSame('active', $subscription->status);
    }

    /**
     * An activation for another invoice holds the parent order with a note and does not complete it.
     */
    public function test_an_activation_for_another_invoice_holds_the_order() {
        list($parent, $subscription) = $this->activate('999');

        $this->assertSame('on-hold', $parent->get_status());
        $this->assertTrue($parent->has_note('Payment received for invoice 999 does not match the order\'s current total or invoice. Check it in your GetPayIn dashboard.'));
        $this->assertSame('pending', $subscription->status);
    }
}

/**
 * Subscription with a parent order and a status.
 */
class Paylink_Test_Parented_Subscription extends WC_Subscription {
    public $status = 'pending';
    public $parent;

    public function __construct($parent) {
        $this->parent = $parent;
    }

    public function get_parent() {
        return $this->parent;
    }

    public function get_related_orders($type = 'ids', $order_type = '') {
        return array();
    }

    public function has_status($status) {
        return in_array($this->status, (array) $status, true);
    }

    public function update_status($status, $note = '') {
        $this->status = $status;
    }
}
