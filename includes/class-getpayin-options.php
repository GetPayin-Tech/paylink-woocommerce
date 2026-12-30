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

        self::forget($name, $autoload);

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
     * @param string $autoload 'yes' or 'no': whether the row is autoloaded.
     * @return bool True when this call changed the row.
     */
    public static function swap($name, $expected, $value, $autoload = 'no') {
        global $wpdb;

        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE `{$wpdb->options}` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` = %s",
            $value,
            $name,
            $expected
        ));

        self::forget($name, $autoload);

        return $changed === 1;
    }

    /**
     * Delete an option only while it holds the given value.
     *
     * @param string $name     Option name.
     * @param string $value    Value the caller wrote.
     * @param string $autoload 'yes' or 'no': whether the row is autoloaded.
     * @return bool True when this call deleted the row.
     */
    public static function delete_if($name, $value, $autoload = 'no') {
        global $wpdb;

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM `{$wpdb->options}` WHERE `option_name` = %s AND `option_value` = %s",
            $name,
            $value
        ));

        self::forget($name, $autoload);

        return $deleted === 1;
    }

    /**
     * Drop the cached copies of an option, so a read after a direct write sees the row. Like
     * `add_option()`, it removes only this option's name from the `notoptions` cache, and writes
     * that cache back only when it held the name. The `alloptions` cache holds only autoloaded
     * rows, so it is dropped only for one of those: a row that is not autoloaded, such as a lock,
     * must not make every request reload the autoloaded rows again.
     *
     * @param string $name     Option name.
     * @param string $autoload 'yes' or 'no': whether the row is autoloaded.
     * @return void
     */
    private static function forget($name, $autoload) {
        wp_cache_delete($name, 'options');

        if ($autoload === 'yes') {
            wp_cache_delete('alloptions', 'options');
        }

        $notoptions = wp_cache_get('notoptions', 'options');

        if (is_array($notoptions) && isset($notoptions[$name])) {
            unset($notoptions[$name]);
            wp_cache_set('notoptions', $notoptions, 'options');
        }
    }
}
