<?php
/**
 * Single-statement writes to the options table.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Options rows written in one SQL statement, so two requests at the same moment cannot both win.
 *
 * `add_option()` is no help here: it checks the cache first and then runs `INSERT ... ON
 * DUPLICATE KEY UPDATE`, so a second request that raced past the check overwrites the first
 * one's value. `INSERT IGNORE` writes only when no row exists, and the database settles who was
 * first, on every host and with or without an object cache. A conditional `UPDATE` or `DELETE`
 * works the same way.
 */
class Paylink_Options {

    /**
     * Write an option only when no row of that name exists.
     *
     * @param string $name     Option name.
     * @param string $value    Value to store.
     * @param string $autoload 'yes' or 'no'.
     * @return bool True when this call wrote the row.
     */
    public static function add_once($name, $value, $autoload = 'no') {
        global $wpdb;

        $written = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s)",
            $name,
            $value,
            $autoload === 'yes' ? 'yes' : 'no'
        ));

        self::forget($name);

        return $written === 1;
    }

    /**
     * The stored value of an option, read from the database and not from the cache, or null
     * when there is no row.
     *
     * @param string $name Option name.
     * @return string|null
     */
    public static function read($name) {
        global $wpdb;

        $value = $wpdb->get_var($wpdb->prepare("SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", $name));

        return $value === null ? null : (string) $value;
    }

    /**
     * Replace an option's value only while it is still the value the caller read.
     *
     * @param string $name     Option name.
     * @param string $expected Value the caller read.
     * @param string $value    New value.
     * @return bool True when this call changed the row.
     */
    public static function swap($name, $expected, $value) {
        global $wpdb;

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s",
            $value,
            $name,
            $expected
        ));

        self::forget($name);

        return $changed === 1;
    }

    /**
     * Delete an option only while it holds the given value.
     *
     * @param string $name  Option name.
     * @param string $value Value the caller wrote.
     * @return bool True when this call deleted the row.
     */
    public static function delete_if($name, $value) {
        global $wpdb;

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s",
            $name,
            $value
        ));

        self::forget($name);

        return $deleted === 1;
    }

    /**
     * Drop the cached copies of an option, so a read after a direct write sees the row.
     *
     * @param string $name Option name.
     * @return void
     */
    private static function forget($name) {
        wp_cache_delete($name, 'options');
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
