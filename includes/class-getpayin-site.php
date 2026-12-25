<?php
/**
 * An id for this store, kept in an option.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tells this store apart from every other store of the same GetPayIn company.
 *
 * A GetPayIn company shares one list of customers and products between all its stores, so a
 * reference such as `wc_user_42` would name two different people when two stores use it. The
 * references this plugin sends carry the id of this store in front of them. The id is made
 * once, kept in an option and never changed.
 */
class Paylink_Site {

    const OPTION = 'getpayin_site_id';

    /**
     * The reference prefix of this store, such as `wc_k3j9x2ab`.
     *
     * @return string
     */
    public static function prefix() {
        return 'wc_' . self::id();
    }

    /**
     * The id of this store: eight lowercase letters and digits, made on first use. When two
     * requests make one at the same time, the first one saved wins and both use it.
     *
     * @return string
     */
    private static function id() {
        $id = (string) get_option(self::OPTION, '');

        if (preg_match('/^[a-z0-9]{8}$/', $id)) {
            return $id;
        }

        $made = strtolower(wp_generate_password(8, false, false));

        add_option(self::OPTION, $made, '', 'yes');

        return (string) get_option(self::OPTION, $made);
    }
}
