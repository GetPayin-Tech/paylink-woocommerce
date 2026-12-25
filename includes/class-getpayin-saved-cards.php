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
     * before the request is sent. The signed request, with its key, is kept on the order too.
     * The attempt number goes up only after a definite decline, so a declined card can be tried
     * again under a new key.
     *
     * An attempt that has no answer yet (no answer, a server error, a charge waiting for the
     * bank, a repeat of a request under another body) leaves the order as it is and stays open.
     * While it is open, paying again sends the kept request again, byte for byte, under the same
     * key and with no new 3-D Secure setup: GetPayIn never charges a key twice, so it answers
     * with the result of the first charge or, when the first request never arrived, charges for
     * the first time. A paid or paused answer is handled as usual; a decline closes the attempt;
     * a charge GetPayIn names but has not paid is asked about with a status check; any other
     * lost answer keeps the attempt open and the order Pending, the shopper is told the payment is
     * being confirmed and may try again with the same card, and a background resend (WP-Cron)
     * asks again a few minutes later. A retry at checkout reuses the same order and the same key.
     * It is closed by a decline, or by GetPayIn reporting the order failed.
     *
     * @param WC_Order         $order Order instance.
     * @param WC_Payment_Token $token The saved card.
     * @return array process_payment result.
     */
    private function process_saved_card_payment($order, $token) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) === '1') {
            return $this->resend_open_card_charge($order, $token);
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

        $request = $this->api()->prepare_token_charge($signed, $this->build_charge_idempotency_key($order, $token, $signed, $attempt));

        $order->update_meta_data(self::META_CARD_REQUEST, (string) wp_json_encode($request));
        $order->save();

        return $this->answer_card_charge($order, $token, $this->api()->send_token_charge($request), false);
    }

    /**
     * Send the kept request of an open attempt again, unchanged. When nothing usable is kept,
     * or the shopper now picked another card or the amount changed, nothing is sent and the
     * shopper is told the payment is being confirmed.
     *
     * @param WC_Order         $order Order instance.
     * @param WC_Payment_Token $token The saved card.
     * @return array process_payment result.
     */
    private function resend_open_card_charge($order, $token) {
        $request = $this->kept_card_request($order, $token);

        if ($request === null) {
            $this->log(sprintf('Saved card charge for order #%d refused: an earlier attempt has no answer yet.', $order->get_id()), 'warning');

            return $this->payment_failure(__('An earlier payment for this order is still being confirmed with the bank. Please wait: your order will update as soon as GetPayIn confirms the result.', 'paylink-woocommerce'));
        }

        $this->log(sprintf('Saved card charge for order #%d is sent again with the same request and key: the earlier attempt has no answer yet.', $order->get_id()), 'warning');

        return $this->answer_card_charge($order, $token, $this->api()->send_token_charge($request), true);
    }

    /**
     * The request kept on the order for the open attempt, or null when none is kept, it is not
     * for the card the shopper chose (checked only when a card is given), or it is not for the
     * order's amount and currency.
     *
     * @param WC_Order              $order Order instance.
     * @param WC_Payment_Token|null $token The saved card, or null when no shopper is present.
     * @return array|null { @type string $body, @type array $headers }
     */
    private function kept_card_request($order, $token = null) {
        $kept = json_decode((string) $order->get_meta(self::META_CARD_REQUEST), true);

        if (!is_array($kept) || !isset($kept['body'], $kept['headers']) || !is_string($kept['body']) || !is_array($kept['headers'])) {
            return null;
        }

        $body = json_decode($kept['body'], true);

        if (!is_array($body)
            || !isset($body['card_token'], $body['price'], $body['currency'])
            || ($token !== null && (string) $body['card_token'] !== (string) $token->get_token())
            || (string) $body['price'] !== $this->normalize_amount($order->get_total(), $order->get_currency())
            || (string) $body['currency'] !== $this->normalize_field($order->get_currency())) {
            return null;
        }

        return array('body' => $kept['body'], 'headers' => $kept['headers']);
    }

    /**
     * What the shopper reads while an attempt has no answer yet.
     *
     * @return string
     */
    private function card_confirming_message() {
        return __('Your payment is being confirmed with the bank. You may try again with the same card: you will not be charged twice. Your order will update as soon as GetPayIn confirms the result.', 'paylink-woocommerce');
    }

    /**
     * Act on GetPayIn's answer to a saved-card charge, first sent or sent again.
     *
     * @param WC_Order         $order  Order instance.
     * @param WC_Payment_Token $token  The saved card.
     * @param array            $result Result of Paylink_Api::send_token_charge().
     * @param bool             $resent Whether the request is a repeat of an open attempt.
     * @return array process_payment result.
     */
    private function answer_card_charge($order, $token, array $result, $resent) {
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['ok']) && $status === 202) {
            return $this->start_card_authentication($order, $token, $result['data']);
        }

        if (!empty($result['ok']) && $status === 201 && isset($result['data']['invoice_id'])) {
            return $this->finish_card_charge($order, $result['data']);
        }

        return $this->card_charge_failure($order, $result, $resent);
    }

    /**
     * The Idempotency-Key of a saved-card charge: the order key and a short hash of the order
     * key, the card's id, the amount, the currency and the attempt number. What changes on every
     * request, such as the 3-D Secure setup reference or the card's token string, is left out, so
     * an attempt keeps its key whatever the setup answered. At most 64 characters.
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
     * Remember that the shopper chose another way to pay while a saved-card attempt is open
     * (a hosted checkout was opened, reused or issued after the attempt started), so the
     * background resend does not charge the card on top of it.
     *
     * @param WC_Order $order Order instance.
     * @return void
     */
    private function mark_card_attempt_superseded($order) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) !== '1') {
            return;
        }

        $order->update_meta_data(self::META_CARD_SUPERSEDED, '1');
        $order->save();
    }

    /**
     * Stop the background resend of the same customer's other orders once a payment starts on
     * this one.
     *
     * WooCommerce reuses the order awaiting payment only when the cart is unchanged, so a
     * shopper who changes the cart after a lost saved-card answer gets a new order while the
     * earlier order stays Pending with its open attempt and its background resend. Whatever way
     * the new order is paid, the resend on the earlier one could still charge the saved card, so
     * each such order is marked superseded (the resend then skips it) and gets a note asking the
     * merchant to check GetPayIn before taking another payment. The lookup is limited to this
     * customer's pending or failed orders of this gateway that have an open attempt, and is not
     * run for a guest, because saved cards need a login.
     *
     * @param WC_Order $order Order a payment is starting on.
     * @return void
     */
    private function supersede_other_open_card_attempts($order) {
        $customer_id = (int) $order->get_customer_id();
        if ($customer_id <= 0) {
            return;
        }

        $others = wc_get_orders(array(
            'limit'          => self::CARD_SUPERSEDE_LIMIT,
            'customer_id'    => $customer_id,
            'payment_method' => $this->id,
            'status'         => array('pending', 'failed'),
            'exclude'        => array($order->get_id()),
            'meta_key'       => self::META_CARD_OPEN,
            'meta_value'     => '1',
        ));

        foreach ((array) $others as $other) {
            if ((string) $other->get_meta(self::META_CARD_SUPERSEDED) === '1') {
                continue;
            }

            $other->update_meta_data(self::META_CARD_SUPERSEDED, '1');
            $other->add_order_note(sprintf(
                /* translators: %d: order number the shopper is paying now */
                __('The shopper started paying order #%d, so the saved card charge on this order will not be sent again in the background. Look at this order in GetPayIn before taking another payment.', 'paylink-woocommerce'),
                $order->get_id()
            ));
            $other->save();
        }
    }

    /**
     * Close the open saved-card attempt of an order and move to the next attempt number, so the
     * next charge goes out under a new Idempotency-Key, and forget the request kept for it.
     * Called only when GetPayIn definitely refused the charge or reported the order failed.
     *
     * @param WC_Order $order Order instance.
     * @return void
     */
    private function close_card_attempt($order) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) !== '1') {
            return;
        }

        $order->delete_meta_data(self::META_CARD_OPEN);
        $order->delete_meta_data(self::META_CARD_REQUEST);
        $order->delete_meta_data(self::META_CARD_RESENDS);
        $order->delete_meta_data(self::META_CARD_SUPERSEDED);
        $order->update_meta_data(self::META_CARD_ATTEMPT, (string) (max(1, (int) $order->get_meta(self::META_CARD_ATTEMPT)) + 1));
    }

    /**
     * What is wrong with the amount or currency a paid saved card answer reports, or an empty
     * string when it matches the order or the answer carries none.
     *
     * The charge answer and the answer that finishes 3-D Secure name `amount` (the invoice total
     * in hundredths of the currency) and `currency`. The status check, the browser return and the
     * webhooks name neither, so for them there is nothing to compare. An answer that omits the
     * fields is not refused; one that sends a value
     * that is not the order's is.
     *
     * @param WC_Order $order Order instance.
     * @param array    $data  Data of the answer.
     * @return string Reason for the merchant note, or an empty string.
     */
    private function card_answer_mismatch($order, array $data) {
        $currency = strtoupper((string) $order->get_currency());

        if (isset($data['currency']) && (!is_string($data['currency']) || strtoupper($data['currency']) !== $currency)) {
            return sprintf(
                /* translators: 1: currency GetPayIn charged, 2: currency of the order */
                __('GetPayIn charged in %1$s, but the order is in %2$s.', 'paylink-woocommerce'),
                is_scalar($data['currency']) ? (string) $data['currency'] : '?',
                $currency
            );
        }

        if (!isset($data['amount'])) {
            return '';
        }

        $expected = Paylink_Money::to_minor($order->get_total(), $currency);

        if ($expected === null) {
            return '';
        }

        $paid = is_int($data['amount']) || (is_string($data['amount']) && ctype_digit($data['amount'])) ? (int) $data['amount'] : null;

        if ($paid === $expected) {
            return '';
        }

        return sprintf(
            /* translators: 1: amount GetPayIn charged in hundredths, 2: order total in hundredths, 3: currency */
            __('GetPayIn charged %1$s, but the order total is %2$s (amounts in hundredths of %3$s).', 'paylink-woocommerce'),
            is_scalar($data['amount']) ? (string) $data['amount'] : '?',
            (string) $expected,
            $currency
        );
    }

    /**
     * Put an order whose paid amount does not match its total on hold, with a note for the
     * merchant, and leave it unpaid. The invoice is kept so the merchant can find the charge.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id Invoice of the charge.
     * @param string   $mismatch   What differs.
     * @return void
     */
    private function hold_for_amount_mismatch($order, $invoice_id, $mismatch) {
        $this->log(sprintf('Saved card charge for order #%d was paid with a different amount: %s', $order->get_id(), $mismatch), 'error');
        $order->update_status('on-hold', sprintf(
            /* translators: 1: what differs, 2: invoice id */
            __('The order was not completed. %1$s Check invoice %2$s in GetPayIn before shipping.', 'paylink-woocommerce'),
            $mismatch,
            $invoice_id
        ));
    }

    /**
     * Record a charge that GetPayIn answered 201 and say how it ended. A paid charge for an
     * amount or currency other than the order's puts the order on hold instead of completing it.
     *
     * @param WC_Order $order Order instance.
     * @param array    $data  Data of the answer: invoice_id, paid_status, and amount and currency.
     * @return array process_payment result.
     */
    private function finish_card_charge($order, array $data) {
        $invoice_id = (string) $data['invoice_id'];
        $paid       = isset($data['paid_status']) && is_scalar($data['paid_status']) ? strtoupper((string) $data['paid_status']) : '';

        $this->remember_invoice($order, $invoice_id);
        $order->update_meta_data(self::META_INVOICE_ID, $invoice_id);
        $order->delete_meta_data(self::META_CARD_REQUEST);
        $order->save();

        $mismatch = $paid === 'PAID' && !$order->is_paid() ? $this->card_answer_mismatch($order, $data) : '';

        if ($mismatch !== '') {
            $this->hold_for_amount_mismatch($order, $invoice_id, $mismatch);
            $order->save();

            return array('result' => 'success', 'redirect' => $order->get_checkout_order_received_url());
        }

        $this->update_order_status_from_gateway($order, $paid === 'PAID' ? 'PAID' : 'pending', 'saved card', $invoice_id);

        return array('result' => 'success', 'redirect' => $order->get_checkout_order_received_url());
    }

    /**
     * Keep what finishing the challenge needs and send the shopper to the step-up page.
     *
     * The attempt is closed once the challenge is stored: the invoice can only be finished
     * through the stored challenge, and GetPayIn sends no event when a shopper walks away from
     * the bank's page, so an attempt left open would block the saved card on this order for good.
     * The next try replaces the stored challenge and goes out under a new key.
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
        $this->close_card_attempt($order);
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
     * Whether a failed charge answer leaves it unknown if the card was charged: no answer, a
     * server error, a timeout (408), a conflict (409), a rate limit (429), a 422 under
     * `idempotency_key`, or the 422 that says the charge was already submitted under the same
     * key. Only a refusal outside this list is a decline, or a request GetPayIn rejected before
     * it charged anything.
     *
     * An answer to a repeat of an open attempt is judged more strictly: a repeat refused with a
     * 422 that lists `errors`, or with a 401, 403 or 404, says nothing about the first charge. Only a 422 without `errors` (a bank decline, with a
     * `reason_code`) is a decline.
     *
     * @param array $result Result of Paylink_Api::send_token_charge().
     * @param bool  $resent Whether the request is a repeat of an open attempt.
     * @return bool
     */
    private function card_charge_outcome_is_unknown(array $result, $resent = false) {
        $status  = isset($result['status']) ? (int) $result['status'] : 0;
        $errors  = isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : array();
        $message = isset($result['error']) && is_string($result['error']) ? $result['error'] : '';

        return $status === 0
            || $status >= 500
            || in_array($status, array(408, 409, 429), true)
            || isset($errors['idempotency_key'])
            || stripos($message, 'idempotency') !== false
            || stripos($message, 'already submitted') !== false
            || ($resent && (in_array($status, array(401, 403, 404), true) || ($status === 422 && !empty($errors))));
    }

    /**
     * Ask, in the background, how an open attempt ended. A few minutes after an answer was lost
     * a WP-Cron event sends the kept request again under the same key, so the order resolves
     * even when the shopper never comes back. GetPayIn's `card_token.charge_*` notification
     * cannot do it: it names only the invoice, which this site does not know yet, and carries no
     * reference of the order. One event per order is waiting at a time.
     *
     * @param WC_Order $order Order instance.
     * @return void
     */
    private function schedule_card_resend($order) {
        if ((string) $order->get_meta(self::META_CARD_OPEN) !== '1' || $this->kept_card_request($order) === null) {
            return;
        }

        $args = array((int) $order->get_id());

        if (wp_next_scheduled(self::CARD_RESEND_HOOK, $args)) {
            return;
        }

        $resends = (int) $order->get_meta(self::META_CARD_RESENDS);

        wp_schedule_single_event(time() + self::CARD_RESEND_DELAY * (2 ** $resends), self::CARD_RESEND_HOOK, $args);
    }

    /**
     * Send the kept request of an order again from WP-Cron, under the same key (GetPayIn answers
     * with the first charge's result, or charges for the first time when the first request never
     * arrived). An order that is no longer waiting for payment (cancelled, refunded), or whose
     * shopper opened another way to pay after the attempt started, is not sent, and a note asks
     * the merchant to check GetPayIn: the saved card could be charged on top of that payment.
     * This resend can be the first charge, up to about two and a half hours after checkout
     * while WP-Cron runs on time (later on a quiet store, where it runs only when a page is
     * visited) and with no shopper present. A paid answer completes the order; a decline closes the attempt;
     * an answer that says nothing schedules another try later, up to CARD_RESEND_MAX tries, and
     * then leaves a note for the merchant. A charge that needs the shopper's bank cannot be
     * finished without the shopper: the attempt is closed and a note says the shopper must pay
     * again, which starts a new charge under a new key.
     *
     * @param int $order_id Order id.
     * @return void
     */
    public function run_card_resend($order_id) {
        $order   = wc_get_order((int) $order_id);
        $request = $order ? $this->kept_card_request($order) : null;

        if (!$order || $request === null || (string) $order->get_meta(self::META_CARD_OPEN) !== '1' || $order->is_paid()) {
            return;
        }

        if ((string) $order->get_meta(self::META_CARD_SUPERSEDED) === '1') {
            $order->add_order_note(__('The saved card charge was not sent again in the background because the shopper opened another way to pay after it. Look at the order in GetPayIn before taking another payment.', 'paylink-woocommerce'));
            $order->save();

            return;
        }

        if (!$order->needs_payment()) {
            $order->add_order_note(__('The saved card charge was not sent again in the background because the order is no longer waiting for payment. Look at the order in GetPayIn before taking another payment.', 'paylink-woocommerce'));
            $order->save();

            return;
        }

        $tries = (int) $order->get_meta(self::META_CARD_RESENDS) + 1;
        $order->update_meta_data(self::META_CARD_RESENDS, (string) $tries);

        $result = $this->api()->send_token_charge($request);
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['ok']) && $status === 201 && isset($result['data']['invoice_id'])) {
            $this->finish_card_charge($order, $result['data']);
            $order->add_order_note(__('GetPayIn confirmed the saved card charge in the background.', 'paylink-woocommerce'));

            return;
        }

        if (!empty($result['ok']) && $status === 202) {
            $this->log(sprintf('Saved card charge for order #%d needs the bank\'s confirmation in the background, so the attempt is closed.', $order->get_id()), 'warning');
            $this->close_card_attempt($order);
            $order->add_order_note(__('The bank asked for a security check on the saved card charge, which cannot be done without the shopper. The shopper must pay again.', 'paylink-woocommerce'));
            $order->save();

            return;
        }

        if (!$this->card_charge_outcome_is_unknown($result, true)) {
            $this->log(sprintf('Saved card charge for order #%d was refused in the background (HTTP %d).', $order->get_id(), $status), 'warning');
            $this->close_card_attempt($order);
            $order->add_order_note(__('GetPayIn declined the saved card charge. The shopper may try again.', 'paylink-woocommerce'));
            $order->save();

            return;
        }

        if ($tries >= self::CARD_RESEND_MAX) {
            $order->add_order_note(__('GetPayIn still has not confirmed the saved card charge after several checks. Look at the order in GetPayIn before taking another payment.', 'paylink-woocommerce'));
            $order->save();

            return;
        }

        $order->save();
        $this->schedule_card_resend($order);
    }

    /**
     * Answer a charge that was neither paid nor paused for the shopper.
     *
     * A 422 under `idempotency_key`, or one that says the charge was already submitted under the
     * same key, means GetPayIn already has a charge under this key (possibly paid), and a
     * missing answer, a server error, a timeout (408), a conflict (409) or a rate limit (429)
     * leaves it unknown whether the card was charged. None of them is a decline: the order is
     * left as it is and the attempt stays open. So is a repeat refused with a 422 that lists
     * `errors`, or with a 401, 403 or 404: GetPayIn turned it away before it looked at the key. When the answer
     * names the invoice, it is kept and asked about with a status check: PAID completes the
     * order, a voided or reversed invoice closes the attempt, anything else keeps waiting. (The
     * "already submitted" answer of GetPayIn carries no invoice today, so it usually keeps
     * waiting until GetPayIn reports the order.) A 422 under `idempotency_key` means the kept
     * request no longer matches the key and is logged as such. When a repeat gets the "already
     * submitted" answer, the shopper is told the earlier payment is still being confirmed; the
     * attempt is not closed, as the first charge may still turn out paid. Any other refusal is
     * a decline or a rejected request: the attempt is closed and the shopper sees GetPayIn's reason.
     *
     * @param WC_Order $order  Order instance.
     * @param array    $result Result of Paylink_Api::send_token_charge().
     * @param bool     $resent Whether the request is a repeat of an open attempt.
     * @return array process_payment result.
     */
    private function card_charge_failure($order, array $result, $resent = false) {
        $status  = isset($result['status']) ? (int) $result['status'] : 0;
        $errors  = isset($result['errors']) && is_array($result['errors']) ? $result['errors'] : array();
        $message = isset($result['error']) && is_string($result['error']) ? $result['error'] : '';

        if ($this->card_charge_outcome_is_unknown($result, $resent)) {
            $this->log(sprintf('Saved card charge for order #%d has an unknown outcome (HTTP %d): %s', $order->get_id(), $status, $message), 'warning');

            if (isset($errors['idempotency_key'])) {
                $this->log(sprintf('Saved card charge for order #%d was refused under its Idempotency-Key: the kept request no longer matches the one GetPayIn holds.', $order->get_id()), 'error');
            }

            $invoice_id = isset($result['data']['invoice_id']) && is_scalar($result['data']['invoice_id']) ? (string) $result['data']['invoice_id'] : '';

            if ($invoice_id !== '') {
                $this->remember_invoice($order, $invoice_id);
                $order->update_meta_data(self::META_INVOICE_ID, $invoice_id);
                $order->save();

                $answer = $this->resolve_open_card_invoice($order, $invoice_id);

                if ($answer !== null) {
                    return $answer;
                }
            }

            $this->schedule_card_resend($order);
            $order->save();
            $order->add_order_note(__('GetPayIn did not confirm the saved card charge. Do not take another payment for this order until it reports a result.', 'paylink-woocommerce'));

            if ($resent && stripos($message, 'already submitted') !== false) {
                return $this->payment_failure(__('Your earlier payment with this card has not been confirmed yet. Please wait: your order will update as soon as GetPayIn confirms the result.', 'paylink-woocommerce'));
            }

            return $this->payment_failure($this->card_confirming_message());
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
     * Ask GetPayIn how an invoice of an open attempt ended. PAID completes the order; a voided
     * or reversed invoice closes the attempt so the next try gets a new key;
     * any other answer, an answer for another order or no answer is null, and the attempt stays
     * open.
     *
     * @param WC_Order $order      Order instance.
     * @param string   $invoice_id Invoice the charge answer named.
     * @return array|null process_payment result, or null to keep waiting.
     */
    private function resolve_open_card_invoice($order, $invoice_id) {
        $check = $this->api()->check_status($invoice_id);

        if (empty($check['ok']) || !isset($check['data']) || !is_array($check['data'])) {
            return null;
        }

        $reference = isset($check['data']['external_reference']) && is_scalar($check['data']['external_reference']) ? (string) $check['data']['external_reference'] : '';

        if (!$this->reference_matches($order, $reference)) {
            $this->log(sprintf('Status check of invoice %s names another order, so order #%d is left unchanged.', $invoice_id, $order->get_id()), 'error');

            return null;
        }

        $paid = isset($check['data']['paid_status']) && is_scalar($check['data']['paid_status']) ? strtoupper((string) $check['data']['paid_status']) : '';

        if ($paid === 'PAID') {
            $order->delete_meta_data(self::META_CARD_REQUEST);
            $this->update_order_status_from_gateway($order, 'PAID', 'saved card', $invoice_id);
            $order->save();

            return array('result' => 'success', 'redirect' => $order->get_checkout_order_received_url());
        }

        if (in_array($paid, array('VOIDED', 'REVERSED'), true)) {
            $this->close_card_attempt($order);
            $order->save();

            return $this->payment_failure(__('Your card was declined. Please try again or choose another payment method.', 'paylink-woocommerce'));
        }

        return null;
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
     * bank decline (a 422 without `errors`, or another 4xx that does not say the outcome is
     * unknown) ends the attempt; a conflict, timeout, rate limit, server error, a 422 that
     * lists `errors` or no answer does not say, and leaves the charge open, so the return link
     * can be used again. Two returns at once cannot both finish the charge: the
     * return holds the same short lock on the order that a checkout does, and a second return
     * that finds it held is sent on with a notice. The order and the state are checked first, for a paid order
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

        $lock_key   = 'paylink_lock_' . (int) $order->get_id();
        $lock_token = Paylink_Lock::acquire($lock_key, self::PROCESS_LOCK_TTL);

        if ($lock_token === '') {
            $this->log(sprintf('Concurrent saved card return for order #%d ignored (lock held).', $order->get_id()), 'warning');
            wc_add_notice(__('We are confirming your payment with the bank. Please do not pay again: your order will update as soon as it is confirmed.', 'paylink-woocommerce'), 'notice');
            $this->redirect_after_return($order, true);
            return;
        }

        try {
            $outcome = $this->complete_card_return($order, $auth);
        } finally {
            Paylink_Lock::release($lock_key, $lock_token);
        }

        $this->redirect_after_return($order, $outcome['thank_you'], $outcome['payment_page']);
    }

    /**
     * Finish the charge of a verified card return, while the order's lock is held. The order is
     * read again first: a return that was waiting on the lock must not finish a charge the
     * other return has already finished.
     *
     * @param WC_Order $order Order instance.
     * @param array    $auth  The charge the order was waiting to finish.
     * @return array { @type bool $thank_you, @type bool $payment_page } Where to send the shopper.
     */
    private function complete_card_return($order, array $auth) {
        $fresh = wc_get_order($order->get_id());
        $order = $fresh ? $fresh : $order;

        if ($order->is_paid() || $this->pending_card_authentication($order) === null) {
            return array('thank_you' => true, 'payment_page' => false);
        }

        $result = $this->api()->token_authentication_complete($auth['card_token'], $auth['invoice_id'], $auth['authentication_transaction_id']);
        $status = isset($result['status']) ? (int) $result['status'] : 0;

        if (!empty($result['ok'])) {
            $order->delete_meta_data(self::META_CARD_AUTH);
            $paid = isset($result['data']['paid_status']) && is_scalar($result['data']['paid_status']) ? strtoupper((string) $result['data']['paid_status']) : '';

            $mismatch = $paid === 'PAID' && isset($result['data']) && is_array($result['data']) ? $this->card_answer_mismatch($order, $result['data']) : '';

            if ($mismatch !== '') {
                $this->hold_for_amount_mismatch($order, (string) $auth['invoice_id'], $mismatch);
                $order->save();
                wc_add_notice(__('Your payment was received. We are checking it and will update your order.', 'paylink-woocommerce'), 'notice');

                return array('thank_you' => true, 'payment_page' => false);
            }

            $this->update_order_status_from_gateway($order, $paid === 'PAID' ? 'PAID' : 'pending', 'saved card', $auth['invoice_id']);
            $order->save();
            wc_add_notice($paid === 'PAID' ? __('Payment confirmed successfully.', 'paylink-woocommerce') : __('Payment is still pending. We will update your order once GetPayIn confirms the result.', 'paylink-woocommerce'), $paid === 'PAID' ? 'success' : 'notice');

            return array('thank_you' => true, 'payment_page' => false);
        }

        if ($status >= 400 && $status < 500 && !$this->card_charge_outcome_is_unknown($result, true)) {
            $order->delete_meta_data(self::META_CARD_AUTH);
            $this->update_order_status_from_gateway($order, 'failed', 'saved card', $auth['invoice_id']);
            $order->save();
            wc_add_notice(__('Payment failed. Please try again or choose another payment method.', 'paylink-woocommerce'), 'error');

            return array('thank_you' => false, 'payment_page' => true);
        }

        $order->add_order_note(__('GetPayIn did not confirm the saved card charge after the bank confirmation. Do not take another payment for this order until it reports a result.', 'paylink-woocommerce'));
        wc_add_notice(__('We are confirming your payment with the bank. Please do not pay again: your order will update as soon as it is confirmed.', 'paylink-woocommerce'), 'notice');

        return array('thank_you' => true, 'payment_page' => false);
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
