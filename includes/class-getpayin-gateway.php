<?php
/**
 * GetPayIn Gateway Class
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * GetPayIn checkout integration for WooCommerce.
 */
class WC_Gateway_Paylink extends WC_Payment_Gateway {

    use Paylink_Saved_Cards;

    const GATEWAY_ID            = 'paylink';
    const TEXT_DOMAIN           = 'paylink-woocommerce';
    const META_INVOICE_ID       = '_paylink_invoice_id';
    const META_INVOICE_IDS      = '_paylink_invoice_ids';
    const META_CHECKOUT_URL     = '_paylink_checkout_url';
    const META_CHECKOUT_EXPIRES = '_paylink_checkout_expires_at';
    const META_CHECKOUT_TOTAL   = '_paylink_checkout_total';
    const META_MANDATE_ID       = '_paylink_mandate_id';
    const META_MANDATE_STATUS   = '_paylink_mandate_status';
    const META_EXTERNAL_REF     = '_paylink_external_reference';
    const META_AUTHORIZED       = '_paylink_authorized_invoice';
    const META_RELEASED         = '_paylink_released_invoices';
    const META_OWN_REFUNDS      = '_paylink_own_refunds';
    const META_PENDING_REFUNDS  = '_paylink_pending_refunds';
    const META_REFUND_EVENTS    = '_paylink_refund_events';
    const META_RETURN_STATE     = '_paylink_return_state';
    const META_STATE_PREFIX     = '_paylink_return_state_';
    const API_ENDPOINT_LIVE     = 'https://pay.getpayin.com';
    const API_ENDPOINT_TEST     = 'https://pay.getpayin.com';
    const LOG_SOURCE            = 'paylink';
    /**
     * Seconds a checkout lock holds, so a double click cannot create two invoices.
     */
    const PROCESS_LOCK_TTL      = 30;
    const SUPPORT_EMAIL         = 'support@getpayin.com';
    const LOGIN_URL             = 'https://pay.getpayin.com/login';
    const RETURN_ROUTE          = 'paylink_return';
    const WEBHOOK_ROUTE         = 'paylink_webhook';
    const CARD_RETURN_ROUTE     = 'paylink_card_return';
    const CARD_STEPUP_ROUTE     = 'paylink_card_stepup';
    const META_CARD_AUTH        = '_paylink_card_authentication';
    const META_TOKENIZE         = '_paylink_tokenize';
    const META_CARD_ATTEMPT     = '_paylink_card_attempt';
    const META_CARD_OPEN        = '_paylink_card_attempt_open';
    const META_CARD_REQUEST     = '_paylink_card_request';
    const META_CARD_RESENDS     = '_paylink_card_resends';
    const META_CARD_SUPERSEDED  = '_paylink_card_superseded';
    const META_CONFIRMING       = '_paylink_confirming';
    const CARD_RESEND_HOOK      = 'paylink_resend_card_charge';
    /**
     * Seconds before the first background resend of a card charge; it doubles each time.
     */
    const CARD_RESEND_DELAY     = 300;
    const CARD_RESEND_MAX       = 5;

    /**
     * How long, in seconds, a refund the plugin sent stays remembered: the Idempotency-Key of a
     * refund whose answer was lost, and the expectation of its own webhook. After that a refund
     * of the same amount is a new refund, and a refund webhook of that amount is not the plugin's.
     */
    const REFUND_MEMORY_TTL = 86400;

    /**
     * Currencies supported by the GetPayIn `/api/integration/init` endpoint.
     * Per the official OpenAPI spec.
     */
    const SUPPORTED_CURRENCIES = array('EGP', 'EUR', 'USD');

    /**
     * Resolved API endpoint.
     *
     * @var string
     */
    private $api_endpoint;

    /**
     * Cached test-mode flag.
     *
     * @var bool
     */
    public $testmode;

    /**
     * Public token (sent to gateway).
     *
     * @var string
     */
    public $public_token;

    /**
     * Hash token (HMAC secret).
     *
     * @var string
     */
    public $hash_token;

    /**
     * Payment action for one-off checkouts: 'capture' or 'authorize'.
     *
     * @var string
     */
    public $payment_mode;

    /**
     * Whether merchant-fixed installments are offered on the hosted checkout.
     *
     * @var bool
     */
    public $installments_enabled;

    /**
     * Fixed number of installments (2–24) when installments are enabled.
     *
     * @var int
     */
    public $installments;

    /**
     * Whether one-off checkouts are embedded in an iframe rather than redirected to.
     *
     * @var bool
     */
    public $iframe_enabled;

    /**
     * Whether to send this site's return/webhook URLs with each request (V2),
     * removing the need to configure them in the GetPayIn dashboard.
     *
     * @var bool
     */
    public $send_own_urls;

    /**
     * Whether orders of logged-in shoppers are linked to GetPayIn customers.
     *
     * @var bool
     */
    public $link_customers;

    /**
     * Whether the order lines are synced to GetPayIn products and sent as `items`.
     *
     * @var bool
     */
    public $send_products;

    /**
     * Whether shoppers may save a card and pay with it later.
     *
     * @var bool
     */
    public $saved_cards;

    /**
     * Lazily-built API client.
     *
     * @var Paylink_Api|null
     */
    private $api = null;

    /**
     * Lazily-built customer sync.
     *
     * @var Paylink_Customers|null
     */
    private $customers = null;

    /**
     * Lazily-built product sync.
     *
     * @var Paylink_Products|null
     */
    private $products = null;

    /**
     * Constructor.
     */
    public function __construct() {
        $this->id                 = self::GATEWAY_ID;
        // No single icon image: get_icon() renders the wallet / card brand strip.
        $this->icon               = '';
        $this->has_fields         = true;
        $this->method_title       = __('GetPayIn', 'paylink-woocommerce');
        $this->method_description = __('Accept payments via GetPayIn in your WooCommerce store.', 'paylink-woocommerce');

        $this->supports = array(
            'products',
            'refunds',
        );

        if (class_exists('Paylink_Subscriptions') && Paylink_Subscriptions::is_available()) {
            $this->supports = array_merge($this->supports, Paylink_Subscriptions::gateway_supports());
        }

        $this->init_form_fields();
        $this->init_settings();

        $this->title        = $this->get_option('title');
        $this->description  = $this->get_option('description');
        $this->enabled      = $this->get_option('enabled');
        $this->testmode     = $this->get_option('testmode') === 'yes';

        if ($this->testmode) {
            $this->public_token = $this->get_option('public_token');
            $this->hash_token   = $this->get_option('hash_token');
        } else {
            $this->public_token = $this->get_option('live_public_token');
            $this->hash_token   = $this->get_option('live_hash_token');
        }

        $this->api_endpoint = $this->testmode ? self::API_ENDPOINT_TEST : self::API_ENDPOINT_LIVE;

        $this->payment_mode         = $this->get_option('payment_mode') === 'authorize' ? 'authorize' : 'capture';
        $this->installments_enabled = $this->get_option('installments_enabled') === 'yes';
        $this->installments         = max(2, min(24, (int) $this->get_option('installments', 3)));
        $this->iframe_enabled       = $this->get_option('iframe_enabled') === 'yes';
        $this->send_own_urls        = $this->get_option('send_own_urls', 'yes') === 'yes';
        $this->link_customers       = $this->get_option('link_customers') === 'yes';
        $this->send_products        = $this->get_option('send_products') === 'yes';
        $this->saved_cards          = $this->get_option('saved_cards') === 'yes';

        if ($this->saved_cards_enabled()) {
            $this->supports[] = 'tokenization';
        }

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_api_paylink_webhook', array($this, 'handle_webhook'));
        add_action('woocommerce_api_paylink_return', array($this, 'handle_payment_return'));
        add_action('woocommerce_api_paylink_health', array($this, 'handle_health_check'));
        add_action('woocommerce_api_' . self::CARD_RETURN_ROUTE, array($this, 'handle_card_return'));
        add_action('woocommerce_api_' . self::CARD_STEPUP_ROUTE, array($this, 'handle_card_stepup'));
        add_action('woocommerce_payment_token_deleted', array($this, 'revoke_deleted_card'), 10, 2);
        add_action('admin_notices', array($this, 'maybe_show_webhook_url_notice'));
        add_action('woocommerce_order_status_changed', array($this, 'handle_status_change'), 10, 4);
        add_action('wp_enqueue_scripts', array($this, 'payment_scripts'));
        add_action('woocommerce_admin_order_data_after_billing_address', array($this, 'render_admin_order_meta'));
        add_action('woocommerce_receipt_' . $this->id, array($this, 'render_iframe_receipt'));
    }

    /**
     * Lazily build the shared API client bound to the active environment's tokens.
     *
     * @return Paylink_Api
     */
    public function api() {
        if ($this->api === null) {
            $logger     = array($this, 'log');
            $this->api  = new Paylink_Api($this->api_endpoint, $this->public_token, $this->hash_token, $logger);
        }

        return $this->api;
    }

    /**
     * Lazily build the customer sync bound to the active environment.
     *
     * @return Paylink_Customers
     */
    private function customers() {
        if ($this->customers === null) {
            $this->customers = new Paylink_Customers($this->api(), substr(hash('sha256', (string) $this->public_token), 0, 10), array($this, 'log'));
        }

        return $this->customers;
    }

    /**
     * Lazily build the product sync bound to the active environment.
     *
     * @return Paylink_Products
     */
    private function products() {
        if ($this->products === null) {
            $this->products = new Paylink_Products($this->api(), substr(hash('sha256', (string) $this->public_token), 0, 10), array($this, 'log'));
        }

        return $this->products;
    }

