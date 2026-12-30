<?php
/**
 * Every request to GetPayIn asks for English, so the messages the plugin matches stay the same
 * whatever language the server or the shopper uses.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * The Accept-Language header of the API client.
 */
class AcceptLanguageTest extends TestCase {

    /**
     * Reset the recorded calls.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
    }

    /**
     * Every kind of request the client sends carries `Accept-Language: en`.
     */
    public function test_every_request_asks_for_english() {
        $api = new Paylink_Api('https://pay.example.test', 'pub', 'test-hash-token');

        $api->create_checkout(array('order_title' => 'x', 'order_amount' => '1.00'), array(), 'key-1');
        $api->check_status('501');
        $api->settle('501', '1.00');
        $api->find_customers('ref');
        $api->create_customer(array('first_name' => 'Ada'), 'key-3');
        $api->find_products('ref');
        $api->get_product('prod_a');
        $api->mandate_action('uid', 'pause');
        $api->mandate_status('uid');

        $this->assertGreaterThanOrEqual(9, count($GLOBALS['paylink_test']['http']));

        foreach ($GLOBALS['paylink_test']['http'] as $call) {
            $this->assertSame('en', $call['args']['headers']['Accept-Language'], $call['url']);
        }
    }
}
