<?php
/**
 * Prices go to GetPayIn as integers in hundredths (the minor unit of a two-decimal currency), with no float drift.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Conversion of a WooCommerce amount to minor units.
 */
class MoneyTest extends TestCase {

    /**
     * Amounts and the minor units they stand for.
     *
     * @return array
     */
    public function exact_amounts() {
        return array(
            '123.45 is 12345'              => array('123.45', 'EGP', 12345),
            '0.10 is 10'                   => array('0.10', 'USD', 10),
            '0.1 is 10'                    => array('0.1', 'USD', 10),
            'a whole number'               => array('100', 'EUR', 10000),
            'an integer'                   => array(7, 'EGP', 700),
            'zero'                         => array('0.00', 'EGP', 0),
            'a float without drift'        => array(0.1 + 0.2, 'EGP', 30),
            '19.99 as a float'             => array(19.99, 'USD', 1999),
            '1.005 as a float is not exact' => array(1.005, 'USD', null),
            'trailing zeros'               => array('12.500', 'EGP', 1250),
            'lowercase currency code'      => array('5.5', 'usd', 550),
            'the largest price'            => array('9999999999.99', 'EGP', 999999999999),
        );
    }

    /**
     * An amount converts to the exact minor units.
     *
     * @dataProvider exact_amounts
     * @param mixed    $amount   Amount.
     * @param string   $currency Currency.
     * @param int|null $minor    Expected minor units.
     */
    public function test_an_amount_converts_exactly($amount, $currency, $minor) {
        $this->assertSame($minor, Paylink_Money::to_minor($amount, $currency));
    }

    /**
     * Amounts that have no exact value in the currency have no conversion, and neither has any
     * amount in a currency without exactly two decimals.
     *
     * @return array
     */
    public function inexact_amounts() {
        return array(
            'three decimals in a two-decimal currency' => array('1.005', 'USD'),
            'decimals in a zero-decimal currency'      => array('1.5', 'JPY'),
            'a zero-decimal currency'                  => array('1500', 'JPY'),
            'a three-decimal currency'                 => array('1.234', 'KWD'),
            'a three-decimal currency, padded'         => array('1.2', 'KWD'),
            'negative'                                 => array('-1.00', 'USD'),
            'text'                                     => array('abc', 'USD'),
            'empty'                                    => array('', 'USD'),
            'scientific notation'                      => array('1.0E-5', 'USD'),
            'over the largest price'                   => array('10000000000.00', 'EGP'),
            'null'                                     => array(null, 'EGP'),
        );
    }

    /**
     * An amount with no exact value has no conversion.
     *
     * @dataProvider inexact_amounts
     * @param mixed  $amount   Amount.
     * @param string $currency Currency.
     */
    public function test_an_amount_with_no_exact_value_has_no_conversion($amount, $currency) {
        $this->assertNull(Paylink_Money::to_minor($amount, $currency));
    }

    /**
     * Decimals of the minor unit per currency.
     */
    public function test_decimals_of_the_minor_unit() {
        $this->assertSame(2, Paylink_Money::decimals('EGP'));
        $this->assertSame(0, Paylink_Money::decimals('JPY'));
        $this->assertSame(3, Paylink_Money::decimals('KWD'));
    }
}
