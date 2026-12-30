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
     * A write clears only its own name from the `notoptions` cache, leaves the names of other
     * options in it, and writes the cache back only when its own name was there.
     */
    public function test_a_write_clears_only_its_own_name_from_notoptions() {
        $GLOBALS['paylink_test']['cache']['options:notoptions'] = array('paylink_lock_7' => true, 'other_option' => true);

        Paylink_Lock::acquire('paylink_lock_7', 60);

        $this->assertSame(array('other_option' => true), $GLOBALS['paylink_test']['cache']['options:notoptions']);
        $this->assertNotContains('options:notoptions', $GLOBALS['paylink_test']['cache_deletes']);

        $GLOBALS['paylink_test']['cache_sets'] = array();
        Paylink_Lock::acquire('paylink_lock_8', 60);

        $this->assertSame(array(), $GLOBALS['paylink_test']['cache_sets']);
        $this->assertSame(array('other_option' => true), $GLOBALS['paylink_test']['cache']['options:notoptions']);
    }

    /**
     * The store id is read before it exists, so its name sits in `notoptions`; making it clears
     * that name, and a read afterward finds the row.
     */
    public function test_the_store_id_clears_its_notoptions_name() {
        $GLOBALS['paylink_test']['cache']['options:notoptions'] = array(Paylink_Site::OPTION => true, 'other_option' => true);

        $prefix = Paylink_Site::prefix();

        $this->assertSame(array('other_option' => true), $GLOBALS['paylink_test']['cache']['options:notoptions']);
        $this->assertSame($prefix, Paylink_Site::prefix());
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
