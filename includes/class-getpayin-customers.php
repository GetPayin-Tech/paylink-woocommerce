<?php
/**
 * Links WooCommerce customers to GetPayIn customers.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finds or creates the GetPayIn customer of a logged-in shopper and keeps it up to date.
 *
 * The customer is found by `external_reference`, a stable value made from the WordPress user
 * id, so a shopper never gets a second customer, even when the id cached in user meta is lost.
 * The id is cached per environment (the test and live tokens belong to different accounts), with
 * the fields it was last synced with, so a checkout makes no request when nothing changed.
 *
 * Nothing here may stop a checkout: every failure is logged and answered with an empty id,
 * which leaves the checkout to send the billing name and email as it always did.
 */
class Paylink_Customers {

    const REFERENCE_SUFFIX = '_user_';
    const META_PREFIX      = '_getpayin_customer_';
    const NAME_PATTERN     = '/^[\p{L}\s]+$/u';
    const NAME_MAX         = 95;
    const EMAIL_MAX        = 190;
    const PHONE_MAX        = 30;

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
     * The reference a WordPress user is known by in GetPayIn: the id of this store and the user
     * id (`wc_<store>_user_<id>`), so another store of the company cannot name the same customer.
     *
     * @param int $user_id WordPress user id.
     * @return string
     */
    public static function reference($user_id) {
        return Paylink_Site::prefix() . self::REFERENCE_SUFFIX . (int) $user_id;
    }

    /**
     * The customer fields of an order's billing details, or null when GetPayIn would refuse
     * them: a name with anything but letters and spaces, a name over 95 characters, or an
     * email that is missing or not valid. A phone number GetPayIn would refuse is left out.
     *
     * @param WC_Order $order Order.
     * @return array<string,string>|null
     */
    public static function fields_for_order($order) {
        $first = trim((string) $order->get_billing_first_name());
        $last  = trim((string) $order->get_billing_last_name());
        $email = trim((string) $order->get_billing_email());
        $phone = trim((string) $order->get_billing_phone());

        foreach (array($first, $last) as $name) {
            if ($name === '' || self::length($name) > self::NAME_MAX || !preg_match(self::NAME_PATTERN, $name)) {
                return null;
            }
        }

        if ($email === '' || self::length($email) > self::EMAIL_MAX || !is_email($email)) {
            return null;
        }

        $fields = array(
            'first_name' => $first,
            'last_name'  => $last,
            'email'      => $email,
        );

        if ($phone !== '' && self::length($phone) <= self::PHONE_MAX) {
            $fields['phone'] = $phone;
        }

        return $fields;
    }

    /**
     * The GetPayIn customer id for the shopper of an order, or an empty string when the order
     * is a guest's, the billing details cannot be a customer, or the customer cannot be had.
     *
     * @param WC_Order $order Order.
     * @return string
     */
    public function customer_id_for_order($order) {
        $user_id = (int) $order->get_customer_id();

        if ($user_id <= 0) {
            return '';
        }

        $fields = self::fields_for_order($order);

        if ($fields === null) {
            $this->log(sprintf('Order #%s keeps its billing name and email: they cannot be a GetPayIn customer.', $order->get_order_number()));

            return '';
        }

        $cached = $this->cached($user_id);

        if ($cached !== null) {
            $id = $this->bring_up_to_date($user_id, $cached['id'], $cached['fields'], $fields);

            if ($id !== null) {
                return $id;
            }
        }

        return $this->find_or_create($user_id, $fields);
    }

    /**
     * Drop the cached id of a user, so the next checkout looks the customer up again.
     *
     * @param int $user_id WordPress user id.
     * @return void
     */
    public function forget($user_id) {
        delete_user_meta((int) $user_id, $this->meta_key());
    }

    /**
     * Send the fields that changed since the customer was last synced.
     *
     * @param int    $user_id WordPress user id.
     * @param string $id      GetPayIn customer id.
     * @param array  $known   Fields the customer is known to have.
     * @param array  $wanted  Fields the customer should have.
     * @return string|null The id to use, an empty string when GetPayIn refused the update (the
     *                      order then goes out with its billing details), or null when the
     *                      customer no longer exists.
     */
    private function bring_up_to_date($user_id, $id, array $known, array $wanted) {
        $changes = $this->changes($known, $wanted);

        if (empty($changes)) {
            return $id;
        }

        $result = $this->api->update_customer($id, $changes);

        if (!empty($result['ok'])) {
            $this->remember($user_id, $id, $wanted);

            return $id;
        }

        if (isset($result['status']) && (int) $result['status'] === 404) {
            $this->forget($user_id);

            return null;
        }

        $this->log(sprintf('GetPayIn customer %s was not updated: %s', $id, $this->failure($result)), 'warning');

        return '';
    }

