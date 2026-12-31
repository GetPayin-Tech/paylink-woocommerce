<?php
/**
 * Stand-ins for the WooCommerce Subscriptions functions and class the checkout layer calls.
 * They answer from `$GLOBALS['paylink_test']['subscriptions']`, which is empty by default.
 *
 * @package GetPayIn_WooCommerce
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Files.OneObjectStructurePerFile,WordPress,Universal,PHPCompatibility

/**
 * Fake subscription.
 */
class WC_Subscription {
    public $id       = 77;
    public $total    = '100.00';
    public $currency = 'EGP';

    public function get_id() {
        return $this->id;
    }

    public function get_total() {
        return $this->total;
    }

    public function get_currency() {
        return $this->currency;
    }

    public function get_billing_period() {
        return 'month';
    }

    public function get_billing_interval() {
        return 1;
    }

    public function get_date($name) {
        return '0';
    }

    public function update_meta_data($key, $value) {
    }

    public function get_meta($key) {
        return '';
    }

    public function get_related_orders($type = 'ids', $order_type = '') {
        return array();
    }

    public function save() {
    }
}

function wcs_order_contains_subscription($order, $types = array()) {
    return !empty($GLOBALS['paylink_test']['subscriptions']);
}

function wcs_get_subscriptions_for_order($order, $args = array()) {
    return isset($GLOBALS['paylink_test']['subscriptions']) ? $GLOBALS['paylink_test']['subscriptions'] : array();
}

if (!function_exists('get_bloginfo')) {
    function get_bloginfo($show = '') {
        return 'Test Store';
    }
}

function wcs_create_renewal_order($subscription) {
    if (!isset($GLOBALS['paylink_test']['renewals'])) {
        $GLOBALS['paylink_test']['renewals'] = array();
    }

    $order = new WC_Order(900 + count($GLOBALS['paylink_test']['renewals']));
    $GLOBALS['paylink_test']['renewals'][] = $order;

    return $order;
}
