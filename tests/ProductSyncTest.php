<?php
/**
 * Order lines are synced to GetPayIn products and sent as items only when they are exact.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The product link of the checkout request.
 */
class ProductSyncTest extends GatewayTestCase {

    /**
     * The gateway with the setting on.
     *
     * @param bool $enabled Whether Send order lines as GetPayIn products is on.
     * @return WC_Gateway_Paylink
     */
    private function product_gateway($enabled = true) {
        $gateway                = $this->gateway();
        $gateway->send_products = $enabled;
        $gateway->send_own_urls = false;

        return $gateway;
    }

    /**
     * An order with the given lines, its total the sum of their prices unless given.
     *
     * @param array       $lines Each: array( WC_Product, quantity, line subtotal ).
     * @param string|null $total Order total, or null for the sum of the lines.
     * @return WC_Order
     */
    private function order_with(array $lines, $total = null) {
        $order = new WC_Order(7);
        $sum   = 0;

        foreach ($lines as $line) {
            $order->items[] = new WC_Order_Item_Product($line[0], $line[1], $line[2]);
            $sum           += (float) $line[2];
        }

        $order->total = $total === null ? number_format($sum, 2, '.', '') : $total;

        return $order;
    }

    /**
     * A queued API answer.
     *
     * @param int   $code HTTP status.
     * @param array $body Decoded JSON body.
     * @return void
     */
    private function queue($code, array $body) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => json_encode($body));
    }

    /**
     * A product record as GetPayIn returns it.
     *
     * @param string $id       Id.
     * @param int    $price    Price in minor units.
     * @param int    $wc_id    WooCommerce id.
     * @param array  $override Fields that differ.
     * @return array
     */
    private function record($id, $price, $wc_id, array $override = array()) {
        return array_merge(array('id' => $id, 'name' => 'Coffee beans', 'price' => $price, 'currency' => 'EGP', 'images' => array(), 'external_reference' => Paylink_Products::reference($wc_id)), $override);
    }

    /**
     * Requests recorded so far, as method and path.
     *
     * @return string[]
     */
    private function calls() {
        return array_map(static function ($call) {
            return $call['method'] . ' ' . parse_url($call['url'], PHP_URL_PATH);
        }, $GLOBALS['paylink_test']['http']);
    }

    /**
     * Cache key of the test environment.
     *
     * @return string
     */
    private function meta_key() {
        return Paylink_Products::META_PREFIX . substr(hash('sha256', 'test-public-token'), 0, 10);
    }

    /**
     * With the setting off nothing changes: no request, the title and amount go out.
     */
    public function test_the_setting_is_off_by_default() {
        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(false), 'build_checkout_fields', array($order));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame('100.00', $fields['signed']['order_amount']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * A new product is looked up and created in minor units, in the order currency, with its
     * https images only, and sent as the last signed field in place of title and amount.
     */
    public function test_a_line_is_created_as_a_product_and_sent_as_items() {
        $GLOBALS['paylink_test']['attachments'] = array(31 => 'https://cdn.shop.test/a.png', 32 => 'http://cdn.shop.test/insecure.png', 33 => 'https://cdn.shop.test/c.png');
        $product              = new WC_Product(15, 'Coffee beans');
        $product->image_id    = 31;
        $product->gallery_ids = array(32, 33, 31);

        $this->queue(200, array('success' => true, 'data' => array()));
        $this->queue(201, array('success' => true, 'data' => $this->record('prod_a', 12345, 15)));

        $order  = $this->order_with(array(array($product, 2, '246.90')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products', 'POST /api/v2/integration/products'), $this->calls());
        $this->assertSame(array(array('product_id' => 'prod_a', 'quantity' => 2)), $fields['signed']['items']);
        $this->assertSame('items', array_key_last($fields['signed']));
        $this->assertArrayNotHasKey('order_title', $fields['signed']);
        $this->assertArrayNotHasKey('order_amount', $fields['signed']);
        $this->assertSame('EGP', $fields['signed']['currency']);

        $body = json_decode($GLOBALS['paylink_test']['http'][1]['args']['body'], true);

        $this->assertSame(12345, $body['price']);
        $this->assertSame('EGP', $body['currency']);
        $this->assertSame(Paylink_Products::reference(15), $body['external_reference']);
        $this->assertSame(array('https://cdn.shop.test/a.png', 'https://cdn.shop.test/c.png'), $body['images']);
        $this->assertLessThanOrEqual(64, strlen($GLOBALS['paylink_test']['http'][1]['args']['headers']['Idempotency-Key']));
    }

    /**
     * Prices go out as integer minor units: 123.45 is 12345 and 0.10 is 10.
     */
    public function test_prices_are_sent_in_minor_units() {
        $this->queue(200, array('data' => array()));
        $this->queue(201, array('data' => $this->record('prod_a', 12345, 15)));
        $this->queue(200, array('data' => array()));
        $this->queue(201, array('data' => $this->record('prod_b', 10, 16)));

        $order = $this->order_with(array(array(new WC_Product(15), 1, '123.45'), array(new WC_Product(16, 'Tea'), 1, '0.10')));
        $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(12345, json_decode($GLOBALS['paylink_test']['http'][1]['args']['body'], true)['price']);
        $this->assertSame(10, json_decode($GLOBALS['paylink_test']['http'][3]['args']['body'], true)['price']);
    }

    /**
     * A currency without exactly two decimals is never sent as items; no product is looked up or created and the amount goes out.
     */
    public function test_a_currency_without_two_decimals_is_sent_as_an_amount() {
        foreach (array(array('JPY', '1500'), array('KWD', '1.500')) as $case) {
            paylink_test_reset();

            $order           = $this->order_with(array(array(new WC_Product(15), 1, $case[1])), $case[1]);
            $order->currency = $case[0];
            $fields          = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

            $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
            $this->assertArrayNotHasKey('items', $fields['signed']);
            $this->assertArrayHasKey('order_amount', $fields['signed']);
            $this->assertSame($case[0], $fields['signed']['currency']);
        }
    }

    /**
     * The unit price is the line's price per piece.
     */
    public function test_the_unit_price_is_the_line_price_per_piece() {
        $this->queue(200, array('data' => array()));
        $this->queue(201, array('data' => $this->record('prod_a', 333, 15)));

        $order = $this->order_with(array(array(new WC_Product(15), 3, '9.99')));
        $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(333, json_decode($GLOBALS['paylink_test']['http'][1]['args']['body'], true)['price']);
    }

    /**
     * A product synced earlier is fetched before every checkout; when its price and currency
     * are what the order needs, nothing else is sent.
     */
    public function test_a_cached_product_is_checked_and_sent_unchanged_when_it_matches() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a'), $this->calls());
        $this->assertSame('prod_a', $fields['signed']['items'][0]['product_id']);
    }

    /**
     * A product read from GetPayIn is trusted for five minutes: the next checkout makes no
     * request, and after the time has passed the product is read again.
     */
    public function test_a_product_read_from_getpayin_is_trusted_for_five_minutes() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $gateway = $this->product_gateway();
        $order   = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $this->call($gateway, 'build_checkout_fields', array($order));
        $first = $this->call($gateway, 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a'), $this->calls());
        $this->assertSame('prod_a', $first['signed']['items'][0]['product_id']);
        $this->assertSame(300, Paylink_Products::TRUST_TTL);

        $GLOBALS['paylink_test']['transients'] = array();
        $this->call($gateway, 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a', 'GET /api/v2/integration/products/prod_a'), $this->calls());
    }

    /**
     * A price patched back is trusted too, so the next checkout does not read the product.
     */
    public function test_a_patched_product_is_trusted_after_the_patch() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 5000, 15)));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $gateway = $this->product_gateway();
        $order   = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $this->call($gateway, 'build_checkout_fields', array($order));
        $this->call($gateway, 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a', 'PATCH /api/v2/integration/products/prod_a'), $this->calls());
    }

    /**
     * A price changed in the GetPayIn panel is put back before the checkout, although the local
     * cache still holds the order's price.
     */
    public function test_a_price_changed_in_getpayin_is_patched_back() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 5000, 15)));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $body = json_decode($GLOBALS['paylink_test']['http'][1]['args']['body'], true);

        $this->assertSame(array('GET /api/v2/integration/products/prod_a', 'PATCH /api/v2/integration/products/prod_a'), $this->calls());
        $this->assertSame(10000, $body['price']);
        $this->assertArrayNotHasKey('name', $body);
        $this->assertSame('prod_a', $fields['signed']['items'][0]['product_id']);
    }

    /**
     * A currency changed in the GetPayIn panel that cannot be put back sends the order with its
     * title and amount.
     */
    public function test_a_changed_currency_that_cannot_be_put_back_falls_back_to_the_amount() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15, array('currency' => 'USD'))));
        $this->queue(422, array('errors' => array('currency' => array('The selected currency is invalid.'))));

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame('100.00', $fields['signed']['order_amount']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * A product that cannot be fetched is not trusted from the cache: the order goes out with
     * its title and amount.
     */
    public function test_a_cached_product_that_cannot_be_checked_falls_back_to_the_amount() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(500, array());

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame('100.00', $fields['signed']['order_amount']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * A product deleted in GetPayIn is looked up by reference and created again.
     */
    public function test_a_product_deleted_in_getpayin_is_created_again() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(404, array('success' => false, 'message' => 'Not found.'));
        $this->queue(200, array('data' => array()));
        $this->queue(201, array('data' => $this->record('prod_b', 10000, 15)));

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a', 'GET /api/v2/integration/products', 'POST /api/v2/integration/products'), $this->calls());
        $this->assertSame('prod_b', $fields['signed']['items'][0]['product_id']);
    }

    /**
     * Images that were removed are cleared with an empty list.
     */
    public function test_removed_images_are_cleared_with_an_empty_list() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array('https://cdn.shop.test/a.png'))));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15, array('images' => array('https://cdn.shop.test/a.png')))));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $order = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array(), json_decode($GLOBALS['paylink_test']['http'][1]['args']['body'], true)['images']);
    }

    /**
     * A lost cache is rebuilt from the lookup: the product is not created a second time.
     */
    public function test_a_lost_cache_finds_the_product_by_reference() {
        $this->queue(200, array('data' => array($this->record('prod_a', 10000, 15))));

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products'), $this->calls());
        $this->assertSame('prod_a', $fields['signed']['items'][0]['product_id']);
    }

    /**
     * Shipping, a fee, a coupon or tax make the total differ, so the title and amount go out.
     */
    public function test_a_total_that_differs_from_the_lines_falls_back_without_a_request() {
        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')), '110.00');
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame('110.00', $fields['signed']['order_amount']);
        $this->assertSame('Order #7', $fields['signed']['order_title']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * A line price with no exact unit price falls back.
     *
     * @dataProvider inexact_lines
     * @param mixed  $quantity Quantity.
     * @param string $subtotal Line subtotal.
     */
    public function test_a_line_without_an_exact_unit_price_falls_back($quantity, $subtotal) {
        $order  = $this->order_with(array(array(new WC_Product(15), $quantity, $subtotal)));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * Lines that cannot be items.
     *
     * @return array
     */
    public function inexact_lines() {
        return array(
            'a fractional quantity'      => array(1.5, '15.00'),
            'a price not divisible'      => array(3, '10.00'),
            'three decimals'             => array(1, '10.005'),
            'a zero quantity'            => array(0, '0.00'),
            'more than the allowed'      => array(10001, '10001.00'),
        );
    }

    /**
     * An order without lines, or a line whose product is gone, falls back.
     */
    public function test_a_missing_product_or_no_lines_falls_back() {
        $gone              = $this->order_with(array(array(false, 1, '100.00')));
        $none              = new WC_Order(8);
        $gateway           = $this->product_gateway();

        $this->assertArrayNotHasKey('items', $this->call($gateway, 'build_checkout_fields', array($gone))['signed']);
        $this->assertArrayNotHasKey('items', $this->call($gateway, 'build_checkout_fields', array($none))['signed']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * More than fifty distinct lines fall back.
     */
    public function test_more_than_fifty_lines_fall_back() {
        $lines = array();
        for ($i = 1; $i <= 51; $i++) {
            $lines[] = array(new WC_Product($i), 1, '1.00');
        }

        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($this->order_with($lines)));

        $this->assertArrayNotHasKey('items', $fields['signed']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * Two lines of one product at one price are one item; at two prices the order falls back.
     */
    public function test_lines_of_one_product_are_merged_when_the_price_agrees() {
        $this->queue(200, array('data' => array()));
        $this->queue(201, array('data' => $this->record('prod_a', 5000, 15)));

        $product = new WC_Product(15);
        $same    = $this->order_with(array(array($product, 1, '50.00'), array($product, 2, '100.00')));
        $fields  = $this->call($this->product_gateway(), 'build_checkout_fields', array($same));

        $this->assertSame(array(array('product_id' => 'prod_a', 'quantity' => 3)), $fields['signed']['items']);

        paylink_test_reset();

        $different = $this->order_with(array(array($product, 1, '50.00'), array($product, 1, '60.00')));

        $this->assertArrayNotHasKey('items', $this->call($this->product_gateway(), 'build_checkout_fields', array($different))['signed']);
    }

    /**
     * A failed sync never blocks the checkout: the title and amount go out.
     *
     * @dataProvider failed_syncs
     * @param array $answers Queued answers as array( code, body ).
     */
    public function test_a_failed_sync_falls_back_silently(array $answers) {
        foreach ($answers as $answer) {
            $GLOBALS['paylink_test']['http_next'][] = array('code' => $answer[0], 'body' => json_encode($answer[1]));
        }

        $order  = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $fields = $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame('100.00', $fields['signed']['order_amount']);
        $this->assertArrayNotHasKey('items', $fields['signed']);
    }

    /**
     * Ways the sync can fail.
     *
     * @return array
     */
    public function failed_syncs() {
        return array(
            'lookup fails'  => array(array(array(500, array()))),
            'create refused' => array(array(array(200, array('data' => array())), array(422, array('errors' => array('currency' => array('The selected currency is invalid.')))))),
            'create without an id' => array(array(array(200, array('data' => array())), array(201, array('data' => array())))),
        );
    }

    /**
     * When GetPayIn refuses the items on init, the checkout is sent again with the title and amount.
     */
    public function test_refused_items_are_retried_with_the_title_and_amount() {
        update_post_meta(15, $this->meta_key(), array('id' => 'gone', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('gone', 10000, 15)));
        $this->queue(422, array('message' => 'invalid', 'errors' => array('items.0.product_id' => array('Product not found for this integration.'))));
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => 'x')));

        $order = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $GLOBALS['paylink_test']['orders'][] = $order;

        $result = $this->product_gateway()->process_payment(7);

        $this->assertSame('success', $result['result']);
        $this->assertStringContainsString('name="items[0][product_id]"', $GLOBALS['paylink_test']['http'][1]['args']['body']);
        $this->assertStringNotContainsString('name="order_amount"', $GLOBALS['paylink_test']['http'][1]['args']['body']);
        $this->assertStringContainsString('name="order_amount"', $GLOBALS['paylink_test']['http'][2]['args']['body']);
        $this->assertStringNotContainsString('items[', $GLOBALS['paylink_test']['http'][2]['args']['body']);
    }

    /**
     * A refusal under `currency` when items were sent counts as a refusal of the items: the
     * checkout is sent again once with the title and amount, and the cached products are dropped.
     */
    public function test_a_currency_refusal_with_items_is_retried_plain_and_drops_the_cache() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));
        $this->queue(422, array('message' => 'invalid', 'errors' => array('currency' => array('All items must be priced in the same currency.'))));
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => 'x')));

        $order = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $GLOBALS['paylink_test']['orders'][] = $order;

        $result = $this->product_gateway()->process_payment(7);

        $this->assertSame('success', $result['result']);
        $this->assertCount(3, $GLOBALS['paylink_test']['http']);
        $this->assertStringContainsString('name="order_amount"', $GLOBALS['paylink_test']['http'][2]['args']['body']);
        $this->assertSame('', (string) get_post_meta(15, $this->meta_key(), true));
    }

    /**
     * A refusal under `currency` without items is not a linked-record refusal and is not retried.
     */
    public function test_a_currency_refusal_without_items_is_not_retried() {
        $this->queue(422, array('message' => 'invalid', 'errors' => array('currency' => array('The selected currency is invalid.'))));

        $order = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $GLOBALS['paylink_test']['orders'][] = $order;

        $result = $this->product_gateway(false)->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertCount(1, $GLOBALS['paylink_test']['http']);
    }

    /**
     * Customer and items together: customer_id first, items last.
     */
    public function test_customer_id_comes_before_items() {
        $gateway                 = $this->product_gateway();
        $gateway->link_customers = true;

        update_user_meta(42, Paylink_Customers::META_PREFIX . substr(hash('sha256', 'test-public-token'), 0, 10), array('id' => 'cust_1', 'fields' => array('first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test')));
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $order              = $this->order_with(array(array(new WC_Product(15), 1, '100.00')));
        $order->customer_id = 42;
        $order->billing['first_name'] = 'Ada';
        $fields             = $this->call($gateway, 'build_checkout_fields', array($order));

        $this->assertSame(array('address', 'city', 'country', 'currency', 'customer_id', 'items'), array_keys($fields['signed']));
    }

    /**
     * A name that ends in an invisible character is trimmed as the server trims it, so the live
     * product matches and nothing is patched at every checkout.
     */
    public function test_a_name_ending_in_an_invisible_character_matches_the_live_product() {
        update_post_meta(15, $this->meta_key(), array('id' => 'prod_a', 'fields' => array('name' => 'Coffee beans', 'price' => '10000', 'currency' => 'EGP', 'images' => array())));
        $this->queue(200, array('data' => $this->record('prod_a', 10000, 15)));

        $order = $this->order_with(array(array(new WC_Product(15, "Coffee beans\u{200B}"), 1, '100.00')));
        $this->call($this->product_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame(array('GET /api/v2/integration/products/prod_a'), $this->calls());
    }

    /**
     * A name cut to the limit is trimmed again, so it does not end in a space the server drops.
     */
    public function test_a_cut_name_does_not_end_in_a_space() {
        $product = new WC_Product(15, str_repeat('a', 189) . ' b');
        $item    = new WC_Order_Item_Product($product, 1, '10.00');
        $gateway = $this->product_gateway();
        $name    = $this->call($this->call($gateway, 'products', array()), 'name', array($product, $item));

        $this->assertSame(str_repeat('a', 189), $name);
    }
}
