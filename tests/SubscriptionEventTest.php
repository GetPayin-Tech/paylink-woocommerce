<?php
/**
 * The subscriptions layer acts on a webhook's event only when `signature_v2` verified it.
 *
 * @package GetPayIn_WooCommerce
 */

/**
 * Event trust in the subscription handler.
 */
class SubscriptionEventTest extends GatewayTestCase {

    /**
     * Signed fields of a subscription webhook.
     *
     * @return array
     */
    private function fields() {
        return array(
            'success'             => '1',
            'invoice_id'          => '501',
            'invoice_status'      => 'PAID',
            'message'             => 'm',
            'mandate_id'          => 'mnd_1',
            'subscription_status' => 'cancelled',
        );
    }

    /**
     * Run a body through the handler. The raw body is handed over as the payload, so the test holds
     * even if the caller passes unsigned fields: the event comes from the normalized view only.
     *
     * @param array $body Webhook body.
     * @return bool Whether the subscriptions layer took the webhook.
     */
    private function handled(array $body) {
        $gateway       = $this->gateway();
        $subscriptions = (new ReflectionClass('Paylink_Subscriptions'))->newInstanceWithoutConstructor();
        $normalized    = $this->call($gateway, 'verified_callback', array($body, 'webhook'));

        $this->assertNotNull($normalized);

        return $subscriptions->handle_subscription_webhook(false, $body, $normalized, $gateway);
    }

    /**
     * A body with only the old signature names an event nobody vouched for: it is not acted on.
     */
    public function test_an_event_name_under_version_one_alone_is_not_acted_on() {
        $fields = $this->fields();
        $body   = array('event' => 'subscription.cancelled') + $fields + array('signature' => Paylink_Signature::v1(array_values($fields), self::HASH_TOKEN));

        $this->assertFalse($this->handled($body));
    }

    /**
     * The same event verified by version 2 is acted on.
     */
    public function test_a_verified_event_is_acted_on() {
        $fields = $this->fields();
        $body   = array('event' => 'subscription.cancelled') + $fields + array(
            'signature_v2' => Paylink_Signature::v2('webhook', $fields + array('event' => 'subscription.cancelled'), self::HASH_TOKEN),
        );

        $this->assertTrue($this->handled($body));
    }
}