    /**
     * Find the customer by its reference, or create it.
     *
     * @param int   $user_id WordPress user id.
     * @param array $fields  Fields the customer should have.
     * @return string
     */
    private function find_or_create($user_id, array $fields) {
        $reference = self::reference($user_id);
        $found     = $this->api->find_customers($reference);

        if (empty($found['ok'])) {
            $this->log('GetPayIn customer lookup failed: ' . $this->failure($found), 'warning');

            return '';
        }

        foreach ((array) $found['data'] as $customer) {
            if (is_array($customer) && isset($customer['id'], $customer['external_reference']) && (string) $customer['external_reference'] === $reference) {
                return $this->adopt($user_id, $customer, $fields);
            }
        }

        $payload = array_merge($fields, array('external_reference' => $reference));
        $created = $this->api->create_customer($payload, $this->idempotency_key($user_id, $payload));

        if (empty($created['ok']) || empty($created['data']['id'])) {
            $this->log('GetPayIn customer was not created: ' . $this->failure($created), 'warning');

            return '';
        }

        $this->remember($user_id, (string) $created['data']['id'], $fields);

        return (string) $created['data']['id'];
    }

    /**
     * Use a customer that already exists for the user, updating what differs.
     *
     * @param int   $user_id  WordPress user id.
     * @param array $customer Customer as GetPayIn returned it.
     * @param array $fields   Fields the customer should have.
     * @return string
     */
    private function adopt($user_id, array $customer, array $fields) {
        $id    = (string) $customer['id'];
        $known = array();

        foreach (array('first_name', 'last_name', 'email', 'phone') as $name) {
            if (isset($customer[$name]) && is_scalar($customer[$name]) && (string) $customer[$name] !== '') {
                $known[$name] = (string) $customer[$name];
            }
        }

        $this->remember($user_id, $id, $known);
        $result = $this->bring_up_to_date($user_id, $id, $known, $fields);

        return $result === null ? '' : $result;
    }

    /**
     * The fields to send: those whose value differs, and an empty value for a field that was
     * set and no longer is.
     *
     * @param array $known  Fields the customer has.
     * @param array $wanted Fields the customer should have.
     * @return array<string,string>
     */
    private function changes(array $known, array $wanted) {
        $changes = array();

        foreach ($wanted as $name => $value) {
            if (!isset($known[$name]) || $known[$name] !== $value) {
                $changes[$name] = $value;
            }
        }

        if (isset($known['phone']) && !isset($wanted['phone'])) {
            $changes['phone'] = '';
        }

        return $changes;
    }

    /**
     * The Idempotency-Key of a create: the user and a hash of what is sent, so a retry of the
     * same request returns the first customer and a changed request is a new one. At most 64
     * characters.
     *
     * @param int   $user_id WordPress user id.
     * @param array $payload Fields sent.
     * @return string
     */
    private function idempotency_key($user_id, array $payload) {
        ksort($payload);

        return 'wc_customer_' . (int) $user_id . '_' . substr(hash('sha256', (string) wp_json_encode($payload)), 0, 16);
    }

    /**
     * The cached customer of a user: its id and the fields it was synced with.
     *
     * @param int $user_id WordPress user id.
     * @return array|null
     */
    private function cached($user_id) {
        $meta = get_user_meta($user_id, $this->meta_key(), true);

        if (!is_array($meta) || empty($meta['id']) || !isset($meta['fields']) || !is_array($meta['fields'])) {
            return null;
        }

        return array('id' => (string) $meta['id'], 'fields' => $meta['fields']);
    }

    /**
     * Cache a customer.
     *
     * @param int    $user_id WordPress user id.
     * @param string $id      GetPayIn customer id.
     * @param array  $fields  Fields the customer has.
     * @return void
     */
    private function remember($user_id, $id, array $fields) {
        update_user_meta($user_id, $this->meta_key(), array('id' => $id, 'fields' => $fields));
    }

    /**
     * Name of the user meta that holds the cache for this environment.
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
     * Length in characters.
     *
     * @param string $value Text.
     * @return int
     */
    private static function length($value) {
        return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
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
