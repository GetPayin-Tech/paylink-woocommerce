<?php
/**
 * The settings panel shows the saved tokens in its inputs.
 *
 * @package GetPayIn_WooCommerce
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,WordPress

if (!function_exists('wp_parse_args')) {
    function wp_parse_args($args, $defaults = array()) {
        return array_merge($defaults, (array) $args);
    }
}

if (!function_exists('wp_kses')) {
    function wp_kses($text, $allowed = array()) {
        return $text;
    }
}

if (!function_exists('esc_attr__')) {
    function esc_attr__($text, $domain = 'default') {
        return $text;
    }
}

if (!function_exists('esc_html_e')) {
    function esc_html_e($text, $domain = 'default') {
        echo $text;
    }
}

if (!function_exists('esc_attr_e')) {
    function esc_attr_e($text, $domain = 'default') {
        echo $text;
    }
}

/**
 * Rendering of the credentials panel.
 */
class SettingsPanelTest extends GatewayTestCase {

    /**
     * Each token input carries the saved value, and rendering raises no PHP warning.
     */
    public function test_the_panel_shows_each_saved_token() {
        $gateway = $this->gateway(array(
            'public_token'      => 'saved-test-public',
            'hash_token'        => 'saved-test-hash',
            'live_public_token' => 'saved-live-public',
            'live_hash_token'   => 'saved-live-hash',
        ));

        $warnings = array();
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });

        try {
            $html = $gateway->generate_paylink_mode_panel_html('mode_panel', array());
        } finally {
            restore_error_handler();
        }

        $this->assertSame(array(), $warnings);

        foreach (array('public_token', 'hash_token', 'live_public_token', 'live_hash_token') as $name) {
            $this->assertMatchesRegularExpression('/name="woocommerce_paylink_' . $name . '"\s+value="saved-[a-z-]+"/', $html, $name);
        }

        foreach (array('saved-test-public', 'saved-test-hash', 'saved-live-public', 'saved-live-hash') as $value) {
            $this->assertStringContainsString('value="' . $value . '"', $html);
        }
    }
}
