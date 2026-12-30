<?php
/**
 * The merchant is warned when the webhook URL cannot be delivered: the server delivers only to a
 * public https URL and does not follow redirects.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Webhook URL warnings.
 */
class WebhookUrlNoticeTest extends GatewayTestCase {

    /**
     * An https site with matching addresses has nothing to warn about.
     */
    public function test_an_https_site_with_matching_addresses_has_no_warning() {
        $this->assertSame(array(), $this->gateway()->webhook_url_warnings());
    }

    /**
     * A site that is not https is told its webhooks will not arrive.
     */
    public function test_a_site_that_is_not_https_is_warned() {
        $GLOBALS['paylink_test']['home'] = 'http://shop.test';
        $GLOBALS['paylink_test']['site'] = 'http://shop.test';

        $warnings = $this->gateway()->webhook_url_warnings();

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('not https', $warnings[0]);
    }

    /**
     * Site and WordPress addresses that differ are warned about as a likely redirect.
     */
    public function test_addresses_that_differ_in_host_are_warned_as_a_likely_redirect() {
        $GLOBALS['paylink_test']['home'] = 'https://shop.test';
        $GLOBALS['paylink_test']['site'] = 'https://www.shop.test';

        $warnings = $this->gateway()->webhook_url_warnings();

        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('redirected', $warnings[0]);
    }
}
