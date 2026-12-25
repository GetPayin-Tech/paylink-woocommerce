<?php
/**
 * A `card_token.` webhook is answered and left alone: this version keeps no cards.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * The webhook handler ignores the card events a store may still receive.
 */
class CardTokenWebhookTest extends GatewayTestCase {

    /**
     * A signed webhook of one event for invoice 501.
     *
     * @param string $event Event name.
     * @param array  $extra Fields signed after the core four.
     * @return array
     */
    private function webhook($event, array $extra = array()) {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'UNPAID', 'message' => 'm') + $extra;
        $signed = Paylink_Signature::callback_fields('webhook', $fields);

        return array('event' => $event) + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $signed + array('event' => $event), self::HASH_TOKEN),
        );
    }

    /**
     * Each `card_token.` event whose `signature_v2` verifies is ignored, and an invoice event is not.
     */
    public function test_a_verified_card_token_event_is_ignored() {
        $gateway = $this->gateway();
        $extra   = array('tokenization_id' => 'tkn_1', 'external_reference' => 'R1', 'card_token' => 'tok_9', 'card_last4' => '4242');

        foreach (array('card_token.created', 'card_token.failed', 'card_token.charge_failed') as $event) {
            $parsed = $this->call($gateway, 'verified_callback', array($this->webhook($event, $extra), 'webhook'));

            $this->assertSame($event, $parsed['event']);
            $this->assertTrue($this->call($gateway, 'is_ignored_event', array($parsed['event'])), $event);
        }

        $parsed = $this->call($gateway, 'verified_callback', array($this->webhook('invoice.paid'), 'webhook'));
        $this->assertFalse($this->call($gateway, 'is_ignored_event', array($parsed['event'])));
    }

    /**
     * A verified `card_token.created` that names a PAID invoice is answered 200 by the real
     * handler and does not change the order that holds the invoice. The handler runs in its own
     * process because it reads the request body itself and ends the request with `exit`.
     */
    public function test_the_webhook_handler_answers_a_card_token_event_without_touching_the_order() {
        $fields = array('success' => 1, 'invoice_id' => '501', 'invoice_status' => 'PAID', 'message' => 'm', 'card_token' => 'tok_9');
        $signed = Paylink_Signature::callback_fields('webhook', $fields);
        $body   = json_encode(array('event' => 'card_token.created') + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $signed + array('event' => 'card_token.created'), self::HASH_TOKEN),
        ));

        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Support/run_webhook.php') . ' ' . escapeshellarg($body));
        $result = json_decode((string) $output, true);

        $this->assertIsArray($result, (string) $output);
        $this->assertSame(200, $result['status']);
        $this->assertSame('pending', $result['order']);
    }

    /**
     * A card event whose signature does not verify is still refused, so it is never ignored on trust.
     */
    public function test_a_card_token_event_with_a_bad_signature_does_not_verify() {
        $body               = $this->webhook('card_token.created', array('card_token' => 'tok_9'));
        $body['card_token'] = 'tok_evil';

        $this->assertNull($this->call($this->gateway(), 'verified_callback', array($body, 'webhook')));
    }
}