    /**
     * Initialize Gateway Settings Form Fields.
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'hero' => array(
                'type' => 'paylink_hero',
            ),
            'hub' => array(
                'type' => 'paylink_hub',
            ),
            'urls_notice' => array(
                'title' => __('GetPayIn integration setup', 'paylink-woocommerce'),
                'type'  => 'paylink_urls',
            ),
            'enabled' => array(
                'title'       => __('Enable/Disable', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Enable GetPayIn', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Enable or disable GetPayIn at checkout.', 'paylink-woocommerce'),
            ),
            'title' => array(
                'title'       => __('Title', 'paylink-woocommerce'),
                'type'        => 'text',
                'description' => __('This controls the title which the user sees during checkout. The accepted wallet and card logos are shown automatically beside it, so a short title reads best.', 'paylink-woocommerce'),
                'default'     => __('Credit card or wallet', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __('Description', 'paylink-woocommerce'),
                'type'        => 'textarea',
                'description' => __('This controls the description which the user sees during checkout.', 'paylink-woocommerce'),
                'default'     => __('Pay securely using your card or wallet via GetPayIn.', 'paylink-woocommerce'),
            ),
            'mode_panel' => array(
                'title' => __('Mode & credentials', 'paylink-woocommerce'),
                'type'  => 'paylink_mode_panel',
            ),
            'testmode' => array(
                'type'    => 'paylink_internal',
                'default' => 'yes',
            ),
            'public_token' => array(
                'type'    => 'paylink_internal',
                'default' => '',
            ),
            'hash_token' => array(
                'type'    => 'paylink_internal',
                'default' => '',
            ),
            'live_public_token' => array(
                'type'    => 'paylink_internal',
                'default' => '',
            ),
            'live_hash_token' => array(
                'type'    => 'paylink_internal',
                'default' => '',
            ),
            'payment_options_title' => array(
                'title'       => __('Payment options', 'paylink-woocommerce'),
                'type'        => 'title',
                'description' => __('Fine-tune how GetPayIn charges your customers.', 'paylink-woocommerce'),
            ),
            'payment_mode' => array(
                'title'       => __('Payment action', 'paylink-woocommerce'),
                'type'        => 'select',
                'default'     => 'capture',
                'options'     => array(
                    'capture'   => __('Capture — charge the card immediately', 'paylink-woocommerce'),
                    'authorize' => __('Authorize — hold funds, capture later', 'paylink-woocommerce'),
                ),
                'description' => __('Authorize places a hold and marks the order “On hold”. Moving the order to Processing or Completed captures the funds; moving it to Cancelled releases the hold. Requires authorize mode enabled on your account.', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'installments_enabled' => array(
                'title'       => __('Installments', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Offer fixed installments on the GetPayIn checkout', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Requires installments to be enabled on your GetPayIn account.', 'paylink-woocommerce'),
            ),
            'installments' => array(
                'title'             => __('Number of installments', 'paylink-woocommerce'),
                'type'              => 'number',
                'default'           => '3',
                'custom_attributes' => array('min' => '2', 'max' => '24', 'step' => '1'),
                'description'       => __('Between 2 and 24. Used only when installments are enabled.', 'paylink-woocommerce'),
                'desc_tip'          => true,
            ),
            'iframe_enabled' => array(
                'title'       => __('Embedded checkout', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Load the GetPayIn checkout in an iframe instead of redirecting', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Keeps customers on your store by embedding the hosted checkout. One-off payments only — subscriptions always redirect. Your integration Origin must exactly match your store URL.', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'send_own_urls' => array(
                'title'       => __('Callback URLs', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Send this store’s return & webhook URLs automatically', 'paylink-woocommerce'),
                'default'     => 'yes',
                'description' => __('When enabled (and the store uses HTTPS), the plugin sends its own return and webhook URLs with every request, so you don’t have to register them in the GetPayIn dashboard. They must resolve to your integration’s registered domain. Disable to use the URLs configured in your dashboard instead.', 'paylink-woocommerce'),
            ),
            'link_customers' => array(
                'title'       => __('Customers', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Link orders to GetPayIn customers', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('For a logged-in customer, the plugin finds or creates the matching customer in GetPayIn and sends its id with the order, so their payments are kept together. Guests, and names GetPayIn does not accept (letters and spaces only), are sent as before.', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'send_products' => array(
                'title'       => __('Products', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Send order lines as GetPayIn products', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Saves each product in the order as a product in GetPayIn and sends the order as those products and quantities, so GetPayIn can report on them. Used only when the lines add up to the order total exactly; an order with shipping, fees, coupons or tax on top is sent as a single amount, as before.', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'saved_cards' => array(
                'title'       => __('Saved cards', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Let shoppers save a card', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Logged-in shoppers can keep the card they pay with and pay with it next time, with their bank\'s confirmation when it asks. The card is kept by GetPayIn, never by your store, and deleting it in My account revokes it. Needs saved cards enabled on your GetPayIn account, and works only with the Capture payment action.', 'paylink-woocommerce'),
                'desc_tip'    => true,
            ),
            'hosted_features_note' => array(
                'title'       => __('More options on the hosted checkout', 'paylink-woocommerce'),
                'type'        => 'title',
                'description' => __('Tipping and multi-currency conversion are configured on your GetPayIn account and appear automatically on the hosted checkout — no plugin setting is needed. Subscriptions require the WooCommerce Subscriptions plugin plus recurring payments enabled on your GetPayIn account.', 'paylink-woocommerce'),
            ),
            'test_cards' => array(
                'title' => __('Test cards', 'paylink-woocommerce'),
                'type'  => 'paylink_test_cards',
            ),
            'support_notice' => array(
                'title' => __('Support', 'paylink-woocommerce'),
                'type'  => 'paylink_support',
            ),
            'refund_notice' => array(
                'title' => __('Refunds', 'paylink-woocommerce'),
                'type'  => 'paylink_refund',
            ),
            'footer' => array(
                'type' => 'paylink_footer',
            ),
            'debug' => array(
                'title'       => __('Debug Log', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Enable logging', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => sprintf(
                    /* translators: %s: full path to the log file */
                    __('Log GetPayIn events, such as API requests, inside %s', 'paylink-woocommerce'),
                    '<code>' . esc_html(wc_get_log_file_path(self::LOG_SOURCE)) . '</code>'
                ),
            ),
            'telemetry' => array(
                'title'       => __('Anonymous usage data', 'paylink-woocommerce'),
                'type'        => 'checkbox',
                'label'       => __('Help improve the plugin by sharing anonymous usage data', 'paylink-woocommerce'),
                'default'     => 'no',
                'description' => __('Sends only WordPress + WooCommerce versions, plugin version, currency, and aggregate error counts to GetPayIn once a week. No personal data, no tokens, no order details.', 'paylink-woocommerce'),
            ),
        );
    }

    /**
     * Render an empty row for fields whose value is saved by WC but whose UI is
     * rendered inside the `paylink_mode_panel` custom field above.
     *
     * `WC_Settings_API::get_field_value()` falls back to `validate_text_field` when
     * a type-specific validator is not defined, which sanitizes the posted value
     * the same way as a plain text field — exactly what we want for the tokens
     * and the yes/no testmode value.
     *
     * @param string $key  Field key.
     * @param array  $data Field config (unused).
     * @return string
     */
    public function generate_paylink_internal_html($key, $data) {
        return '';
    }

    /**
     * Stricter sanitizer for `paylink_internal` fields. Strips tags entirely
     * (vs. WC's default text validator which allows post-safe HTML) — appropriate
     * for tokens and the yes/no testmode flag.
     *
     * @param string $key   Field key.
     * @param mixed  $value Posted value.
     * @return string
     */
    public function validate_paylink_internal_field($key, $value) {
        if (is_null($value)) {
            return '';
        }
        return wp_strip_all_tags(trim((string) wp_unslash($value)));
    }

    /**
     * Render the hero / status banner at the very top of the settings page.
     *
     * Spans both columns of the form-table for a banner effect.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_hero_html($key, $data) {
        $saved_mode = $this->get_option('testmode') === 'yes' ? 'test' : 'live';
        $test_pub   = (string) $this->get_option('public_token');
        $test_hash  = (string) $this->get_option('hash_token');
        $live_pub   = (string) $this->get_option('live_public_token');
        $live_hash  = (string) $this->get_option('live_hash_token');
        $enabled    = $this->get_option('enabled') === 'yes';

        if ($saved_mode === 'test') {
            $configured = ($test_pub !== '' && $test_hash !== '');
        } else {
            $configured = ($live_pub !== '' && $live_hash !== '');
        }

        $is_ready = ($enabled && $configured);

        if ($is_ready) {
            $status_class = 'is-ready';
            $status_label = $saved_mode === 'test'
                ? __('Connected · Test mode', 'paylink-woocommerce')
                : __('Connected · Live mode', 'paylink-woocommerce');
            $status_icon  = 'yes-alt';
        } elseif ($enabled && !$configured) {
            $status_class = 'is-warning';
            $status_label = __('Enabled · Credentials missing', 'paylink-woocommerce');
            $status_icon  = 'warning';
        } else {
            $status_class = 'is-idle';
            $status_label = __('Not yet enabled', 'paylink-woocommerce');
            $status_icon  = 'marker';
        }

        // Setup checklist — three high-signal markers.
        $checks = array(
            array(
                'done'  => $configured,
                'label' => $saved_mode === 'test'
                    ? __('Test credentials saved', 'paylink-woocommerce')
                    : __('Live credentials saved', 'paylink-woocommerce'),
            ),
            array(
                'done'  => ($test_pub !== '' && $test_hash !== '') || ($live_pub !== '' && $live_hash !== ''),
                'label' => __('At least one environment configured', 'paylink-woocommerce'),
            ),
            array(
                'done'  => $enabled,
                'label' => __('Gateway enabled at checkout', 'paylink-woocommerce'),
            ),
        );

        ob_start();
        ?>
        <tr valign="top" class="paylink-hero-row">
            <td colspan="2" class="paylink-hero-cell">
                <div class="paylink-hero <?php echo esc_attr($status_class); ?>">
                    <div class="paylink-hero-main">
                        <div class="paylink-hero-brand">
                            <div class="paylink-hero-text">
                                <h2><?php esc_html_e('GetPayIn for WooCommerce', 'paylink-woocommerce'); ?></h2>
                                <p>
                                    <?php
                                    printf(
                                        /* translators: %s: plugin version */
                                        esc_html__('Version %s', 'paylink-woocommerce'),
                                        esc_html(PAYLINK_VERSION)
                                    );
                                    ?>
                                </p>
                            </div>
                        </div>
                        <div class="paylink-hero-status">
                            <span class="paylink-status-pill paylink-status-pill--<?php echo esc_attr($status_class); ?>">
                                <span class="dashicons dashicons-<?php echo esc_attr($status_icon); ?>" aria-hidden="true"></span>
                                <?php echo esc_html($status_label); ?>
                            </span>
                        </div>
                    </div>
                    <ul class="paylink-hero-checklist">
                        <?php foreach ($checks as $item) : ?>
                            <li class="<?php echo $item['done'] ? 'is-done' : 'is-pending'; ?>">
                                <span class="dashicons dashicons-<?php echo $item['done'] ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
                                <?php echo esc_html($item['label']); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the Hub panel — update + license status with one-click "check now"
     * actions for both the manifest and license endpoints.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_hub_html($key, $data) {
        $current_version = PAYLINK_VERSION;

        // Update info.
        $manifest        = class_exists('Paylink_Updater') ? Paylink_Updater::get_manifest() : null;
        $latest_version  = (is_array($manifest) && !isset($manifest['__error']) && !empty($manifest['version']))
            ? (string) $manifest['version']
            : '';
        $update_state    = '';
        if ($latest_version !== '') {
            $update_state = version_compare($latest_version, $current_version, '>') ? 'available' : 'current';
        } elseif (is_array($manifest) && isset($manifest['__error'])) {
            $update_state = 'unreachable';
        } else {
            $update_state = 'unknown';
        }

        $force_check_url = '';
        if (class_exists('Paylink_Updater')) {
            $force_check_url = wp_nonce_url(
                add_query_arg('paylink_force_update_check', '1'),
                Paylink_Updater::FORCE_CHECK_ACTION
            );
        }
        $plugins_screen_url = admin_url('plugins.php');

        // License info.
        $license_state   = class_exists('Paylink_License') ? Paylink_License::get_state() : 'unknown';
        $license_message = class_exists('Paylink_License') ? Paylink_License::get_message() : '';
        $renewal_url     = class_exists('Paylink_License') ? Paylink_License::get_renewal_url() : '';
        $last_checked    = class_exists('Paylink_License') ? Paylink_License::get_last_checked() : 0;

        $license_label = '';
        $license_class = '';
        switch ($license_state) {
            case 'active':
                $license_label = __('Active', 'paylink-woocommerce');
                $license_class = 'is-active';
                break;
            case 'grace':
                $license_label = __('Grace period · renew soon', 'paylink-woocommerce');
                $license_class = 'is-warning';
                break;
            case 'expired':
                $license_label = __('Expired', 'paylink-woocommerce');
                $license_class = 'is-danger';
                break;
            case 'suspended':
                $license_label = __('Suspended', 'paylink-woocommerce');
                $license_class = 'is-danger';
                break;
            default:
                $license_label = __('Not yet verified', 'paylink-woocommerce');
                $license_class = 'is-idle';
                break;
        }

        $update_label = '';
        $update_class = '';
        switch ($update_state) {
            case 'available':
                /* translators: %s: latest version */
                $update_label = sprintf(__('Update available · v%s', 'paylink-woocommerce'), $latest_version);
                $update_class = 'is-warning';
                break;
            case 'current':
                $update_label = __('Up to date', 'paylink-woocommerce');
                $update_class = 'is-active';
                break;
            case 'unreachable':
                $update_label = __('Update server unreachable', 'paylink-woocommerce');
                $update_class = 'is-idle';
                break;
            default:
                $update_label = __('Checking…', 'paylink-woocommerce');
                $update_class = 'is-idle';
                break;
        }

        ob_start();
        ?>
        <tr valign="top" class="paylink-hub-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-hub-card">
                    <div class="paylink-section-head">
                        <span class="dashicons dashicons-cloud" aria-hidden="true"></span>
                        <div>
                            <h3><?php esc_html_e('GetPayIn Hub', 'paylink-woocommerce'); ?></h3>
                            <p><?php esc_html_e('Plugin updates and subscription status for your GetPayIn integration.', 'paylink-woocommerce'); ?></p>
                        </div>
                    </div>

                    <div class="paylink-hub-grid">
                        <div class="paylink-hub-tile">
                            <div class="paylink-hub-tile-head">
                                <span class="dashicons dashicons-update" aria-hidden="true"></span>
                                <span class="paylink-hub-tile-title"><?php esc_html_e('Plugin updates', 'paylink-woocommerce'); ?></span>
                                <span class="paylink-hub-status-pill <?php echo esc_attr($update_class); ?>"><?php echo esc_html($update_label); ?></span>
                            </div>
                            <div class="paylink-hub-tile-body">
                                <p>
                                    <?php
                                    printf(
                                        /* translators: 1: installed version, 2: latest available version (or em dash) */
                                        esc_html__('Installed: %1$s · Latest: %2$s', 'paylink-woocommerce'),
                                        '<code>' . esc_html($current_version) . '</code>', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                        '<code>' . esc_html($latest_version !== '' ? $latest_version : '—') . '</code>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                    );
                                    ?>
                                </p>
                                <div class="paylink-hub-tile-actions">
                                    <?php if ($force_check_url !== '') : ?>
                                        <a href="<?php echo esc_url($force_check_url); ?>" class="button">
                                            <span class="dashicons dashicons-update-alt" aria-hidden="true"></span>
                                            <?php esc_html_e('Check for updates', 'paylink-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($update_state === 'available') : ?>
                                        <a href="<?php echo esc_url($plugins_screen_url); ?>" class="button button-primary">
                                            <span class="dashicons dashicons-download" aria-hidden="true"></span>
                                            <?php esc_html_e('Update now', 'paylink-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <?php
                        $health_url = '';
                        $hash_token = (string) $this->get_option(
                            $this->testmode ? 'hash_token' : 'live_hash_token'
                        );
                        if ($hash_token !== '') {
                            $health_url = add_query_arg(array(
                                'wc-api' => 'paylink_health',
                                'secret' => $this->compute_health_secret($hash_token),
                            ), home_url('/'));
                        }
                        ?>
                        <div class="paylink-hub-tile">
                            <div class="paylink-hub-tile-head">
                                <span class="dashicons dashicons-id" aria-hidden="true"></span>
                                <span class="paylink-hub-tile-title"><?php esc_html_e('Subscription', 'paylink-woocommerce'); ?></span>
                                <span class="paylink-hub-status-pill <?php echo esc_attr($license_class); ?>"><?php echo esc_html($license_label); ?></span>
                            </div>
                            <div class="paylink-hub-tile-body">
                                <p>
                                    <?php
                                    if ($license_message !== '') {
                                        echo esc_html($license_message);
                                    } elseif ($last_checked > 0) {
                                        printf(
                                            /* translators: %s: relative time, e.g. "2 hours ago" */
                                            esc_html__('Last verified %s.', 'paylink-woocommerce'),
                                            esc_html(human_time_diff($last_checked, time()) . ' ' . __('ago', 'paylink-woocommerce'))
                                        );
                                    } else {
                                        esc_html_e('Not yet checked. Verification runs automatically once the integration is configured.', 'paylink-woocommerce');
                                    }
                                    ?>
                                </p>
                                <div class="paylink-hub-tile-actions">
                                    <?php if ($renewal_url !== '') : ?>
                                        <a href="<?php echo esc_url($renewal_url); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
                                            <span class="dashicons dashicons-external" aria-hidden="true"></span>
                                            <?php esc_html_e('Renew subscription', 'paylink-woocommerce'); ?>
                                        </a>
                                    <?php else : ?>
                                        <a href="mailto:<?php echo esc_attr(self::SUPPORT_EMAIL); ?>" class="button">
                                            <span class="dashicons dashicons-email" aria-hidden="true"></span>
                                            <?php esc_html_e('Contact billing', 'paylink-woocommerce'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($health_url !== '') : ?>
                                        <button type="button" class="button paylink-copy-btn" data-paylink-copy="<?php echo esc_attr($health_url); ?>" title="<?php echo esc_attr__('Diagnostic URL — share with GetPayIn support if asked', 'paylink-woocommerce'); ?>">
                                            <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                            <span class="paylink-copy-label"><?php esc_html_e('Copy diagnostic URL', 'paylink-woocommerce'); ?></span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the footer card with quick links.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_footer_html($key, $data) {
        ob_start();
        ?>
        <tr valign="top" class="paylink-footer-row">
            <td colspan="2" class="paylink-footer-cell">
                <div class="paylink-footer">
                    <div class="paylink-footer-item">
                        <span class="dashicons dashicons-book" aria-hidden="true"></span>
                        <a href="https://pay.getpayin.com/docs/payment_integration/index.html" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('API documentation', 'paylink-woocommerce'); ?>
                        </a>
                    </div>
                    <div class="paylink-footer-item">
                        <span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
                        <a href="<?php echo esc_url(self::LOGIN_URL); ?>" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('Open GetPayIn dashboard', 'paylink-woocommerce'); ?>
                        </a>
                    </div>
                    <div class="paylink-footer-item">
                        <span class="dashicons dashicons-email-alt" aria-hidden="true"></span>
                        <a href="mailto:<?php echo esc_attr(self::SUPPORT_EMAIL); ?>">
                            <?php echo esc_html(self::SUPPORT_EMAIL); ?>
                        </a>
                    </div>
                    <div class="paylink-footer-item paylink-footer-item--brand">
                        <?php
                        printf(
                            /* translators: %s: plugin version */
                            esc_html__('GetPayIn for WooCommerce · v%s', 'paylink-woocommerce'),
                            esc_html(PAYLINK_VERSION)
                        );
                        ?>
                    </div>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the test/live tabbed credentials panel.
     *
     * Both tab panels are rendered server-side; a small vanilla-JS file
     * (`assets/js/admin-settings.js`) handles tab clicks and toggles a hidden
     * input that holds the active mode (yes/no) which WC saves under `testmode`.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_mode_panel_html($key, $data) {
        $data = wp_parse_args($data, array(
            'title' => __('Mode & credentials', 'paylink-woocommerce'),
            'class' => '',
        ));

        $saved_mode      = $this->get_option('testmode') === 'yes' ? 'test' : 'live';
        $field_testmode  = $this->get_field_key('testmode');
        $field_test_pub  = $this->get_field_key('public_token');
        $field_test_hash = $this->get_field_key('hash_token');
        $field_live_pub  = $this->get_field_key('live_public_token');
        $field_live_hash = $this->get_field_key('live_hash_token');

        $test_pub  = (string) $this->get_option('public_token');
        $test_hash = (string) $this->get_option('hash_token');
        $live_pub  = (string) $this->get_option('live_public_token');
        $live_hash = (string) $this->get_option('live_hash_token');

        $test_filled = ($test_pub !== '' && $test_hash !== '');
        $live_filled = ($live_pub !== '' && $live_hash !== '');

        ob_start();
        ?>
        <tr valign="top" class="paylink-mode-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-section-head">
                    <span class="dashicons dashicons-admin-network" aria-hidden="true"></span>
                    <div>
                        <h3><?php echo esc_html($data['title']); ?></h3>
                        <p><?php esc_html_e('Choose which environment is active and paste the matching tokens.', 'paylink-woocommerce'); ?></p>
                    </div>
                </div>
                <div class="paylink-mode-panel" data-active-mode="<?php echo esc_attr($saved_mode); ?>">
                    <input type="hidden"
                        id="<?php echo esc_attr($field_testmode); ?>"
                        name="<?php echo esc_attr($field_testmode); ?>"
                        value="<?php echo $saved_mode === 'test' ? 'yes' : 'no'; ?>" />

                    <div class="paylink-active-toggle">
                        <div class="paylink-active-toggle-text">
                            <span class="paylink-active-toggle-title"><?php esc_html_e('Active on the website', 'paylink-woocommerce'); ?></span>
                            <span class="paylink-active-toggle-help"><?php esc_html_e('The highlighted option is the one customers will pay through after you click Save.', 'paylink-woocommerce'); ?></span>
                        </div>
                        <div class="paylink-toggle" role="radiogroup" aria-label="<?php echo esc_attr__('Active environment', 'paylink-woocommerce'); ?>">
                            <button type="button"
                                class="paylink-toggle-option<?php echo $saved_mode === 'test' ? ' is-active' : ''; ?>"
                                data-mode="test"
                                role="radio"
                                aria-checked="<?php echo $saved_mode === 'test' ? 'true' : 'false'; ?>">
                                <span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
                                <?php esc_html_e('Test', 'paylink-woocommerce'); ?>
                            </button>
                            <button type="button"
                                class="paylink-toggle-option<?php echo $saved_mode === 'live' ? ' is-active' : ''; ?>"
                                data-mode="live"
                                role="radio"
                                aria-checked="<?php echo $saved_mode === 'live' ? 'true' : 'false'; ?>">
                                <span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
                                <?php esc_html_e('Live', 'paylink-woocommerce'); ?>
                            </button>
                        </div>
                        <p class="paylink-toggle-hint">
                            <span class="dashicons dashicons-info" aria-hidden="true"></span>
                            <span><?php
                                echo wp_kses(
                                    __('To switch to live: click <strong>Live</strong> above, make sure the live tokens below are filled, then scroll down and click <strong>Save changes</strong>.', 'paylink-woocommerce'),
                                    array('strong' => array())
                                );
                            ?></span>
                        </p>
                    </div>

                    <div class="paylink-creds-stack">
                        <section class="paylink-creds-card paylink-creds-card--test<?php echo $saved_mode === 'test' ? ' is-active' : ''; ?>" data-mode="test">
                            <header class="paylink-creds-head">
                                <span class="dashicons dashicons-admin-tools" aria-hidden="true"></span>
                                <h4><?php esc_html_e('Test credentials', 'paylink-woocommerce'); ?></h4>
                                <span class="paylink-creds-active-pill"><?php esc_html_e('Active', 'paylink-woocommerce'); ?></span>
                                <span class="paylink-mode-creds-state <?php echo $test_filled ? 'is-ready' : 'is-pending'; ?>">
                                    <span class="dashicons dashicons-<?php echo $test_filled ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
                                    <?php echo $test_filled
                                        ? esc_html__('Configured', 'paylink-woocommerce')
                                        : esc_html__('Incomplete', 'paylink-woocommerce'); ?>
                                </span>
                            </header>
                            <p class="paylink-creds-summary"><?php esc_html_e('Sandbox credentials used to verify the integration before going live.', 'paylink-woocommerce'); ?></p>
                            <p class="paylink-mode-field">
                                <label for="<?php echo esc_attr($field_test_pub); ?>">
                                    <?php esc_html_e('Authentication Token', 'paylink-woocommerce'); ?>
                                    <span class="paylink-status-dot <?php echo $test_pub !== '' ? 'is-filled' : 'is-empty'; ?>" aria-hidden="true"></span>
                                </label>
                                <input type="text"
                                    id="<?php echo esc_attr($field_test_pub); ?>"
                                    name="<?php echo esc_attr($field_test_pub); ?>"
                                    value="<?php echo esc_attr($test_pub); ?>"
                                    placeholder="<?php echo esc_attr__('Paste your Test Authentication Token', 'paylink-woocommerce'); ?>"
                                    autocomplete="off"
                                    spellcheck="false" />
                            </p>
                            <p class="paylink-mode-field">
                                <label for="<?php echo esc_attr($field_test_hash); ?>">
                                    <?php esc_html_e('Hash Token', 'paylink-woocommerce'); ?>
                                    <span class="paylink-status-dot <?php echo $test_hash !== '' ? 'is-filled' : 'is-empty'; ?>" aria-hidden="true"></span>
                                </label>
                                <input type="password"
                                    id="<?php echo esc_attr($field_test_hash); ?>"
                                    name="<?php echo esc_attr($field_test_hash); ?>"
                                    value="<?php echo esc_attr($test_hash); ?>"
                                    placeholder="<?php echo esc_attr__('Paste your Test Hash Token', 'paylink-woocommerce'); ?>"
                                    autocomplete="off"
                                    spellcheck="false" />
                            </p>
                            <?php if (!$test_filled) : ?>
                                <p class="paylink-mode-empty"><?php esc_html_e('Both tokens are required to use the test environment.', 'paylink-woocommerce'); ?></p>
                            <?php endif; ?>
                        </section>

                        <section class="paylink-creds-card paylink-creds-card--live<?php echo $saved_mode === 'live' ? ' is-active' : ''; ?>" data-mode="live">
                            <header class="paylink-creds-head">
                                <span class="dashicons dashicons-shield-alt" aria-hidden="true"></span>
                                <h4><?php esc_html_e('Live credentials', 'paylink-woocommerce'); ?></h4>
                                <span class="paylink-creds-active-pill"><?php esc_html_e('Active', 'paylink-woocommerce'); ?></span>
                                <span class="paylink-mode-creds-state <?php echo $live_filled ? 'is-ready' : 'is-pending'; ?>">
                                    <span class="dashicons dashicons-<?php echo $live_filled ? 'yes-alt' : 'marker'; ?>" aria-hidden="true"></span>
                                    <?php echo $live_filled
                                        ? esc_html__('Configured', 'paylink-woocommerce')
                                        : esc_html__('Incomplete', 'paylink-woocommerce'); ?>
                                </span>
                            </header>
                            <div class="paylink-creds-summary paylink-creds-summary--live">
                                <span class="dashicons dashicons-megaphone" aria-hidden="true"></span>
                                <span><?php
                                    printf(
                                        /* translators: %s: support email rendered as a mailto link */
                                        wp_kses(
                                            __('After a successful test transaction, email <a href="mailto:%1$s">%1$s</a> to request a live account, then paste the live tokens here.', 'paylink-woocommerce'),
                                            array('a' => array('href' => array()))
                                        ),
                                        esc_html(self::SUPPORT_EMAIL)
                                    );
                                ?></span>
                            </div>
                            <p class="paylink-mode-field">
                                <label for="<?php echo esc_attr($field_live_pub); ?>">
                                    <?php esc_html_e('Authentication Token', 'paylink-woocommerce'); ?>
                                    <span class="paylink-status-dot <?php echo $live_pub !== '' ? 'is-filled' : 'is-empty'; ?>" aria-hidden="true"></span>
                                </label>
                                <input type="text"
                                    id="<?php echo esc_attr($field_live_pub); ?>"
                                    name="<?php echo esc_attr($field_live_pub); ?>"
                                    value="<?php echo esc_attr($live_pub); ?>"
                                    placeholder="<?php echo esc_attr__('Paste your Live Authentication Token', 'paylink-woocommerce'); ?>"
                                    autocomplete="off"
                                    spellcheck="false" />
                            </p>
                            <p class="paylink-mode-field">
                                <label for="<?php echo esc_attr($field_live_hash); ?>">
                                    <?php esc_html_e('Hash Token', 'paylink-woocommerce'); ?>
                                    <span class="paylink-status-dot <?php echo $live_hash !== '' ? 'is-filled' : 'is-empty'; ?>" aria-hidden="true"></span>
                                </label>
                                <input type="password"
                                    id="<?php echo esc_attr($field_live_hash); ?>"
                                    name="<?php echo esc_attr($field_live_hash); ?>"
                                    value="<?php echo esc_attr($live_hash); ?>"
                                    placeholder="<?php echo esc_attr__('Paste your Live Hash Token', 'paylink-woocommerce'); ?>"
                                    autocomplete="off"
                                    spellcheck="false" />
                            </p>
                            <?php if (!$live_filled) : ?>
                                <p class="paylink-mode-empty"><?php esc_html_e('Both tokens are required to use the live environment.', 'paylink-woocommerce'); ?></p>
                            <?php endif; ?>
                        </section>
                    </div>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the "GetPayIn integration setup" panel on the gateway settings screen.
     *
     * Shows the Origin / Redirection / Webhook URLs as readonly inputs the merchant
     * can copy into the GetPayIn dashboard, plus the step-by-step instructions.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_urls_html($key, $data) {
        $data = wp_parse_args($data, array(
            'title' => __('GetPayIn integration setup', 'paylink-woocommerce'),
            'class' => '',
        ));

        $origin_url  = home_url('/');
        $return_url  = home_url('/?wc-api=paylink_return');
        $webhook_url = home_url('/?wc-api=paylink_webhook');

        $allowed_strong = array('strong' => array());
        $allowed_link   = array('a' => array('href' => array(), 'target' => array(), 'rel' => array()));

        ob_start();
        ?>
        <tr valign="top" class="paylink-urls-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-setup-box">
                    <div class="paylink-section-head">
                        <span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
                        <div>
                            <h3><?php esc_html_e('Setup steps', 'paylink-woocommerce'); ?></h3>
                            <p><?php esc_html_e('Follow these steps in your GetPayIn dashboard, then return here to paste the tokens.', 'paylink-woocommerce'); ?></p>
                        </div>
                    </div>
                        <ol class="paylink-step-list">
                            <li>
                                <span class="paylink-step-num">1</span>
                                <div class="paylink-step-body">
                                    <?php
                                    printf(
                                        /* translators: %s: GetPayIn login URL */
                                        wp_kses(__('Log in to your <a href="%s" target="_blank" rel="noopener noreferrer">GetPayIn account</a>.', 'paylink-woocommerce'), $allowed_link),
                                        esc_url(self::LOGIN_URL)
                                    );
                                    ?>
                                </div>
                            </li>
                            <li>
                                <span class="paylink-step-num">2</span>
                                <div class="paylink-step-body">
                                    <?php echo wp_kses(__('Go to <strong>Settings → Payment Integrations</strong> and click <strong>Add new integration</strong>.', 'paylink-woocommerce'), $allowed_strong); ?>
                                </div>
                            </li>
                            <li>
                                <span class="paylink-step-num">3</span>
                                <div class="paylink-step-body">
                                    <p class="paylink-step-text"><?php esc_html_e('Enter an integration name, then copy the URLs below into the matching fields:', 'paylink-woocommerce'); ?></p>
                                    <div class="paylink-url-list">
                                        <?php
                                        $url_rows = array(
                                            array('label' => __('Origin domain', 'paylink-woocommerce'),    'value' => $origin_url),
                                            array('label' => __('Redirection URL', 'paylink-woocommerce'), 'value' => $return_url),
                                            array('label' => __('Webhook URL', 'paylink-woocommerce'),     'value' => $webhook_url),
                                        );
                                        foreach ($url_rows as $row) :
                                            ?>
                                            <div class="paylink-url-row">
                                                <span class="paylink-url-label"><?php echo esc_html($row['label']); ?></span>
                                                <span class="paylink-copy-group">
                                                    <input type="text" readonly value="<?php echo esc_attr($row['value']); ?>" data-paylink-copy-source />
                                                    <button type="button" class="button paylink-copy-btn" data-paylink-copy="<?php echo esc_attr($row['value']); ?>">
                                                        <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                                        <span class="paylink-copy-label"><?php esc_html_e('Copy', 'paylink-woocommerce'); ?></span>
                                                    </button>
                                                </span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </li>
                            <li>
                                <span class="paylink-step-num">4</span>
                                <div class="paylink-step-body">
                                    <?php esc_html_e('Save the new integration.', 'paylink-woocommerce'); ?>
                                </div>
                            </li>
                            <li>
                                <span class="paylink-step-num">5</span>
                                <div class="paylink-step-body">
                                    <?php echo wp_kses(__('Open the integration in <strong>Edit</strong> mode and copy the <strong>Authentication Token</strong> and <strong>Hash Token</strong>.', 'paylink-woocommerce'), $allowed_strong); ?>
                                </div>
                            </li>
                            <li>
                                <span class="paylink-step-num">6</span>
                                <div class="paylink-step-body">
                                    <?php echo wp_kses(__('Paste them into the <strong>Authentication Token</strong> and <strong>Hash Token</strong> fields in the Mode &amp; credentials panel below, then save these settings.', 'paylink-woocommerce'), $allowed_strong); ?>
                                </div>
                            </li>
                        </ol>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the test-cards reference panel on the gateway settings screen.
     *
     * Only rendered while Test Mode is enabled — they have no effect in production
     * and would only confuse merchants on a live site.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_test_cards_html($key, $data) {
        if ($this->get_option('testmode') !== 'yes') {
            return '';
        }

        $data = wp_parse_args($data, array(
            'title' => __('Test cards', 'paylink-woocommerce'),
            'class' => '',
        ));

        // Use any future expiry date and any matching-length CVN/CVV.
        // outcome_kind: 'approved' | 'declined' (for badge color).
        $cards = array(
            array('brand' => __('Visa', 'paylink-woocommerce'),                 'number' => '4111 1111 1111 1111', 'cvn' => '123',  'outcome' => __('Approved', 'paylink-woocommerce'),                       'outcome_kind' => 'approved'),
            array('brand' => __('Visa', 'paylink-woocommerce'),                 'number' => '4000 0000 0000 0002', 'cvn' => '123',  'outcome' => __('Declined (do not honor)', 'paylink-woocommerce'),         'outcome_kind' => 'declined'),
            array('brand' => __('Visa', 'paylink-woocommerce'),                 'number' => '4000 0000 0000 9995', 'cvn' => '123',  'outcome' => __('Declined (insufficient funds)', 'paylink-woocommerce'),   'outcome_kind' => 'declined'),
            array('brand' => __('Visa', 'paylink-woocommerce'),                 'number' => '4000 0000 0000 0069', 'cvn' => '123',  'outcome' => __('Declined (expired card)', 'paylink-woocommerce'),         'outcome_kind' => 'declined'),
            array('brand' => __('Mastercard', 'paylink-woocommerce'),           'number' => '5555 5555 5555 4444', 'cvn' => '123',  'outcome' => __('Approved', 'paylink-woocommerce'),                       'outcome_kind' => 'approved'),
            array('brand' => __('Mastercard (2-series)', 'paylink-woocommerce'),'number' => '2222 4000 7000 0005', 'cvn' => '123',  'outcome' => __('Approved', 'paylink-woocommerce'),                       'outcome_kind' => 'approved'),
        );

        ob_start();
        ?>
        <tr valign="top" class="paylink-test-cards-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-test-cards-box">
                    <div class="paylink-section-head">
                        <span class="dashicons dashicons-money-alt" aria-hidden="true"></span>
                        <div>
                            <h3><?php esc_html_e('Sandbox card numbers', 'paylink-woocommerce'); ?></h3>
                            <p><?php esc_html_e('Use any future expiry date and any matching-length CVN. Click a card number to copy it.', 'paylink-woocommerce'); ?></p>
                        </div>
                    </div>
                        <table class="widefat striped paylink-test-cards-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Brand', 'paylink-woocommerce'); ?></th>
                                    <th><?php esc_html_e('Card number', 'paylink-woocommerce'); ?></th>
                                    <th><?php esc_html_e('CVN', 'paylink-woocommerce'); ?></th>
                                    <th><?php esc_html_e('Expected outcome', 'paylink-woocommerce'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($cards as $card) : ?>
                                    <tr>
                                        <td><?php echo esc_html($card['brand']); ?></td>
                                        <td>
                                            <button type="button" class="paylink-test-card-number" data-paylink-copy="<?php echo esc_attr(str_replace(' ', '', $card['number'])); ?>" title="<?php echo esc_attr__('Click to copy', 'paylink-woocommerce'); ?>">
                                                <?php echo esc_html($card['number']); ?>
                                            </button>
                                        </td>
                                        <td><code><?php echo esc_html($card['cvn']); ?></code></td>
                                        <td>
                                            <span class="paylink-outcome paylink-outcome--<?php echo esc_attr($card['outcome_kind']); ?>">
                                                <span class="dashicons dashicons-<?php echo $card['outcome_kind'] === 'approved' ? 'yes-alt' : 'dismiss'; ?>" aria-hidden="true"></span>
                                                <?php echo esc_html($card['outcome']); ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the support contact panel on the gateway settings screen.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_support_html($key, $data) {
        $data = wp_parse_args($data, array(
            'title' => __('Support', 'paylink-woocommerce'),
            'class' => '',
        ));

        ob_start();
        ?>
        <tr valign="top" class="paylink-support-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-support-box">
                        <div class="paylink-support-icon" aria-hidden="true">
                            <span class="dashicons dashicons-email-alt"></span>
                        </div>
                        <div class="paylink-support-body">
                            <h3 class="paylink-support-title"><?php esc_html_e('Need a hand?', 'paylink-woocommerce'); ?></h3>
                            <p class="paylink-support-text">
                                <?php esc_html_e('Reach the GetPayIn team for onboarding, live credentials, or any integration questions:', 'paylink-woocommerce'); ?>
                            </p>
                            <div class="paylink-support-actions">
                                <a href="mailto:<?php echo esc_attr(self::SUPPORT_EMAIL); ?>" class="button button-primary">
                                    <span class="dashicons dashicons-email" aria-hidden="true"></span>
                                    <?php
                                    printf(
                                        /* translators: %s: support email address */
                                        esc_html__('Email %s', 'paylink-woocommerce'),
                                        esc_html(self::SUPPORT_EMAIL)
                                    );
                                    ?>
                                </a>
                                <button type="button" class="button paylink-copy-btn" data-paylink-copy="<?php echo esc_attr(self::SUPPORT_EMAIL); ?>">
                                    <span class="dashicons dashicons-admin-page" aria-hidden="true"></span>
                                    <span class="paylink-copy-label"><?php esc_html_e('Copy email', 'paylink-woocommerce'); ?></span>
                                </button>
                            </div>
                        </div>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Render the refund-info panel: refunds are issued from the order screen, in full or in
     * part, and GetPayIn returns the money to the shopper's card.
     *
     * @param string $key  Field key.
     * @param array  $data Field config.
     * @return string
     */
    public function generate_paylink_refund_html($key, $data) {
        $data = wp_parse_args($data, array(
            'title' => __('Refunds', 'paylink-woocommerce'),
            'class' => '',
        ));

        ob_start();
        ?>
        <tr valign="top" class="paylink-refund-row">
            <td colspan="2" class="paylink-fullwidth-cell">
                <div class="paylink-refund-box">
                    <div class="paylink-refund-icon" aria-hidden="true">
                        <span class="dashicons dashicons-undo"></span>
                    </div>
                    <div class="paylink-refund-body">
                        <h3 class="paylink-refund-title"><?php esc_html_e('How to issue a refund', 'paylink-woocommerce'); ?></h3>
                        <p class="paylink-refund-text">
                            <?php esc_html_e('Open the order and use the Refund button, in full or for part of the amount. The plugin asks GetPayIn to return the money to the shopper’s card and records the refund on the order. A refund made from your GetPayIn dashboard is recorded on the order too.', 'paylink-woocommerce'); ?>
                        </p>
                    </div>
                </div>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * The wallets and card schemes the hosted checkout accepts.
     *
     * Single source of truth for both checkouts: the classic checkout renders these
     * beside the option the customer selects (see get_icon()) and inside the expanded
     * payment form, and the blocks integration hands the same list to the block.
     *
     * @return array[] Each entry: id, src, alt, class.
     */
    public static function payment_logos() {
        return array(
            array(
                'id'    => 'apple-pay',
                'src'   => PAYLINK_PLUGIN_URL . 'assets/images/apple-pay.png',
                'alt'   => __('Apple Pay', 'paylink-woocommerce'),
                'class' => '',
            ),
            array(
                'id'    => 'google-pay',
                'src'   => PAYLINK_PLUGIN_URL . 'assets/images/google-pay.png',
                'alt'   => __('Google Pay', 'paylink-woocommerce'),
                'class' => '',
            ),
            array(
                'id'    => 'visa',
                'src'   => PAYLINK_PLUGIN_URL . 'assets/images/visa.png',
                'alt'   => __('Visa', 'paylink-woocommerce'),
                'class' => '',
            ),
            array(
                'id'    => 'mastercard',
                'src'   => PAYLINK_PLUGIN_URL . 'assets/images/mastercard.png',
                'alt'   => __('Mastercard', 'paylink-woocommerce'),
                'class' => '',
            ),
        );
    }

    /**
     * Markup for the brand logo strip.
     *
     * @param string $extra_class Additional class on the wrapper element.
     * @return string
     */
    public static function payment_logos_html($extra_class = '') {
        $html = '<span class="' . esc_attr(trim('getpayin-payment-logos ' . $extra_class)) . '"'
            . ' role="list" aria-label="' . esc_attr__('Supported payment methods', 'paylink-woocommerce') . '">';

        foreach (self::payment_logos() as $logo) {
            $html .= '<img src="' . esc_url($logo['src']) . '" alt="' . esc_attr($logo['alt']) . '"'
                . ($logo['class'] !== '' ? ' class="' . esc_attr($logo['class']) . '"' : '')
                . ' role="listitem" />';
        }

        return $html . '</span>';
    }

    /**
     * Icon shown beside the payment option the customer selects at checkout.
     *
     * WooCommerce prints this inside the option's label, so the shopper can see which
     * wallets and cards GetPayIn accepts before expanding it. Overridden because the
     * gateway shows a strip of brand logos rather than one icon image.
     *
     * @return string
     */
    public function get_icon() {
        $icon = self::payment_logos_html('getpayin-payment-logos--inline');

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * Whether the cart sets up a subscription. Subscriptions always redirect to the
     * hosted checkout, even when Embedded checkout is enabled.
     *
     * @return bool
     */
    public static function cart_has_subscription() {
        return class_exists('WC_Subscriptions_Cart')
            && method_exists('WC_Subscriptions_Cart', 'cart_contains_subscription')
            && WC_Subscriptions_Cart::cart_contains_subscription();
    }

    /**
     * What the customer is told will happen after they place the order.
     *
     * @param bool $embedded Whether the hosted checkout will be embedded on this store.
     * @return string
     */
    public static function checkout_notice($embedded = false) {
        if ($embedded) {
            return __('The secure GetPayIn payment form opens on the next step, without leaving this store.', 'paylink-woocommerce');
        }

        return __('You will be redirected to GetPayIn to complete your payment.', 'paylink-woocommerce');
    }

    /**
     * Payment form on checkout page.
     */
    public function payment_fields() {
        if ($this->description) {
            echo wp_kses_post(wpautop(wptexturize($this->description)));
        }

        $embedded = $this->iframe_enabled && !self::cart_has_subscription();

        // No logo strip here: WooCommerce already prints get_icon() in the option's
        // own label, and repeating it under the description showed it twice.
        printf(
            '<div id="paylink-payment-form"><p>%s</p></div>',
            esc_html(self::checkout_notice($embedded))
        );

        $this->render_saved_card_fields();
    }

    /**
     * Process the payment and return the result.
     *
     * @param int $order_id Order ID.
     * @return array
     */
    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (!$order) {
            return $this->payment_failure(__('Order not found.', 'paylink-woocommerce'));
        }

        if (empty($this->public_token) || empty($this->hash_token)) {
            $this->log('Payment aborted: gateway credentials are not configured.', 'error');
            return $this->payment_failure(__('GetPayIn is not configured. Please contact the store administrator.', 'paylink-woocommerce'));
        }

        if (!$this->is_currency_supported($order->get_currency())) {
            $this->log(sprintf('Payment aborted: order currency %s is not supported by GetPayIn.', $order->get_currency()), 'warning');
            return $this->payment_failure(sprintf(
                /* translators: 1: order currency code, 2: comma-separated supported currencies */
                __('GetPayIn does not support %1$s. Supported currencies: %2$s.', 'paylink-woocommerce'),
                $order->get_currency(),
                implode(', ', $this->get_supported_currencies())
            ));
        }

        /**
         * Let the subscriptions layer take over when the order sets up a
         * subscription. It returns a WC process_payment array, or null to let the
         * one-off flow below handle an ordinary order.
         *
         * @param array|null $result Subscription result, or null to passthrough.
         * @param WC_Order   $order  Order instance.
         * @param self       $gateway Gateway instance.
         */
        $subscription_result = apply_filters('paylink_process_subscription_payment', null, $order, $this);
        if (is_array($subscription_result)) {
            return $subscription_result;
        }

        $saved_token = $this->posted_saved_token($order);
        if ($saved_token === null) {
            $this->mark_card_attempt_superseded($order);
        }
        $existing_checkout_url = $saved_token === null ? $this->get_reusable_checkout_url($order) : '';
        if ($existing_checkout_url) {
            $this->log(sprintf('Reusing existing GetPayIn checkout for order #%d', $order->get_id()));
            return $this->checkout_success_response($order, $existing_checkout_url);
        }

        // Short-lived lock prevents a fast double-click from creating two GetPayIn invoices.
        $lock_key = 'paylink_lock_' . (int) $order_id;
        if (get_transient($lock_key)) {
            $this->log(sprintf('Concurrent process_payment ignored for order #%d (lock held).', $order_id), 'warning');
            return $this->payment_failure(__('A payment is already being processed for this order. Please wait a moment.', 'paylink-woocommerce'));
        }
        set_transient($lock_key, time(), self::PROCESS_LOCK_TTL);

        try {
            if ($saved_token !== null) {
                return $this->process_saved_card_payment($order, $saved_token);
            }

            $fields = $this->build_checkout_fields($order);

            /**
             * Filter the checkout fields before they are signed and sent to GetPayIn.
             *
             * Shape: array( 'signed' => array<string,string>, 'unsigned' => array<string,string> ).
             * The `signed` map MUST stay in the server's canonical field order — reordering
             * it will invalidate the HMAC signature.
             *
             * @param array    $fields  Signed + unsigned field maps.
             * @param WC_Order $order   Order instance.
             * @param self     $gateway Gateway instance.
             */
            $fields = apply_filters('paylink_checkout_fields', $fields, $order, $this);

            $result = $this->send_checkout($order, $fields);

            if (empty($result['ok']) && $this->refused_linked_records($result, $fields)) {
                $this->log(sprintf('GetPayIn refused the linked records of order #%d; retrying with the billing details.', $order->get_id()), 'warning');
                $this->customers()->forget((int) $order->get_customer_id());
                if (isset($fields['signed']['items'])) {
                    $this->products()->forget_order($order);
                }
                $fields = apply_filters('paylink_checkout_fields', $this->build_checkout_fields($order, true), $order, $this);
                $result = $this->send_checkout($order, $fields);
            }

            if (empty($result['ok'])) {
                throw new Exception(isset($result['error']) ? $result['error'] : __('Unknown error from GetPayIn.', 'paylink-woocommerce'));
            }

            $checkout_url = $result['checkout_url'];
            $invoice_id   = $result['invoice_id'];

            $this->remember_invoice($order, (string) $invoice_id);
            $this->remember_checkout_identity($order, (string) $invoice_id, isset($fields['unsigned']) && is_array($fields['unsigned']) ? $fields['unsigned'] : array());
            $order->update_meta_data(self::META_INVOICE_ID, $invoice_id);
            $order->update_meta_data(self::META_CHECKOUT_URL, $checkout_url);
            $order->update_meta_data(self::META_CHECKOUT_EXPIRES, $result['expires_at']);
            $order->update_meta_data(self::META_CHECKOUT_TOTAL, $this->order_total_signature($order));
            $order->save();

            $order->add_order_note(sprintf(
                /* translators: %s: GetPayIn invoice ID */
                __('GetPayIn checkout link issued (invoice %s).', 'paylink-woocommerce'),
                $invoice_id
            ));

            /**
             * Fires after a GetPayIn checkout has been issued for an order.
             *
             * @param WC_Order $order        Order instance.
             * @param string   $invoice_id   GetPayIn invoice identifier.
             * @param string   $checkout_url GetPayIn checkout URL.
             */
            do_action('paylink_checkout_initiated', $order, $invoice_id, $checkout_url);

            return $this->checkout_success_response($order, $checkout_url);

        } catch (Exception $e) {
            $message = $e->getMessage();
            $this->log('Error processing payment: ' . $message, 'error');
            return $this->payment_failure(sprintf(
                /* translators: %s: error detail from the gateway */
                __('Payment error: %s', 'paylink-woocommerce'),
                wp_strip_all_tags($message)
            ));
        } finally {
            delete_transient($lock_key);
        }
    }

    /**
     * Send the checkout fields to GetPayIn with the order's Idempotency-Key.
     *
     * @param WC_Order $order  Order instance.
     * @param array    $fields Signed and unsigned field maps.
     * @return array Result of Paylink_Api::create_checkout().
     */
    private function send_checkout($order, array $fields) {
        $signed   = isset($fields['signed']) && is_array($fields['signed']) ? $fields['signed'] : array();
        $unsigned = isset($fields['unsigned']) && is_array($fields['unsigned']) ? $fields['unsigned'] : array();

        return $this->api()->create_checkout($signed, $unsigned, $this->build_idempotency_key($order, $signed, $unsigned));
    }

    /**
     * Whether GetPayIn refused a checkout because of something the plugin added to it: the
     * `customer_id` (a customer deleted in GetPayIn since it was cached), the `items` (a product
     * that is gone, or a `currency` that does not match the products'), or saving
     * the card (`tokenize_*` codes, for an account that cannot keep cards). The checkout is then
     * sent once more without them.
     *
     * @param array $result Failed result of Paylink_Api::create_checkout().
     * @param array $fields Fields that were sent.
     * @return bool
     */
    private function refused_linked_records($result, array $fields) {
        $signed   = isset($fields['signed']) && is_array($fields['signed']) ? $fields['signed'] : array();
        $unsigned = isset($fields['unsigned']) && is_array($fields['unsigned']) ? $fields['unsigned'] : array();

        if (isset($unsigned['tokenize']) && isset($result['code']) && strpos((string) $result['code'], 'tokenize_') === 0) {
            return true;
        }

        if (!isset($signed['customer_id']) && !isset($signed['items'])) {
            return false;
        }

        foreach (array_keys(isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : array()) as $field) {
            if ($field === 'customer_id' || $field === 'items' || strpos((string) $field, 'items.') === 0 || ($field === 'currency' && isset($signed['items']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build a checkout failure response that works for both classic and blocks checkout.
     *
     * Classic checkout reads notices added via wc_add_notice. WC Blocks reads the `messages`
     * key in the returned array, so we set both.
     *
     * @param string $message Customer-facing message.
     * @return array
     */
    private function payment_failure($message) {
        wc_add_notice($message, 'error');

        return array(
            'result'   => 'failure',
            'messages' => $message,
        );
    }

    /**
     * Build the process_payment success response for a one-off checkout.
     *
     * When Embedded checkout is enabled (one-off orders only), the customer is sent
     * to the order-pay (receipt) page, which renders the hosted checkout inside an
     * iframe rather than navigating away from the store. Otherwise the customer is
     * redirected straight to the hosted checkout as before.
     *
     * @param WC_Order $order        Order instance.
     * @param string   $checkout_url Hosted GetPayIn checkout URL (carries iframe=1 when embedded).
     * @return array
     */
    private function checkout_success_response($order, $checkout_url) {
        if ($this->iframe_enabled && !$this->order_is_subscription($order)) {
            $order->update_meta_data(self::META_CHECKOUT_URL, $checkout_url);
            $order->save();

            return array(
                'result'   => 'success',
                'redirect' => $order->get_checkout_payment_url(true),
            );
        }

        return array(
            'result'   => 'success',
            'redirect' => $checkout_url,
        );
    }

    /**
     * Render the embedded (iframe) checkout on the order-pay (receipt) page.
     *
     * Hooked on `woocommerce_receipt_{$id}`. Reached only when Embedded checkout is
     * enabled and `process_payment()` redirected the customer here instead of to the
     * hosted checkout. The hosted checkout, loaded in iframe mode, posts an unsigned
     * `paylink_payment` message on completion (not proof of payment); a small static listener
     * (assets/js/iframe-checkout.js) moves the top window to the order-received or
     * pay page accordingly. No inline JS is emitted, so the output is CSP-safe.
     *
     * @param int $order_id Order ID.
     */
    public function render_iframe_receipt($order_id) {
        $order = wc_get_order($order_id);

        $checkout_url = $order ? (string) $order->get_meta(self::META_CHECKOUT_URL) : '';

        if (!$order || $checkout_url === '') {
            echo '<p class="getpayin-embedded-error">'
                . esc_html__('The checkout could not be loaded. Please try placing your order again.', 'paylink-woocommerce')
                . ' <a href="' . esc_url(wc_get_cart_url()) . '">'
                . esc_html__('Return to cart', 'paylink-woocommerce')
                . '</a></p>';
            return;
        }

        // Origin the checkout posts its completion message from — the scheme://host of
        // the configured GetPayIn API base URL the API client talks to.
        $origin = $this->checkout_origin();

        $success_url = $order->get_checkout_order_received_url();
        $fail_url    = $order->get_checkout_payment_url(false);

        wp_enqueue_script(
            'getpayin-iframe-checkout',
            PAYLINK_PLUGIN_URL . 'assets/js/iframe-checkout.js',
            array(),
            PAYLINK_VERSION,
            true
        );

        printf(
            '<div id="getpayin-embedded-checkout" data-checkout-url="%s" data-origin="%s" data-success-url="%s" data-fail-url="%s">'
                . '<iframe class="getpayin-embedded-frame" src="%1$s" allow="payment *" allowpaymentrequest="true" style="width:100%%;min-height:640px;height:82vh;border:0;"></iframe>'
                . '<p class="getpayin-embedded-fallback"><a href="%1$s" target="_top">%5$s</a></p>'
            . '</div>',
            esc_url($checkout_url),
            esc_url($origin),
            esc_url($success_url),
            esc_url($fail_url),
            esc_html__('Trouble viewing the checkout? Open it in this window', 'paylink-woocommerce')
        );
    }

    /**
     * Scheme://host of the active GetPayIn checkout endpoint — the exact origin the
     * hosted checkout stamps on its `paylink_payment` postMessage. Derived from the
     * same base URL the API client uses so the two never drift.
     *
     * @return string
     */
    private function checkout_origin() {
        $parts = wp_parse_url($this->api_endpoint);

        if (empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }

    /**
     * Build the signed + unsigned checkout fields for the GetPayIn v2 init call.
     *
     * The `signed` map is ordered to match the server's signature contract exactly:
     * first_name, last_name, email, order_title, order_amount, address, city,
     * country, currency, [redirection_url], [webhook_url]. Unsigned fields
     * (external_reference, return_state, payment_mode, installments) travel in the body
     * but are excluded from both signatures.
     *
     * With Link orders to GetPayIn customers on, a logged-in shopper's order sends `customer_id`
     * (after `webhook_url`, where GetPayIn signs it) in place of first_name, last_name and
     * email. With Send order lines as GetPayIn products on, an order whose lines add up to its
     * total sends `items` (last, after `customer_id`) in place of order_title and order_amount.
     * `$plain` builds the request without either, for the retry after GetPayIn refused one.
     *
     * @param WC_Order $order Order instance.
     * @param bool     $plain Whether to leave out what links the order to GetPayIn records.
     * @return array{signed: array<string,string>, unsigned: array<string,string>}
     */
    private function build_checkout_fields($order, $plain = false) {
        $address_line_1 = $this->normalize_field($order->get_billing_address_1());
        $address_line_2 = $this->normalize_field($order->get_billing_address_2());

        $signed = array(
            'first_name'   => $this->normalize_field($order->get_billing_first_name()),
            'last_name'    => $this->normalize_field($order->get_billing_last_name()),
            'email'        => $this->normalize_field($order->get_billing_email()),
            'order_title'  => $this->normalize_field(sprintf(
                /* translators: %s: order number */
                __('Order #%s', 'paylink-woocommerce'),
                $order->get_order_number()
            )),
            'order_amount' => $this->normalize_amount($order->get_total(), $order->get_currency()),
            'address'      => $this->normalize_field(Paylink_Signature::trim($address_line_1 . ' ' . $address_line_2)),
            'city'         => $this->normalize_field($order->get_billing_city()),
            'country'      => $this->normalize_field($order->get_billing_country()),
            'currency'     => $this->normalize_field($order->get_currency()),
        );

        $own_urls = $this->maybe_own_callback_urls();
        if ($own_urls !== null) {
            $signed['redirection_url'] = $own_urls['redirection_url'];
            $signed['webhook_url']     = $own_urls['webhook_url'];
        }

        $customer_id = $this->link_customers && !$plain ? $this->customers()->customer_id_for_order($order) : '';
        if ($customer_id !== '') {
            unset($signed['first_name'], $signed['last_name'], $signed['email']);
            $signed['customer_id'] = $customer_id;
        }

        $items = $this->send_products && !$plain ? $this->products()->items_for_order($order) : null;
        if ($items !== null) {
            unset($signed['order_title'], $signed['order_amount']);
            $signed['items'] = $items;
        }

        $unsigned = array(
            'external_reference' => $this->order_reference($order),
            'return_state'       => $this->order_return_state($order),
        );
        if (!$plain && $this->saved_cards_enabled() && (int) $order->get_customer_id() > 0 && $this->posted_save_card() && !$this->order_is_subscription($order)) {
            $unsigned['tokenize']                  = '1';
            $unsigned['tokenization_consent_text'] = self::save_card_consent_text();
        }
        if ($this->payment_mode === 'authorize') {
            $unsigned['payment_mode'] = 'authorize';
        }
        if ($this->installments_enabled) {
            $unsigned['installments_enabled'] = '1';
            $unsigned['installments']         = (string) $this->installments;
        }

        // Embedded (iframe) checkout is one-off only: the server signs the flag on the
        // one-off /init path but not on the recurring path, so subscriptions always
        // redirect. Guard defensively even though subscriptions early-return before we
        // ever reach checkout creation, so a mixed cart can never be baked as iframe.
        if ($this->iframe_enabled && !$this->order_is_subscription($order)) {
            $unsigned['iframe'] = '1';
        }

        return array('signed' => $signed, 'unsigned' => $unsigned);
    }

    /**
     * Whether the order sets up a WooCommerce subscription (parent / resubscribe /
     * switch). Mirrors the detection used by the subscriptions bridge; when
     * WooCommerce Subscriptions is not active there are no subscription orders, so
     * this is always false.
     *
     * @param WC_Order $order Order instance.
     * @return bool
     */
    private function order_is_subscription($order) {
        return function_exists('wcs_order_contains_subscription')
            && wcs_order_contains_subscription($order, array('parent', 'resubscribe', 'switch'));
    }

    /**
     * This site's return + webhook URLs, sent per-request so the merchant does not
     * have to register them in the dashboard. Returns null when disabled or when the
     * site is not served over HTTPS (the server rejects non-HTTPS callback URLs).
     *
     * @return array{redirection_url: string, webhook_url: string}|null
     */
    private function maybe_own_callback_urls() {
        if (!$this->send_own_urls) {
            return null;
        }

        $return_url  = home_url('/?wc-api=' . self::RETURN_ROUTE);
        $webhook_url = home_url('/?wc-api=' . self::WEBHOOK_ROUTE);

        if (strtolower((string) wp_parse_url($return_url, PHP_URL_SCHEME)) !== 'https') {
            $this->log('Per-request callback URLs skipped: the store is not served over HTTPS.', 'warning');
            return null;
        }

        return array(
            'redirection_url' => $return_url,
            'webhook_url'     => $webhook_url,
        );
    }

    /**
     * The reference sent with a checkout so every result for it names the order: the order
     * number, trimmed, at most 255 characters (GetPayIn's limit).
     *
     * @param WC_Order $order Order instance.
     * @return string
     */
    private function order_reference($order) {
        $reference = Paylink_Signature::trim((string) $order->get_order_number());

        return function_exists('mb_substr') ? mb_substr($reference, 0, 255) : substr($reference, 0, 255);
    }

    /**
     * The random value that comes back on the browser return as `state`. One per order, made on
     * the first checkout and reused afterwards, so a retry of the same checkout keeps its
     * Idempotency-Key. The order is saved as soon as the value is made, before the request that
     * sends it, so a checkout that fails and is tried again finds the same value. Letters and digits only, 32 characters (GetPayIn allows letters,
     * digits, `-` and `_`, up to 128).
     *
     * @param WC_Order $order Order instance.
     * @return string
     */
    private function order_return_state($order) {
        $state = (string) $order->get_meta(self::META_RETURN_STATE);

        if ($state === '') {
            $state = (string) wp_generate_password(32, false, false);
            $order->update_meta_data(self::META_RETURN_STATE, $state);
            $order->save();
        }

        return $state;
    }

    /**
     * Keep what the checkout just issued was created with: the reference it carries on every
     * result, and the `state` its return link must bring back. The state is kept per invoice,
     * so an earlier invoice of the order that was made without one is not refused.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id The invoice just issued.
     * @param array    $unsigned   The unsigned fields that were sent.
     * @return void
     */
    private function remember_checkout_identity($order, $invoice_id, array $unsigned) {
        if (!empty($unsigned['external_reference'])) {
            $this->add_meta_value($order, self::META_EXTERNAL_REF, (string) $unsigned['external_reference']);
        }

        if (!empty($unsigned['return_state'])) {
            $order->update_meta_data(self::META_STATE_PREFIX . $invoice_id, (string) $unsigned['return_state']);
        }

        if (!empty($unsigned['tokenize'])) {
            $order->update_meta_data(self::META_TOKENIZE, '1');
        }
    }

    /**
     * Add a value to a multi-value order meta unless it is already there.
     *
     * @param WC_Order $order Order instance.
     * @param string   $key   Meta key.
     * @param string   $value Value.
     * @return void
     */
    private function add_meta_value($order, $key, $value) {
        if (!in_array($value, $this->meta_values($order, $key), true)) {
            $order->add_meta_data($key, $value, false);
        }
    }

    /**
     * Every value of a multi-value order meta, as strings.
     *
     * @param WC_Order $order Order instance.
     * @param string   $key   Meta key.
     * @return string[]
     */
    private function meta_values($order, $key) {
        return array_map(static function ($meta) {
            return is_object($meta) && isset($meta->value) ? (string) $meta->value : (string) $meta;
        }, (array) $order->get_meta($key, false));
    }

    /**
     * Whether a verified message belongs to this order by the reference it carries.
     *
     * A message with no reference is accepted (an invoice opened before references were sent has
     * none). One that carries a reference must name this order: its order number, or a reference
     * the plugin itself sent for it.
     *
     * @param WC_Order $order     Order found by the invoice id.
     * @param string   $reference The `external_reference` of the verified message.
     * @return bool
     */
    private function reference_matches($order, $reference) {
        $reference = Paylink_Signature::trim((string) $reference);

        if ($reference === '') {
            return true;
        }

        $known = array_merge($this->meta_values($order, self::META_EXTERNAL_REF), array($this->order_reference($order)));

        return in_array($reference, $known, true);
    }

    /**
     * Whether a browser return brings back the `state` its invoice was issued with.
     *
     * The value is not signed, so this is an extra check on the link and never a replacement for
     * the signature. An invoice issued without one (before the plugin sent it) is not checked.
     *
     * @param WC_Order $order      Order found by the invoice id.
     * @param string   $invoice_id Verified invoice id of the return.
     * @param array    $params     Return parameters.
     * @return bool
     */
    private function state_matches($order, $invoice_id, array $params) {
        $expected = (string) $order->get_meta(self::META_STATE_PREFIX . $invoice_id);

        if ($expected === '') {
            return true;
        }

        return isset($params['state']) && is_string($params['state']) && hash_equals($expected, $params['state']);
    }

    /**
     * Build the Idempotency-Key for one checkout request: the order key, then a short hash of
     * the fields sent and of the order total and currency. The total is hashed because an items
     * request carries no amount, so a changed price would otherwise keep the key. A retry of the
     * same request for the same order carries the same key, so it never creates a duplicate
     * GetPayIn invoice. When the details change before the shopper pays (a corrected email or
     * address, a changed total, a changed plugin setting), the hash changes and so does the key:
     * GetPayIn refuses a key reused with a different request, so reusing the old one would leave
     * the shopper unable to pay. The token and the signatures are left out of the hash; the
     * fields are sorted so their order never matters. At most 64 characters, GetPayIn's limit.
     *
     * @param WC_Order $order    Order instance.
     * @param array    $signed   The signed fields sent.
     * @param array    $unsigned The unsigned fields sent.
     * @return string
     */
    private function build_idempotency_key($order, array $signed, array $unsigned) {
        $fields = array_merge($signed, $unsigned);
        unset($fields['token'], $fields['signature'], $fields['signature_v2']);
        $fields['wc_order_total'] = $this->order_total_signature($order);
        ksort($fields);

        return substr('wc_' . $order->get_order_key(), 0, 47) . '_' . substr(hash('sha256', (string) wp_json_encode($fields)), 0, 16);
    }

    /**
     * Keep every GetPayIn invoice issued for an order, so a payment on an earlier one is still
     * matched to the order. The order can get a new invoice when its details change before the
     * shopper pays (the Idempotency-Key changes with them); the earlier checkout page may still be
     * open, so a webhook for it must find the order too. When a new invoice replaces an earlier
     * one, an order note says so.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id The invoice just issued.
     * @return void
     */
    private function remember_invoice($order, $invoice_id) {
        $previous = (string) $order->get_meta(self::META_INVOICE_ID);
        $known    = array_map(static function ($meta) {
            return is_object($meta) && isset($meta->value) ? (string) $meta->value : (string) $meta;
        }, (array) $order->get_meta(self::META_INVOICE_IDS, false));

        if ($previous !== '' && !in_array($previous, $known, true)) {
            $order->add_meta_data(self::META_INVOICE_IDS, $previous, false);
            $known[] = $previous;
        }

        if (!in_array($invoice_id, $known, true)) {
            $order->add_meta_data(self::META_INVOICE_IDS, $invoice_id, false);
        }

        if ($previous !== '' && $previous !== $invoice_id) {
            $order->add_order_note(sprintf(
                /* translators: 1: new GetPayIn invoice ID, 2: earlier GetPayIn invoice ID */
                __('GetPayIn invoice %1$s replaces invoice %2$s, as the order details changed. A payment on either one is matched to this order.', 'paylink-woocommerce'),
                $invoice_id,
                $previous
            ));
        }
    }

    /**
     * Leave an order note when a GetPayIn invoice other than the one that paid the order reports
     * a payment or a hold: the shopper paid twice (each invoice in its own checkout page), and
     * the merchant has to refund or release one of them. The same invoice reporting again adds
     * nothing.
     *
     * @param WC_Order $order      Order instance, already paid.
     * @param string   $invoice_id The invoice that reported the payment or hold.
     * @return void
     */
    private function note_second_payment($order, $invoice_id) {
        $paid_with = (string) $order->get_transaction_id();

        if ($invoice_id === '' || $paid_with === '' || $paid_with === $invoice_id) {
            return;
        }

        $order->add_order_note(sprintf(
            /* translators: 1: GetPayIn invoice ID that reported a payment, 2: GetPayIn invoice ID that paid the order */
            __('GetPayIn invoice %1$s reports a payment, but this order was already paid with invoice %2$s. The shopper may have paid twice: refund or release one of them in GetPayIn.', 'paylink-woocommerce'),
            $invoice_id,
            $paid_with
        ));
    }

    /**
     * Two decimals, the form GetPayIn reads a refund amount in: major units, so 10.5 is ten
     * and a half pounds and is sent as "10.50", never as minor units.
     *
     * @param mixed $amount Amount in major units.
     * @return string
     */
    private function refund_amount_string($amount) {
        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    /**
     * Refund an order through GetPayIn, in full or in part (WooCommerce calls this from the
     * order's Refund button). The amount is sent in the order currency, in major units. The
     * request carries an Idempotency-Key that is stored on the order, with the amount, before the
     * call. When the answer is lost (a timeout, a dropped connection, a server error) the record
     * stays, and the next refund of the same amount reuses its key, so GetPayIn answers with the
     * first refund instead of taking the money out twice. The record also stays after a refusal,
     * since a refused refund leaves nothing behind at GetPayIn and a repeat of one that went
     * through is answered "Refund already processed."; it ends with a success or after a day.
     * The plugin's own `invoice.refunded` webhook is expected from the moment the call is made,
     * so it is not recorded a second time whether it arrives before or after the reply. The
     * expectation ends when GetPayIn refuses the refund, so it cannot swallow a dashboard refund.
     *
     * @param int        $order_id Order ID.
     * @param float|null $amount   Amount to refund.
     * @param string     $reason   Reason given by the merchant.
     * @return bool|WP_Error
     */
    public function process_refund($order_id, $amount = null, $reason = '') {
        $order = wc_get_order($order_id);

        if (!$order) {
            return new WP_Error('paylink_refund_failed', __('Order not found.', 'paylink-woocommerce'));
        }

        $invoice_id = (string) $order->get_transaction_id();
        if ($invoice_id === '') {
            $invoice_id = (string) $order->get_meta(self::META_INVOICE_ID);
        }

        if ($invoice_id === '' || !is_numeric($amount) || (float) $amount < 0.01) {
            return new WP_Error('paylink_refund_failed', __('Enter a refund amount of at least 0.01 for an order paid with GetPayIn.', 'paylink-woocommerce'));
        }

        $formatted = $this->refund_amount_string($amount);
        $pending   = $this->pending_refund($order, $formatted);

        if ($pending !== null && $pending[3] === 'booked') {
            $this->log(sprintf('Refund of %s for order #%d is not sent again: GetPayIn already reported it.', $formatted, $order->get_id()), 'warning');

            return new WP_Error('paylink_refund_failed', __('This refund was already made in GetPayIn. It is recorded in the order, so it is not sent again. To refund the same amount again, make a new refund in the GetPayIn dashboard.', 'paylink-woocommerce'));
        }

        $key = $pending !== null ? $pending[1] : '';

        if ($key === '') {
            $key = 'wc_refund_' . (int) $order_id . '_' . substr(hash('sha256', $invoice_id . '|' . $formatted . '|' . wp_generate_password(32, false, false)), 0, 16);
            $order->add_meta_data(self::META_PENDING_REFUNDS, $formatted . '|' . $key . '|' . time(), false);
            $order->add_meta_data(self::META_OWN_REFUNDS, $formatted . '|' . time(), false);
        } else {
            $this->ensure_own_refund($order, $formatted);
        }

        $this->set_pending_refund_state($order, $formatted, 'waiting');
        $open = $this->count_own_refunds($order, $formatted);
        $order->save();

        $result = $this->api()->refund($invoice_id, $formatted, $key);

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : __('unknown error', 'paylink-woocommerce');
            $this->log(sprintf('Refund of %s for order #%d failed: %s', $formatted, $order->get_id(), $error), 'error');

            if ($this->refund_answer_is_definite($result)) {
                $this->take_own_refund($order, $formatted);
                $order->save();

                return new WP_Error('paylink_refund_failed', wp_strip_all_tags($error));
            }

            return $this->refund_answer_lost($order, $formatted, wp_strip_all_tags($error), $open);
        }

        $this->forget_pending_refund($order, $formatted);
        $order->add_order_note(sprintf(
            /* translators: 1: amount, 2: currency, 3: GetPayIn invoice ID */
            __('GetPayIn refunded %1$s %2$s (invoice %3$s).', 'paylink-woocommerce'),
            $formatted,
            $order->get_currency(),
            $invoice_id
        ));
        $order->save();

        return true;
    }

    /**
     * The end of a refund call whose answer settles nothing. The order is read again first: the
     * plugin's own `invoice.refunded` webhook may have come while the call was open and used the
     * marker, which proves GetPayIn took the refund, so WooCommerce keeps its refund (true). That
     * proof holds only when this call's marker was the only open one of the amount when the call
     * started: with two open, the webhook that used one may belong to an earlier refund. Otherwise the pending record is marked "lost", so a webhook that arrives later is booked
     * instead of being taken for the answer to this call, and the merchant gets an error.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @param string   $error  Plain-text error of the call.
     * @param int      $open   Open own-refund markers of this amount when the call started.
     * @return bool|WP_Error
     */
    private function refund_answer_lost($order, $amount, $error, $open = 1) {
        $current = wc_get_order($order->get_id());
        $order   = $current ? $current : $order;
        $marked  = false;

        foreach ($this->fresh_refund_records($order, self::META_OWN_REFUNDS) as $parts) {
            $marked = $marked || $parts[0] === $amount;
        }

        if (!$marked && $open === 1) {
            $this->forget_pending_refund($order, $amount);
            $order->add_order_note(sprintf(
                /* translators: 1: amount, 2: currency */
                __('GetPayIn reported the refund of %1$s %2$s although the answer to the request was lost, so WooCommerce keeps it.', 'paylink-woocommerce'),
                $amount,
                $order->get_currency()
            ));
            $order->save();

            return true;
        }

        $this->set_pending_refund_state($order, $amount, 'lost');
        $order->save();

        return new WP_Error('paylink_refund_failed', $error);
    }

    /**
     * The refund records of an order that are still fresh, as lists of their parts. A record is
     * `amount|key|time` or `amount|key|time|state` (pending; state is `lost` or `booked`, and
     * none means the call is waiting for its answer) or `amount|time` (own). One older than the memory time, or
     * one in an earlier format, is dropped from the order here.
     *
     * @param WC_Order $order Order instance.
     * @param string   $meta  META_PENDING_REFUNDS or META_OWN_REFUNDS.
     * @return array[]
     */
    private function fresh_refund_records($order, $meta) {
        $all   = $this->meta_values($order, $meta);
        $fresh = array();

        $time_at = $meta === self::META_PENDING_REFUNDS ? 2 : 1;

        foreach ($all as $record) {
            $parts = explode('|', $record);

            if (count($parts) > $time_at && (int) $parts[$time_at] > time() - self::REFUND_MEMORY_TTL) {
                $fresh[] = $parts;
            }
        }

        if (count($fresh) !== count($all)) {
            $order->delete_meta_data($meta);
            foreach ($fresh as $parts) {
                $order->add_meta_data($meta, implode('|', $parts), false);
            }
        }

        return $fresh;
    }

    /**
     * The pending refund of this amount: its Idempotency-Key (sending the next refund of that
     * amount with it makes GetPayIn answer with the first refund instead of taking the money out
     * a second time) and its state: `waiting` while the call has no answer, `lost` once the call
     * ended without one, `booked` once a webhook for it was recorded in WooCommerce.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @return array|null Amount, key, time, state; null when there is none.
     */
    private function pending_refund($order, $amount) {
        foreach ($this->fresh_refund_records($order, self::META_PENDING_REFUNDS) as $parts) {
            if ($parts[0] === $amount) {
                return array($parts[0], $parts[1], $parts[2], isset($parts[3]) && $parts[3] !== '' ? $parts[3] : 'waiting');
            }
        }

        return null;
    }

    /**
     * Set the state of the pending refund of this amount. A record that is not there is left
     * alone.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @param string   $state  waiting, lost or booked.
     * @return void
     */
    private function set_pending_refund_state($order, $amount, $state) {
        $records = $this->fresh_refund_records($order, self::META_PENDING_REFUNDS);

        $order->delete_meta_data(self::META_PENDING_REFUNDS);

        foreach ($records as $parts) {
            if ($parts[0] === $amount) {
                $parts = array($parts[0], $parts[1], $parts[2]) + ($state === 'waiting' ? array() : array(3 => $state));
            }

            $order->add_meta_data(self::META_PENDING_REFUNDS, implode('|', $parts), false);
        }
    }

    /**
     * Forget the pending refund of this amount: GetPayIn accepted it, so its key is not needed
     * again.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @return void
     */
    private function forget_pending_refund($order, $amount) {
        $keep = array_filter($this->fresh_refund_records($order, self::META_PENDING_REFUNDS), static function ($parts) use ($amount) {
            return $parts[0] !== $amount;
        });

        $order->delete_meta_data(self::META_PENDING_REFUNDS);
        foreach ($keep as $parts) {
            $order->add_meta_data(self::META_PENDING_REFUNDS, implode('|', $parts), false);
        }
    }

    /**
     * Take one own-refund marker of this amount off the order, if there is one: the webhook of
     * a refund the plugin sent is expected once, and a marker whose refund failed is removed so
     * it cannot swallow a later refund of the same amount made in the dashboard.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @return bool Whether a marker was taken.
     */
    private function take_own_refund($order, $amount) {
        $records = $this->fresh_refund_records($order, self::META_OWN_REFUNDS);
        $taken   = false;
        $keep    = array();

        foreach ($records as $parts) {
            if (!$taken && $parts[0] === $amount) {
                $taken = true;
                continue;
            }
            $keep[] = $parts;
        }

        $order->delete_meta_data(self::META_OWN_REFUNDS);
        foreach ($keep as $parts) {
            $order->add_meta_data(self::META_OWN_REFUNDS, implode('|', $parts), false);
        }

        return $taken;
    }

    /**
     * How many own-refund markers of this amount are on the order.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @return int
     */
    private function count_own_refunds($order, $amount) {
        $count = 0;

        foreach ($this->fresh_refund_records($order, self::META_OWN_REFUNDS) as $parts) {
            $count += $parts[0] === $amount ? 1 : 0;
        }

        return $count;
    }

    /**
     * Whether a failed refund call got an answer from GetPayIn that settles it: a refusal, not
     * a lost connection, a timeout, a server error, a rate limit (429), a conflict (409), the
     * 422 that says another operation is in progress, or the 422 that says the refund was sent to
     * the bank but could not be confirmed, where the refund may have been taken or may still be
     * taken.
     *
     * @param array $result Result of Paylink_Api::refund().
     * @return bool
     */
    private function refund_answer_is_definite(array $result) {
        $status  = isset($result['status']) ? (int) $result['status'] : 0;
        $message = isset($result['error']) && is_string($result['error']) ? $result['error'] : '';

        if ($status < 400 || $status >= 500 || in_array($status, array(408, 409, 429), true)) {
            return false;
        }

        return stripos($message, 'in progress') === false && stripos($message, 'could not be confirmed') === false;
    }

    /**
     * Make sure one own-refund marker of this amount is on the order, so the webhook of the
     * refund about to be sent is told from a dashboard refund. Used when a repeat reuses its key:
     * it adds one only when the earlier marker was used or removed. A new key always adds its own.
     *
     * @param WC_Order $order  Order instance.
     * @param string   $amount Refund amount, two decimals.
     * @return void
     */
    private function ensure_own_refund($order, $amount) {
        foreach ($this->fresh_refund_records($order, self::META_OWN_REFUNDS) as $parts) {
            if ($parts[0] === $amount) {
                return;
            }
        }

        $order->add_meta_data(self::META_OWN_REFUNDS, $amount . '|' . time(), false);
    }

    /**
     * Record an `invoice.refunded` webhook on the order.
     *
     * Read only when the event was verified (`signature_v2`). A refund the plugin made itself was recorded by WooCommerce when it was asked for,
     * so the first webhook of that amount is matched to it and nothing is added. When the answer
     * to that call was lost, WooCommerce dropped its refund, so the webhook is recorded with a
     * note and the pending record is marked booked. Any other refund (made in the GetPayIn
     * dashboard) is recorded as a WooCommerce refund. Two partial refunds are told apart by
     * their delivery, and a redelivery of the same one is ignored.
     *
     * @param WC_Order $order   Order instance.
     * @param array    $payload Verified, normalized webhook.
     * @return void
     */
    private function record_refund_webhook($order, array $payload) {
        $amount = $payload['refund_amount'];

        if (!is_numeric($amount) || (float) $amount <= 0) {
            $order->add_order_note(__('GetPayIn reported a refund without an amount. Reconcile it in WooCommerce if required.', 'paylink-woocommerce'));

            return;
        }

        $amount   = $this->refund_amount_string($amount);
        $delivery = $payload['event_triggered_at'] . '|' . $amount;

        if (in_array($delivery, $this->meta_values($order, self::META_REFUND_EVENTS), true)) {
            return;
        }

        $order->add_meta_data(self::META_REFUND_EVENTS, $delivery, false);

        $lost = $this->pending_refund($order, $amount);
        $lost = $lost !== null && $lost[3] === 'lost';

        if ($lost) {
            $this->set_pending_refund_state($order, $amount, 'booked');
            $this->take_own_refund($order, $amount);
        } elseif ($this->take_own_refund($order, $amount)) {
            $order->save();

            return;
        }

        $order->save();

        if ($lost) {
            $order->add_order_note(sprintf(
                /* translators: 1: amount, 2: currency */
                __('GetPayIn reports the refund of %1$s %2$s that WooCommerce asked for. The answer to the request was lost, so the refund is recorded now.', 'paylink-woocommerce'),
                $amount,
                $order->get_currency()
            ));
        }

        if (!function_exists('wc_create_order_refund')) {
            $order->add_order_note(sprintf(
                /* translators: %s: refund amount */
                __('GetPayIn reported a refund of %s. Reconcile it in WooCommerce if required.', 'paylink-woocommerce'),
                $amount
            ));

            return;
        }

        $refund = wc_create_order_refund(array(
            'order_id'       => $order->get_id(),
            'amount'         => $amount,
            'reason'         => $lost ? __('Refunded in GetPayIn; the answer to the refund request was lost.', 'paylink-woocommerce') : __('Refunded in the GetPayIn dashboard.', 'paylink-woocommerce'),
            'refund_payment' => false,
        ));

        if (is_wp_error($refund)) {
            $order->add_order_note(sprintf(
                /* translators: 1: refund amount, 2: error */
                __('GetPayIn reported a refund of %1$s that could not be recorded: %2$s', 'paylink-woocommerce'),
                $amount,
                $refund->get_error_message()
            ));
        }
    }

    /**
     * Capture or release an authorized payment when the merchant acts on the order.
     *
     * With Payment action set to Authorize, the order waits on hold with the shopper's funds held
     * and not taken. Moving it on to Processing or Completed captures the payment (settle, for
     * the order total); moving it to Cancelled or Failed releases the hold (reverse
     * authorization). A capture that GetPayIn refuses puts the order back on hold with a note, so
     * an order is never shipped on a payment that was not taken. An order that holds no
     * authorization, or that is not paid with this gateway, is left alone.
     *
     * @param int      $order_id Order ID.
     * @param string   $from     Previous status, without the wc- prefix.
     * @param string   $to       New status, without the wc- prefix.
     * @param WC_Order $order    Order instance.
     * @return void
     */
    public function handle_status_change($order_id, $from, $to, $order = null) {
        if (!$order instanceof WC_Order) {
            $order = wc_get_order($order_id);
        }

        if (!$order instanceof WC_Order || $order->get_payment_method() !== self::GATEWAY_ID || $from !== 'on-hold') {
            return;
        }

        $invoice_id = (string) $order->get_meta(self::META_AUTHORIZED);

        if ($invoice_id === '') {
            return;
        }

        if (in_array($to, array('processing', 'completed'), true)) {
            $this->capture_authorization($order, $invoice_id);
        } elseif (in_array($to, array('cancelled', 'failed'), true)) {
            $this->release_authorization($order, $invoice_id);
        }
    }

    /**
     * Capture an authorized invoice for the order total.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id Authorized GetPayIn invoice.
     * @return void
     */
    private function capture_authorization($order, $invoice_id) {
        $amount = $this->normalize_amount($order->get_total(), $order->get_currency());
        $result = $this->api()->settle($invoice_id, $amount);

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : __('unknown error', 'paylink-woocommerce');
            $this->log(sprintf('Capture of invoice %s for order #%d failed: %s', $invoice_id, $order->get_id(), $error), 'error');
            $order->update_status('on-hold', sprintf(
                /* translators: %s: error detail from GetPayIn */
                __('GetPayIn could not capture the authorized payment: %s. The order is back on hold.', 'paylink-woocommerce'),
                wp_strip_all_tags($error)
            ));

            return;
        }

        $order->delete_meta_data(self::META_AUTHORIZED);
        $order->set_transaction_id($invoice_id);
        $order->save();
        $order->add_order_note(sprintf(
            /* translators: 1: amount, 2: currency, 3: GetPayIn invoice ID */
            __('GetPayIn captured %1$s %2$s (invoice %3$s).', 'paylink-woocommerce'),
            $amount,
            $order->get_currency(),
            $invoice_id
        ));
        $this->log(sprintf('Captured invoice %s for order #%d', $invoice_id, $order->get_id()));
    }

    /**
     * Release the hold of an authorized invoice.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id Authorized GetPayIn invoice.
     * @return void
     */
    private function release_authorization($order, $invoice_id) {
        $result = $this->api()->reverse_authorization($invoice_id);

        if (empty($result['ok'])) {
            $error = isset($result['error']) ? $result['error'] : __('unknown error', 'paylink-woocommerce');
            $this->log(sprintf('Release of invoice %s for order #%d failed: %s', $invoice_id, $order->get_id(), $error), 'error');
            $order->add_order_note(sprintf(
                /* translators: %s: error detail from GetPayIn */
                __('GetPayIn could not release the held funds: %s. Release them from your GetPayIn dashboard.', 'paylink-woocommerce'),
                wp_strip_all_tags($error)
            ));

            return;
        }

        $order->delete_meta_data(self::META_AUTHORIZED);
        $this->add_meta_value($order, self::META_RELEASED, $invoice_id);
        $order->save();
        $order->add_order_note(sprintf(
            /* translators: %s: GetPayIn invoice ID */
            __('GetPayIn released the held funds (invoice %s).', 'paylink-woocommerce'),
            $invoice_id
        ));
    }

    /**
     * Handle webhook from GetPayIn.
     */
    public function handle_webhook() {
        if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
            $this->log('Webhook rejected: invalid HTTP method', 'warning');
            status_header(405);
            exit;
        }

        if (empty($this->hash_token)) {
            $this->log('Webhook rejected: hash_token is not configured', 'error');
            status_header(503);
            exit;
        }

        $raw_body = file_get_contents('php://input');
        $payload  = $this->parse_webhook_payload($raw_body);

        if (empty($payload)) {
            $this->log('Invalid webhook payload', 'warning');
            status_header(400);
            exit;
        }

        $this->log('Webhook received raw payload: ' . $this->redact_payload_for_log($payload));

        $normalized = $this->verified_callback($payload, Paylink_Signature::CONTEXT_WEBHOOK);

        if ($normalized === null) {
            $this->log('Invalid webhook signature — request rejected', 'error');
            status_header(401);
            exit;
        }

        if (empty($normalized['invoice_id']) || empty($normalized['status'])) {
            $this->log('Webhook missing required fields after normalization', 'warning');
            status_header(400);
            exit;
        }

        // Subscription lifecycle events bill a fresh invoice id per cycle that maps to
        // no local order; hand them to the subscriptions layer, which correlates by
        // mandate id instead. Returns true when it has handled the event.
        $verified = isset($normalized['raw']) && is_array($normalized['raw']) ? $normalized['raw'] : array();

        if (isset($verified['mandate_id']) && (string) $verified['mandate_id'] !== '') {
            /**
             * @param bool  $handled    Whether the subscriptions layer handled the event.
             * @param array $payload    Verified webhook payload. A webhook that only the old
             *                          `signature` vouches for carries its core fields alone.
             * @param array $normalized Normalized invoice_id/status view.
             * @param self  $gateway    Gateway instance.
             */
            $handled = apply_filters('paylink_handle_subscription_webhook', false, $verified, $normalized, $this);
            if ($handled) {
                status_header(200);
                exit;
            }
        }

        $this->process_webhook_payment($normalized);

        status_header(200);
        exit;
    }

    /**
     * Problems with the webhook URL this store sends (or would have to register) to GetPayIn.
     * GetPayIn delivers a webhook only to a public https URL and does not follow a redirect,
     * so a URL that is not https, or whose host or scheme the site redirects to another, never
     * arrives and the orders are not updated by webhook.
     *
     * @return string[] Messages for the merchant; empty when the URL looks deliverable.
     */
    public function webhook_url_warnings() {
        $warnings = array();
        $webhook  = home_url('/?wc-api=' . self::WEBHOOK_ROUTE);
        $home     = wp_parse_url(home_url('/'));
        $site     = wp_parse_url(site_url('/'));

        if (strtolower((string) wp_parse_url($webhook, PHP_URL_SCHEME)) !== 'https') {
            $warnings[] = sprintf(
                /* translators: %s: webhook URL */
                __('Your webhook URL (%s) is not https. GetPayIn only delivers webhooks to public https addresses, so payment confirmations will not reach this store. Serve the site over https and set both WordPress Address and Site Address to https.', 'paylink-woocommerce'),
                $webhook
            );
        }

        if (
            isset($home['scheme'], $home['host'], $site['scheme'], $site['host'])
            && (strtolower($home['scheme']) !== strtolower($site['scheme']) || strtolower($home['host']) !== strtolower($site['host']))
        ) {
            $warnings[] = sprintf(
                /* translators: 1: Site Address, 2: WordPress Address */
                __('Your Site Address (%1$s) and WordPress Address (%2$s) differ in scheme or host, so a request to the webhook URL is likely to be redirected. GetPayIn does not follow redirects, so the webhook would not be delivered. Make them the same.', 'paylink-woocommerce'),
                home_url('/'),
                site_url('/')
            );
        }

        return $warnings;
    }

    /**
     * Show the webhook URL warnings on this gateway's settings screen.
     *
     * @return void
     */
    public function maybe_show_webhook_url_notice() {
        $section = isset($_GET['section']) ? sanitize_text_field(wp_unslash($_GET['section'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ($section !== $this->id || !current_user_can('manage_woocommerce')) {
            return;
        }

        foreach ($this->webhook_url_warnings() as $warning) {
            printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html($warning));
        }
    }

    /**
     * Diagnostic health endpoint — returns a redacted JSON snapshot of the
     * integration state so support can triage merchant issues with one URL.
     *
     * Authenticated via a shared secret derived from the merchant's Hash Token:
     *   secret = first 16 chars of base64( hmac_sha256( 'paylink-health', hash_token ) )
     *
     * Hit with: `?wc-api=paylink_health&secret=<value>`. Returns 401 if missing
     * or wrong, 503 if no Hash Token is configured (no shared secret to compare).
     */
    public function handle_health_check() {
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');

        if (empty($this->hash_token)) {
            status_header(503);
            echo wp_json_encode(array('ok' => false, 'reason' => 'hash_token_not_configured'));
            exit;
        }

        $expected = $this->compute_health_secret($this->hash_token);
        $provided = isset($_GET['secret']) ? sanitize_text_field(wp_unslash($_GET['secret'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        if ($provided === '' || !hash_equals($expected, $provided)) {
            status_header(401);
            echo wp_json_encode(array('ok' => false, 'reason' => 'unauthorized'));
            exit;
        }

        $test_pub  = (string) $this->get_option('public_token');
        $test_hash = (string) $this->get_option('hash_token');
        $live_pub  = (string) $this->get_option('live_public_token');
        $live_hash = (string) $this->get_option('live_hash_token');

        $data = array(
            'ok'              => true,
            'plugin_version'  => PAYLINK_VERSION,
            'wp_version'      => get_bloginfo('version'),
            'wc_version'      => defined('WC_VERSION') ? WC_VERSION : '',
            'php_version'     => PHP_VERSION,
            'site_url'        => home_url('/'),
            'mode'            => $this->testmode ? 'test' : 'live',
            'enabled'         => ($this->enabled === 'yes'),
            'currency'        => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '',
            'currency_supported' => function_exists('get_woocommerce_currency')
                ? $this->is_currency_supported(get_woocommerce_currency())
                : null,
            'tokens' => array(
                'test_public' => $test_pub  !== '' ? $this->redact($test_pub)  : null,
                'test_hash'   => $test_hash !== '' ? $this->redact($test_hash) : null,
                'live_public' => $live_pub  !== '' ? $this->redact($live_pub)  : null,
                'live_hash'   => $live_hash !== '' ? $this->redact($live_hash) : null,
            ),
            'license' => class_exists('Paylink_License') ? array(
                'state'        => Paylink_License::get_state(),
                'last_checked' => Paylink_License::get_last_checked(),
            ) : null,
            'updates' => class_exists('Paylink_Updater') ? (function () {
                $manifest = Paylink_Updater::get_manifest();
                return is_array($manifest) && empty($manifest['__error']) ? array(
                    'latest_version' => isset($manifest['version']) ? $manifest['version'] : null,
                    'reachable'      => true,
                ) : array(
                    'latest_version' => null,
                    'reachable'      => false,
                );
            })() : null,
            'webhook_url'  => home_url('/?wc-api=paylink_webhook'),
            'return_url'   => home_url('/?wc-api=paylink_return'),
            'generated_at' => gmdate('c'),
        );

        echo wp_json_encode($data);
        exit;
    }

    /**
     * Compute the shared secret used by the health endpoint.
     *
     * @param string $hash_token Merchant's Hash Token.
     * @return string 16-character secret.
     */
    private function compute_health_secret($hash_token) {
        return substr(base64_encode(hash_hmac('sha256', 'paylink-health', (string) $hash_token, true)), 0, 16);
    }

    /**
     * Handle customer redirect after GetPayIn checkout.
     *
     * The link passes through the shopper's browser, so nothing on it is believed until the
     * signature has been checked. The order is then found, and its status read, from the
     * signed fields only.
     */
    public function handle_payment_return() {
        $params     = $this->collect_return_params();
        $normalized = $this->verified_callback($params, Paylink_Signature::CONTEXT_REDIRECT);

        if ($normalized === null) {
            $this->log('Payment return refused: the signature is missing or does not verify.', 'error');
            wc_add_notice(__('We could not verify the payment confirmation. If your payment was completed it will be confirmed by webhook shortly.', 'paylink-woocommerce'), 'notice');
            $this->redirect_after_return(false);
            return;
        }

        $invoice_id = $normalized['invoice_id'];
        $status     = $normalized['status'];

        $this->log('Processing payment return payload: ' . $this->redact_payload_for_log($normalized));

        if (!$invoice_id) {
            $this->log('Missing invoice ID in payment return.', 'warning');
            $this->redirect_after_return(false);
            return;
        }

        if (!$status) {
            $this->log('Missing status in payment return.', 'warning');
            $this->redirect_after_return(false);
            return;
        }

        $order = $this->find_order_by_invoice_id($invoice_id);

        if (!$order) {
            $this->log('Order not found for return invoice ID: ' . $invoice_id, 'warning');
            $this->redirect_after_return(false);
            return;
        }

        if (!$this->reference_matches($order, $normalized['external_reference'])) {
            $this->log(sprintf('Return for invoice %s names another order (reference %s), so order #%d is left unchanged.', $invoice_id, $normalized['external_reference'], $order->get_id()), 'error');
            wc_add_notice(__('We could not verify the payment confirmation. If your payment was completed it will be confirmed by webhook shortly.', 'paylink-woocommerce'), 'notice');
            $this->redirect_after_return(false);
            return;
        }

        if (!$this->state_matches($order, $invoice_id, $params)) {
            $this->log(sprintf('Return for invoice %s brought a different state, so order #%d is left unchanged.', $invoice_id, $order->get_id()), 'error');
            wc_add_notice(__('We could not verify the payment confirmation. If your payment was completed it will be confirmed by webhook shortly.', 'paylink-woocommerce'), 'notice');
            $this->redirect_after_return(false);
            return;
        }

        if (strtolower($status) === 'unpaid' && !$order->is_paid() && !$this->holds_authorization($order)) {
            if (!$this->invoice_is_paid($invoice_id)) {
                $this->hold_for_confirmation($order, __('GetPayIn has not confirmed the payment yet. The order is on hold until GetPayIn reports a result.', 'paylink-woocommerce'));
                $order->save();
                wc_add_notice(__('We could not confirm this payment yet. If you were charged, your order updates automatically.', 'paylink-woocommerce'), 'notice');
                $this->redirect_after_return($order, true);
                return;
            }

            $status = 'PAID';
        }

        $result = $this->update_order_status_from_gateway($order, $status, 'redirect', $invoice_id);

        switch ($result) {
            case 'success':
                wc_add_notice(__('Payment confirmed successfully.', 'paylink-woocommerce'), 'success');
                $this->redirect_after_return($order, true);
                return;

            case 'authorized':
                wc_add_notice(__('Payment authorized. Your order will be processed once the payment is captured.', 'paylink-woocommerce'), 'success');
                $this->redirect_after_return($order, true);
                return;

            case 'failed':
                wc_add_notice(__('Payment failed. Please try again or choose another payment method.', 'paylink-woocommerce'), 'error');
                $this->redirect_after_return($order, false, true);
                return;

            case 'late':
                wc_add_notice(__('This order was cancelled before your payment arrived, so it was not applied. If you were charged, the store will look into it.', 'paylink-woocommerce'), 'notice');
                $this->redirect_after_return($order, false);
                return;

            case 'pending':
                wc_add_notice(__('Payment is still pending. We will update your order once GetPayIn confirms the result.', 'paylink-woocommerce'), 'notice');
                $this->redirect_after_return($order, true);
                return;

            case 'installment':
                wc_add_notice(__('Your first installment was received. Your order will be completed when the plan is paid in full.', 'paylink-woocommerce'), 'success');
                $this->redirect_after_return($order, true);
                return;

            case 'retry':
                wc_add_notice(__('Payment was not completed. Please try again to finish your order.', 'paylink-woocommerce'), 'error');
                wp_safe_redirect(wc_get_checkout_url());
                exit;

            default:
                wc_add_notice(__('We received an unexpected payment status. Please contact support if this persists.', 'paylink-woocommerce'), 'notice');
                $this->redirect_after_return($order, true);
                return;
        }
    }

    /**
     * Ask GetPayIn whether an invoice is paid, for a browser return that says UNPAID. A decline
     * and a payment GetPayIn is still confirming with the bank look the same on the link, and
     * the wording that tells them apart is translated for the shopper, so the link's message is
     * never read. The invoice is asked instead: GetPayIn may have found the payment by now.
     * Anything but a clear PAID, including a status check that fails, means "not confirmed":
     * the order is put on hold, so it cannot be paid again while GetPayIn decides, and the
     * shopper is sent to the thank-you page.
     *
     * @param string $invoice_id Verified invoice id of the return.
     * @return bool True only when GetPayIn reports the invoice PAID.
     */
    private function invoice_is_paid($invoice_id) {
        $check = $this->api()->check_status($invoice_id);

        if (empty($check['ok'])) {
            $this->log(sprintf('Status check for invoice %s failed, so the payment is not confirmed.', $invoice_id), 'warning');

            return false;
        }

        $paid_status = strtoupper(isset($check['data']['paid_status']) && is_scalar($check['data']['paid_status']) ? (string) $check['data']['paid_status'] : '');

        return $paid_status === 'PAID';
    }

    /**
     * Redirect customer after processing the GetPayIn return payload.
     *
     * @param WC_Order|false $order             Order instance or false if not available.
     * @param bool           $to_thank_you      Whether to send user to the order received page.
     * @param bool           $force_payment_url Whether to send user back to the payment page.
     */
    private function redirect_after_return($order, $to_thank_you = true, $force_payment_url = false) {
        if ($order instanceof WC_Order) {
            if ($force_payment_url) {
                $redirect_url = $order->get_checkout_payment_url(true);
            } elseif ($to_thank_you) {
                $redirect_url = $order->get_checkout_order_received_url();
            } else {
                $redirect_url = wc_get_checkout_url();
            }
        } else {
            $redirect_url = wc_get_checkout_url();
        }

        wp_safe_redirect($redirect_url);
        exit;
    }

    /**
     * Process webhook payment status update.
     *
     * @param array $payload Normalized payload.
     */
    private function process_webhook_payment($payload) {
        $invoice_id = $payload['invoice_id'];
        $status     = $this->status_for_event(isset($payload['event']) ? (string) $payload['event'] : '', $payload['status']);

        $order = $this->find_order_by_invoice_id($invoice_id);

        if (!$order) {
            $this->log('Order not found for invoice ID: ' . $invoice_id, 'warning');
            return;
        }

        if (!$this->reference_matches($order, $payload['external_reference'])) {
            $this->log(sprintf('Webhook for invoice %s names another order (reference %s), so order #%d is left unchanged.', $invoice_id, $payload['external_reference'], $order->get_id()), 'error');
            return;
        }

        if (isset($payload['event']) && $payload['event'] === 'invoice.refunded') {
            $this->record_refund_webhook($order, $payload);

            return;
        }

        if (!empty($payload['raw']['card_token'])) {
            $this->store_card_token($order, $payload['raw']);
        }

        if (isset($payload['event']) && in_array($payload['event'], array('card_token.created', 'card_token.failed'), true)) {
            $this->log(sprintf('Card token notification %s handled for order #%d.', $payload['event'], $order->get_id()));

            return;
        }

        $this->update_order_status_from_gateway($order, $status, 'webhook', $invoice_id);
    }

    /**
     * Enqueue payment scripts on the checkout page.
     */
    public function payment_scripts() {
        if (!is_checkout() || $this->enabled !== 'yes') {
            return;
        }

        wp_enqueue_script(
            'paylink-checkout',
            PAYLINK_PLUGIN_URL . 'assets/js/checkout.js',
            array(),
            PAYLINK_VERSION,
            true
        );
    }

    /**
     * Log a message via the WC logger when debug mode is enabled.
     *
     * @param string $message Message to log.
     * @param string $level   Logger level (info, warning, error).
     */
    public function log($message, $level = 'info') {
        if ($this->get_option('debug') !== 'yes') {
            return;
        }

        $logger = wc_get_logger();
        $context = array('source' => self::LOG_SOURCE);

        switch ($level) {
            case 'warning':
                $logger->warning($message, $context);
                break;
            case 'error':
                $logger->error($message, $context);
                break;
            default:
                $logger->info($message, $context);
        }
    }

    /**
     * Locate an order using a GetPayIn invoice ID issued for it: the current one, or an earlier
     * one the order kept when its details changed.
     *
     * Looked up with `meta_key` and `meta_value`, one key at a time, which both order storages
     * honor.
     *
     * @param string $invoice_id GetPayIn invoice identifier.
     * @return WC_Order|false
     */
    private function find_order_by_invoice_id($invoice_id) {
        if (empty($invoice_id)) {
            return false;
        }

        foreach (array(self::META_INVOICE_ID, self::META_INVOICE_IDS) as $meta_key) {
            $orders = wc_get_orders(array(
                'limit'      => 1,
                'meta_key'   => $meta_key,
                'meta_value' => (string) $invoice_id,
            ));

            if (!empty($orders)) {
                return $orders[0];
            }
        }

        return false;
    }

    /**
     * Sync WooCommerce order status with GetPayIn status notifications.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $status     Status string from GetPayIn.
     * @param string   $source     Notification source (webhook|redirect).
     * @param string   $invoice_id Invoice identifier from GetPayIn.
     * @return string Normalized result (success|authorized|failed|late|pending|installment|retry|refunded|unknown). `late` is an authorization that came after the order was cancelled or its invoice released.
     */
    private function update_order_status_from_gateway($order, $status, $source, $invoice_id = '') {
        if (!$order instanceof WC_Order) {
            return 'unknown';
        }

        $normalized_status = strtolower(trim((string) $status));
        /* translators: %s: notification source */
        $context = sprintf(__('GetPayIn %s notification', 'paylink-woocommerce'), $source);

        switch ($normalized_status) {
            case 'completed':
            case 'success':
            case 'paid':
            case 'processing':
                if (!$order->is_paid()) {
                    $order->delete_meta_data(self::META_AUTHORIZED);
                    $order->delete_meta_data(self::META_CONFIRMING);
                    $order->update_meta_data(self::META_INVOICE_ID, (string) $invoice_id);
                    $order->payment_complete($invoice_id);
                    $order->add_order_note(sprintf(
                        /* translators: %s: notification context */
                        __('Payment completed via GetPayIn (%s).', 'paylink-woocommerce'),
                        $context
                    ));
                    $this->log(sprintf('Payment completed for order #%d (status: %s, source: %s)', $order->get_id(), $normalized_status, $source));

                    /**
                     * Fires after an order has been marked paid via GetPayIn.
                     *
                     * @param WC_Order $order      Order instance.
                     * @param string   $invoice_id GetPayIn invoice identifier.
                     * @param string   $source     Notification source (webhook|redirect).
                     */
                    do_action('paylink_payment_completed', $order, $invoice_id, $source);
                } else {
                    $this->log(sprintf('Order #%d already marked paid (source: %s, status: %s)', $order->get_id(), $source, $normalized_status));
                    $this->note_second_payment($order, (string) $invoice_id);
                }
                return 'success';

            case 'failed':
            case 'failure':
            case 'declined':
            case 'canceled':
            case 'cancelled':
                if (!$order->is_paid()) {
                    $this->close_card_attempt($order);
                    $order->delete_meta_data(self::META_CONFIRMING);
                    $order->delete_meta_data(self::META_CHECKOUT_URL);
                    $order->delete_meta_data(self::META_CHECKOUT_EXPIRES);
                    $order->delete_meta_data(self::META_CHECKOUT_TOTAL);
                    $order->update_status('failed', sprintf(
                        /* translators: %s: notification context */
                        __('Payment failed via GetPayIn (%s).', 'paylink-woocommerce'),
                        $context
                    ));
                    $this->log(sprintf('Payment failed for order #%d (status: %s, source: %s)', $order->get_id(), $normalized_status, $source), 'warning');

                    /**
                     * Fires after an order has been marked failed via GetPayIn.
                     *
                     * @param WC_Order $order      Order instance.
                     * @param string   $invoice_id GetPayIn invoice identifier.
                     * @param string   $source     Notification source (webhook|redirect).
                     * @param string   $status     Raw status string from GetPayIn.
                     */
                    do_action('paylink_payment_failed', $order, $invoice_id, $source, $normalized_status);
                } else {
                    $this->log(sprintf('Ignored failure status for already paid order #%d (source: %s)', $order->get_id(), $source));
                }
                return 'failed';

            case 'unpaid':
                if ($order->is_paid()) {
                    $this->log(sprintf('Ignored unpaid status for already paid order #%d (source: %s)', $order->get_id(), $source));

                    return 'success';
                }

                if ($this->holds_authorization($order)) {
                    $this->log(sprintf('Ignored unpaid status for order #%d, which holds an authorization (source: %s)', $order->get_id(), $source));

                    return 'authorized';
                }

                $order->delete_meta_data(self::META_CONFIRMING);
                $order->update_status('pending', sprintf(
                    /* translators: %s: notification context */
                    __('Payment marked unpaid via GetPayIn (%s).', 'paylink-woocommerce'),
                    $context
                ));
                $this->log(sprintf('Payment marked unpaid for order #%d (status: %s, source: %s)', $order->get_id(), $normalized_status, $source));
                return 'retry';

            case 'partially_paid':
                if ($order->is_paid()) {
                    return 'success';
                }

                if (!$order->has_status('on-hold')) {
                    $order->update_status('on-hold', sprintf(
                        /* translators: %s: notification context */
                        __('Installment plan active via GetPayIn (%s). The order completes when the plan is paid in full.', 'paylink-woocommerce'),
                        $context
                    ));
                }
                return 'installment';

            case 'installment_failed':
                $order->add_order_note(sprintf(
                    /* translators: %s: notification context */
                    __('An installment payment failed via GetPayIn (%s). GetPayIn may retry it.', 'paylink-woocommerce'),
                    $context
                ));
                return 'installment';

            case 'installment_suspended':
                if (!$order->is_paid()) {
                    $order->update_status('on-hold', sprintf(
                        /* translators: %s: notification context */
                        __('Installment plan suspended via GetPayIn (%s).', 'paylink-woocommerce'),
                        $context
                    ));
                }
                return 'installment';

            case 'pending':
            case 'initiated':
            case 'in_progress':
                if ($order->is_paid()) {
                    $this->log(sprintf('Ignored pending status for already paid order #%d (source: %s)', $order->get_id(), $source));

                    return 'success';
                }

                if ($this->holds_authorization($order)) {
                    $this->log(sprintf('Ignored pending status for order #%d, which holds an authorization (source: %s)', $order->get_id(), $source));

                    return 'authorized';
                }

                $pending_note = sprintf(
                    /* translators: %s: notification context */
                    __('Payment pending via GetPayIn (%s).', 'paylink-woocommerce'),
                    $context
                );

                if ($this->is_confirming_hold($order)) {
                    $this->log(sprintf('Pending status for order #%d, which GetPayIn is still confirming, keeps it on hold (source: %s)', $order->get_id(), $source));

                    return 'pending';
                }

                if ($source === 'saved card') {
                    $this->hold_for_confirmation($order, $pending_note);

                    return 'pending';
                }

                $order->update_status('pending', $pending_note);
                $this->log(sprintf('Payment pending for order #%d (status: %s, source: %s)', $order->get_id(), $normalized_status, $source));
                return 'pending';

            case 'authorized':
                if (!$order->is_paid() && $this->authorization_is_stale($order, (string) $invoice_id)) {
                    return 'late';
                }

                if (!$order->is_paid()) {
                    $order->update_meta_data(self::META_AUTHORIZED, (string) $invoice_id);
                    $order->update_status('on-hold', sprintf(
                        /* translators: %s: notification context */
                        __('Payment authorized via GetPayIn — awaiting capture (%s).', 'paylink-woocommerce'),
                        $context
                    ));
                    $this->log(sprintf('Payment authorized for order #%d (source: %s)', $order->get_id(), $source));

                    /**
                     * Fires after an order has been authorized (funds held, not captured).
                     *
                     * @param WC_Order $order      Order instance.
                     * @param string   $invoice_id GetPayIn invoice identifier.
                     * @param string   $source     Notification source (webhook|redirect).
                     */
                    do_action('paylink_payment_authorized', $order, $invoice_id, $source);
                } else {
                    $this->log(sprintf('Ignored authorized status for already paid order #%d (source: %s)', $order->get_id(), $source));
                    $this->note_second_payment($order, (string) $invoice_id);
                }
                return 'authorized';

            case 'voided':
            case 'reversed':
                if (!$order->is_paid()) {
                    $order->delete_meta_data(self::META_AUTHORIZED);
                    $order->delete_meta_data(self::META_CONFIRMING);
                    $this->add_meta_value($order, self::META_RELEASED, (string) $invoice_id);
                    $order->update_status('cancelled', sprintf(
                        /* translators: %s: notification context */
                        __('Authorization voided/reversed via GetPayIn (%s).', 'paylink-woocommerce'),
                        $context
                    ));
                    $this->log(sprintf('Authorization voided/reversed for order #%d (status: %s, source: %s)', $order->get_id(), $normalized_status, $source), 'warning');
                }
                return 'failed';

            case 'refunded':
            case 'partially_refunded':
                $order->add_order_note(sprintf(
                    /* translators: 1: status string, 2: notification context */
                    __('GetPayIn reported a %1$s status (%2$s). Reconcile the refund in WooCommerce if required.', 'paylink-woocommerce'),
                    $normalized_status,
                    $context
                ));
                $this->log(sprintf('Refund status "%s" received for order #%d (source: %s)', $normalized_status, $order->get_id(), $source));
                return 'refunded';

            default:
                $order->add_order_note(sprintf(
                    /* translators: 1: status string, 2: notification context */
                    __('Received unhandled GetPayIn status "%1$s" (%2$s).', 'paylink-woocommerce'),
                    $normalized_status,
                    $context
                ));
                $this->log(sprintf('Unhandled GetPayIn status "%s" for order #%d (source: %s)', $normalized_status, $order->get_id(), $source), 'warning');
                return 'unknown';
        }
    }

    /**
     * Normalize scalar fields so signature and request payload stay in sync.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private function normalize_field($value) {
        if (is_null($value)) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return Paylink_Signature::trim((string) $value);
        }

        return '';
    }

    /**
     * Normalize monetary value for signature generation.
     *
     * @param mixed  $amount   Order amount.
     * @param string $currency Currency code.
     * @return string
     */
    private function normalize_amount($amount, $currency) {
        if (!function_exists('wc_format_decimal')) {
            return $this->normalize_field($amount);
        }

        $decimals  = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        $formatted = wc_format_decimal($amount, $decimals);

        return $this->normalize_field($formatted);
    }

    /**
     * Collect return parameters from GET/POST/JSON payloads.
     *
     * @return array
     */
    private function collect_return_params() {
        $params = array();

        $sources = array(
            wp_unslash($_GET),  // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            wp_unslash($_POST), // phpcs:ignore WordPress.Security.NonceVerification.Missing
        );

        foreach ($sources as $source) {
            if (empty($source) || !is_array($source)) {
                continue;
            }

            foreach ($source as $key => $value) {
                if (is_array($value)) {
                    continue;
                }
                $params[(string) $key] = (string) $value;
            }
        }

        if (!empty($params)) {
            return $params;
        }

        $raw_body = file_get_contents('php://input');

        if ($raw_body) {
            $decoded = json_decode($raw_body, true);

            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_scalar($value)) {
                        $params[(string) $key] = (string) $value;
                    }
                }
            } else {
                $fallback = array();
                parse_str($raw_body, $fallback);

                if (!empty($fallback) && is_array($fallback)) {
                    foreach ($fallback as $key => $value) {
                        if (is_scalar($value)) {
                            $params[(string) $key] = (string) $value;
                        }
                    }
                }
            }
        }

        return $params;
    }

    /**
     * Check a callback's signature and, only when it verifies, read the result from it.
     *
     * Fails closed: without a Hash Token, without a signature, or with one that does not
     * verify, nothing is returned and the caller must not touch an order. A `signature_v2`
     * on the callback must verify; `signature` (version 1) is checked only when there is none. A
     * callback verified by version 1 alone is trusted for its four core fields only.
     *
     * @param array  $params  Decoded callback payload (browser return or webhook).
     * @param string $context Paylink_Signature::CONTEXT_REDIRECT or CONTEXT_WEBHOOK.
     * @return array|null Normalized invoice_id/status view, or null when it does not verify.
     */
    private function verified_callback(array $params, $context) {
        if (!Paylink_Signature::verify_callback($context, $params, (string) $this->hash_token)) {
            return null;
        }

        if (!array_key_exists('signature_v2', $params)) {
            $params = array_intersect_key($params, array_flip(array_merge(Paylink_Signature::CORE_FIELDS, array('signature'))));
        }

        $normalized          = $this->normalize_gateway_payload($params);
        $normalized['event'] = $this->verified_event($params);

        return $normalized;
    }

    /**
     * The event name of a webhook, only when `signature_v2` verified it. Version 1 leaves the
     * event out of what it signs, so under version 1 alone it is not believed.
     *
     * @param array $params Verified callback payload.
     * @return string
     */
    private function verified_event(array $params) {
        if (!array_key_exists('signature_v2', $params) || !isset($params['event']) || !is_string($params['event'])) {
            return '';
        }

        return trim($params['event']);
    }

    /**
     * The order status a webhook event stands for when the `invoice_status` alone does not say.
     * The installment events (plan activated, charged, payment failed, suspended, completed)
     * say where an installment plan stands: the invoice is PARTIALLY_PAID until the plan is
     * paid in full. `installment.plan_completed` pays the order only when its `invoice_status`
     * is PAID; with any other status it is handled by that status like any other webhook.
     * `invoice.authorized` and `invoice.authorization_reversed` both carry `invoice_status` UNPAID, because the invoice is not paid; the event
     * says what happened. The event is read only when it was verified.
     *
     * @param string $event  Verified event name, or ''.
     * @param string $status The `invoice_status` of the webhook.
     * @return string
     */
    private function status_for_event($event, $status) {
        $installment = array(
            'installment.plan_activated'  => 'PARTIALLY_PAID',
            'installment.charged'         => 'PARTIALLY_PAID',
            'installment.payment_failed'  => 'installment_failed',
            'installment.plan_suspended'  => 'installment_suspended',
        );

        if ($event === 'installment.plan_completed' && strtoupper(trim($status)) === 'PAID') {
            return 'PAID';
        }

        if (isset($installment[$event])) {
            return $installment[$event];
        }

        if (strtoupper($status) !== 'UNPAID') {
            return $status;
        }

        if ($event === 'card_token.charge_failed') {
            return 'failed';
        }

        if ($event === 'invoice.authorized') {
            return 'AUTHORIZED';
        }

        if ($event === 'invoice.authorization_reversed') {
            return 'REVERSED';
        }

        return $status;
    }

    /**
     * Whether an `authorized` notification must be ignored: its invoice was released or reversed
     * (the notification is a late or repeated one), or the order is cancelled. Acting on it would
     * put the order back on hold. For a cancelled order whose invoice was never released, a note
     * tells the merchant that the funds may still be held.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id The invoice that reports the authorization.
     * @return bool
     */
    private function authorization_is_stale($order, $invoice_id) {
        $released = in_array($invoice_id, $this->meta_values($order, self::META_RELEASED), true);

        if (!$released && !$order->has_status('cancelled')) {
            return false;
        }

        $this->log(sprintf('Ignored authorized status for invoice %s: order #%d is cancelled or the invoice was released.', $invoice_id, $order->get_id()), 'warning');

        if (!$released) {
            $order->add_order_note(sprintf(
                /* translators: %s: GetPayIn invoice ID */
                __('GetPayIn reports an authorization (invoice %s) on a cancelled order. The funds may still be held: release them in GetPayIn if needed.', 'paylink-woocommerce'),
                $invoice_id
            ));
        }

        return true;
    }

    /**
     * Put an order on hold while GetPayIn is still confirming its payment: a return that
     * GetPayIn's status check did not confirm, or a saved card answer that was lost. A held order
     * cannot be paid again from My account, and WooCommerce does not cancel it on its own, so
     * the shopper cannot pay twice while GetPayIn decides. A paid or declined notification moves
     * it on. Only a pending or failed order is held: a paid, cancelled or authorized one is left
     * as it is.
     *
     * @param WC_Order $order Order instance.
     * @param string   $note  Order note that says why.
     * @return bool Whether the order was put on hold.
     */
    private function hold_for_confirmation($order, $note) {
        if (!$order->has_status(array('pending', 'failed'))) {
            return false;
        }

        $order->update_meta_data(self::META_CONFIRMING, '1');
        $order->update_status('on-hold', $note);

        return true;
    }

    /**
     * Whether an order is on hold by {@see hold_for_confirmation()}, not for an authorization or
     * an installment plan.
     *
     * @param WC_Order $order Order instance.
     * @return bool
     */
    private function is_confirming_hold($order) {
        return $order->has_status('on-hold') && (string) $order->get_meta(self::META_CONFIRMING) === '1';
    }

    /**
     * Open a held order for payment again, after GetPayIn gave a definite answer that is not a
     * payment, so the shopper can pay.
     *
     * @param WC_Order $order Order instance.
     * @return void
     */
    private function release_confirming_hold($order) {
        if (!$this->is_confirming_hold($order)) {
            return;
        }

        $order->delete_meta_data(self::META_CONFIRMING);
        $order->update_status('pending', __('GetPayIn answered, so the order can be paid again.', 'paylink-woocommerce'));
    }

    /**
     * Whether an order is on hold because its payment was authorized and not yet captured. A
     * later notification that the invoice is unpaid or pending must not drop it to pending.
     *
     * @param WC_Order $order Order instance.
     * @return bool
     */
    private function holds_authorization($order) {
        return $order->has_status('on-hold') && (string) $order->get_meta(self::META_AUTHORIZED) !== '';
    }

    /**
     * Read the fields of a callback the signature covers: `invoice_id`, `invoice_status`,
     * `message`, `success` and, when present, `external_reference`. Two unsigned fields of a
     * refund webhook (`refund_amount` and `event_triggered_at`) are passed along too, and are
     * used only for a webhook whose event was verified by `signature_v2`. Any other name that carries a similar value (an alias for the
     * invoice or the status) is not covered by the signature, so it is never read: the order is
     * found and its status set from the signed fields only.
     *
     * Call this only on a payload that passed {@see verified_callback()}.
     *
     * @param array $data Verified payload.
     * @return array
     */
    private function normalize_gateway_payload(array $data) {
        return array(
            'invoice_id'         => $this->get_array_value($data, array('invoice_id')),
            'status'             => $this->get_array_value($data, array('invoice_status')),
            'signature'          => $this->get_array_value($data, array('signature')),
            'message'            => $this->get_array_value($data, array('message')),
            'external_reference' => $this->get_array_value($data, array('external_reference')),
            'refund_amount'      => $this->get_array_value($data, array('refund_amount')),
            'event_triggered_at' => $this->get_array_value($data, array('event_triggered_at')),
            'success'            => array_key_exists('success', $data) ? $this->bool_from_value($data['success']) : null,
            'raw'                => $data,
        );
    }

    /**
     * Retrieve first matching value from an array using multiple keys.
     *
     * @param array $array Source array.
     * @param array $keys  Keys to inspect.
     * @return string
     */
    private function get_array_value(array $array, array $keys) {
        foreach ($keys as $key) {
            if (isset($array[$key]) && $array[$key] !== '') {
                return (string) $array[$key];
            }
        }

        return '';
    }

    /**
     * Convert various scalar values into boolean context.
     *
     * @param mixed $value Raw value.
     * @return bool
     */
    private function bool_from_value($value) {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (float) $value > 0;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, array('1', 'true', 'yes', 'y', 'success', 'paid', 'completed'), true);
    }

    /**
     * Parse webhook payload supporting JSON and form-encoded bodies.
     *
     * @param string $raw_body Raw request body.
     * @return array
     */
    private function parse_webhook_payload($raw_body) {
        if (empty($raw_body)) {
            return array();
        }

        $decoded = json_decode($raw_body, true);

        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        $parsed = array();
        parse_str($raw_body, $parsed);

        if (!empty($parsed) && is_array($parsed)) {
            $clean = array();
            foreach ($parsed as $key => $value) {
                if (is_scalar($value)) {
                    $clean[(string) $key] = (string) $value;
                }
            }
            return $clean;
        }

        return array();
    }

    /**
     * Check if this gateway is available for use.
     *
     * @return bool
     */
    public function is_available() {
        if (!parent::is_available()) {
            return false;
        }

        if (empty($this->public_token) || empty($this->hash_token)) {
            return false;
        }

        if (!$this->is_currency_supported(get_woocommerce_currency())) {
            return false;
        }

        if (class_exists('Paylink_License') && !Paylink_License::is_allowed()) {
            return false;
        }

        return true;
    }

    /**
     * Currencies the GetPayIn `/api/integration/init` endpoint accepts.
     *
     * Filterable so other plugins (or merchants whose accounts have been provisioned for
     * additional currencies) can extend the list.
     *
     * @return string[]
     */
    public function get_supported_currencies() {
        $currencies = array_map('strtoupper', array_filter(
            (array) apply_filters('paylink_supported_currencies', self::SUPPORTED_CURRENCIES, $this),
            'is_string'
        ));

        return array_values(array_unique($currencies));
    }

    /**
     * Whether the given currency code is in the supported list.
     *
     * @param string $currency Currency code (3-letter ISO 4217).
     * @return bool
     */
    public function is_currency_supported($currency) {
        return in_array(strtoupper((string) $currency), $this->get_supported_currencies(), true);
    }

    /**
     * Get payment method data for block-based checkout.
     *
     * @return array
     */
    public function get_payment_method_data() {
        return array(
            'id'          => $this->id,
            'title'       => $this->title,
            'description' => $this->description,
            'notice'      => self::checkout_notice($this->iframe_enabled && !self::cart_has_subscription()),
            'icons'       => self::payment_logos(),
            'supports'    => $this->supports,
        );
    }

    /**
     * Get payment method script handles for block-based checkout.
     *
     * @return array
     */
    public function get_payment_method_script_handles() {
        return array('paylink-checkout');
    }


    /**
     * The order total and currency as one string, in the amount format sent to GetPayIn. Kept
     * with a checkout link so the link is reused only while the order still costs the same.
     *
     * @param WC_Order $order Order instance.
     * @return string
     */
    private function order_total_signature($order) {
        return $this->normalize_amount($order->get_total(), $order->get_currency()) . ' ' . $this->normalize_field($order->get_currency());
    }

    /**
     * Return a still-usable GetPayIn checkout URL for the given order, or empty string. The link
     * is reused only when it is unexpired, the order is unpaid and open, and the order total and
     * currency are still those the link was issued for (a resumed cart can change them).
     *
     * @param WC_Order $order Order instance.
     * @return string
     */
    private function get_reusable_checkout_url($order) {
        if (!$order instanceof WC_Order) {
            return '';
        }

        $invoice_id   = (string) $order->get_meta(self::META_INVOICE_ID);
        $checkout_url = (string) $order->get_meta(self::META_CHECKOUT_URL);

        if ($invoice_id === '' || $checkout_url === '') {
            return '';
        }

        if ($order->is_paid()) {
            return '';
        }

        if ($order->has_status(array('failed', 'cancelled', 'refunded'))) {
            return '';
        }

        if ($this->is_checkout_expired((string) $order->get_meta(self::META_CHECKOUT_EXPIRES))) {
            return '';
        }

        if ((string) $order->get_meta(self::META_CHECKOUT_TOTAL) !== $this->order_total_signature($order)) {
            return '';
        }

        if (!wp_http_validate_url($checkout_url)) {
            return '';
        }

        return $checkout_url;
    }

    /**
     * Decide whether a stored expires_at value is in the past.
     *
     * Accepts unix seconds, unix milliseconds, or any strtotime()-parsable string.
     * An empty / unparsable value is treated as "no expiry" (not expired).
     *
     * @param string $expires_at Stored expiry value.
     * @return bool
     */
    private function is_checkout_expired($expires_at) {
        $expires_at = trim((string) $expires_at);
        if ($expires_at === '') {
            return false;
        }

        if (is_numeric($expires_at)) {
            $ts = (float) $expires_at;
            if ($ts > 1e11) {
                $ts = $ts / 1000;
            }
            return (int) $ts <= time();
        }

        $ts = strtotime($expires_at);
        if (false === $ts) {
            return false;
        }

        return $ts <= time();
    }

    /**
     * Format an expires_at value for human display in the admin.
     *
     * @param string $expires_at Stored expiry value.
     * @return string
     */
    private function format_expiry_for_display($expires_at) {
        $expires_at = trim((string) $expires_at);
        if ($expires_at === '') {
            return '';
        }

        $ts = is_numeric($expires_at) ? (float) $expires_at : strtotime($expires_at);
        if (!$ts) {
            return $expires_at;
        }
        if ($ts > 1e11) {
            $ts = $ts / 1000;
        }

        $format = trim(get_option('date_format') . ' ' . get_option('time_format'));
        return wp_date($format, (int) $ts);
    }

    /**
     * Render the GetPayIn payment panel on the order edit screen.
     *
     * Hooked to `woocommerce_admin_order_data_after_billing_address`, which is
     * fired by both the legacy posts-based screen and the HPOS order screen.
     *
     * @param WC_Order $order Order instance.
     */
    public function render_admin_order_meta($order) {
        if (!$order instanceof WC_Order) {
            return;
        }

        if ($order->get_payment_method() !== self::GATEWAY_ID) {
            return;
        }

        $invoice_id = (string) $order->get_meta(self::META_INVOICE_ID);
        if ($invoice_id === '') {
            return;
        }

        $checkout_url = (string) $order->get_meta(self::META_CHECKOUT_URL);
        $expires_at   = (string) $order->get_meta(self::META_CHECKOUT_EXPIRES);
        $expired      = $this->is_checkout_expired($expires_at);
        $is_paid      = $order->is_paid();

        /**
         * Filter the URL used to deep-link from an order to the matching GetPayIn invoice.
         *
         * Default: empty string (no link). Return a full URL to render the invoice ID as a link.
         *
         * @param string   $url        Default empty.
         * @param string   $invoice_id GetPayIn invoice identifier.
         * @param WC_Order $order      Order instance.
         */
        $default_dashboard_url = $invoice_id !== ''
            ? 'https://pay.getpayin.com/invoices/' . rawurlencode($invoice_id)
            : '';
        $dashboard_url = (string) apply_filters('paylink_admin_invoice_url', $default_dashboard_url, $invoice_id, $order);

        ?>
        <div class="paylink-order-meta">
            <h4><?php esc_html_e('GetPayIn Payment', 'paylink-woocommerce'); ?></h4>
            <p>
                <strong><?php esc_html_e('Invoice ID:', 'paylink-woocommerce'); ?></strong>
                <?php if ($dashboard_url !== '') : ?>
                    <a href="<?php echo esc_url($dashboard_url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($invoice_id); ?></a>
                <?php else : ?>
                    <code><?php echo esc_html($invoice_id); ?></code>
                <?php endif; ?>
            </p>
            <?php
            $mandate_id     = (string) $order->get_meta(self::META_MANDATE_ID);
            $mandate_status = (string) $order->get_meta(self::META_MANDATE_STATUS);
            if ($mandate_id !== '') :
                ?>
                <p>
                    <strong><?php esc_html_e('Subscription mandate:', 'paylink-woocommerce'); ?></strong>
                    <code><?php echo esc_html($mandate_id); ?></code>
                    <?php if ($mandate_status !== '') : ?>
                        <span class="paylink-mandate-status">(<?php echo esc_html($mandate_status); ?>)</span>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($expires_at !== '') : ?>
                <p>
                    <strong><?php esc_html_e('Checkout expires:', 'paylink-woocommerce'); ?></strong>
                    <?php echo esc_html($this->format_expiry_for_display($expires_at)); ?>
                    <?php if ($expired) : ?>
                        <span class="paylink-expired">(<?php esc_html_e('expired', 'paylink-woocommerce'); ?>)</span>
                    <?php endif; ?>
                </p>
            <?php endif; ?>
            <?php if ($checkout_url !== '' && !$is_paid && !$expired) : ?>
                <p>
                    <a href="<?php echo esc_url($checkout_url); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary"><?php esc_html_e('Open GetPayIn checkout', 'paylink-woocommerce'); ?></a>
                </p>
            <?php endif; ?>
            <?php if ($is_paid) :
                $subject = sprintf(
                    /* translators: 1: order number, 2: invoice id */
                    __('Refund request — Order #%1$s (invoice %2$s)', 'paylink-woocommerce'),
                    $order->get_order_number(),
                    $invoice_id
                );
                $body = sprintf(
                    /* translators: 1: site URL, 2: order number, 3: invoice id, 4: amount, 5: currency */
                    __("Hi,\n\nPlease refund the following order:\n\nSite: %1\$s\nOrder #: %2\$s\nInvoice ID: %3\$s\nAmount: %4\$s %5\$s\n\nReason: ", 'paylink-woocommerce'),
                    home_url('/'),
                    $order->get_order_number(),
                    $invoice_id,
                    $order->get_total(),
                    $order->get_currency()
                );
                $mailto = 'mailto:' . self::REFUND_EMAIL
                    . '?subject=' . rawurlencode($subject)
                    . '&body='    . rawurlencode($body);
                ?>
                <p>
                    <a href="<?php echo esc_url($mailto); ?>" class="button"><?php
                        printf(
                            /* translators: %s: refund email */
                            esc_html__('Request refund via %s', 'paylink-woocommerce'),
                            esc_html(self::REFUND_EMAIL)
                        );
                    ?></a>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Redact a likely-sensitive string for logging.
     *
     * @param string $value Value to redact.
     * @return string
     */
    private function redact($value) {
        if (!is_string($value) || $value === '') {
            return '';
        }

        $length = strlen($value);
        if ($length <= 8) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 4) . str_repeat('*', max(0, $length - 8)) . substr($value, -4);
    }

    /**
     * JSON-encode a payload for log output, redacting sensitive keys: the signatures and tokens,
     * and the values a return link or webhook carries outside its signature (`card_token`,
     * `auth_code`, `state`), which the log must not hold in the clear.
     *
     * @param array $payload Payload data.
     * @return string
     */
    private function redact_payload_for_log($payload) {
        if (!is_array($payload)) {
            return '';
        }

        $sensitive = array('signature', 'signature_v2', 'signaturevalue', 'sign', 'token', 'hash_token', 'public_token', 'authorization', 'card_token', 'auth_code', 'state', 'return_state');
        $copy      = array();

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $copy[$key] = $this->redact_payload_for_log($value);
                continue;
            }
            if (in_array(strtolower((string) $key), $sensitive, true)) {
                $copy[$key] = $this->redact((string) $value);
            } else {
                $copy[$key] = $value;
            }
        }

        $encoded = wp_json_encode($copy);
        if (!is_string($encoded)) {
            return '';
        }

        if (strlen($encoded) > 4000) {
            $encoded = substr($encoded, 0, 4000) . '...';
        }

        return $encoded;
    }
}
