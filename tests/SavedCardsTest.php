<?php
/**
 * Saved cards: saving a card from a verified notification, paying with it, the bank's
 * confirmation, and revoking it.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The saved card flow of the gateway.
 */
class SavedCardsTest extends GatewayTestCase {

    /**
     * The gateway with Let shoppers save a card on.
     *
     * @param bool $enabled Whether the setting is on.
     * @return WC_Gateway_Paylink
     */
    private function card_gateway($enabled = true) {
        $gateway               = $this->gateway();
        $gateway->saved_cards  = $enabled;
        $gateway->send_own_urls = false;

        return $gateway;
    }

    /**
     * An order of user 42, registered so the gateway can find it.
     *
     * @param int $id Order id.
     * @return WC_Order
     */
    private function order_of_user($id = 7) {
        $order              = new WC_Order($id);
        $order->customer_id = 42;
        $GLOBALS['paylink_test']['orders'][] = $order;

        return $order;
    }

    /**
     * A saved card of a user.
     *
     * @param int    $id      Token id.
     * @param int    $user_id User id.
     * @param string $gateway Gateway id.
     * @return WC_Payment_Token_CC
     */
    private function saved_token($id = 3, $user_id = 42, $gateway = 'paylink') {
        $token = new WC_Payment_Token_CC();
        $token->set_id($id);
        $token->set_token('tok_abc');
        $token->set_gateway_id($gateway);
        $token->set_user_id($user_id);
        $token->save();

        return $token;
    }

