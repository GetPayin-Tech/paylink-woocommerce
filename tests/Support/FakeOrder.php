<?php
/**
 * In-memory stand-in for WC_Order, with only the methods the plugin calls.
 *
 * @package GetPayIn_WooCommerce
 */

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.ClassComment,Squiz.Commenting.VariableComment,Generic.Commenting.DocComment,Generic.Files.OneObjectStructurePerFile,WordPress.NamingConventions,WordPress.WP.AlternativeFunctions,Universal.NamingConventions,PHPCompatibility.FunctionUse,WordPress.Security.EscapeOutput,Generic.CodeAnalysis,WordPress.CodeAnalysis

/**
 * Fake WooCommerce order.
 */
class WC_Order {
    public $id;
    public $status;
    public $notes       = array();
    public $metas       = array();
    public $txn         = '';
    public $total       = '100.00';
    public $currency    = 'EGP';
    public $refunds     = array();
    public $method      = 'paylink';
    public $saved       = 0;

    /**
     * @param int    $id     Order id.
     * @param string $status Status without the wc- prefix.
     */
    public function __construct($id = 1, $status = 'pending') {
        $this->id     = $id;
        $this->status = $status;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_order_number() {
        return (string) $this->id;
    }

    public function get_order_key() {
        return 'wc_order_key' . $this->id;
    }

    public function get_total() {
        return $this->total;
    }

    public function get_currency() {
        return $this->currency;
    }

    public function get_status() {
        return $this->status;
    }

    public function has_status($status) {
        return in_array($this->status, (array) $status, true);
    }

    public function is_paid() {
        return in_array($this->status, array('processing', 'completed'), true);
    }

    public function needs_payment() {
        return in_array($this->status, array('pending', 'failed'), true);
    }

    public function get_transaction_id() {
        return $this->txn;
    }

    public function update_status($status, $note = '') {
        $this->status  = $status;
        $this->notes[] = $note;
    }

    public function set_transaction_id($txn) {
        $this->txn = (string) $txn;
    }

    public function payment_complete($txn = '') {
        $this->status = 'processing';
        $this->txn    = (string) $txn;
    }

    public function add_order_note($note) {
        $this->notes[] = $note;
    }

    public function update_meta_data($key, $value) {
        $this->metas[$key] = array((string) $value);
    }

    public function add_meta_data($key, $value, $unique = false) {
        $this->metas[$key][] = (string) $value;
    }

    public function delete_meta_data($key) {
        unset($this->metas[$key]);
    }

    /**
     * @param string $key    Meta key.
     * @param bool   $single Whether to return one value.
     * @return mixed
     */
    public function get_meta($key, $single = true) {
        $values = isset($this->metas[$key]) ? $this->metas[$key] : array();

        if ($single) {
            return empty($values) ? '' : $values[0];
        }

        return array_map(static function ($value) {
            return (object) array('value' => $value);
        }, $values);
    }

    public function meta_values($key) {
        return isset($this->metas[$key]) ? $this->metas[$key] : array();
    }

    public function save() {
        $this->saved += 1;
    }

    public function get_checkout_order_received_url() {
        return 'https://shop.test/checkout/order-received/' . $this->id . '/';
    }

    public function get_checkout_payment_url($on_checkout = false) {
        return 'https://shop.test/checkout/order-pay/' . $this->id . '/';
    }

    public $billing = array(
        'first_name' => ' Ada ',
        'last_name'  => 'Lovelace',
        'email'      => 'ada@example.test',
        'address_1'  => '1 Main St',
        'address_2'  => '',
        'city'       => 'Cairo',
        'country'    => 'EG',
    );

    public $customer_id = 0;
    public $items       = array();

    public function get_items() {
        return $this->items;
    }

    public function get_customer_id() {
        return $this->customer_id;
    }

    public function get_billing_phone() {
        return isset($this->billing['phone']) ? $this->billing['phone'] : '';
    }

    public function get_billing_first_name() {
        return $this->billing['first_name'];
    }

    public function get_billing_last_name() {
        return $this->billing['last_name'];
    }

    public function get_billing_email() {
        return $this->billing['email'];
    }

    public function get_billing_address_1() {
        return $this->billing['address_1'];
    }

    public function get_billing_address_2() {
        return $this->billing['address_2'];
    }

    public function get_billing_city() {
        return $this->billing['city'];
    }

    public function get_billing_country() {
        return $this->billing['country'];
    }

    public function get_refunds() {
        return $this->refunds;
    }

    public function set_payment_method($method) {
        $this->method = $method;
    }

    public function get_payment_method() {
        return $this->method;
    }

    /**
     * Whether any note contains the text.
     *
     * @param string $needle Text to look for.
     * @return bool
     */
    public function has_note($needle) {
        foreach ($this->notes as $note) {
            if (strpos($note, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
