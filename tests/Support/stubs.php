<?php
/**
 * Minimal stand-ins for the WordPress and WooCommerce API the plugin classes call.
 *
 * Calls that would redirect or exit are recorded in $GLOBALS['paylink_test'] and, for a
 * redirect, thrown as Paylink_Test_Redirect so the code after it never runs.
 *
 * @package GetPayIn_WooCommerce
 */

// phpcs:disable Squiz.Commenting.FunctionComment,Squiz.Commenting.ClassComment,Squiz.Commenting.VariableComment,Generic.Commenting.DocComment,Generic.Files.OneObjectStructurePerFile,WordPress.NamingConventions,WordPress.WP.AlternativeFunctions,Universal.NamingConventions,PHPCompatibility.FunctionUse,WordPress.Security.EscapeOutput,Generic.CodeAnalysis,WordPress.CodeAnalysis

/**
 * Thrown by the wp_safe_redirect stub in place of sending a redirect and exiting.
 */
class Paylink_Test_Redirect extends Exception {
}

/**
 * Reset the recorded calls and the order registry between tests.
 *
 * @return void
 */
function paylink_test_reset() {
    $GLOBALS['paylink_test'] = array(
        'notices'   => array(),
        'redirects' => array(),
        'actions'   => array(),
        'orders'    => array(),
        'http'      => array(),
        'http_next' => array(),
        'filters'   => array(),
        'refunds'   => array(),
        'user_meta' => array(),
        'post_meta' => array(),
        'products'  => array(),
        'attachments' => array(),
        'tokens'    => array(),
        'cron'      => array(),
        'transients' => array(),
        'options'   => array(),
        'user'      => 0,
    );
}

paylink_test_reset();

/**
 * Minimal WooCommerce payment gateway base class.
 */
class WC_Payment_Gateway {
    public $id;
    public $settings = array();
    public $supports = array();
    public $form_fields = array();

    /**
     * @param string $key           Option name.
     * @param mixed  $empty_value   Default.
     * @return mixed
     */
    public function get_option($key, $empty_value = null) {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $empty_value;
    }

    /**
     * @param string $feature Feature name.
     * @return bool
     */
    public function supports($feature) {
        return in_array($feature, $this->supports, true);
    }
}

function __($text, $domain = 'default') {
    return $text;
}

function esc_html__($text, $domain = 'default') {
    return $text;
}

function esc_html($text) {
    return $text;
}

function esc_attr($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES);
}

function esc_url($url) {
    return $url;
}

function apply_filters($tag, $value) {
    if (isset($GLOBALS['paylink_test']['filters'][$tag])) {
        return call_user_func_array($GLOBALS['paylink_test']['filters'][$tag], func_get_args());
    }

    return $value;
}

function wp_next_scheduled($hook, $args = array()) {
    foreach ($GLOBALS['paylink_test']['cron'] as $event) {
        if ($event['hook'] === $hook && $event['args'] === $args) {
            return $event['time'];
        }
    }

    return false;
}

function wp_schedule_single_event($time, $hook, $args = array()) {
    $GLOBALS['paylink_test']['cron'][] = array('time' => $time, 'hook' => $hook, 'args' => $args);

    return true;
}

function do_action($tag) {
    $GLOBALS['paylink_test']['actions'][] = func_get_args();
}

function wc_add_notice($message, $type = 'success') {
    $GLOBALS['paylink_test']['notices'][] = array($type, $message);
}

function wp_safe_redirect($url) {
    $GLOBALS['paylink_test']['redirects'][] = $url;
    throw new Paylink_Test_Redirect($url);
}

function wc_get_checkout_url() {
    return 'https://shop.test/checkout/';
}

function wc_get_cart_url() {
    return 'https://shop.test/cart/';
}

function home_url($path = '') {
    $base = isset($GLOBALS['paylink_test']['home']) ? $GLOBALS['paylink_test']['home'] : 'https://shop.test';

    return $base . $path;
}

function site_url($path = '') {
    $base = isset($GLOBALS['paylink_test']['site']) ? $GLOBALS['paylink_test']['site'] : 'https://shop.test';

    return $base . $path;
}