    /**
     * A queued API answer.
     *
     * @param int   $code HTTP status.
     * @param array $body Decoded JSON body.
     * @return void
     */
    private function queue($code, array $body) {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => $code, 'body' => json_encode($body));
    }

    /**
     * The decoded JSON body of a recorded request.
     *
     * @param int $index Position among the recorded requests.
     * @return array
     */
    private function body($index) {
        return json_decode($GLOBALS['paylink_test']['http'][$index]['args']['body'], true);
    }

    /**
     * Paths of the recorded requests.
     *
     * @return string[]
     */
    private function paths() {
        return array_map(static function ($call) {
            return parse_url($call['url'], PHP_URL_PATH);
        }, $GLOBALS['paylink_test']['http']);
    }

    /**
     * The fields of a verified card_token.created webhook for invoice 501.
     *
     * @param array $override Fields that differ.
     * @return array
     */
    private function created_webhook(array $override = array()) {
        $signed = array_merge(array(
            'success'            => '1',
            'invoice_id'         => '501',
            'invoice_status'     => 'UNPAID',
            'message'            => 'Card saved.',
            'external_reference' => '7',
            'tokenization_id'    => 'tkz_1',
            'card_token'         => 'tok_new',
            'card_brand'         => 'VISA',
            'card_last4'         => '4242',
            'card_exp_month'     => '9',
            'card_exp_year'      => '2031',
        ), $override);

        return $signed + array(
            'event'        => 'card_token.created',
            'signature_v2' => Paylink_Signature::v2('webhook', $signed + array('event' => 'card_token.created'), self::HASH_TOKEN),
        );
    }

    /**
     * Run a webhook payload through verification and the order update, as the handler does.
     *
     * @param WC_Gateway_Paylink $gateway Gateway.
     * @param array              $payload Webhook fields.
     * @return bool Whether the payload verified.
     */
    private function deliver($gateway, array $payload) {
        $normalized = $this->call($gateway, 'verified_callback', array($payload, 'webhook'));

        if ($normalized === null) {
            return false;
        }

        $this->call($gateway, 'process_webhook_payment', array($normalized));

        return true;
    }

    /**
     * An order whose checkout asked for the card to be kept.
     *
     * @return WC_Order
     */
    private function tokenizing_order() {
        $order = $this->order_with_invoice(7, '501');
        $order->customer_id = 42;
        $order->update_meta_data(WC_Gateway_Paylink::META_TOKENIZE, '1');

        return $order;
    }

    /**
     * With the setting off the gateway does not declare tokenization and sends no tokenize.
     */
    public function test_the_setting_is_off_by_default() {
        $_POST['wc-paylink-new-payment-method'] = '1';
        $order                                   = new WC_Order(7);
        $order->customer_id                      = 42;

        $fields = $this->call($this->card_gateway(false), 'build_checkout_fields', array($order));

        $this->assertArrayNotHasKey('tokenize', $fields['unsigned']);
        $this->assertFalse($this->card_gateway(false)->saved_cards_enabled());
    }

    /**
     * Ticking Save card sends tokenize and the wording the shopper agreed to, outside the
     * signature.
     */
    public function test_save_card_sends_tokenize_with_the_consent_text() {
        $_POST['wc-paylink-new-payment-method'] = '1';
        $order                                   = new WC_Order(7);
        $order->customer_id                      = 42;

        $fields = $this->call($this->card_gateway(), 'build_checkout_fields', array($order));

        $this->assertSame('1', $fields['unsigned']['tokenize']);
        $this->assertSame(WC_Gateway_Paylink::save_card_consent_text(), $fields['unsigned']['tokenization_consent_text']);
        $this->assertArrayNotHasKey('tokenize', $fields['signed']);
    }

    /**
     * No tokenize without the box, for a guest, or in authorize mode.
     */
    public function test_tokenize_is_not_sent_without_the_box_for_a_guest_or_in_authorize_mode() {
        $order              = new WC_Order(7);
        $order->customer_id = 42;

        $this->assertArrayNotHasKey('tokenize', $this->call($this->card_gateway(), 'build_checkout_fields', array($order))['unsigned']);

        $_POST['wc-paylink-new-payment-method'] = '1';
        $guest                                   = new WC_Order(8);

        $this->assertArrayNotHasKey('tokenize', $this->call($this->card_gateway(), 'build_checkout_fields', array($guest))['unsigned']);

        $authorize               = $this->card_gateway();
        $authorize->payment_mode = 'authorize';

        $this->assertArrayNotHasKey('tokenize', $this->call($authorize, 'build_checkout_fields', array($order))['unsigned']);
    }

    /**
     * A verified card_token.created notification becomes a saved card of the shopper, with the
     * brand, last four digits and expiry, and leaves the order status alone.
     */
    public function test_a_verified_notification_saves_the_card() {
        $order = $this->tokenizing_order();

        $this->assertTrue($this->deliver($this->card_gateway(), $this->created_webhook()));

        $saved = $GLOBALS['paylink_test']['tokens'][0];

        $this->assertSame('tok_new', $saved->get_token());
        $this->assertSame('paylink', $saved->get_gateway_id());
        $this->assertSame(42, $saved->get_user_id());
        $this->assertSame('visa', $saved->get_card_type());
        $this->assertSame('4242', $saved->get_last4());
        $this->assertSame('09', $saved->get_expiry_month());
        $this->assertSame('2031', $saved->get_expiry_year());
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A two-digit year is read as 20YY.
     */
    public function test_a_two_digit_year_is_read_as_20yy() {
        $this->tokenizing_order();

        $this->deliver($this->card_gateway(), $this->created_webhook(array('card_exp_year' => '31')));

        $this->assertSame('2031', $GLOBALS['paylink_test']['tokens'][0]->get_expiry_year());
    }

    /**
     * A notification repeated does not save the card twice.
     */
    public function test_the_same_token_is_saved_once() {
        $this->tokenizing_order();
        $gateway = $this->card_gateway();

        $this->deliver($gateway, $this->created_webhook());
        $this->deliver($gateway, $this->created_webhook());

        $this->assertCount(1, $GLOBALS['paylink_test']['tokens']);
    }

    /**
     * A notification with a wrong signature is refused before anything is read from it.
     */
    public function test_an_unverified_notification_saves_nothing() {
        $this->tokenizing_order();
        $payload               = $this->created_webhook();
        $payload['card_token'] = 'tok_other';

        $this->assertFalse($this->deliver($this->card_gateway(), $payload));
        $this->assertSame(array(), $GLOBALS['paylink_test']['tokens']);
    }

    /**
     * A card is kept only when the order's checkout asked for it.
     */
    public function test_a_card_nobody_asked_to_keep_is_not_saved() {
        $order              = $this->order_with_invoice(7, '501');
        $order->customer_id = 42;

        $this->deliver($this->card_gateway(), $this->created_webhook());

        $this->assertSame(array(), $GLOBALS['paylink_test']['tokens']);
    }

    /**
     * A guest's order saves nothing, and neither does a notification that does not describe
     * the card, or a store with the setting off.
     */
    public function test_no_card_is_saved_for_a_guest_an_unknown_card_or_with_the_setting_off() {
        $order = $this->tokenizing_order();

        $order->customer_id = 0;
        $this->deliver($this->card_gateway(), $this->created_webhook());

        $order->customer_id = 42;
        $this->deliver($this->card_gateway(), $this->created_webhook(array('card_last4' => '')));
        $this->deliver($this->card_gateway(), $this->created_webhook(array('card_exp_month' => '13')));
        $this->deliver($this->card_gateway(false), $this->created_webhook());

        $this->assertSame(array(), $GLOBALS['paylink_test']['tokens']);
    }

    /**
     * The card_token on the browser return link is not signed, so it is never kept.
     */
    public function test_the_token_on_the_return_link_is_ignored() {
        $this->tokenizing_order();
        $fields = array('success' => '1', 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm');

        $this->run_return($this->card_gateway(), $fields + array('signature_v2' => Paylink_Signature::v2('redirect', $fields, self::HASH_TOKEN), 'card_token' => 'tok_on_the_link'));

        $this->assertSame(array(), $GLOBALS['paylink_test']['tokens']);
    }

    /**
     * Paying with a saved card prepares 3-D Secure, then charges with the reference, the return
     * URL and an Idempotency-Key of at most 64 characters, and marks the paid order paid.
     */
    public function test_paying_with_a_saved_card() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';

        $this->queue(200, array('success' => true, 'data' => array('card_token' => 'tok_abc', 'reference_id' => 'ref-99', 'access_token' => 'x', 'device_data_collection_url' => 'https://bank.example.test/ddc')));
        $this->queue(201, array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID', 'card_token' => 'tok_abc')));

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame(array('/api/v2/integration/tokens/authentication/setup', '/api/v2/integration/tokens/charge'), $this->paths());
        $this->assertSame('success', $result['result']);
        $this->assertSame($order->get_checkout_order_received_url(), $result['redirect']);
        $this->assertSame('processing', $order->get_status());

        $charge = $this->body(1);
        $key    = $GLOBALS['paylink_test']['http'][1]['args']['headers']['Idempotency-Key'];

        $this->assertSame('customer', $charge['initiator']);
        $this->assertSame('tok_abc', $charge['card_token']);
        $this->assertSame('100.00', $charge['price']);
        $this->assertSame('EGP', $charge['currency']);
        $this->assertSame('Order #7', $charge['product']);
        $this->assertSame('7', $charge['reference_number']);
        $this->assertSame('ref-99', $charge['authentication_reference_id']);
        $this->assertStringStartsWith('https://shop.test/?wc-api=paylink_card_return&order=7&state=', $charge['authentication_return_url']);
        $this->assertArrayNotHasKey('items', $charge);
        $this->assertLessThanOrEqual(64, strlen($key));
        $this->assertStringStartsWith('wc_charge_', $key);
        $this->assertSame('321', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
    }

    /**
     * The key follows the order, the card, the amount, the currency and the attempt, and nothing
     * that changes on every request.
     */
    public function test_the_idempotency_key_follows_the_request() {
        $this->order_of_user();
        $token   = $this->saved_token();
        $other   = $this->saved_token(4);
        $gateway = $this->card_gateway();
        $order   = new WC_Order(7);
        $signed  = array('card_token' => 'tok_abc', 'price' => '100.00', 'currency' => 'EGP', 'authentication_reference_id' => 'ref-1');
        $key     = function ($t, array $fields, $attempt) use ($gateway, $order) {
            return $this->call($gateway, 'build_charge_idempotency_key', array($order, $t, $fields, $attempt));
        };

        $this->assertSame($key($token, $signed, 1), $key($token, array_merge($signed, array('authentication_reference_id' => 'ref-2', 'card_token' => 'tok_new')), 1));
        $this->assertNotSame($key($token, $signed, 1), $key($token, array_merge($signed, array('price' => '101.00')), 1));
        $this->assertNotSame($key($token, $signed, 1), $key($token, array_merge($signed, array('currency' => 'USD')), 1));
        $this->assertNotSame($key($token, $signed, 1), $key($other, $signed, 1));
        $this->assertNotSame($key($token, $signed, 1), $key($token, $signed, 2));
        $this->assertLessThanOrEqual(64, strlen($key($token, $signed, 1)));
    }

    /**
     * Charges sent for an order, in order.
     *
     * @return array
     */
    private function charges() {
        return array_values(array_filter($GLOBALS['paylink_test']['http'], static function ($call) {
            return strpos($call['url'], 'tokens/charge') !== false;
        }));
    }

    /**
     * Lose the answer to the first charge of order 7 and return the gateway.
     *
     * @return WC_Gateway_Paylink
     */
    private function lost_first_charge() {
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $gateway = $this->card_gateway();

        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('timeout', 'cURL error 28');
        $gateway->process_payment(7);

        return $gateway;
    }

    /**
     * After a lost answer a retry sends exactly one more request: the same body and key, with no
     * new 3-D Secure setup.
     */
    public function test_a_retry_after_a_lost_answer_sends_the_same_request_again() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $calls = count($GLOBALS['paylink_test']['http']);

        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('timeout', 'cURL error 28');
        $second = $gateway->process_payment(7);
        $charges = $this->charges();

        $this->assertSame('failure', $second['result']);
        $this->assertStringContainsString('being confirmed', $second['messages']);
        $this->assertCount($calls + 1, $GLOBALS['paylink_test']['http']);
        $this->assertCount(2, $charges);
        $this->assertSame($charges[0]['args']['body'], $charges[1]['args']['body']);
        $this->assertSame($charges[0]['args']['headers'], $charges[1]['args']['headers']);
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('ref-1', json_decode($charges[1]['args']['body'], true)['authentication_reference_id']);
    }

    /**
     * A repeat answered with success completes the order.
     */
    public function test_a_replay_answered_with_success_completes_the_order() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $second = $gateway->process_payment(7);

        $this->assertSame('success', $second['result']);
        $this->assertSame('processing', $order->get_status());
        $this->assertSame('900', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_REQUEST));
    }

    /**
     * The real "already submitted" answer carries no invoice id: nothing is asked about, the
     * order is left as it is, and the attempt stays open.
     */
    public function test_already_submitted_as_the_server_sends_it_keeps_the_attempt_open() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $calls   = count($GLOBALS['paylink_test']['http']);

        $this->queue(422, array('success' => false, 'message' => 'This charge was already submitted with the same idempotency key.', 'reason_code' => null));
        $second = $gateway->process_payment(7);

        $this->assertSame('failure', $second['result']);
        $this->assertCount($calls + 1, $GLOBALS['paylink_test']['http']);
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * Forward-compatible case: should GetPayIn name the invoice in the "already submitted"
     * answer, it is resolved with a status check, and PAID completes.
     */
    public function test_forward_compatible_already_submitted_with_an_invoice_is_resolved_by_a_status_check() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(422, array('success' => false, 'message' => 'This charge was already submitted with the same idempotency key.', 'data' => array('invoice_id' => 901)));
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 901, 'paid_status' => 'PAID', 'external_reference' => '7')));
        $second = $gateway->process_payment(7);

        $this->assertSame('success', $second['result']);
        $paths = $this->paths();

        $this->assertSame('/api/integration/check-status', end($paths));
        $this->assertSame('901', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * Forward-compatible case: an invoice named in the answer that is still unpaid keeps the
     * attempt open, a status that is not a paid status of GetPayIn does too, and a voided
     * invoice closes it.
     */
    public function test_forward_compatible_a_status_check_keeps_waiting_or_declines() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(422, array('message' => 'This charge was already submitted with the same idempotency key.', 'data' => array('invoice_id' => 901)));
        $this->queue(200, array('data' => array('invoice_id' => 901, 'paid_status' => 'UNPAID')));
        $waiting = $gateway->process_payment(7);

        $this->assertSame('failure', $waiting['result']);
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));

        $this->queue(422, array('message' => 'This charge was already submitted with the same idempotency key.', 'data' => array('invoice_id' => 901)));
        $this->queue(200, array('data' => array('invoice_id' => 901, 'paid_status' => 'DECLINED')));
        $gateway->process_payment(7);

        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));

        $this->queue(422, array('message' => 'This charge was already submitted with the same idempotency key.', 'data' => array('invoice_id' => 901)));
        $this->queue(200, array('data' => array('invoice_id' => 901, 'paid_status' => 'VOIDED')));
        $gateway->process_payment(7);

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
    }

    /**
     * A repeat that GetPayIn declines closes the attempt, so the next try gets a new key.
     */
    public function test_a_declined_replay_closes_the_attempt_and_the_next_try_gets_a_new_key() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.'));
        $gateway->process_payment(7);

        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_REQUEST));

        $this->queue(200, array('data' => array('reference_id' => 'ref-2')));
        $this->queue(201, array('data' => array('invoice_id' => 902, 'paid_status' => 'PAID')));
        $third   = $gateway->process_payment(7);
        $charges = $this->charges();

        $this->assertSame('success', $third['result']);
        $this->assertCount(3, $charges);
        $this->assertNotSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[2]['args']['headers']['Idempotency-Key']);
    }

    /**
     * A repeat answered 202 goes to the step-up page as a first answer does.
     */
    public function test_a_replay_that_needs_the_bank_goes_to_the_step_up_page() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'data' => array('invoice_id' => 321, 'card_token' => 'tok_abc', 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));
        $second = $gateway->process_payment(7);

        $this->assertSame('success', $second['result']);
        $this->assertSame('https://shop.test/?wc-api=paylink_card_stepup&order=7&key=wc_order_key7', $second['redirect']);
        $this->assertSame('txn-5', json_decode($order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH), true)['authentication_transaction_id']);
    }

    /**
     * A 422 under idempotency_key on a repeat keeps the attempt open and the order unchanged.
     */
    public function test_a_replay_refused_under_the_key_stays_open() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(422, array('message' => 'The given data was invalid.', 'errors' => array('idempotency_key' => array('This Idempotency-Key was already used with a different request.'))));
        $second = $gateway->process_payment(7);

        $this->assertSame('failure', $second['result']);
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * After a definite decline the next attempt goes out under a new key, even without the 3-D
     * Secure setup, and the attempt number is kept on the order before the first request.
     */
    public function test_a_declined_card_can_be_tried_again_under_a_new_key() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $gateway = $this->card_gateway();

        $this->queue(500, array());
        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.'));
        $gateway->process_payment(7);

        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));

        $this->queue(500, array());
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $second = $gateway->process_payment(7);

        $charges = $this->charges();

        $this->assertSame('success', $second['result']);
        $this->assertCount(2, $charges);
        $this->assertNotSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[1]['args']['headers']['Idempotency-Key']);
    }

    /**
     * Two sends of one attempt, with a different 3-D Secure reference each, carry the same key.
     */
    public function test_one_attempt_keeps_its_key_across_setup_references() {
        $this->order_of_user();
        $token   = $this->saved_token();
        $gateway = $this->card_gateway();
        $order   = new WC_Order(7);
        $one     = array('price' => '100.00', 'currency' => 'EGP', 'authentication_reference_id' => 'ref-1');
        $two     = array('price' => '100.00', 'currency' => 'EGP', 'authentication_reference_id' => 'ref-2');

        $this->assertSame(
            $this->call($gateway, 'build_charge_idempotency_key', array($order, $token, $one, 1)),
            $this->call($gateway, 'build_charge_idempotency_key', array($order, $token, $two, 1))
        );
    }

    /**
     * A failed notification closes the open attempt, so the shopper may pay again.
     */
    public function test_a_failed_order_closes_the_open_attempt() {
        $order = $this->order_of_user();
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_OPEN, '1');
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_ATTEMPT, '1');

        $this->call($this->card_gateway(), 'update_order_status_from_gateway', array($order, 'failed', 'webhook', '55'));

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
    }

    /**
     * When 3-D Secure cannot be prepared the charge goes out without its fields.
     */
    public function test_a_failed_setup_still_charges_without_authentication_fields() {
        $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';

        $this->queue(500, array());
        $this->queue(201, array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID')));

        $this->card_gateway()->process_payment(7);

        $this->assertArrayNotHasKey('authentication_reference_id', $this->body(1));
        $this->assertArrayNotHasKey('authentication_return_url', $this->body(1));
    }

    /**
     * A charge the issuer pauses (202) sends the shopper to the step-up route and keeps what
     * finishing it needs; the order is not paid.
     */
    public function test_a_paused_charge_redirects_to_the_step_up_page() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';

        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'message' => 'Authentication required.', 'data' => array('invoice_id' => 321, 'card_token' => 'tok_abc', 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('success', $result['result']);
        $this->assertSame('https://shop.test/?wc-api=paylink_card_stepup&order=7&key=wc_order_key7', $result['redirect']);
        $this->assertSame('pending', $order->get_status());
        $this->assertSame('321', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
        $this->assertSame('txn-5', json_decode($order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH), true)['authentication_transaction_id']);
    }

    /**
     * A 202 without a usable https step-up page is a failure, not a redirect to nowhere.
     */
    public function test_a_paused_charge_without_a_step_up_page_fails() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';

        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(202, array('data' => array('invoice_id' => 321, 'step_up_url' => 'http://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));
    }

    /**
     * The step-up page is a form post of the access token and the order to the issuer, shown
     * once, and only for the order's key.
     */
    public function test_the_step_up_page_posts_the_token_once_for_the_right_key() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(202, array('data' => array('invoice_id' => 321, 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));
        $gateway = $this->card_gateway();
        $gateway->process_payment(7);

        $this->assertNull($this->call($gateway, 'take_card_stepup_page', array($order, 'wrong')));

        $page = $this->call($gateway, 'take_card_stepup_page', array($order, 'wc_order_key7'));

        $this->assertStringContainsString('action="https://bank.example.test/step"', $page);
        $this->assertStringContainsString('name="JWT" value="jwt-1"', $page);
        $this->assertStringContainsString('name="MD" value="7"', $page);
        $this->assertNull($this->call($gateway, 'take_card_stepup_page', array($order, 'wc_order_key7')));
        $this->assertSame('txn-5', json_decode($order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH), true)['authentication_transaction_id']);
    }

    /**
     * An order with a charge waiting for the bank, ready for the shopper's return.
     *
     * @return WC_Order
     */
    private function waiting_order() {
        $order = $this->order_of_user();
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_AUTH, json_encode(array('invoice_id' => '321', 'step_up_url' => '', 'access_token' => '', 'authentication_transaction_id' => 'txn-5', 'card_token' => 'tok_abc', 'state' => 'ST4TE')));

        return $order;
    }

    /**
     * Run the issuer's return and report the redirect.
     *
     * @param WC_Gateway_Paylink $gateway Gateway.
     * @param string             $state   State on the return URL.
     * @return string Redirect URL.
     */
    private function run_card_return($gateway, $state = 'ST4TE') {
        $_GET = array('order' => '7', 'state' => $state);

        try {
            $gateway->handle_card_return();
        } catch (Paylink_Test_Redirect $redirect) {
            return $redirect->getMessage();
        }

        $this->fail('The card return did not redirect.');
    }

    /**
     * The return finishes the charge with the stored transaction id and pays the order on
     * GetPayIn's answer.
     */
    public function test_the_return_completes_the_charge_and_pays_the_order() {
        $order = $this->waiting_order();
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID', 'card_token' => 'tok_abc')));
        $_POST = array('TransactionId' => 'posted-and-ignored');

        $redirect = $this->run_card_return($this->card_gateway());
        $body     = $this->body(0);

        $this->assertSame('/api/v2/integration/tokens/authentication/complete', $this->paths()[0]);
        $this->assertSame('txn-5', $body['authentication_transaction_id']);
        $this->assertSame('321', $body['invoice_id']);
        $this->assertSame('tok_abc', $body['card_token']);
        $this->assertSame('processing', $order->get_status());
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));
    }

    /**
     * A return with another state is refused and calls nothing.
     */
    public function test_a_return_with_the_wrong_state_is_refused() {
        $order = $this->waiting_order();

        $this->run_card_return($this->card_gateway(), 'forged');

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A refused completion fails the attempt and sends the shopper back to pay again.
     */
    public function test_a_refused_completion_fails_the_order() {
        $order = $this->waiting_order();
        $this->queue(422, array('success' => false, 'message' => 'Authentication failed.', 'reason_code' => '476'));

        $redirect = $this->run_card_return($this->card_gateway());

        $this->assertSame('failed', $order->get_status());
        $this->assertSame($order->get_checkout_payment_url(true), $redirect);
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));
    }

    /**
     * Answers that do not say the bank declined: the order is not failed and the charge stays
     * open for another return.
     *
     * @return array
     */
    public function completion_answers_that_are_not_a_decline() {
        return array(
            'conflict'          => array(409, array('success' => false, 'message' => 'Conflict.')),
            'rate limit'        => array(429, array('success' => false, 'message' => 'Too many requests.')),
            'timeout'           => array(408, array('success' => false, 'message' => 'Timeout.')),
            'server error'      => array(503, array('success' => false, 'message' => 'Unavailable.')),
            'validation errors' => array(422, array('success' => false, 'message' => 'Invalid.', 'errors' => array('invoice_id' => array('Invalid.')))),
        );
    }

    /**
     * Only a bank decline fails the order; the answers above leave it Pending with the charge open.
     *
     * @dataProvider completion_answers_that_are_not_a_decline
     * @param int   $status HTTP status.
     * @param array $body   Body of the answer.
     */
    public function test_a_completion_answer_that_is_not_a_decline_does_not_fail_the_order($status, array $body) {
        $order = $this->waiting_order();
        $this->queue($status, $body);

        $redirect = $this->run_card_return($this->card_gateway());

        $this->assertSame('pending', $order->get_status());
        $this->assertNotSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
    }

    /**
     * No answer leaves the charge open for another return and does not fail the order.
     */
    public function test_an_unanswered_completion_keeps_the_charge_open() {
        $order = $this->waiting_order();
        $this->queue(500, array());

        $this->run_card_return($this->card_gateway());

        $this->assertSame('pending', $order->get_status());
        $this->assertNotSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));
        $this->assertTrue($order->has_note('Do not take another payment'));
    }

    /**
     * A return that finds the order's lock held is sent on without a call to GetPayIn, and the
     * lock is released after a return that ran.
     */
    public function test_a_return_with_the_order_lock_held_makes_no_call() {
        $order = $this->waiting_order();
        $GLOBALS['paylink_test']['options']['paylink_lock_7'] = (time() + 60) . ':held';

        $redirect = $this->run_card_return($this->card_gateway());

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
        $this->assertNotSame('', $order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH));

        unset($GLOBALS['paylink_test']['options']['paylink_lock_7']);
        $this->queue(200, array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID')));
        $this->run_card_return($this->card_gateway());

        $this->assertArrayNotHasKey('paylink_lock_7', $GLOBALS['paylink_test']['options']);
    }

    /**
     * A second return that arrives while the first is still waiting for GetPayIn does not
     * finish the charge again.
     */
    public function test_a_second_return_during_the_first_does_not_complete_twice() {
        $order   = $this->waiting_order();
        $gateway = $this->card_gateway();
        $inner   = null;

        $GLOBALS['paylink_test']['http_next'][] = function () use ($gateway, &$inner) {
            $inner = $this->run_card_return($gateway);

            return array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array('invoice_id' => 321, 'paid_status' => 'PAID'))));
        };

        $this->run_card_return($gateway);

        $this->assertCount(1, $GLOBALS['paylink_test']['http']);
        $this->assertSame($order->get_checkout_order_received_url(), $inner);
        $this->assertSame('processing', $order->get_status());
    }

    /**
     * A return that passes the check for an order already paid goes to the thank-you page
     * without another call.
     */
    public function test_a_verified_return_for_a_paid_order_makes_no_call() {
        $order = $this->waiting_order();
        $order->payment_complete('321');

        $redirect = $this->run_card_return($this->card_gateway());

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
        $this->assertSame($order->get_checkout_order_received_url(), $redirect);
    }

    /**
     * A return with the wrong state, or for an order with nothing waiting for the bank, is sent
     * to the checkout page.
     */
    public function test_a_return_that_fails_the_check_goes_to_the_checkout_page() {
        $order = $this->waiting_order();
        $order->payment_complete('321');

        $this->assertSame('https://shop.test/checkout/', $this->run_card_return($this->card_gateway(), 'forged'));

        $order->delete_meta_data(WC_Gateway_Paylink::META_CARD_AUTH);

        $this->assertSame('https://shop.test/checkout/', $this->run_card_return($this->card_gateway()));
        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * A declined charge shows GetPayIn's reason and does not mark the order failed.
     */
    public function test_a_declined_charge_shows_the_reason() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.', 'reason_code' => '51'));

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertStringContainsString('Insufficient funds.', $result['messages']);
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A 422 under idempotency_key is not a decline: the shopper is told not to pay again.
     */
    public function test_a_422_under_idempotency_key_is_not_treated_as_a_decline() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(422, array('message' => 'The given data was invalid.', 'errors' => array('idempotency_key' => array('This Idempotency-Key was already used with a different request.'))));

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertStringContainsString('will not be charged twice', $result['messages']);
        $this->assertSame('pending', $order->get_status());
        $this->assertTrue($order->has_note('Do not take another payment'));
    }

    /**
     * No answer to the charge is unknown, not a decline.
     */
    public function test_no_answer_to_the_charge_is_held() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('timeout', 'cURL error 28');

        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('failure', $result['result']);
        $this->assertStringContainsString('will not be charged twice', $result['messages']);
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * A card of another shopper, of another gateway, or a new payment method never charges a
     * saved card.
     */
    public function test_only_the_shoppers_own_card_can_be_charged() {
        $this->order_of_user();
        $this->saved_token(3, 99);
        $this->saved_token(4, 42, 'other');
        $gateway = $this->card_gateway();
        $order   = new WC_Order(7);
        $order->customer_id = 42;

        $_POST['wc-paylink-payment-token'] = '3';
        $this->assertNull($this->call($gateway, 'posted_saved_token', array($order)));

        $_POST['wc-paylink-payment-token'] = '4';
        $this->assertNull($this->call($gateway, 'posted_saved_token', array($order)));

        $_POST['wc-paylink-payment-token'] = 'new';
        $this->assertNull($this->call($gateway, 'posted_saved_token', array($order)));

        $this->saved_token(5, 42);
        $_POST['wc-paylink-payment-token'] = '5';
        $this->assertNotNull($this->call($gateway, 'posted_saved_token', array($order)));
        $this->assertNull($this->call($this->card_gateway(false), 'posted_saved_token', array($order)));
    }

    /**
     * Deleting a saved card revokes it at GetPayIn; another gateway's token is left alone and a
     * refused revoke does not raise.
     */
    public function test_deleting_a_saved_card_revokes_it() {
        $gateway = $this->card_gateway();

        $gateway->revoke_deleted_card(3, $this->saved_token(3));
        $gateway->revoke_deleted_card(4, $this->saved_token(4, 42, 'other'));

        $this->assertSame(array('/api/v2/integration/tokens/revoke'), $this->paths());
        $this->assertSame('tok_abc', $this->body(0)['card_token']);

        $this->queue(403, array('success' => false, 'message' => 'Card tokenization is not enabled for your account.'));
        $gateway->revoke_deleted_card(3, $this->saved_token(3));

        $this->assertCount(2, $GLOBALS['paylink_test']['http']);
    }

    /**
     * When GetPayIn cannot keep cards for the account, the checkout is sent again without
     * tokenize rather than failing.
     */
    public function test_a_refused_tokenize_is_retried_without_it() {
        $_POST['wc-paylink-new-payment-method'] = '1';
        $this->order_of_user();
        $this->queue(403, array('success' => false, 'code' => 'tokenize_disabled', 'message' => 'Card tokenization is not enabled for your account.'));
        $this->queue(200, array('data' => array('checkout_url' => 'https://pay.example.test/c/1', 'invoice_id' => 55, 'expires_at' => 'x')));

        $order  = $GLOBALS['paylink_test']['orders'][0];
        $result = $this->card_gateway()->process_payment(7);

        $this->assertSame('success', $result['result']);
        $this->assertStringContainsString('name="tokenize"', $GLOBALS['paylink_test']['http'][0]['args']['body']);
        $this->assertStringNotContainsString('name="tokenize"', $GLOBALS['paylink_test']['http'][1]['args']['body']);
        $this->assertSame('', $order->get_meta(WC_Gateway_Paylink::META_TOKENIZE));
    }

    /**
     * A saved card charge's failure webhook fails an unpaid order.
     */
    public function test_a_charge_failed_notification_fails_the_order() {
        $order  = $this->order_with_invoice(7, '501');
        $signed = array('success' => '0', 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'Declined.');

        $this->deliver($this->card_gateway(), $signed + array('event' => 'card_token.charge_failed', 'signature_v2' => Paylink_Signature::v2('webhook', $signed + array('event' => 'card_token.charge_failed'), self::HASH_TOKEN)));

        $this->assertSame('failed', $order->get_status());
    }

    /**
     * A rate limit, a timeout or a conflict on a repeat says nothing about the card: the attempt
     * stays open, and the next repeat goes out under the same key.
     *
     * @dataProvider unknown_statuses
     * @param int $status HTTP status of the answer to the repeat.
     */
    public function test_a_non_decline_answer_to_a_repeat_keeps_the_attempt_open($status) {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue($status, array('message' => 'Try again shortly.'));
        $second = $gateway->process_payment(7);

        $this->assertSame('failure', $second['result']);
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));

        $this->queue(201, array('data' => array('invoice_id' => 902, 'paid_status' => 'PAID')));
        $third   = $gateway->process_payment(7);
        $charges = $this->charges();

        $this->assertSame('success', $third['result']);
        $this->assertCount(3, $charges);
        $this->assertSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[2]['args']['headers']['Idempotency-Key']);
    }

    /**
     * Statuses that leave the outcome of a charge unknown.
     *
     * @return array
     */
    public function unknown_statuses() {
        return array('rate limit' => array(429), 'timeout' => array(408), 'conflict' => array(409));
    }

    /**
     * A challenge the shopper walks away from does not block the card: the attempt is closed
     * when the challenge is stored, and the next try is a new charge under a new key that
     * replaces the stored challenge.
     */
    public function test_an_abandoned_step_up_does_not_block_the_next_try() {
        $order = $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $gateway = $this->card_gateway();

        $this->queue(200, array('data' => array('reference_id' => 'ref-99')));
        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'data' => array('invoice_id' => 321, 'card_token' => 'tok_abc', 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-1', 'authentication_transaction_id' => 'txn-5')));
        $gateway->process_payment(7);

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));

        $this->queue(200, array('data' => array('reference_id' => 'ref-100')));
        $this->queue(202, array('success' => false, 'status' => 'requires_authentication', 'data' => array('invoice_id' => 322, 'card_token' => 'tok_abc', 'step_up_url' => 'https://bank.example.test/step', 'access_token' => 'jwt-2', 'authentication_transaction_id' => 'txn-6')));
        $again   = $gateway->process_payment(7);
        $charges = $this->charges();

        $this->assertSame('success', $again['result']);
        $this->assertCount(2, $charges);
        $this->assertNotSame($charges[0]['args']['headers']['Idempotency-Key'], $charges[1]['args']['headers']['Idempotency-Key']);
        $this->assertSame('txn-6', json_decode($order->get_meta(WC_Gateway_Paylink::META_CARD_AUTH), true)['authentication_transaction_id']);
    }

    /**
     * The scheduled events of the background resend.
     *
     * @return array[]
     */
    private function cron_events() {
        return $GLOBALS['paylink_test']['cron'];
    }

    /**
     * A lost answer schedules one background resend a few minutes later, and a second lost
     * answer does not add another.
     */
    public function test_a_lost_answer_schedules_one_background_resend() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $events = $this->cron_events();

        $this->assertCount(1, $events);
        $this->assertSame(WC_Gateway_Paylink::CARD_RESEND_HOOK, $events[0]['hook']);
        $this->assertSame(array(7), $events[0]['args']);
        $this->assertGreaterThanOrEqual(time() + WC_Gateway_Paylink::CARD_RESEND_DELAY - 5, $events[0]['time']);

        $GLOBALS['paylink_test']['http_next'][] = new WP_Error('timeout', 'cURL error 28');
        $gateway->process_payment(7);

        $this->assertCount(1, $this->cron_events());
    }

    /**
     * A decline or a first-time success schedules nothing.
     */
    public function test_a_clear_answer_schedules_no_resend() {
        $this->order_of_user();
        $this->saved_token();
        $_POST['wc-paylink-payment-token'] = '3';
        $this->queue(200, array('data' => array('reference_id' => 'ref-1')));
        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.'));
        $this->card_gateway()->process_payment(7);

        $this->assertSame(array(), $this->cron_events());
    }

    /**
     * The background resend sends the kept request again, byte for byte, and a paid answer
     * completes the order without the shopper.
     */
    public function test_the_background_resend_completes_the_order() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);
        $charges = $this->charges();

        $this->assertCount(2, $charges);
        $this->assertSame($charges[0]['args']['body'], $charges[1]['args']['body']);
        $this->assertSame($charges[0]['args']['headers'], $charges[1]['args']['headers']);
        $this->assertSame('processing', $order->get_status());
        $this->assertSame('900', $order->get_meta(WC_Gateway_Paylink::META_INVOICE_ID));
    }

    /**
     * A decline in the background closes the attempt, so the shopper's next try is a new charge.
     */
    public function test_the_background_resend_closes_the_attempt_on_a_decline() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();

        $this->queue(422, array('success' => false, 'message' => 'Insufficient funds.'));
        $gateway->run_card_resend(7);

        $this->assertSame('', (string) $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $this->assertSame('2', $order->get_meta(WC_Gateway_Paylink::META_CARD_ATTEMPT));
        $this->assertSame('pending', $order->get_status());
    }

    /**
     * An unknown answer schedules the next try later, up to the limit, and then leaves a note.
     */
    public function test_the_background_resend_backs_off_and_then_gives_up() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $times   = array($this->cron_events()[0]['time']);

        for ($try = 1; $try < WC_Gateway_Paylink::CARD_RESEND_MAX; $try++) {
            $GLOBALS['paylink_test']['cron'] = array();
            $this->queue(429, array('message' => 'Too many requests.'));
            $gateway->run_card_resend(7);

            $this->assertCount(1, $this->cron_events(), 'try ' . $try . ' schedules the next');
            $times[] = $this->cron_events()[0]['time'];
        }

        $this->assertGreaterThan($times[0], $times[1]);
        $this->assertGreaterThan($times[1], $times[2]);
        $this->assertGreaterThan($times[2], $times[3]);

        $GLOBALS['paylink_test']['cron'] = array();
        $this->queue(429, array('message' => 'Too many requests.'));
        $gateway->run_card_resend(7);

        $this->assertSame(array(), $this->cron_events());
        $this->assertTrue($order->has_note('still has not confirmed'));
        $this->assertSame('1', $order->get_meta(WC_Gateway_Paylink::META_CARD_OPEN));
        $charges = $this->charges();
        $this->assertSame($charges[0]['args']['headers']['Idempotency-Key'], end($charges)['args']['headers']['Idempotency-Key']);
    }

    /**
     * The background resend does nothing for an order whose attempt is closed.
     */
    public function test_the_background_resend_skips_a_closed_attempt() {
        $order = $this->order_of_user();
        $order->update_meta_data(WC_Gateway_Paylink::META_CARD_OPEN, '');
        $this->card_gateway()->run_card_resend(7);

        $this->assertSame(array(), $GLOBALS['paylink_test']['http']);
    }

    /**
     * A paid order is never sent again.
     */
    public function test_the_background_resend_skips_a_paid_order() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $order->update_status('processing');
        $gateway->run_card_resend(7);

        $this->assertCount(1, $this->charges());
    }

    /**
     * A failed order can still be paid, so the background resend goes ahead.
     */
    public function test_the_background_resend_still_sends_for_a_failed_order() {
        $order   = $this->order_of_user();
        $gateway = $this->lost_first_charge();
        $order->update_status('failed');
        $this->queue(201, array('data' => array('invoice_id' => 900, 'paid_status' => 'PAID')));
        $gateway->run_card_resend(7);

        $this->assertCount(2, $this->charges());
        $this->assertSame('processing', $order->get_status());
    }
}
