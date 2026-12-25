<?php
/**
 * Version 1 and version 2 signatures: building them and verifying a received callback.
 *
 * The canonical texts are the ones in GetPayIn's signing specification (field order, context
 * line, operation after a colon, escaping, and external_reference after the four return-link
 * fields). The HMAC values were computed independently of the plugin
 * with `openssl dgst -sha256 -hmac test-hash-token -binary | base64` over those texts.
 *
 * @package GetPayIn_WooCommerce
 */

use PHPUnit\Framework\TestCase;

/**
 * Signature building and callback verification.
 */
class SignatureTest extends TestCase {

    const KEY = 'test-hash-token';

    /**
     * Fields of a genuine browser return for invoice 77, signed with both versions.
     *
     * @param array $extra Fields added after the four, before signing.
     * @return array
     */
    private function signed_return(array $extra = array()) {
        $fields = array(
            'success'        => '1',
            'invoice_id'     => '77',
            'invoice_status' => 'PAID',
            'message'        => 'Payment successful',
        ) + $extra;

        return $fields + array(
            'signature'    => Paylink_Signature::v1(array_values($fields), self::KEY),
            'signature_v2' => Paylink_Signature::v2(Paylink_Signature::CONTEXT_REDIRECT, $fields, self::KEY),
        );
    }

    /**
     * Fields of a genuine webhook for invoice 77, signed with both versions.
     *
     * @param string $event Event name.
     * @param array  $extra Fields added after the four, before signing.
     * @return array
     */
    private function signed_webhook($event = 'invoice.paid', array $extra = array()) {
        $fields = array(
            'success'        => 1,
            'invoice_id'     => 77,
            'invoice_status' => 'PAID',
            'message'        => 'Payment successful',
        ) + $extra;

        return array('event' => $event, 'event_triggered_at' => '2026-01-01T00:00:00+00:00', 'timezone' => 'UTC')
            + $fields
            + array(
                'signature'    => Paylink_Signature::v1(array_values(Paylink_Signature::callback_fields('webhook', $fields)), self::KEY),
                'signature_v2' => Paylink_Signature::v2('webhook', Paylink_Signature::callback_fields('webhook', $fields) + array('event' => $event), self::KEY),
            );
    }

    /**
     * The webhook text is the context, then the fields in ascending order, null as empty.
     */
    public function test_webhook_canonical_text_and_signature_match_the_server_golden_value() {
        $text = Paylink_Signature::canonical_v2('webhook', array(
            'invoice_status' => 'PAID',
            'event'          => 'invoice.paid',
            'success'        => 1,
            'invoice_id'     => 4512,
            'message'        => null,
        ));

        $this->assertSame("webhook\nevent=invoice.paid\ninvoice_id=4512\ninvoice_status=PAID\nmessage=\nsuccess=1", $text);
        $this->assertSame(
            '3to60IRnAEoUlGt60NS8UbNvY511Hs5ukjtdYqr0Sts=',
            Paylink_Signature::v2('webhook', array('invoice_status' => 'PAID', 'event' => 'invoice.paid', 'success' => 1, 'invoice_id' => 4512, 'message' => null), self::KEY)
        );
    }

    /**
     * An inbound request names its operation after the context.
     */
    public function test_request_signature_names_the_operation_after_the_context() {
        $this->assertSame(
            "request:integration.v2.tokens.charge\ninvoice_id=7",
            Paylink_Signature::canonical_v2('request', array('invoice_id' => 7), 'integration.v2.tokens.charge')
        );
        $this->assertSame(
            'jvG1Yinh5psnalxlL3A0r06ppqJLBHZ+oJgRdc8mpq0=',
            Paylink_Signature::v2('request', array('invoice_id' => 7), self::KEY, 'integration.v2.tokens.charge')
        );
    }

    /**
     * A newline or a backslash in a value is escaped, so a value never reads as a separate field.
     */
    public function test_values_are_escaped_so_no_value_can_add_a_field() {
        $text = Paylink_Signature::canonical_v2('app_return', array('invoice_status' => 'UNPAID', 'message' => "x\ninvoice_status=PAID"));

        $this->assertSame("app_return\ninvoice_status=UNPAID\nmessage=x\\ninvoice_status=PAID", $text);
        $this->assertSame(2, substr_count($text, "\n"));
        $this->assertSame("app_return\nmessage=back\\\\slash", Paylink_Signature::canonical_v2('app_return', array('message' => 'back\\slash')));
        $this->assertSame(
            'zOOD6qTvQaex92uD5uut5Off0x4LW7vvKx1/aNEz5QU=',
            Paylink_Signature::v2('app_return', array('invoice_status' => 'UNPAID', 'message' => "x\ninvoice_status=PAID"), self::KEY)
        );
    }

