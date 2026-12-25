<?php
/**
 * Values are trimmed the way GetPayIn trims them: whitespace plus the
 * invisible characters, at both ends, and a value of only those is empty.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Trimming in the signer and wherever a value is cleaned.
 */
class TrimTest extends GatewayTestCase {

    /**
     * The characters PHP's trim leaves alone and the server removes.
     *
     * @return array
     */
    public function invisible() {
        return array(
            'no-break space'       => array("\xC2\xA0"),
            'left-to-right mark'   => array("\xE2\x80\x8E"),
            'right-to-left mark'   => array("\xE2\x80\x8F"),
            'arabic letter mark'   => array("\xD8\x9C"),
            'zero-width space'     => array("\xE2\x80\x8B"),
            'byte order mark'      => array("\xEF\xBB\xBF"),
            'ideographic space'    => array("\xE3\x80\x80"),
            'ordinary whitespace'  => array(" \t\n"),
        );
    }

    /**
     * The signer trims both ends.
     *
     * @dataProvider invisible
     *
     * @param string $char Character.
     */
    public function test_the_signer_trims_both_ends($char) {
        $this->assertSame('Ada', Paylink_Signature::trim($char . $char . 'Ada' . $char));
        $this->assertSame('a b', Paylink_Signature::trim($char . 'a b' . $char));
        $this->assertSame('', Paylink_Signature::trim($char . $char));
    }

    /**
     * An all-blank value is signed as empty, in both versions, and sent as empty.
     *
     * @dataProvider invisible
     *
     * @param string $char Character.
     */
    public function test_a_blank_value_is_signed_and_sent_as_empty($char) {
        $signed = Paylink_Signature::sign_request(array('invoice_id' => $char . '501' . $char, 'note' => $char), 'secret', 'op');

        $this->assertSame(array('invoice_id' => '501', 'note' => ''), $signed['fields']);
        $this->assertSame(Paylink_Signature::v1(array('501', ''), 'secret'), $signed['signature']);
        $this->assertSame(Paylink_Signature::v2('request', array('invoice_id' => '501', 'note' => ''), 'secret', 'op'), $signed['signature_v2']);
    }

    /**
     * A character in the middle stays, and invalid UTF-8 falls back to plain trim.
     */
    public function test_the_middle_is_kept_and_bad_utf8_does_not_fail() {
        $this->assertSame("a\xE2\x80\x8Bb", Paylink_Signature::trim("a\xE2\x80\x8Bb"));
        $this->assertSame("\xFF", Paylink_Signature::trim(" \xFF "));
    }

    /**
     * The gateway cleans checkout values the same way.
     *
     * @dataProvider invisible
     *
     * @param string $char Character.
     */
    public function test_the_gateway_cleans_field_values_like_the_server($char) {
        $gateway = $this->gateway();

        $this->assertSame('Ada', $this->call($gateway, 'normalize_field', array($char . 'Ada' . $char)));
        $this->assertSame('', $this->call($gateway, 'normalize_field', array($char)));
    }

    /**
     * The subscriptions layer cleans values the same way.
     *
     * @dataProvider invisible
     *
     * @param string $char Character.
     */
    public function test_the_subscriptions_layer_cleans_field_values_like_the_server($char) {
        $subscriptions = (new ReflectionClass('Paylink_Subscriptions'))->newInstanceWithoutConstructor();

        $this->assertSame('Ada', $this->call($subscriptions, 'clean', array($char . 'Ada' . $char)));
        $this->assertSame('', $this->call($subscriptions, 'clean', array($char)));
    }

    /**
     * A reference with invisible edges is compared as the server trims it.
     */
    public function test_a_reference_with_invisible_edges_still_matches_its_order() {
        $order = new WC_Order(10);

        $this->assertTrue($this->call($this->gateway(), 'reference_matches', array($order, "\xE2\x80\x8E10\xE2\x80\x8F")));
    }
}