function wp_parse_url($url, $component = -1) {
    return parse_url($url, $component);
}

function wp_json_encode($data) {
    return json_encode($data);
}

function sanitize_text_field($v) {
    return trim(strip_tags((string) $v));
}

function current_user_can($c) {
    return true;
}

function wp_unslash($value) {
    return $value;
}

function wp_strip_all_tags($text) {
    return strip_tags($text);
}

function is_wp_error($thing) {
    return $thing instanceof WP_Error;
}

function status_header($code) {
    $GLOBALS['paylink_test']['status'] = $code;
}

function get_option($key, $default = false) {
    return array_key_exists($key, $GLOBALS['paylink_test']['options']) ? $GLOBALS['paylink_test']['options'][$key] : $default;
}

function add_option($key, $value, $deprecated = '', $autoload = 'yes') {
    if (array_key_exists($key, $GLOBALS['paylink_test']['options'])) {
        return false;
    }

    $GLOBALS['paylink_test']['options'][$key] = $value;

    return true;
}

function get_transient($key) {
    return isset($GLOBALS['paylink_test']['transients'][$key]) ? $GLOBALS['paylink_test']['transients'][$key] : false;
}

function set_transient($key, $value, $ttl) {
    $GLOBALS['paylink_test']['transients'][$key] = $value;

    return true;
}

function delete_transient($key) {
    unset($GLOBALS['paylink_test']['transients'][$key]);

    return true;
}

function wc_get_logger() {
    return new class() {
        public function __call($name, $args) {
            return null;
        }
    };
}

/**
 * Find fake orders by a single meta key and value, as the plugin's lookup does.
 *
 * @param array $args wc_get_orders arguments.
 * @return array
 */
function wc_get_orders($args) {
    $found = array();

    foreach ($GLOBALS['paylink_test']['orders'] as $order) {
        if (isset($args['customer_id']) && (int) $args['customer_id'] !== (int) $order->get_customer_id()) {
            continue;
        }
        if (isset($args['payment_method']) && $args['payment_method'] !== $order->get_payment_method()) {
            continue;
        }
        if (isset($args['status']) && !in_array($order->get_status(), (array) $args['status'], true)) {
            continue;
        }
        if (isset($args['exclude']) && in_array($order->get_id(), array_map('intval', (array) $args['exclude']), true)) {
            continue;
        }
        if (isset($args['meta_key'])) {
            $values = array_map('strval', $order->meta_values($args['meta_key']));
            if (!in_array((string) $args['meta_value'], $values, true)) {
                continue;
            }
        }
        $found[] = $order;
    }

    return array_slice($found, 0, isset($args['limit']) ? (int) $args['limit'] : count($found));
}

function wc_get_order($id) {
    foreach ($GLOBALS['paylink_test']['orders'] as $order) {
        if ($order->get_id() === (int) $id) {
            return $order;
        }
    }

    return false;
}

/**
 * Record an outgoing HTTP request and answer with the next queued response.
 *
 * @param string $method HTTP method.
 * @param string $url    URL.
 * @param array  $args   Request arguments.
 * @return array
 */
function paylink_test_http($method, $url, $args) {
    $GLOBALS['paylink_test']['http'][] = array('method' => $method, 'url' => $url, 'args' => $args);

    $next = array_shift($GLOBALS['paylink_test']['http_next']);

    if ($next instanceof Closure) {
        $next = $next();
    }

    return $next !== null ? $next : array('code' => 200, 'body' => '{}');
}

function wp_remote_request($url, $args = array()) {
    return paylink_test_http(isset($args['method']) ? $args['method'] : 'GET', $url, $args);
}

function wp_remote_post($url, $args = array()) {
    return paylink_test_http('POST', $url, $args);
}

function wp_remote_get($url, $args = array()) {
    return paylink_test_http('GET', $url, $args);
}

function wp_remote_retrieve_response_code($response) {
    return $response['code'];
}

function wp_remote_retrieve_body($response) {
    return $response['body'];
}

