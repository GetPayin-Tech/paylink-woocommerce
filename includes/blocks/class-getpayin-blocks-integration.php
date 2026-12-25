<?php
/**
 * GetPayIn Blocks Integration
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * GetPayIn Payment Method Block Integration.
 */
final class WC_Paylink_Blocks_Support extends AbstractPaymentMethodType {

    const SETTINGS_OPTION = 'woocommerce_paylink_settings';

    /**
     * Payment method name (matches gateway id).
     *
     * @var string
     */
    protected $name = 'paylink';

    /**
     * Initialize the payment method type.
     */
    public function initialize() {
        $this->settings = get_option(self::SETTINGS_OPTION, array());
    }

    /**
     * Whether this payment method should be active for blocks checkout.
     *
     * @return bool
     */
    public function is_active() {
        return !empty($this->settings['enabled']) && 'yes' === $this->settings['enabled'];
    }

    /**
     * Returns an array of script handles to enqueue for this payment method.
     *
     * @return string[]
     */
    public function get_payment_method_script_handles() {
        $asset_path   = PAYLINK_PLUGIN_PATH . 'build/blocks-integration.asset.php';
        $version      = PAYLINK_VERSION;
        $dependencies = array('wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n');

        if (file_exists($asset_path)) {
            $asset = require $asset_path;
            if (is_array($asset)) {
                if (isset($asset['version'])) {
                    $version = $asset['version'];
                }
                if (isset($asset['dependencies']) && is_array($asset['dependencies'])) {
                    $dependencies = $asset['dependencies'];
                }
            }
        }

        wp_register_script(
            'wc-paylink-blocks-integration',
            PAYLINK_PLUGIN_URL . 'build/blocks-integration.js',
            $dependencies,
            $version,
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('wc-paylink-blocks-integration', 'paylink-woocommerce');
        }

        return array('wc-paylink-blocks-integration');
    }

    /**
     * Returns an array of supported features.
     *
     * @return string[]
     */
    public function get_supported_features() {
        $features = array('products');

        if ($this->saved_cards_enabled()) {
            $features[] = 'tokenization';
        }

        if (class_exists('Paylink_Subscriptions') && Paylink_Subscriptions::is_available()) {
            $features = array_merge($features, Paylink_Subscriptions::gateway_supports());
        }

        return $features;
    }

    /**
     * Whether shoppers may save a card: the setting is on and the payment action is Capture,
     * as for the classic checkout.
     *
     * @return bool
     */
    private function saved_cards_enabled() {
        return 'yes' === $this->get_setting('saved_cards') && 'authorize' !== $this->get_setting('payment_mode');
    }

    /**
     * Returns payment method data for the frontend.
     *
     * Carries the brand logos and the post-order notice so the option the customer
     * selects in the block checkout matches the classic one.
     *
     * @return array
     */
    public function get_payment_method_data() {
        $embedded = 'yes' === $this->get_setting('iframe_enabled')
            && !WC_Gateway_Paylink::cart_has_subscription();

        return array(
            'title'        => $this->get_setting('title', __('Credit card or wallet', 'paylink-woocommerce')),
            'description'  => $this->get_setting('description', __('Pay securely using your card or wallet via GetPayIn.', 'paylink-woocommerce')),
            'notice'       => WC_Gateway_Paylink::checkout_notice($embedded),
            'icons'        => WC_Gateway_Paylink::payment_logos(),
            'testmode'     => $this->get_setting('testmode') === 'yes',
            'supports'     => $this->get_supported_features(),
            'savedCards'   => $this->saved_cards_enabled(),
            'saveCardText' => WC_Gateway_Paylink::save_card_consent_text(),
        );
    }
}

/**
 * Register the blocks integration once WC Blocks is ready.
 */
add_action('woocommerce_blocks_payment_method_type_registration', function ($payment_method_registry) {
    $payment_method_registry->register(new WC_Paylink_Blocks_Support());
});
