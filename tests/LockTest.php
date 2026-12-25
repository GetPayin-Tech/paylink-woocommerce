<?php
/**
 * The lock of a checkout and of a 3-D Secure return cannot be taken twice.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Paylink_Lock is one INSERT IGNORE, a conditional UPDATE for a dead lock, and a conditional
 * DELETE for the release.
 */
class LockTest extends GatewayTestCase {

    /**
     * Reset the options and any race.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['wpdb']->race = null;
    }

    /**
     * The first request gets the lock and the second does not, even when the second read the
     * row as absent: the insert itself decides.
     */
    public function test_two_requests_cannot_both_take_the_lock() {
        $first = Paylink_Lock::acquire('paylink_lock_7', 60);

        $this->assertNotSame('', $first);
        $this->assertSame('', Paylink_Lock::acquire('paylink_lock_7', 60));
    }

    /**
     * Two requests that both found the lock free still cannot both get it: the one that
     * writes second is refused by the database.
     */
    public function test_a_request_that_loses_the_race_does_not_get_the_lock() {
        $other = '';
        $GLOBALS['wpdb']->race = function () use (&$other) {
            $other = Paylink_Lock::acquire('paylink_lock_7', 60);
        };

        $mine = Paylink_Lock::acquire('paylink_lock_7', 60);

        $this->assertNotSame($mine === '', $other === '');
    }

    /**
     * Only the owner's token releases the lock.
     */
    public function test_only_the_owner_releases_the_lock() {
        $token = Paylink_Lock::acquire('paylink_lock_7', 60);

        Paylink_Lock::release('paylink_lock_7', '1:not-the-owner');
        $this->assertArrayHasKey('paylink_lock_7', $GLOBALS['paylink_test']['options']);

        Paylink_Lock::release('paylink_lock_7', $token);
        $this->assertArrayNotHasKey('paylink_lock_7', $GLOBALS['paylink_test']['options']);
        $this->assertNotSame('', Paylink_Lock::acquire('paylink_lock_7', 60));
    }

    /**
     * A lock whose expiry has passed (a request that died) can be taken over, and two requests
     * that find it dead cannot both take it over.
     */
    public function test_a_dead_lock_is_taken_over_by_one_request() {
        $GLOBALS['paylink_test']['options']['paylink_lock_7'] = (time() - 5) . ':dead';
        $other = '';
        $GLOBALS['wpdb']->race = function () use (&$other) {
            $other = Paylink_Lock::acquire('paylink_lock_7', 60);
        };

        $mine = Paylink_Lock::acquire('paylink_lock_7', 60);

        $this->assertNotSame($mine === '', $other === '');
    }

    /**
     * The lock outlasts a request that waits the full 30 second timeout.
     */
    public function test_the_lock_lasts_longer_than_the_request_timeout() {
        $this->assertGreaterThan(30, WC_Gateway_Paylink::PROCESS_LOCK_TTL);

        Paylink_Lock::acquire('paylink_lock_7', WC_Gateway_Paylink::PROCESS_LOCK_TTL);
        $expires = (int) $GLOBALS['paylink_test']['options']['paylink_lock_7'];

        $this->assertGreaterThanOrEqual(time() + 59, $expires);
    }

    /**
     * A checkout that finds the order's lock held creates no invoice, and the lock is released
     * after a checkout that ran, also when it failed.
     */
    public function test_a_checkout_respects_and_releases_the_lock() {
        $order = new WC_Order(7);
        $GLOBALS['paylink_test']['orders'][] = $order;
        $GLOBALS['paylink_test']['options']['paylink_lock_7'] = (time() + 60) . ':held';

        $result = $this->gateway()->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);

        unset($GLOBALS['paylink_test']['options']['paylink_lock_7']);
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 500, 'body' => '');
        $this->gateway()->process_payment(7);

        $this->assertArrayNotHasKey('paylink_lock_7', $GLOBALS['paylink_test']['options']);
    }
}