function wp_generate_password($length = 12, $special = true, $extra = false) {
    return substr(bin2hex(random_bytes($length)), 0, $length);
}

function wp_http_validate_url($url) {
    return (bool) filter_var($url, FILTER_VALIDATE_URL);
}

/**
 * Behave like WordPress core: added values are not encoded and a trailing `=` is dropped.
 */
function add_query_arg($args, $url = null) {
    if (!is_array($args)) {
        $args = array($args => $url);
        $url  = func_num_args() > 2 ? func_get_arg(2) : '';
    }

    $pairs = array();

    foreach ($args as $name => $value) {
        $pairs[] = $name . '=' . $value;
    }

    $query = preg_replace('#=(&|$)#', '$1', implode('&', $pairs));

    return $url . (strpos($url, '?') === false ? '?' : '&') . $query;
}

function wc_get_price_decimals() {
    return 2;
}

function wc_format_decimal($amount, $decimals = 2) {
    return number_format((float) $amount, (int) $decimals, '.', '');
}

class WP_Error {
    public $code;
    public $message;

    public function __construct($code = '', $message = '') {
        $this->code    = $code;
        $this->message = $message;
    }

    public function get_error_message() {
        return $this->message;
    }
}

/**
 * Record a refund the plugin asks WooCommerce to create.
 *
 * @param array $args Refund arguments.
 * @return object
 */
function wc_create_order_refund($args) {
    $GLOBALS['paylink_test']['refunds'][] = $args;

    return (object) $args;
}

function is_email($email) {
    return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
}

function get_user_meta($user_id, $key, $single = false) {
    return isset($GLOBALS['paylink_test']['user_meta'][$user_id][$key]) ? $GLOBALS['paylink_test']['user_meta'][$user_id][$key] : '';
}

function update_user_meta($user_id, $key, $value) {
    $GLOBALS['paylink_test']['user_meta'][$user_id][$key] = $value;

    return true;
}

function delete_user_meta($user_id, $key) {
    unset($GLOBALS['paylink_test']['user_meta'][$user_id][$key]);

    return true;
}

function get_post_meta($post_id, $key, $single = false) {
    return isset($GLOBALS['paylink_test']['post_meta'][$post_id][$key]) ? $GLOBALS['paylink_test']['post_meta'][$post_id][$key] : '';
}

function update_post_meta($post_id, $key, $value) {
    $GLOBALS['paylink_test']['post_meta'][$post_id][$key] = $value;

    return true;
}

function delete_post_meta($post_id, $key) {
    unset($GLOBALS['paylink_test']['post_meta'][$post_id][$key]);

    return true;
}

function wp_get_attachment_url($attachment_id) {
    return isset($GLOBALS['paylink_test']['attachments'][$attachment_id]) ? $GLOBALS['paylink_test']['attachments'][$attachment_id] : false;
}

function wc_get_product($product_id) {
    return isset($GLOBALS['paylink_test']['products'][$product_id]) ? $GLOBALS['paylink_test']['products'][$product_id] : false;
}

/**
 * Fake product or variation.
 */
class WC_Product {
    public $id;
    public $name;
    public $image_id    = 0;
    public $gallery_ids = array();
    public $parent_id   = 0;

    public function __construct($id = 1, $name = 'Coffee beans') {
        $this->id   = $id;
        $this->name = $name;
    }

    public function get_id() {
        return $this->id;
    }

    public function get_name() {
        return $this->name;
    }

    public function get_image_id() {
        return $this->image_id;
    }

    public function get_gallery_image_ids() {
        return $this->gallery_ids;
    }

    public function get_parent_id() {
        return $this->parent_id;
    }
}

/**
 * Fake order line.
 */
class WC_Order_Item_Product {
    public $product;
    public $quantity;
    public $subtotal;
    public $name;

    public function __construct($product, $quantity, $subtotal, $name = 'Line name') {
        $this->product  = $product;
        $this->quantity = $quantity;
        $this->subtotal = $subtotal;
        $this->name     = $name;
    }

    public function get_product() {
        return $this->product;
    }

    public function get_quantity() {
        return $this->quantity;
    }