    /**
     * Version 2 keeps each value in its own field and ignores the array order.
     */
    public function test_version_two_keeps_each_value_in_its_own_field() {
        $paid   = array('success' => 1, 'invoice_id' => 4512, 'invoice_status' => 'PAID', 'message' => null);
        $unpaid = array('success' => 1, 'invoice_id' => 4512, 'invoice_status' => 'UNPAID', 'message' => null);

        $this->assertSame('7//gsrIipmVaKsSUeCvE2/ceSA1zBg1I31aU5diky3c=', Paylink_Signature::v1(array('1', '4512', 'PAID', ''), self::KEY));
        $this->assertNotSame(Paylink_Signature::v2('redirect', $paid, self::KEY), Paylink_Signature::v2('redirect', $unpaid, self::KEY));
        $this->assertSame(
            Paylink_Signature::v2('redirect', array('success' => 1, 'invoice_id' => 7), self::KEY),
            Paylink_Signature::v2('redirect', array('invoice_id' => 7, 'success' => 1), self::KEY)
        );
    }

    /**
     * Return link, webhook body and event name all sign differently.
     */
    public function test_a_return_link_signature_is_not_a_webhook_signature() {
        $fields = array('success' => 0, 'invoice_id' => 9, 'invoice_status' => 'UNPAID', 'message' => 'Declined');

        $redirect = Paylink_Signature::v2('redirect', $fields, self::KEY);
        $webhook  = Paylink_Signature::v2('webhook', $fields, self::KEY);
        $paid     = Paylink_Signature::v2('webhook', $fields + array('event' => 'invoice.paid'), self::KEY);

        $this->assertNotSame($redirect, $webhook);
        $this->assertNotSame($redirect, $paid);
        $this->assertNotSame($webhook, $paid);
    }

