<?php
/**
 * The references of customers and products carry an id of the store.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Two stores of one GetPayIn company must not name the same customer or product.
 */
class SiteReferenceTest extends TestCase {

    /**
     * Reset the recorded calls and the options.
     *
     * @return void
     */
    protected function setUp(): void {
        paylink_test_reset();
    }

    /**
     * References are the store id, the kind and the WordPress id.
     */
    public function test_references_carry_the_store_id() {
        $this->assertMatchesRegularExpression('/^wc_[a-z0-9]{8}_user_42$/', Paylink_Customers::reference(42));
        $this->assertMatchesRegularExpression('/^wc_[a-z0-9]{8}_product_15$/', Paylink_Products::reference(15));
    }

    /**
     * The id is made once and kept in an option, so every later reference uses it.
     */
    public function test_the_store_id_is_made_once() {
        $first = Paylink_Customers::reference(42);

        $this->assertSame($first, Paylink_Customers::reference(42));
        $this->assertSame(Paylink_Site::prefix(), substr(Paylink_Products::reference(15), 0, strlen(Paylink_Site::prefix())));
        $this->assertSame('wc_' . $GLOBALS['paylink_test']['options'][Paylink_Site::OPTION], Paylink_Site::prefix());
    }

    /**
     * The id is read on every request, so its row is written autoloaded, and the cached list of
     * autoloaded rows is dropped so the next read sees it.
     */
    public function test_the_store_id_is_written_autoloaded() {
        Paylink_Site::prefix();

        $this->assertSame('yes', $GLOBALS['paylink_test']['autoload'][Paylink_Site::OPTION]);
        $this->assertContains('options:alloptions', $GLOBALS['paylink_test']['cache_deletes']);
    }

    /**
     * Two stores get two ids, so the same user id is not the same reference.
     */
    public function test_two_stores_do_not_share_references() {
        $one = Paylink_Customers::reference(42);
        paylink_test_reset();
        $two = Paylink_Customers::reference(42);

        $this->assertNotSame($one, $two);
    }

    /**
     * A request that makes its id after another request already saved one uses the saved id
     * and does not overwrite it.
     */
    public function test_a_second_first_request_uses_the_id_the_first_saved() {
        $GLOBALS['wpdb']->race = function () {
            $GLOBALS['paylink_test']['options'][Paylink_Site::OPTION] = 'abcd1234';
        };

        $this->assertSame('wc_abcd1234', Paylink_Site::prefix());
        $this->assertSame('abcd1234', $GLOBALS['paylink_test']['options'][Paylink_Site::OPTION]);
        $this->assertSame('wc_abcd1234', Paylink_Site::prefix());
    }

    /**
     * An id that is not eight lowercase letters or digits is replaced by a new one.
     */
    public function test_a_malformed_stored_id_is_replaced() {
        $GLOBALS['paylink_test']['options'][Paylink_Site::OPTION] = 'BAD';

        $first = Paylink_Site::prefix();

        $this->assertMatchesRegularExpression('/^wc_[a-z0-9]{8}$/', $first);
        $this->assertSame($first, Paylink_Site::prefix());
    }
}
