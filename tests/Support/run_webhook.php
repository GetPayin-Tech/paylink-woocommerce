<?php
/**
 * Runs the real webhook handler in its own process and prints what it did as JSON.
 *
 * The handler reads `php://input` and ends the request with `exit`, so a test cannot call it in
 * its own process. This script feeds it the body in argument 1, puts one order holding invoice
 * 501 in the registry, and reports the answer code and the order status when the request ends.
 *
 * @package GetPayIn_WooCommerce
 */

// phpcs:disable Squiz.Commenting,Generic.Commenting,Generic.Files.OneObjectStructurePerFile,WordPress,Universal,PHPCompatibility

require dirname(__DIR__) . '/bootstrap.php';

/**
 * Stream wrapper that serves the request body in place of `php://input`.
 */
class Paylink_Test_Input_Stream {
    public static $body = '';
    private $position   = 0;

    public function stream_open($path, $mode, $options, &$opened_path) {
        return true;
    }

    public function stream_read($count) {
        $chunk          = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof() {
        return $this->position >= strlen(self::$body);
    }

    public function stream_stat() {
        return array();
    }
}

Paylink_Test_Input_Stream::$body = (string) $argv[1];
stream_wrapper_unregister('php');
stream_wrapper_register('php', 'Paylink_Test_Input_Stream');

$_SERVER['REQUEST_METHOD'] = 'POST';
$order                     = new WC_Order(10, 'pending');
$order->update_meta_data(WC_Gateway_Paylink::META_INVOICE_ID, '501');
$GLOBALS['paylink_test']['orders'][] = $order;

$reflection = new ReflectionClass('WC_Gateway_Paylink');
$gateway    = $reflection->newInstanceWithoutConstructor();

$gateway->id           = 'paylink';
$gateway->settings     = array();
$gateway->hash_token   = 'test-hash-token';
$gateway->public_token = 'test-public-token';
$gateway->payment_mode = 'capture';

register_shutdown_function(static function () use ($order) {
    stream_wrapper_restore('php');
    echo json_encode(array(
        'status' => isset($GLOBALS['paylink_test']['status']) ? $GLOBALS['paylink_test']['status'] : null,
        'order'  => $order->get_status(),
    ));
});

$gateway->handle_webhook();