    public function get_subtotal() {
        return $this->subtotal;
    }

    public function get_name() {
        return $this->name;
    }
}

function is_user_logged_in() {
    return !empty($GLOBALS['paylink_test']['user']);
}

function get_current_user_id() {
    return isset($GLOBALS['paylink_test']['user']) ? (int) $GLOBALS['paylink_test']['user'] : 0;
}

/**
 * Fake saved payment token.
 */
class WC_Payment_Token_CC {
    public $data  = array();
    public $saved = false;

    public function __call($name, $args) {
        if (strpos($name, 'set_') === 0) {
            $this->data[substr($name, 4)] = $args[0];

            return null;
        }

        if (strpos($name, 'get_') === 0) {
            return isset($this->data[substr($name, 4)]) ? $this->data[substr($name, 4)] : '';
        }

        return null;
    }

    public function save() {
        $this->saved = true;
        $GLOBALS['paylink_test']['tokens'][] = $this;

        return 1;
    }
}

/**
 * Fake token registry.
 */
class WC_Payment_Tokens {
    public static function get($token_id) {
        foreach ($GLOBALS['paylink_test']['tokens'] as $token) {
            if ((int) $token->get_id() === (int) $token_id) {
                return $token;
            }
        }

        return null;
    }

    public static function get_customer_tokens($user_id, $gateway_id = '') {
        return array_values(array_filter($GLOBALS['paylink_test']['tokens'], static function ($token) use ($user_id, $gateway_id) {
            return (int) $token->get_user_id() === (int) $user_id && ($gateway_id === '' || $token->get_gateway_id() === $gateway_id);
        }));
    }
}

/**
 * Drop cached copies of an option. The tests keep options in one array, so there is no cache.
 *
 * @param string $key   Cache key.
 * @param string $group Cache group.
 * @return bool
 */
function wp_cache_delete($key, $group = '') {
    return true;
}

/**
 * A database that understands the four statements Paylink_Options sends, on the options array of
 * the tests. `$race` runs once, just before the next statement, so a test can let another
 * request act between a read and a write.
 */
class Paylink_Test_Wpdb {
    public $options = 'wp_options';

    /**
     * A callable run before the next statement, then forgotten.
     *
     * @var callable|null
     */
    public $race = null;

    /**
     * @param string $sql  SQL with %s placeholders.
     * @param mixed  ...$args Values.
     * @return string Encoded statement.
     */
    public function prepare($sql, ...$args) {
        return json_encode(array($sql, $args));
    }

    /**
     * @param string $statement Encoded statement.
     * @return int Rows changed.
     */
    public function query($statement) {
        $this->run_race();
        list($sql, $args) = json_decode($statement, true);
        $rows             = &$GLOBALS['paylink_test']['options'];

        if (strpos($sql, 'INSERT IGNORE') === 0) {
            if (array_key_exists($args[0], $rows)) {
                return 0;
            }
            $rows[$args[0]] = $args[1];

            return 1;
        }

        if (strpos($sql, 'UPDATE') === 0) {
            if (!array_key_exists($args[1], $rows) || (string) $rows[$args[1]] !== (string) $args[2]) {
                return 0;
            }
            $rows[$args[1]] = $args[0];

            return 1;
        }

        if (strpos($sql, 'DELETE') === 0) {
            if (!array_key_exists($args[0], $rows) || (string) $rows[$args[0]] !== (string) $args[1]) {
                return 0;
            }
            unset($rows[$args[0]]);

            return 1;
        }

        return 0;
    }

    /**
     * @param string $statement Encoded statement.
     * @return string|null
     */
    public function get_var($statement) {
        $this->run_race();
        list(, $args) = json_decode($statement, true);

        return array_key_exists($args[0], $GLOBALS['paylink_test']['options']) ? (string) $GLOBALS['paylink_test']['options'][$args[0]] : null;
    }

    /**
     * @return void
     */
    private function run_race() {
        if ($this->race !== null) {
            $race       = $this->race;
            $this->race = null;
            $race();
        }
    }
}

$GLOBALS['wpdb'] = new Paylink_Test_Wpdb();
