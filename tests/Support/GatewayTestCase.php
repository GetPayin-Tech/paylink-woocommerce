<?php
/**
 * Shared helpers for tests that drive the gateway class without a WordPress install.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Base test case: builds a gateway without its constructor and reaches private methods.
 */
abstract class GatewayTestCase extends TestCase {

    const HASH_TOKEN = 'test-hash-token';

    /**
     * Reset the recorded calls and request globals.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
        $_GET  = array();
        $_POST = array();
    }

    /**
     * Build the gateway with the given settings, skipping the WordPress-heavy constructor.
     *
     * @param array $settings Option values.
     * @return WC_Gateway_Paylink
     */
    protected function gateway(array $settings = array()) {
        $reflection = new ReflectionClass('WC_Gateway_Paylink');
        $gateway    = $reflection->newInstanceWithoutConstructor();

        $gateway->id           = 'paylink';
        $gateway->settings     = $settings;
        $gateway->hash_token   = self::HASH_TOKEN;
        $gateway->public_token = 'test-public-token';
        $gateway->payment_mode = 'capture';

        $endpoint = $reflection->getProperty('api_endpoint');
        $endpoint->setAccessible(true);
        $endpoint->setValue($gateway, 'https://pay.example.test');

        return $gateway;
    }

    /**
     * Call a private method.
     *
     * @param object $target Target.
     * @param string $method Method name.
     * @param array  $args   Arguments.
     * @return mixed
     */
    protected function call($target, $method, array $args = array()) {
        $reflection = new ReflectionMethod($target, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($target, $args);
    }

    /**
     * Register an order the gateway can find by invoice id.
     *
     * @param int    $id         Order id.
     * @param string $invoice_id Invoice id.
     * @param string $status     Order status.
     * @return WC_Order
     */
    protected function order_with_invoice($id, $invoice_id, $status = 'pending') {
        $order = new WC_Order($id, $status);
        $order->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, $invoice_id);
        $GLOBALS['paylink_test']['orders'][] = $order;

        return $order;
    }

    /**
     * Pay an order again the way WooCommerce does. At checkout, WooCommerce reuses the order of
     * the session only while it is pending or failed; an order in any other status is never
     * resumed and the shopper gets a new order. A test that retries an order through here fails
     * when the order is in a status WooCommerce would not reuse.
     *
     * @param WC_Gateway_Paylink $gateway Gateway.
     * @param WC_Order           $order   Order the shopper pays again.
     * @return array process_payment result.
     */
    protected function resume_checkout($gateway, $order) {
        $this->assertTrue(
            $order->has_status(array('pending', 'failed')),
            'WooCommerce resumes only a pending or failed order, not one that is ' . $order->get_status()
        );

        return $gateway->process_payment($order->get_id());
    }

    /**
     * Version 1 signature of a callback: the signed values joined with nothing between them.
     *
     * @param array $values Values in signature order.
     * @return string
     */
    protected function v1(array $values) {
        return base64_encode(hash_hmac('sha256', implode('', $values), self::HASH_TOKEN, true));
    }

    /**
     * Run the browser return handler and report where it redirected.
     *
     * @param WC_Gateway_Paylink $gateway Gateway.
     * @param array              $params  Query string of the return link.
     * @return string Redirect URL.
     */
    protected function run_return($gateway, array $params) {
        $_GET = $params;

        try {
            $gateway->handle_payment_return();
        } catch (Paylink_Test_Redirect $redirect) {
            return $redirect->getMessage();
        }

        $this->fail('The return handler did not redirect.');
    }
}
