<?php
/**
 * The payload log never holds a card token, an auth code or a return state in the clear.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Redaction of logged callback payloads.
 */
class LogRedactionTest extends GatewayTestCase {

    /**
     * Card token, auth code and state are masked, also inside the verified view's `raw` copy.
     */
    public function test_secrets_on_a_return_are_redacted_in_the_log_line() {
        $payload = array(
            'invoice_id'  => '501',
            'signature'   => 'sig-value-1234567890',
            'card_token'  => 'tok_live_abcdefghijkl',
            'auth_code'   => 'AUTH123456789',
            'state'       => 'S3cretStateValue123456',
            'raw'         => array('card_token' => 'tok_live_abcdefghijkl', 'auth_code' => 'AUTH123456789', 'state' => 'S3cretStateValue123456'),
        );

        $logged = $this->call($this->gateway(), 'redact_payload_for_log', array($payload));

        foreach (array('tok_live_abcdefghijkl', 'AUTH123456789', 'S3cretStateValue123456', 'sig-value-1234567890') as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
        $this->assertStringContainsString('501', $logged);
    }
}
