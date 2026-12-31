<?php
/**
 * The health report says only whether each Hash Token is set.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Token fields of the health report.
 */
class DiagnosticsTest extends GatewayTestCase {

    /**
     * A Hash Token that is set is reported as true and one that is not as false, with no characters of it.
     */
    public function test_the_health_report_says_only_whether_each_hash_token_is_set() {
        $gateway = $this->gateway(array('hash_token' => 'testhashtoken-abcdef123456', 'live_hash_token' => '', 'public_token' => 'pub-test-1234567890'));

        $tokens = $this->call($gateway, 'health_tokens');

        $this->assertTrue($tokens['test_hash']);
        $this->assertFalse($tokens['live_hash']);

        $this->assertSame('{"test_hash":true,"live_hash":false}', json_encode(array_intersect_key($tokens, array('test_hash' => 1, 'live_hash' => 1))));
    }
}
