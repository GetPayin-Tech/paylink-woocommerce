<?php
/**
 * Which cached copies a direct write to the options table drops.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The `alloptions` cache is dropped only for an autoloaded row.
 */
class OptionsCacheTest extends GatewayTestCase {

    /**
     * Reset the options, the recorded cache calls and any race.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();
        $GLOBALS['wpdb']->race = null;
    }

    /**
     * A lock row is not autoloaded, so taking, taking over and releasing a lock leave `alloptions` alone.
     */
    public function test_a_lock_does_not_clear_the_alloptions_cache() {
        $token = Paylink_Lock::acquire('paylink_lock_7', 60);
        $GLOBALS['paylink_test']['options']['paylink_lock_8'] = (time() - 5) . ':dead';
        Paylink_Lock::acquire('paylink_lock_8', 60);
        Paylink_Lock::release('paylink_lock_7', $token);

        $this->assertContains('options:paylink_lock_7', $GLOBALS['paylink_test']['cache_deletes']);
        $this->assertNotContains('options:alloptions', $GLOBALS['paylink_test']['cache_deletes']);
    }

    /**
     * A row that is autoloaded still drops `alloptions`, whichever statement wrote it.
     */
    public function test_an_autoloaded_row_clears_the_alloptions_cache() {
        foreach (array(
            static function () {
                Paylink_Options::add_once('paylink_demo', 'a', 'yes');
            },
            static function () {
                Paylink_Options::swap('paylink_demo', 'a', 'b', 'yes');
            },
            static function () {
                Paylink_Options::delete_if('paylink_demo', 'b', 'yes');
            },
        ) as $write) {
            $GLOBALS['paylink_test']['cache_deletes'] = array();
            $write();

            $this->assertContains('options:alloptions', $GLOBALS['paylink_test']['cache_deletes']);
        }
    }
}
