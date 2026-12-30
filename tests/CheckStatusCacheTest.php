<?php
/**
 * The status check is cached per invoice for a short time.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Repeated status checks must not each reach GetPayIn.
 */
class CheckStatusCacheTest extends TestCase {

    /**
     * Reset the recorded calls and the transients.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
    }

    /**
     * The API client.
     *
     * @return Paylink_Api
     */
    private function api() {
        return new Paylink_Api('https://pay.example.test', 'pub', 'test-hash-token');
    }

    /**
     * Queue a status answer.
     *
     * @param string $paid_status Paid status.
     * @param int    $code        HTTP status.
     * @return void
     */
    private function answer($paid_status, $code = 200) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => json_encode(array('success' => $code === 200, 'data' => array('invoice_id' => 501, 'paid_status' => $paid_status))));
    }

    /**
     * Asking again for the same invoice within the minute makes no new request.
     */
    public function test_a_repeat_check_is_answered_from_the_cache() {
        $api = $this->api();
        $this->answer('UNPAID');

        $first  = $api->check_status('501');
        $second = $api->check_status('501');

        $this->assertCount(1, $GLOBALS['paylink_test']['http']);
        $this->assertSame($first, $second);
        $this->assertSame('UNPAID', $second['data']['paid_status']);
    }

    /**
     * Another invoice is asked about.
     */
    public function test_another_invoice_is_not_answered_from_the_cache() {
        $api = $this->api();
        $this->answer('UNPAID');
        $this->answer('PAID');
        $api->check_status('501');
        $api->check_status('502');

        $this->assertCount(2, $GLOBALS['paylink_test']['http']);
    }

    /**
     * An answer that failed is not kept, so the next check asks again.
     */
    public function test_a_failed_check_is_not_cached() {
        $api = $this->api();
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 503, 'body' => '');
        $this->answer('PAID');

        $this->assertEmpty($api->check_status('501')['ok']);
        $this->assertSame('PAID', $api->check_status('501')['data']['paid_status']);
        $this->assertCount(2, $GLOBALS['paylink_test']['http']);
    }

    /**
     * The answer is kept for sixty seconds.
     */
    public function test_the_answer_is_kept_for_about_a_minute() {
        $this->assertSame(60, Paylink_Api::CHECK_STATUS_CACHE_TTL);
    }
}
