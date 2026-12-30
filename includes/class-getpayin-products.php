<?php
/**
 * Sends the lines of an order to GetPayIn as products.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Works out the `items` of a checkout and keeps the GetPayIn products behind them in step.
 *
 * Each line of an order is a product or a variation, kept in GetPayIn under a stable
 * `external_reference` (`wc_<store>_product_<id>`) with its name, its price in minor units, the order's
 * currency and up to eight https image URLs. The id GetPayIn gave it is cached with the fields
 * it was synced with, per environment. A product is fetched from GetPayIn and its price and
 * currency compared with the order's, because a price changed in the GetPayIn panel is what
 * would be charged; the cached fields are never trusted alone. What GetPayIn answered is
 * trusted for five minutes per product, so a busy store does not fetch every product at every
 * checkout.
 *
 * `items` are offered only when they are exact: every line is a product that could be synced,
 * and the lines add up to the order total to the minor unit. A shipping charge, a fee, a
 * coupon or a tax that makes the total differ, a quantity that is not a whole number, a price
 * with no exact value in the currency, or any failure to sync gives null, and the checkout
 * goes out with its order title and amount as it always did.
 */
class Paylink_Products {

    const REFERENCE_SUFFIX = '_product_';
    const META_PREFIX      = '_getpayin_product_';
    /**
     * Seconds the fields of a product read from GetPayIn are trusted before it is read again.
     */
    const TRUST_TTL        = 300;
    const NAME_MAX         = 190;
    const IMAGES_MAX       = 8;
    const IMAGE_URL_MAX    = 2048;
    const ITEMS_MAX        = 50;
    const QUANTITY_MAX     = 10000;

    /**
     * API client.
     *
     * @var Paylink_Api
     */
    private $api;

    /**
     * Identifies the environment the cached ids belong to.
     *
     * @var string
     */
    private $scope;

    /**
     * Optional logger: callable( string $message, string $level ).
     *
     * @var callable|null
     */
    private $logger;

    /**
     * Build the sync for one environment.
     *
     * @param Paylink_Api   $api    API client.
     * @param string        $scope  Short value that differs between the test and the live account.
     * @param callable|null $logger Optional logger callback.
     */
    public function __construct(Paylink_Api $api, $scope, $logger = null) {
        $this->api    = $api;
        $this->scope  = (string) $scope;
        $this->logger = is_callable($logger) ? $logger : null;
    }

    /**
     * The reference a product or variation is known by in GetPayIn: the id of this store and the
     * product id (`wc_<store>_product_<id>`), so another store of the company cannot name the
     * same product.
     *
     * @param int $product_id Product or variation id.
     * @return string
     */
    public static function reference($product_id) {
        return Paylink_Site::prefix() . self::REFERENCE_SUFFIX . (int) $product_id;
    }

    /**
     * The `items` for an order, a list of product id and quantity pairs, or null when the order
     * cannot be sent as items.
     *
     * @param WC_Order $order Order.
     * @return array<int,array{product_id: string, quantity: int}>|null
     */
    public function items_for_order($order) {
        $currency = strtoupper((string) $order->get_currency());
        $lines    = $this->lines($order, $currency);

        if ($lines === null) {
            return null;
        }

        $items = array();

        foreach ($lines as $line) {
            $id = $this->sync($line, $currency);

            if ($id === '') {
                $this->log(sprintf('Order #%s is sent without items: product %s could not be synced.', $order->get_order_number(), $line['reference']), 'warning');

                return null;
            }

            $items[] = array('product_id' => $id, 'quantity' => $line['quantity']);
        }

        return $items;
    }

