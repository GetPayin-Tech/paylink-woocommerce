<?php
/**
 * Saved cards for the GetPayIn gateway.
 *
 * @package GetPayIn_WooCommerce
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lets a logged-in shopper keep a card and pay with it later.
 *
 * No card data ever reaches this plugin. The card is entered on the GetPayIn checkout. When the
 * shopper asked to keep it, the checkout request carries `tokenize`, and GetPayIn then sends a
 * signed `card_token.created` notification with the token and the card's brand, last four
 * digits and expiry. The token on the browser return link is not signed, so it is never used.
 *
 * Paying with a saved card asks GetPayIn to prepare 3-D Secure (`tokens/authentication/setup`)
 * and then to charge the token (`tokens/charge`). When the issuer wants the shopper to confirm,
 * the charge is answered 202 and the shopper is sent to the issuer's step-up page by a form post
 * from this site. The issuer returns the shopper to this site, and the charge is finished with
 * `tokens/authentication/complete`. The order is paid only on GetPayIn's own answer to a request
 * this plugin signed, or on a verified notification.
 *
 * A trait of the gateway because it shares the gateway's order, invoice and status helpers.
 */
trait Paylink_Saved_Cards {

    /**
     * Whether shoppers may save a card and pay with a saved one. It needs the setting on and
     * Payment action set to Capture: a saved card is charged at once, so an authorize-only
     * store keeps the checkout as it is.
     *
     * @return bool
     */
    public function saved_cards_enabled() {
        return $this->saved_cards && $this->payment_mode === 'capture';
    }

    /**
     * The sentence shown next to the Save card box, and sent to GetPayIn as the wording the
     * shopper agreed to.
     *
     * @return string
     */
    public static function save_card_consent_text() {
        return __('I agree that GetPayIn keeps my card for this store, so I can pay with it next time. I can delete it from My account at any time.', 'paylink-woocommerce');
    }

    /**
     * Show the saved cards and the Save card box on the classic checkout.
     *
     * @return void
     */
    private function render_saved_card_fields() {
        if (!$this->saved_cards_enabled() || !is_user_logged_in() || self::cart_has_subscription()) {
            return;
        }

        $this->tokenization_script();
        $this->saved_payment_methods();
        $this->save_payment_method_checkbox();
        printf('<p class="getpayin-save-card-consent">%s</p>', esc_html(self::save_card_consent_text()));
    }

    /**
     * Whether the shopper ticked Save card on the checkout this request comes from.
     *
     * @return bool
     */
    private function posted_save_card() {
        $field = 'wc-' . $this->id . '-new-payment-method';

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return isset($_POST[$field]) && in_array(strtolower(sanitize_text_field(wp_unslash($_POST[$field]))), array('1', 'true', 'yes', 'on'), true);
    }

    /**
     * The saved card the shopper chose to pay with, or null when they chose a new payment method.
     * A token that is not this gateway's, or not the shopper's, is never returned.
     *
     * @param WC_Order $order Order instance.
     * @return WC_Payment_Token|null
     */
    private function posted_saved_token($order) {
        $field = 'wc-' . $this->id . '-payment-token';

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $posted = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';

        if (!$this->saved_cards_enabled() || $posted === '' || $posted === 'new' || !ctype_digit($posted)) {
            return null;
        }

        $token = WC_Payment_Tokens::get((int) $posted);

        if (!$token || $token->get_gateway_id() !== $this->id || (int) $token->get_user_id() !== (int) $order->get_customer_id() || (int) $order->get_customer_id() <= 0) {
            return null;
        }

        return $token;
    }

