<?php
/**
 * The product endpoints and `items` on init: golden signatures and request shapes.
 *
 * The expected signatures are not produced by the plugin. Each is the HMAC-SHA256 of the text
 * GetPayIn signs for the operation (the `images.N` and `items.N.field` lines, sorted by name
 * in byte order), computed by a separate script over hand-written text. The example with the
 * hash token `secret` is the one in GetPayIn's signing examples.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Product requests and items of the API client.
 */
class ProductEndpointsTest extends TestCase {

    const KEY  = 'test-hash-token';
    const URLS = array('redirection_url' => 'https://shop.test/?wc-api=paylink_return', 'webhook_url' => 'https://shop.test/?wc-api=paylink_webhook');

    /**
     * Reset the recorded calls.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
    }

    /**
     * An API client.
     *
     * @param string $key Hash token.
     * @return Paylink_Api
     */
    private function api($key = self::KEY) {
        return new Paylink_Api('https://pay.example.test', 'pub', $key);
    }

    /**
     * The decoded JSON body of the last request.
     *
     * @return array
     */
    private function body() {
        $calls = $GLOBALS['paylink_test']['http'];

        return json_decode(end($calls)['args']['body'], true);
    }

    /**
     * The form fields of the last multipart request, by the name they are sent under.
     *
     * @return array
     */
    private function multipart() {
        $calls = $GLOBALS['paylink_test']['http'];
        preg_match_all('/name="([^"]+)"\r\n\r\n(.*?)\r\n--/s', end($calls)['args']['body'], $matches, PREG_SET_ORDER);

        $fields = array();
        foreach ($matches as $match) {
            $fields[$match[1]] = $match[2];
        }

        return $fields;
    }

    /**
     * The lookup by reference is signed with the page and the reference.
     */
    public function test_products_index_signs_page_and_reference() {
        $this->api()->find_products('wc_product_15');

        parse_str((string) parse_url($GLOBALS['paylink_test']['http'][0]['url'], PHP_URL_QUERY), $query);

        $this->assertSame('v38Enk9M9lTdtGfv6ubah15PFNmN433otWrlwjhrtwQ=', $query['signature_v2']);
    }

    /**
     * Each image signs as its own line by position; the price goes out as a JSON integer and
     * the images as a list.
     */
    public function test_products_store_signs_images_by_position() {
        $this->api()->create_product(
            array('name' => 'Coffee beans', 'price' => '12345', 'currency' => 'EGP', 'images' => array('https://cdn.shop.test/a.png', 'https://cdn.shop.test/b.png'), 'external_reference' => 'wc_product_15'),
            'wc_product_15_x'
        );

        $body = $this->body();

        $this->assertSame(12345, $body['price']);
        $this->assertSame(array('https://cdn.shop.test/a.png', 'https://cdn.shop.test/b.png'), $body['images']);
        $this->assertSame('JwEr4QKUfdNOMZ1YJYVM1reIuMMl/i3hQ5m95wxc/OI=', $body['signature_v2']);
        $this->assertSame('wc_product_15_x', $GLOBALS['paylink_test']['http'][0]['args']['headers']['Idempotency-Key']);
    }

    /**
     * A product without images signs no images line.
     */
    public function test_products_store_without_images_signs_no_images_line() {
        $this->api()->create_product(array('name' => 'Tea', 'price' => '10', 'currency' => 'EGP', 'external_reference' => 'wc_product_15'), 'k');

        $body = $this->body();

        $this->assertSame(10, $body['price']);
        $this->assertArrayNotHasKey('images', $body);
        $this->assertSame('WZRNZx7xnvPKpqP7wXsxQm6fKWfSgzghpHf0HMFhRtg=', $body['signature_v2']);
    }

    /**
     * An empty images list clears the images and signs as `images=`.
     */
    public function test_products_update_with_empty_images_signs_an_empty_line() {
        $this->api()->update_product('6f1c2a9b8d3e4', array('name' => 'Coffee beans 2', 'images' => array()));

        $body = $this->body();

        $this->assertSame('PATCH', $GLOBALS['paylink_test']['http'][0]['method']);
        $this->assertSame('https://pay.example.test/api/v2/integration/products/6f1c2a9b8d3e4', $GLOBALS['paylink_test']['http'][0]['url']);
        $this->assertSame(array(), $body['images']);
        $this->assertArrayNotHasKey('product', $body);
        $this->assertSame('AksS8txSwdtQMeekcMOjalqPNpMD0KDx5HfYXjR5Z2o=', $body['signature_v2']);
    }