    /**
     * Drop the cached ids of every product in an order, after GetPayIn refused the order's
     * items, so the next checkout looks each product up again.
     *
     * @param WC_Order $order Order.
     * @return void
     */
    public function forget_order($order) {
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();

            if ($product) {
                $this->forget((int) $product->get_id());
            }
        }
    }

    /**
     * The lines of an order as products with a unit price in minor units, or null when they
     * cannot stand for the order: no line, too many lines, a product that is gone, a quantity
     * that is not a whole number, a line price with no exact unit price, or a sum that is not
     * the order total.
     *
     * Lines of the same product at the same unit price are merged.
     *
     * @param WC_Order $order    Order.
     * @param string   $currency Order currency.
     * @return array<int,array>|null
     */
    private function lines($order, $currency) {
        $total = Paylink_Money::to_minor($order->get_total(), $currency);
        $lines = array();
        $sum   = 0;

        if ($total === null) {
            return $this->decline($order, 'the total has no exact value in the currency');
        }

        foreach ($order->get_items() as $item) {
            $product  = $item->get_product();
            $quantity = $this->whole_number($item->get_quantity());
            $line     = Paylink_Money::to_minor($item->get_subtotal(), $currency);

            if (!$product || $quantity === null || $quantity < 1 || $quantity > self::QUANTITY_MAX || $line === null || $line % $quantity !== 0) {
                return $this->decline($order, 'a line cannot be a product at an exact price');
            }

            $unit      = intdiv($line, $quantity);
            $reference = self::reference($product->get_id());
            $sum      += $unit * $quantity;

            if (isset($lines[$reference])) {
                if ($lines[$reference]['unit'] !== $unit) {
                    return $this->decline($order, 'one product has two prices');
                }
                $lines[$reference]['quantity'] += $quantity;
                continue;
            }

            $lines[$reference] = array(
                'reference' => $reference,
                'product'   => $product,
                'name'      => $this->name($product, $item),
                'unit'      => $unit,
                'quantity'  => $quantity,
            );
        }

        if (empty($lines) || count($lines) > self::ITEMS_MAX) {
            return $this->decline($order, 'the number of lines is not between 1 and ' . self::ITEMS_MAX);
        }

        if ($sum !== $total) {
            return $this->decline($order, 'the lines do not add up to the total');
        }

        return array_values($lines);
    }

    /**
     * Log why an order is not sent as items and answer null.
     *
     * @param WC_Order $order  Order.
     * @param string   $reason Short reason.
     * @return null
     */
    private function decline($order, $reason) {
        $this->log(sprintf('Order #%s is sent with its title and amount: %s.', $order->get_order_number(), $reason));

        return null;
    }

    /**
     * A quantity as an integer when it is a whole number, otherwise null.
     *
     * @param mixed $quantity Quantity of an order line.
     * @return int|null
     */
    private function whole_number($quantity) {
        if (is_int($quantity)) {
            return $quantity;
        }

        if ((is_string($quantity) || is_float($quantity)) && is_numeric($quantity) && (float) (int) $quantity === (float) $quantity) {
            return (int) $quantity;
        }

        return null;
    }

    /**
     * The name of a product, at most 190 characters.
     *
     * @param WC_Product            $product Product or variation.
     * @param WC_Order_Item_Product $item    Order line.
     * @return string
     */
    private function name($product, $item) {
        $name = Paylink_Signature::trim(wp_strip_all_tags((string) $product->get_name()));

        if ($name === '') {
            $name = Paylink_Signature::trim(wp_strip_all_tags((string) $item->get_name()));
        }

        if ($name === '') {
            $name = 'Product ' . $product->get_id();
        }

        $name = function_exists('mb_substr') ? mb_substr($name, 0, self::NAME_MAX) : substr($name, 0, self::NAME_MAX);

        return Paylink_Signature::trim($name);
    }

    /**
     * Up to eight https image URLs of a product: its own image and gallery, and for a
     * variation without an image of its own the parent's.
     *
     * @param WC_Product $product Product or variation.
     * @return string[]
     */
    private function images($product) {
        $ids = array_merge(array($product->get_image_id()), (array) $product->get_gallery_image_ids());

        if (!$product->get_image_id() && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());

            if ($parent) {
                $ids = array_merge(array($parent->get_image_id()), (array) $parent->get_gallery_image_ids());
            }
        }

        $urls = array();

        foreach ($ids as $id) {
            $url = $id ? wp_get_attachment_url($id) : '';

            if (is_string($url) && strpos($url, 'https://') === 0 && strlen($url) <= self::IMAGE_URL_MAX && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }

        return array_slice($urls, 0, self::IMAGES_MAX);
    }

    /**
     * The GetPayIn product id of a line, creating or updating the product as needed, or an
     * empty string when that cannot be done. The product is read from GetPayIn, and its fields
     * are trusted for TRUST_TTL seconds, so a busy store does not read every product at every
     * checkout.
     *
     * @param array  $line     Line from {@see lines()}.
     * @param string $currency Order currency.
     * @return string
     */
    private function sync(array $line, $currency) {
        $fields = array(
            'name'     => $line['name'],
            'price'    => (string) $line['unit'],
            'currency' => $currency,
            'images'   => $this->images($line['product']),
        );
        $id     = (int) $line['product']->get_id();
        $cached = $this->cached($id);

        if ($cached !== null) {
            $known   = $this->trusted($id, $cached['id']);
            $current = array();

            if ($known === null) {
                $current = $this->api->get_product($cached['id']);

                if (!empty($current['ok']) && isset($current['data']['id'])) {
                    $known = $this->known_fields($current['data']);
                    $this->trust($id, $cached['id'], $known);
                }
            }

            if ($known !== null) {
                $result = $this->bring_up_to_date($id, $cached['id'], $known, $fields);

                if ($result !== null) {
                    return $result;
                }
            } elseif (isset($current['status']) && (int) $current['status'] === 404) {
                $this->forget($id);
            } else {
                $this->log(sprintf('GetPayIn product %s could not be checked: %s', $cached['id'], $this->failure($current)), 'warning');

                return '';
            }
        }

        return $this->find_or_create($id, $line['reference'], $fields);
    }

    /**
     * Send the fields that changed since the product was last synced.
     *
     * @param int    $wc_id  WooCommerce product id.
     * @param string $id     GetPayIn product id.
     * @param array  $known  Fields the product is known to have.
     * @param array  $wanted Fields the product should have.
     * @return string|null The id, an empty string when the update failed, or null when the product no longer exists.
     */
    private function bring_up_to_date($wc_id, $id, array $known, array $wanted) {
        $changes = array();

        foreach ($wanted as $name => $value) {
            if (!isset($known[$name]) || $known[$name] !== $value) {
                $changes[$name] = $value;
            }
        }

        if (empty($changes)) {
            return $id;
        }

        $result = $this->api->update_product($id, $changes);

        if (!empty($result['ok'])) {
            $this->remember($wc_id, $id, $wanted);

            return $id;
        }

        if (isset($result['status']) && (int) $result['status'] === 404) {
            $this->forget($wc_id);

            return null;
        }

        $this->log(sprintf('GetPayIn product %s was not updated: %s', $id, $this->failure($result)), 'warning');

        return '';
    }

    /**
     * Find the product by its reference, or create it.
     *
     * @param int    $wc_id     WooCommerce product id.
     * @param string $reference External reference.
     * @param array  $fields    Fields the product should have.
     * @return string
     */
    private function find_or_create($wc_id, $reference, array $fields) {
        $found = $this->api->find_products($reference);

        if (empty($found['ok'])) {
            $this->log('GetPayIn product lookup failed: ' . $this->failure($found), 'warning');

            return '';
        }

        foreach ((array) $found['data'] as $product) {
            if (is_array($product) && !empty($product['id']) && isset($product['external_reference']) && (string) $product['external_reference'] === $reference) {
                return $this->adopt($wc_id, $product, $fields);
            }
        }

        $payload = array_merge($fields, array('external_reference' => $reference));
        $created = $this->api->create_product($payload, $this->idempotency_key($wc_id, $payload));

        if (empty($created['ok']) || empty($created['data']['id'])) {
            $this->log('GetPayIn product was not created: ' . $this->failure($created), 'warning');

            return '';
        }

        $this->remember($wc_id, (string) $created['data']['id'], $fields);

        return (string) $created['data']['id'];
    }

    /**
     * Use a product that already exists under the reference, updating what differs.
     *
     * @param int   $wc_id   WooCommerce product id.
     * @param array $product Product as GetPayIn returned it.
     * @param array $fields  Fields the product should have.
     * @return string
     */
    private function adopt($wc_id, array $product, array $fields) {
        $id     = (string) $product['id'];
        $result = $this->bring_up_to_date($wc_id, $id, $this->known_fields($product), $fields);

        return $result === null ? '' : $result;
    }

    /**
     * The synced fields of a product as GetPayIn returned it.
     *
     * @param array $product Product record.
     * @return array
     */
    private function known_fields(array $product) {
        return array(
            'name'     => isset($product['name']) && is_scalar($product['name']) ? (string) $product['name'] : '',
            'price'    => isset($product['price']) && is_scalar($product['price']) ? (string) $product['price'] : '',
            'currency' => isset($product['currency']) && is_scalar($product['currency']) ? (string) $product['currency'] : '',
            'images'   => isset($product['images']) && is_array($product['images']) ? array_values($product['images']) : array(),
        );
    }

    /**
     * The Idempotency-Key of a create: the product and a hash of what is sent, so a retry of
     * the same request returns the first product. At most 64 characters.
     *
     * @param int   $wc_id   WooCommerce product id.
     * @param array $payload Fields sent.
     * @return string
     */
    private function idempotency_key($wc_id, array $payload) {
        ksort($payload);

        return 'wc_product_' . (int) $wc_id . '_' . substr(hash('sha256', (string) wp_json_encode($payload)), 0, 16);
    }

    /**
     * The cached product of a WooCommerce product: its GetPayIn id and the fields it was synced with.
     *
     * @param int $wc_id WooCommerce product id.
     * @return array|null
     */
    private function cached($wc_id) {
        $meta = get_post_meta($wc_id, $this->meta_key(), true);

        if (!is_array($meta) || empty($meta['id']) || !isset($meta['fields']) || !is_array($meta['fields'])) {
            return null;
        }

        return array('id' => (string) $meta['id'], 'fields' => $meta['fields']);
    }

    /**
     * Cache a product.
     *
     * @param int    $wc_id  WooCommerce product id.
     * @param string $id     GetPayIn product id.
     * @param array  $fields Fields the product has.
     * @return void
     */
    private function remember($wc_id, $id, array $fields) {
        update_post_meta($wc_id, $this->meta_key(), array('id' => $id, 'fields' => $fields));
        $this->trust($wc_id, $id, $fields);
    }

    /**
     * Trust the fields a product is known to have at GetPayIn for a few minutes.
     *
     * @param int    $wc_id  WooCommerce product id.
     * @param string $id     GetPayIn product id.
     * @param array  $fields Fields the product has.
     * @return void
     */
    private function trust($wc_id, $id, array $fields) {
        set_transient($this->trust_key($wc_id), array('id' => (string) $id, 'fields' => $fields), self::TRUST_TTL);
    }

    /**
     * The fields of a product read from GetPayIn, or written to it, in the last TRUST_TTL
     * seconds, or null when it is time to read the product again.
     *
     * @param int    $wc_id WooCommerce product id.
     * @param string $id    GetPayIn product id.
     * @return array|null
     */
    private function trusted($wc_id, $id) {
        $kept = get_transient($this->trust_key($wc_id));

        return is_array($kept) && isset($kept['id'], $kept['fields']) && (string) $kept['id'] === (string) $id && is_array($kept['fields']) ? $kept['fields'] : null;
    }

    /**
     * Name of the transient that keeps the trusted fields of a product for this environment.
     *
     * @param int $wc_id WooCommerce product id.
     * @return string
     */
    private function trust_key($wc_id) {
        return 'paylink_product_' . substr(hash('sha256', $this->scope . '|' . (int) $wc_id), 0, 32);
    }

    /**
     * Drop the cached id of a product.
     *
     * @param int $wc_id WooCommerce product id.
     * @return void
     */
    private function forget($wc_id) {
        delete_post_meta($wc_id, $this->meta_key());
        delete_transient($this->trust_key($wc_id));
    }

    /**
     * Name of the post meta that holds the cache for this environment.
     *
     * @return string
     */
    private function meta_key() {
        return self::META_PREFIX . $this->scope;
    }

    /**
     * A one-line reason out of a failed API result.
     *
     * @param array $result API result.
     * @return string
     */
    private function failure($result) {
        return isset($result['error']) && is_string($result['error']) ? $result['error'] : 'no answer';
    }

    /**
     * Emit a log line through the injected logger, if any.
     *
     * @param string $message Message.
     * @param string $level   Level.
     * @return void
     */
    private function log($message, $level = 'info') {
        if ($this->logger !== null) {
            call_user_func($this->logger, $message, $level);
        }
    }
}