    /**
     * Pay an order with a saved card.
     *
     * The device is prepared for 3-D Secure first; when that fails the charge goes out without
     * it, as the issuer may still accept it. The charge carries an Idempotency-Key made of the
     * order key, the card, the amount, the currency and an attempt number kept on the order
     * before the request is sent. The attempt number goes up only after a definite decline, so
     * a request sent again after a lost answer keeps its key, and a declined card can be tried
     * again under a new one. The 3-D Secure setup reference is not part of the key.
     *
     * An attempt that has no answer yet (no answer, a server error, a charge waiting for the
     * bank, a repeat of a request under another body) leaves the order as it is. While it is
     * open no new saved-card charge is sent for the order and the shopper is told the payment is
     * being confirmed. It is closed by a decline, or by GetPayIn reporting the order failed.
     *
     * @param WC_Order         $order Order instance.
     * @param WC_Payment_Token $token The saved card.
     * @return array process_payment result.
     */
    private function process_saved_card_payment($order, $token) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) === '1') {
            $this->log(sprintf('Saved card charge for order #%d refused: an earlier attempt has no answer yet.', $order->get_id()), 'warning');

            return $this->payment_failure(__('Your payment is being confirmed with the bank. Please do not pay again: your order will update as soon as GetPayIn confirms the result.', 'paylink-woocommerce'));
        }

        $attempt = max(1, (int) $order->get_meta(self::META_CARD_ATTEMPT));

        $order->update_meta_data(self::META_CARD_ATTEMPT, (string) $attempt);
        $order->update_meta_data(self::META_CARD_OPEN, '1');
        $order->save();

        $reference = $this->order_reference($order);
        $state     = $this->order_return_state($order);
        $signed    = array(
            'card_token'       => (string) $token->get_token(),
            'initiator'        => 'customer',
            'currency'         => $this->normalize_field($order->get_currency()),
            'price'            => $this->normalize_amount($order->get_total(), $order->get_currency()),
            'product'          => $this->normalize_field(sprintf(
                /* translators: %s: order number */
                __('Order #%s', 'paylink-woocommerce'),
                $order->get_order_number()
            )),
            'reference_number' => $reference,
        );

        $return_url = home_url('/?wc-api=' . self::CARD_RETURN_ROUTE . '&order=' . (int) $order->get_id() . '&state=' . rawurlencode($state));
        $setup      = strtolower((string) wp_parse_url($return_url, PHP_URL_SCHEME)) === 'https'
            ? $this->api()->token_authentication_setup($token->get_token(), $reference)
            : array('ok' => false);

        if (!empty($setup['ok']) && !empty($setup['data']['reference_id']) && is_scalar($setup['data']['reference_id'])) {
            $signed['authentication_return_url']  = $return_url;
            $signed['authentication_reference_id'] = (string) $setup['data']['reference_id'];
        }

        $result = $this->api()->token_charge($signed, $this->build_charge_idempotency_key($order, $token, $signed, $attempt));
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['ok']) && $status === 202) {
            return $this->start_card_authentication($order, $token, $result['data']);
        }

        if (!empty($result['ok']) && $status === 201 && isset($result['data']['invoice_id'])) {
            return $this->finish_card_charge($order, $result['data']);
        }

        return $this->card_charge_failure($order, $result);
    }

    /**
     * The Idempotency-Key of a saved-card charge: the order key and a short hash of the order
     * key, the card's id, the amount, the currency and the attempt number. What changes on every
     * request, such as the 3-D Secure setup reference or the card's token string, is left out, so
     * a charge sent again after a lost answer is the same request. At most 64 characters.
     *
     * @param WC_Order         $order   Order instance.
     * @param WC_Payment_Token $token   The saved card.
     * @param array            $signed  The signed fields sent.
     * @param int              $attempt Attempt number kept on the order.
     * @return string
     */
    private function build_charge_idempotency_key($order, $token, array $signed, $attempt) {
        $parts = array(
            (string) $order->get_order_key(),
            (string) $token->get_id(),
            isset($signed['price']) ? (string) $signed['price'] : '',
            isset($signed['currency']) ? (string) $signed['currency'] : '',
            (string) (int) $attempt,
        );

        return substr('wc_charge_' . $order->get_order_key(), 0, 44) . '_' . substr(hash('sha256', implode('|', $parts)), 0, 16);
    }

    /**
     * Close the open saved-card attempt of an order and move to the next attempt number, so the
     * next charge goes out under a new Idempotency-Key. Called only when GetPayIn definitely
     * refused the charge or reported the order failed.
     *
     * @param WC_Order $order Order instance.
     * @return void
     */
    private function close_card_attempt($order) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) !== '1') {
            return;
        }

        $order->delete_meta_data(self::META_CARD_OPEN);
        $order->update_meta_data(self::META_CARD_ATTEMPT, (string) (max(1, (int) $order->get_meta(self::META_CARD_ATTEMPT)) + 1));
    }

    /**
     * Record a charge that GetPayIn answered 201 and say how it ended.
     *
     * @param WC_Order $order Order instance.
     * @param array    $data  Data of the answer: invoice_id, paid_status.
     * @return array process_payment result.
     */
    private function finish_card_charge($order, array $data) {
        $invoice_id = (string) $data['invoice_id'];
        $paid       = isset($data['paid_status']) && is_scalar($data['paid_status']) ? strtoupper((string) $data['paid_status']) : '';

        $this->remember_invoice($order, $invoice_id);
        $order->update_meta_data(self::META_INVOICE_ID, $invoice_id);
        $order->save();

        $this->update_order_status_from_gateway($order, $paid === 'PAID' ? 'PAID' : 'pending', 'saved card', $invoice_id);

        return array('result' => 'success', 'redirect' => $order->get_checkout_order_received_url());
    }

    /**
     * Keep what finishing the challenge needs and send the shopper to the step-up page.
     *
     * @param WC_Order         $order Order instance.
     * @param WC_Payment_Token $token The saved card.
     * @param array            $data  Data of the 202 answer.
     * @return array process_payment result.
     */
    private function start_card_authentication($order, $token, array $data) {
        $fields = array();

        foreach (array('invoice_id', 'step_up_url', 'access_token', 'authentication_transaction_id') as $name) {
            $fields[$name] = isset($data[$name]) && is_scalar($data[$name]) ? Paylink_Signature::trim((string) $data[$name]) : '';
        }

        if (in_array('', $fields, true) || strtolower((string) wp_parse_url($fields['step_up_url'], PHP_URL_SCHEME)) !== 'https') {
            $this->log(sprintf('Saved card charge for order #%d needs authentication, but GetPayIn sent no usable step-up page.', $order->get_id()), 'error');

            return $this->payment_failure(__('Your bank asked for confirmation, but it could not be started. Please try another payment method.', 'paylink-woocommerce'));
        }

        $this->remember_invoice($order, $fields['invoice_id']);
        $order->update_meta_data(self::META_INVOICE_ID, $fields['invoice_id']);
        $order->update_meta_data(self::META_CARD_AUTH, (string) wp_json_encode(array_merge($fields, array('card_token' => (string) $token->get_token(), 'state' => $this->order_return_state($order)))));
        $order->save();
        $order->add_order_note(sprintf(
            /* translators: %s: GetPayIn invoice ID */
            __('GetPayIn saved card charge (invoice %s) is waiting for the shopper to confirm with the bank.', 'paylink-woocommerce'),
            $fields['invoice_id']
        ));

        return array(
            'result'   => 'success',
            'redirect' => home_url('/?wc-api=' . self::CARD_STEPUP_ROUTE . '&order=' . (int) $order->get_id() . '&key=' . rawurlencode($order->get_order_key())),
        );
    }

    /**
     * Answer a charge that was neither paid nor paused for the shopper.
     *
     * A 422 under `idempotency_key`, or one that says the charge was already submitted under the
     * same key, means GetPayIn already has a charge under this key (possibly paid), and a
     * missing answer or a server error leaves it unknown whether the card was charged. None of
     * them is a decline: the order is left as it is, the attempt stays open (the invoice id is
     * kept when the answer names one) and the shopper is told not to pay again. Any other refusal
     * is a decline or a rejected request: the attempt is closed and the shopper sees GetPayIn's
     * reason.
     *
     * @param WC_Order $order  Order instance.
     * @param array    $result Result of Paylink_Api::token_charge().
     * @return array process_payment result.
     */
    private function card_charge_failure($order, array $result) {
        $status  = isset($result['status']) ? (int) $result['status'] : 0;
        $errors  = isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : array();
        $message = isset($result['error']) && is_string($result['error']) ? $result['error'] : '';

        if ($status === 0 || $status >= 500 || isset($errors['idempotency_key']) || stripos($message, 'idempotency') !== false) {
            $this->log(sprintf('Saved card charge for order #%d has an unknown outcome (HTTP %d): %s', $order->get_id(), $status, $message), 'warning');

            if (isset($result['data']['invoice_id']) && is_scalar($result['data']['invoice_id']) && (string) $order->get_meta(self::META_INVOICE_ID) === '') {
                $this->remember_invoice($order, (string) $result['data']['invoice_id']);
                $order->update_meta_data(self::META_INVOICE_ID, (string) $result['data']['invoice_id']);
            }

            $order->save();
            $order->add_order_note(__('GetPayIn did not confirm the saved card charge. Do not take another payment for this order until it reports a result.', 'paylink-woocommerce'));

            return $this->payment_failure(__('We could not confirm your payment with the bank. Please do not pay again: your order will update as soon as GetPayIn confirms the result.', 'paylink-woocommerce'));
        }

        $this->log(sprintf('Saved card charge for order #%d was refused (HTTP %d): %s', $order->get_id(), $status, $message), 'warning');
        $this->close_card_attempt($order);
        $order->save();

        return $this->payment_failure(sprintf(
            /* translators: %s: error detail from the gateway */
            __('Payment error: %s', 'paylink-woocommerce'),
            wp_strip_all_tags($message !== '' ? $message : __('The card was declined.', 'paylink-woocommerce'))
        ));
    }

    /**
     * Send the shopper to the issuer's step-up page. Reached from the order's redirect after a
     * saved card charge was answered 202. The link carries the order's key, which proves the
     * shopper is the one who placed the order. The page is a form posted to the issuer with the
     * access token GetPayIn gave for it; both are kept on the order only until this page is
     * shown, so a reload does not show them again.
     *
     * @return void
     */
    public function handle_card_stepup() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $order = isset($_GET['order']) ? wc_get_order((int) $_GET['order']) : false;
        $key   = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $page = $order ? $this->take_card_stepup_page($order, $key) : null;

        if ($page === null) {
            wc_add_notice(__('We could not open your bank\'s confirmation page. Please try again.', 'paylink-woocommerce'), 'error');
            wp_safe_redirect($order ? $order->get_checkout_payment_url(true) : wc_get_checkout_url());
            exit;
        }

        echo $page; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * The step-up page of an order, and the end of the secrets it carries: the issuer's URL and
     * the access token are cleared from the order as the page is made. Null when the key is not
     * the order's or the order has nothing to confirm.
     *
     * @param WC_Order $order Order instance.
     * @param string   $key   Order key from the link.
     * @return string|null HTML.
     */
    private function take_card_stepup_page($order, $key) {
        $auth = $this->pending_card_authentication($order);

        if (!hash_equals((string) $order->get_order_key(), $key) || $auth === null || $auth['step_up_url'] === '' || $auth['access_token'] === '') {
            return null;
        }

        $page = $this->card_stepup_page($auth['step_up_url'], $auth['access_token'], (string) $order->get_id());

        $auth['step_up_url']  = '';
        $auth['access_token'] = '';
        $order->update_meta_data(self::META_CARD_AUTH, (string) wp_json_encode($auth));
        $order->save();

        return $page;
    }

    /**
     * The page that posts the shopper to the issuer: a form with the access token as `JWT` and
     * the order as `MD`, submitted at once, with a button for a browser that does not.
     *
     * @param string $step_up_url Issuer's step-up URL.
     * @param string $token       Access token for the step-up.
     * @param string $order_id    Order id, echoed back by the issuer.
     * @return string HTML.
     */
    private function card_stepup_page($step_up_url, $token, $order_id) {
        return sprintf(
            '<!DOCTYPE html><html><head><meta charset="utf-8"><title>%1$s</title></head><body>'
            . '<form id="getpayin-stepup" method="post" action="%2$s">'
            . '<input type="hidden" name="JWT" value="%3$s"><input type="hidden" name="MD" value="%4$s">'
            . '<p>%1$s</p><noscript><button type="submit">%5$s</button></noscript>'
            . '</form><script>document.getElementById("getpayin-stepup").submit();</script></body></html>',
            esc_html__('Confirming with your bank', 'paylink-woocommerce'),
            esc_url($step_up_url),
            esc_attr($token),
            esc_attr($order_id),
            esc_html__('Continue', 'paylink-woocommerce')
        );
    }

    /**
     * The shopper comes back from the issuer: finish the charge.
     *
     * The order and the `state` are on the return URL this plugin gave the issuer, which posts
     * the shopper back to it; the issuer's browser carries no login, so the random `state` kept
     * on the order is the proof. The transaction id used is the one GetPayIn gave when it paused the
     * charge, not anything posted back, and the order is paid only on GetPayIn's answer. A
     * refusal ends the attempt; an answer that does not say leaves the charge open, so the
     * return link can be used again. The order and the state are checked first, for a paid order
     * as for any other: a request that fails the check is sent to the checkout page.
     *
     * @return void
     */
    public function handle_card_return() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $order = isset($_GET['order']) ? wc_get_order((int) $_GET['order']) : false;
        $state = isset($_GET['state']) ? sanitize_text_field(wp_unslash($_GET['state'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $auth = $order ? $this->pending_card_authentication($order) : null;

        if (!$order || $auth === null || !hash_equals((string) $auth['state'], $state)) {
            $this->log('Saved card return refused: the order or the state does not match.', 'error');
            wc_add_notice(__('We could not verify your confirmation. If your payment was completed it will be confirmed shortly.', 'paylink-woocommerce'), 'notice');
            $this->redirect_after_return($order ? $order : false, false);
            return;
        }

        if ($order->is_paid()) {
            $this->redirect_after_return($order, true);
            return;
        }

        $result = $this->api()->token_authentication_complete($auth['card_token'], $auth['invoice_id'], $auth['authentication_transaction_id']);
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['ok'])) {
            $order->delete_meta_data(self::META_CARD_AUTH);
            $paid = isset($result['data']['paid_status']) && is_scalar($result['data']['paid_status']) ? strtoupper((string) $result['data']['paid_status']) : '';
            $this->update_order_status_from_gateway($order, $paid === 'PAID' ? 'PAID' : 'pending', 'saved card', $auth['invoice_id']);
            $order->save();
            wc_add_notice($paid === 'PAID' ? __('Payment confirmed successfully.', 'paylink-woocommerce') : __('Payment is still pending. We will update your order once GetPayIn confirms the result.', 'paylink-woocommerce'), $paid === 'PAID' ? 'success' : 'notice');
            $this->redirect_after_return($order, true);
            return;
        }

        if ($status >= 400 && $status < 500) {
            $order->delete_meta_data(self::META_CARD_AUTH);
            $this->update_order_status_from_gateway($order, 'failed', 'saved card', $auth['invoice_id']);
            $order->save();
            wc_add_notice(__('Payment failed. Please try again or choose another payment method.', 'paylink-woocommerce'), 'error');
            $this->redirect_after_return($order, false, true);
            return;
        }

        $order->add_order_note(__('GetPayIn did not confirm the saved card charge after the bank confirmation. Do not take another payment for this order until it reports a result.', 'paylink-woocommerce'));
        wc_add_notice(__('We are confirming your payment with the bank. Please do not pay again: your order will update as soon as it is confirmed.', 'paylink-woocommerce'), 'notice');
        $this->redirect_after_return($order, true);
    }

    /**
     * The charge an order is waiting to finish with the bank, or null.
     *
     * @param WC_Order $order Order instance.
     * @return array|null Keys invoice_id, step_up_url, access_token, authentication_transaction_id, card_token, state.
     */
    private function pending_card_authentication($order) {
        $decoded = json_decode((string) $order->get_meta(self::META_CARD_AUTH), true);

        if (!is_array($decoded)) {
            return null;
        }

        $auth = array();

        foreach (array('invoice_id', 'step_up_url', 'access_token', 'authentication_transaction_id', 'card_token', 'state') as $name) {
            $auth[$name] = isset($decoded[$name]) && is_scalar($decoded[$name]) ? (string) $decoded[$name] : '';
        }

        return $auth['invoice_id'] === '' || $auth['card_token'] === '' || $auth['authentication_transaction_id'] === '' ? null : $auth;
    }

    /**
     * Keep the card of a verified `card_token.created` notification as a WooCommerce payment
     * token of the order's customer.
     *
     * Only for an order whose checkout asked for the card to be kept, and only for a customer
     * who is logged in. Everything comes from the signed fields of the notification, and a card
     * GetPayIn did not describe (last four digits and expiry) is not kept, because the customer
     * could not tell which card it is. The same token is never kept twice.
     *
     * @param WC_Order $order   Order the notification belongs to.
     * @param array    $payload Verified notification fields.
     * @return bool Whether a payment token was created.
     */
    private function store_card_token($order, array $payload) {
        $card_token = isset($payload['card_token']) && is_scalar($payload['card_token']) ? trim((string) $payload['card_token']) : '';
        $user_id    = (int) $order->get_customer_id();

        if ($card_token === '' || !$this->saved_cards_enabled() || (string) $order->get_meta(self::META_TOKENIZE) !== '1' || $user_id <= 0) {
            $this->log(sprintf('Card token of order #%d is not kept: the shopper did not ask for it, or is a guest.', $order->get_id()), 'warning');

            return false;
        }

        $last4 = isset($payload['card_last4']) ? preg_replace('/\D/', '', (string) $payload['card_last4']) : '';
        $month = isset($payload['card_exp_month']) ? str_pad(preg_replace('/\D/', '', (string) $payload['card_exp_month']), 2, '0', STR_PAD_LEFT) : '';
        $year  = isset($payload['card_exp_year']) ? preg_replace('/\D/', '', (string) $payload['card_exp_year']) : '';
        $year  = strlen($year) === 2 ? '20' . $year : $year;

        if (strlen($last4) !== 4 || (int) $month < 1 || (int) $month > 12 || strlen($year) !== 4) {
            $this->log(sprintf('Card token of order #%d is not kept: GetPayIn sent no usable last four digits or expiry.', $order->get_id()), 'warning');

            return false;
        }

        foreach (WC_Payment_Tokens::get_customer_tokens($user_id, $this->id) as $existing) {
            if ($existing->get_token() === $card_token) {
                return false;
            }
        }

        $brand = isset($payload['card_brand']) ? strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $payload['card_brand'])) : '';

        $saved = new WC_Payment_Token_CC();
        $saved->set_token($card_token);
        $saved->set_gateway_id($this->id);
        $saved->set_user_id($user_id);
        $saved->set_card_type($brand !== '' ? $brand : 'card');
        $saved->set_last4($last4);
        $saved->set_expiry_month($month);
        $saved->set_expiry_year($year);
        $saved->save();

        $order->add_order_note(__('The shopper\'s card was saved for next time.', 'paylink-woocommerce'));

        return true;
    }

    /**
     * Revoke a saved card at GetPayIn when the customer deletes it in My account. Hooked on
     * `woocommerce_payment_token_deleted`, after the token is gone locally, so a failure is
     * logged and cannot undo the deletion.
     *
     * @param int              $token_id Deleted token id.
     * @param WC_Payment_Token $token    Deleted token.
     * @return void
     */
    public function revoke_deleted_card($token_id, $token) {
        if (!is_object($token) || $token->get_gateway_id() !== $this->id) {
            return;
        }

        $result = $this->api()->revoke_token($token->get_token());

        if (empty($result['ok'])) {
            $this->log(sprintf('GetPayIn did not revoke saved card %d: %s', (int) $token_id, isset($result['error']) ? (string) $result['error'] : 'no answer'), 'warning');
        }
    }
}
