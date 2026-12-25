<?php
/**
 * PHPUnit bootstrap.
 *
 * Loads only the plugin classes under test, with the few WordPress and WooCommerce
 * functions and classes they touch replaced by the stubs in tests/Support/stubs.php.
 * No WordPress install is needed.
 *
 * @package GetPayIn_WooCommerce
 */

define('ABSPATH', dirname(__DIR__) . '/');
define('PAYLINK_VERSION', 'test');
define('PAYLINK_PLUGIN_URL', 'https://shop.test/wp-content/plugins/getpayin/');

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once __DIR__ . '/Support/stubs.php';
require_once __DIR__ . '/Support/FakeOrder.php';
require_once __DIR__ . '/Support/GatewayTestCase.php';

require_once dirname(__DIR__) . '/includes/class-getpayin-signature.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-api.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-options.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-lock.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-site.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-customers.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-money.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-products.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-saved-cards.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-gateway.php';
require_once dirname(__DIR__) . '/includes/class-getpayin-subscriptions.php';
