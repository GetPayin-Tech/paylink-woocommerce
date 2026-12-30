<?php
/**
 * Amounts in minor units.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Converts a WooCommerce amount to the integer units GetPayIn stores prices in.
 *
 * Products are sent only for currencies with exactly two decimals, so an amount in any other
 * currency has no conversion, and the order is sent as a single amount instead.
 *
 * The conversion is made on the decimal text of the amount, never with float arithmetic, so
 * 19.99 is 1999 and 0.1 + 0.2 is 30. An amount that has no exact value in the currency (more
 * decimals than the currency has, a negative or a non-numeric one) has no conversion at all.
 */
class Paylink_Money {

    /**
     * The largest price GetPayIn accepts, in minor units.
     */
    const MAX_MINOR = 999999999999;

    /**
     * Currencies without a minor unit (ISO 4217 exponent 0).
     *
     * @var string[]
     */
    const ZERO_DECIMALS = array('BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF');

    /**
     * Currencies whose minor unit is a thousandth (ISO 4217 exponent 3).
     *
     * @var string[]
     */
    const THREE_DECIMALS = array('BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND');

    /**
     * Decimals of a currency's minor unit.
     *
     * @param string $currency ISO 4217 code.
     * @return int
     */
    public static function decimals($currency) {
        $currency = strtoupper((string) $currency);

        if (in_array($currency, self::ZERO_DECIMALS, true)) {
            return 0;
        }

        return in_array($currency, self::THREE_DECIMALS, true) ? 3 : 2;
    }

    /**
     * An amount in the currency's minor units, or null when it has no exact value there or the
     * currency does not have exactly two decimals.
     *
     * @param string|int|float $amount   Amount in major units, for example "123.45".
     * @param string           $currency ISO 4217 code.
     * @return int|null
     */
    public static function to_minor($amount, $currency) {
        $decimals = self::decimals($currency);

        if ($decimals !== 2) {
            return null;
        }

        if (is_float($amount)) {
            $text = sprintf('%.' . ($decimals + 6) . 'F', $amount);
        } elseif (is_int($amount) || is_string($amount)) {
            $text = trim((string) $amount);
        } else {
            return null;
        }

        if (!preg_match('/^(\d+)(?:\.(\d+))?$/', $text, $match)) {
            return null;
        }

        $fraction = isset($match[2]) ? $match[2] : '';

        if (strlen($fraction) > $decimals) {
            if (trim(substr($fraction, $decimals), '0') !== '') {
                return null;
            }
            $fraction = substr($fraction, 0, $decimals);
        }

        $digits = ltrim($match[1] . str_pad($fraction, $decimals, '0'), '0');

        if ($digits === '') {
            return 0;
        }

        if (strlen($digits) > strlen((string) self::MAX_MINOR) || (int) $digits > self::MAX_MINOR) {
            return null;
        }

        return (int) $digits;
    }
}