    /**
     * A genuine version 2 return and webhook verify.
     */
    public function test_a_genuine_version_two_return_and_webhook_verify() {
        $this->assertTrue(Paylink_Signature::verify_callback('redirect', $this->signed_return(), self::KEY));
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $this->signed_webhook(), self::KEY));
    }

    /**
     * A present signature_v2 that does not verify is refused even when version 1 would match.
     */
    public function test_a_bad_version_two_is_refused_even_when_version_one_matches() {
        $return = $this->signed_return();
        $return['signature_v2'] = 'AAAA';
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $return, self::KEY));

        $empty = $this->signed_return();
        $empty['signature_v2'] = '';
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $empty, self::KEY));
    }

    /**
     * Version 1 is accepted only when version 2 is absent.
     */
    public function test_version_one_is_the_fallback_only_when_version_two_is_absent() {
        $return = $this->signed_return();
        unset($return['signature_v2']);
        $this->assertTrue(Paylink_Signature::verify_callback('redirect', $return, self::KEY));

        $webhook = $this->signed_webhook();
        unset($webhook['signature_v2']);
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        unset($return['signature']);
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $return, self::KEY));
    }

    /**
     * No Hash Token, no verification.
     */
    public function test_nothing_verifies_without_a_hash_token() {
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $this->signed_return(), ''));
    }

    /**
     * The webhook event is signed in version 2, so a webhook whose event was changed is refused.
     */
    public function test_the_webhook_event_is_covered_by_version_two() {
        $webhook = $this->signed_webhook('invoice.not_paid');
        $webhook['event'] = 'invoice.paid';
        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        $no_event = $this->signed_webhook();
        unset($no_event['event']);
        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $no_event, self::KEY));
    }

    /**
     * A signed return link sent as a webhook, with an event name added, is refused.
     */
    public function test_a_return_link_sent_as_a_webhook_is_refused() {
        $return = $this->signed_return();
        $return['event'] = 'invoice.paid';

        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $return, self::KEY));
    }

    /**
     * Fields that are not part of the signature can change without breaking it.
     */
    public function test_unsigned_extras_are_excluded_from_the_signature() {
        $return = $this->signed_return();
        $return += array('auth_code' => '123456', 'card_token' => 'tok_1', 'state' => 'abc', 'wc-api' => 'paylink_return');
        $this->assertTrue(Paylink_Signature::verify_callback('redirect', $return, self::KEY));

        $webhook = $this->signed_webhook();
        $webhook += array('auth_code' => '654321', 'refund_amount' => '10.00', 'refund_currency' => 'EGP', 'state' => 'x');
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        $webhook['event_triggered_at'] = '2030-01-01T00:00:00+00:00';
        $webhook['timezone']           = 'EET';
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));
    }

    /**
     * The merchant's reference is signed on a return link and on every webhook.
     */
    public function test_the_external_reference_is_covered_by_both_versions() {
        $return = $this->signed_return(array('external_reference' => 'ORDER-1001'));
        $this->assertTrue(Paylink_Signature::verify_callback('redirect', $return, self::KEY));
        $this->assertSame('atlJVPi6psZ/9OzPcK6R9NVzYioc4KK94Jj/l0LVV6k=', $return['signature_v2']);
        $this->assertSame('RyvhyLTbGV3tInSMFB1mCLejmSCLTlwBgplisTwcJtw=', $return['signature']);

        $changed = $return;
        $changed['external_reference'] = 'ORDER-9999';
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $changed, self::KEY));

        unset($return['signature_v2']);
        $return['external_reference'] = 'ORDER-9999';
        $this->assertFalse(Paylink_Signature::verify_callback('redirect', $return, self::KEY));
    }

    /**
     * Version 1 appends external_reference after message whenever the body has one, not only for a subscription.
     */
    public function test_version_one_puts_the_external_reference_after_the_message_for_an_ordinary_webhook() {
        $webhook = $this->signed_webhook('invoice.paid', array('external_reference' => '57'));
        unset($webhook['signature_v2']);

        $this->assertSame(Paylink_Signature::v1(array('1', '77', 'PAID', 'Payment successful', '57'), self::KEY), $webhook['signature']);
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        $without = $webhook;
        unset($without['external_reference']);
        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $without, self::KEY));
    }

    /**
     * An installment checkout signs the mandate block, with the reference in its slot.
     */
    public function test_a_mandate_webhook_signs_the_reference_in_its_slot() {
        $extra   = array('mandate_id' => 'mnd_1', 'external_reference' => '', 'subscription_status' => 'pending');
        $webhook = $this->signed_webhook('invoice.paid', $extra);

        $this->assertSame(Paylink_Signature::v1(array('1', '77', 'PAID', 'Payment successful', 'mnd_1', '', 'pending'), self::KEY), $webhook['signature']);
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        unset($webhook['signature_v2']);
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        $webhook['subscription_status'] = 'active';
        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));
    }

    /**
     * A card saved at checkout signs its token and details in the webhook.
     */
    public function test_a_card_token_webhook_signs_the_card_fields() {
        $extra   = array('tokenization_id' => 'tkn_1', 'external_reference' => 'R1', 'card_token' => 'tok_9', 'card_brand' => 'VISA', 'card_last4' => '4242', 'card_exp_month' => '12', 'card_exp_year' => '2030');
        $webhook = $this->signed_webhook('card_token.created', $extra);
        $this->assertTrue(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));

        $webhook['card_token'] = 'tok_evil';
        $this->assertFalse(Paylink_Signature::verify_callback('webhook', $webhook, self::KEY));
    }

    /**
     * Outgoing requests are trimmed, then signed with both versions under the operation name.
     */
    public function test_a_request_is_trimmed_and_signed_with_both_versions() {
        $signed = Paylink_Signature::sign_request(array(
            'first_name'   => ' Ada ',
            'last_name'    => 'Lovelace',
            'email'        => 'a@b.test',
            'order_title'  => 'Order #5',
            'order_amount' => '100.00',
            'address'      => '1 Main St',
            'city'         => 'Cairo',
            'country'      => 'EG',
            'currency'     => 'EGP',
        ), self::KEY, 'integration.v2.init');

        $this->assertSame('Ada', $signed['fields']['first_name']);
        $this->assertSame('5qY4rOxVVEYdPmDPtFYgVqbXC0rpbFXNyQxILT+2td0=', $signed['signature_v2']);
        $this->assertSame(Paylink_Signature::v1(array('Ada', 'Lovelace', 'a@b.test', 'Order #5', '100.00', '1 Main St', 'Cairo', 'EG', 'EGP'), self::KEY), $signed['signature']);
    }
}