    /**
     * Fetching a product signs its id under the show operation and sends it only in the URL.
     */
    public function test_products_show_signs_the_id_and_sends_it_in_the_path() {
        $this->api()->get_product('6f1c2a9b8d3e4');

        $sent = $GLOBALS['paylink_test']['http'][0];
        parse_str((string) parse_url($sent['url'], PHP_URL_QUERY), $query);

        $this->assertSame('GET', $sent['method']);
        $this->assertSame('/api/v2/integration/products/6f1c2a9b8d3e4', parse_url($sent['url'], PHP_URL_PATH));
        $this->assertSame(array('token', 'signature_v2'), array_keys($query));
        $this->assertSame(Paylink_Signature::v2('request', array('product' => '6f1c2a9b8d3e4'), self::KEY, 'integration.v2.products.show'), $query['signature_v2']);
    }

    /**
     * GetPayIn's documented example: init with two items under the hash token `secret`.
     */
    public function test_the_documented_items_example_signs_the_same_in_both_versions() {
        $this->api('secret')->create_checkout(array(
            'first_name' => 'John',
            'last_name'  => 'Doe',
            'email'      => 'john.doe@example.com',
            'items'      => array(array('product_id' => '8c3f1e7a2b9d4', 'quantity' => 2), array('product_id' => '5d2a9c7e1f3b8', 'quantity' => 1)),
        ));

        $fields = $this->multipart();

        $this->assertSame('i/GTUIxg18s6oaokyca3IOQVAFe1t6jBJW1ZNoQQ68E=', $fields['signature']);
        $this->assertSame('LRisETO/0rqspAndS0Gezem/0cs8VouuB8Vc/ZazrPE=', $fields['signature_v2']);
    }

    /**
     * Three items sign after the URLs; the body names them items[N][field].
     */
    public function test_three_items_sign_after_the_urls_and_are_sent_as_bracketed_fields() {
        $this->api()->create_checkout(array_merge(
            array('address' => '1 Main St', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'),
            self::URLS,
            array('items' => array(array('product_id' => '8c3f1e7a2b9d4', 'quantity' => 2), array('product_id' => '5d2a9c7e1f3b8', 'quantity' => 1), array('product_id' => 'p3', 'quantity' => 3)))
        ));

        $fields = $this->multipart();

        $this->assertSame('8c3f1e7a2b9d4', $fields['items[0][product_id]']);
        $this->assertSame('3', $fields['items[2][quantity]']);
        $this->assertArrayNotHasKey('items.0.product_id', $fields);
        $this->assertArrayNotHasKey('order_title', $fields);
        $this->assertSame('DmRgbcYHKlN7BDJVWLdEmxHHKq/ZNiFMuLKkmcSPxFw=', $fields['signature']);
        $this->assertSame('YcExrdUsembjcB82VXAZ5MnO4NIndk61OD9KZyeGCGk=', $fields['signature_v2']);
    }

    /**
     * Twelve items pin the byte-order sort of version 2 (items.10 sorts before items.2) and the
     * list order of version 1.
     */
    public function test_twelve_items_pin_the_byte_order_sort() {
        $items = array();
        for ($i = 0; $i < 12; $i++) {
            $items[] = array('product_id' => 'p' . $i, 'quantity' => $i + 1);
        }

        $this->api()->create_checkout(array_merge(
            array('address' => '1 Main St', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'),
            self::URLS,
            array('items' => $items)
        ));

        $fields = $this->multipart();

        $this->assertSame('p11', $fields['items[11][product_id]']);
        $this->assertSame('n0d1JoGrOKETI9mROeStbojQTB4+3VxDW6YHM9p+I9k=', $fields['signature']);
        $this->assertSame('I+ZBpV/mcS+kC+38L8omiXwA+Dx0rwZGMOFNo/dL00s=', $fields['signature_v2']);
    }

    /**
     * With a customer and items, version 1 appends customer_id and then the items.
     */
    public function test_customer_id_signs_before_items_in_version_1() {
        $this->api()->create_checkout(array_merge(
            array('address' => '1 Main St', 'city' => 'Cairo', 'country' => 'EG', 'currency' => 'EGP'),
            self::URLS,
            array('customer_id' => '8a2b4c6d8e0f1', 'items' => array(array('product_id' => '8c3f1e7a2b9d4', 'quantity' => 2)))
        ));

        $fields = $this->multipart();

        $this->assertSame('vuvEbvVm69DhBbCho7ckrxn33+J5drVFE01da381ZxQ=', $fields['signature']);
        $this->assertSame('sSepb7C0gnPKsHuqAUZ5AaG7ndS0RVt0S9+zPH8VbRo=', $fields['signature_v2']);
    }
}
