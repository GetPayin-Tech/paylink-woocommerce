<?php
/**
 * A lock that two requests cannot both take.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A lock kept in an options row.
 *
 * The row is written with a single `INSERT IGNORE`, so exactly one of two simultaneous requests
 * gets it. The options table is used and not MySQL `GET_LOCK`: that lock belongs to one
 * database connection, which persistent connections, proxies and pooled hosts share or drop,
 * and some managed databases do not support it. WordPress core takes its upgrade lock the same
 * way. The row holds its expiry and a token only its owner knows. A row whose expiry has passed
 * (a request that died) is taken over with one conditional `UPDATE`, so two requests cannot
 * both take it over, and only the owner's token can release it.
 */
class Paylink_Lock {

    /**
     * Take the lock.
     *
     * @param string $name Lock name, the option it is kept in.
     * @param int    $ttl  Seconds the lock holds if it is never released.
     * @return string The token to release it with, or an empty string when someone else holds it.
     */
    public static function acquire($name, $ttl) {
        $token = (time() + (int) $ttl) . ':' . bin2hex(random_bytes(8));

        if (Paylink_Options::add_once($name, $token)) {
            return $token;
        }

        $current = Paylink_Options::read($name);

        if ($current === null) {
            return Paylink_Options::add_once($name, $token) ? $token : '';
        }

        if ((int) $current > time()) {
            return '';
        }

        return Paylink_Options::swap($name, $current, $token) ? $token : '';
    }

    /**
     * Release the lock, only when the token is the one the lock holds now.
     *
     * @param string $name  Lock name.
     * @param string $token Token acquire() gave.
     * @return void
     */
    public static function release($name, $token) {
        if ($token !== '') {
            Paylink_Options::delete_if($name, $token);
        }
    }
}
