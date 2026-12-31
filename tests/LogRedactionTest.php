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

    /**
     * The `signatureValue` key is masked whatever its case.
     */
    public function test_signature_value_is_redacted() {
        $logged = $this->call($this->gateway(), 'redact_payload_for_log', array(array('signatureValue' => 'sig-value-abcdef123456', 'invoice_id' => '501')));

        $this->assertStringNotContainsString('sig-value-abcdef123456', $logged);
        $this->assertStringContainsString('501', $logged);
    }

    /**
     * The log lines an API client wrote while making calls.
     *
     * @param callable $call Receives the client and makes the calls.
     * @return string
     */
    private function logged(callable $call) {
        $lines = array();
        $api   = new Paylink_Api('https://pay.example.test', 'pub', self::HASH_TOKEN, static function ($message) use (&$lines) {
            $lines[] = $message;
        });

        $call($api);

        return implode("\n", $lines);
    }

    /**
     * An answer is logged with its card token, access token, step-up page and transaction id
     * masked, also inside the nested data.
     */
    public function test_secrets_in_an_answer_are_masked_in_the_log() {
        $data = array(
            'invoice_id'                    => 321,
            'card_token'                    => 'tok_live_abcdefghijkl',
            'access_token'                  => 'jwt-access-abcdefghijkl',
            'step_up_url'                   => 'https://bank.example.test/stepup?x=secretvalue123',
            'authentication_transaction_id' => 'txn-abcdefghijkl-999',
        );

        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => $data)));

        $logged = $this->logged(static function ($api) {
            $api->check_status('321');
        });

        foreach (array('jwt-access-abcdefghijkl', 'secretvalue123', 'txn-abcdefghijkl-999') as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
        $this->assertStringNotContainsString('"card_token":"tok_live_abcdefghijkl"', substr($logged, strpos($logged, 'response')));
        $this->assertStringContainsString('321', $logged);
    }

    /**
     * A customer's name, email and phone in an answer are not written to the log.
     */
    public function test_a_customer_answer_hides_personal_data_in_the_log() {
        $customer = array('id' => 'cust_1', 'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000', 'external_reference' => 'wc_user_42');

        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array($customer))));

        $logged = $this->logged(static function ($api) {
            $api->find_customers('wc_user_42');
        });

        foreach (array('Ada', 'Lovelace', 'ada@example.test', '+201000000000') as $personal) {
            $this->assertStringNotContainsString($personal, substr($logged, strpos($logged, 'response')));
        }
        $this->assertStringContainsString('cust_1', $logged);
    }

    /**
     * The auth code of a status answer and the return state of a checkout are masked in the log.
     */
    public function test_auth_code_and_return_states_are_masked_in_the_log() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array('invoice_id' => 1, 'paid_status' => 'PAID', 'auth_code' => 'AUTHSECRET99'))));
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array('checkout_url' => 'https://x.example.test', 'invoice_id' => 2))));

        $logged = $this->logged(static function ($api) {
            $api->check_status('1');
            $api->create_checkout(array('order_amount' => '10.00', 'currency' => 'EGP'), array('return_state' => 'RETURNSTATESECRET1234'), 'k1');
        });

        foreach (array('AUTHSECRET99', 'RETURNSTATESECRET1234') as $secret) {
            $this->assertStringNotContainsString($secret, $logged);
        }
        $this->assertStringContainsString('paid_status', $logged);
    }

    /**
     * A URL in a logged answer keeps its path and other parameters, and its `state` value is masked.
     */
    public function test_a_state_in_a_url_is_masked_in_the_log() {
        $data = array('invoice_id' => 77, 'return_link' => 'https://shop.example.test/return?order=5&state=SECRETSTATEVALUE&x=1');

        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => $data)));

        $logged = $this->logged(static function ($api) {
            $api->check_status('77');
        });

        $this->assertStringNotContainsString('SECRETSTATEVALUE', $logged);
        $this->assertStringContainsString('state=SECR', $logged);
        $this->assertStringContainsString('order=5', $logged);
    }

    /**
     * A request is logged with the customer's name, email, phone and address masked.
     */
    public function test_a_request_hides_personal_data_in_the_log() {
        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => array('checkout_url' => 'https://x.example.test', 'invoice_id' => 2))));

        $signed = array(
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.test', 'phone' => '+201000000000',
            'address' => '1 Main St', 'city' => 'Cairo', 'order_amount' => '10.00', 'currency' => 'EGP',
        );

        $logged = $this->logged(static function ($api) use ($signed) {
            $api->create_checkout($signed, array(), 'k1');
        });

        foreach (array('Ada', 'Lovelace', 'ada@example.test', '+201000000000', '1 Main St', 'Cairo') as $personal) {
            $this->assertStringNotContainsString($personal, $logged);
        }
        $this->assertStringContainsString('10.00', $logged);
    }

    /**
     * The card digits and expiry in an answer are masked in the log.
     */
    public function test_card_details_in_an_answer_are_masked_in_the_log() {
        $data = array('invoice_id' => 77, 'card_last4' => '4242', 'card_exp_month' => 12, 'card_exp_year' => 2031);

        $GLOBALS['paylink_test']['http_next'][] = array('code' => 200, 'body' => json_encode(array('success' => true, 'data' => $data)));

        $logged = $this->logged(static function ($api) {
            $api->check_status('77');
        });

        foreach (array('4242', '"card_exp_month":12', '2031') as $card) {
            $this->assertStringNotContainsString($card, $logged);
        }
        $this->assertStringContainsString('77', $logged);
    }

    /**
     * The card digits and expiry in a webhook are masked in the log line.
     */
    public function test_card_details_in_a_webhook_are_masked_in_the_log_line() {
        $payload = array('invoice_id' => '501', 'card_last4' => '4242', 'card_exp_month' => '12', 'card_exp_year' => '2031');

        $logged = $this->call($this->gateway(), 'redact_payload_for_log', array($payload));

        foreach (array('4242', '"12"', '2031') as $card) {
            $this->assertStringNotContainsString($card, $logged);
        }
        $this->assertStringContainsString('501', $logged);
    }
}
