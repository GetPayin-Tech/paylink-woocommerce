# Contributing

## Setup

```bash
composer install
composer run lint      # phpcs against phpcs.xml (WordPress + PHP 7.2 compatibility)
composer run test      # PHPUnit; no WordPress install needed
```

Before opening a PR, run the linter and a syntax check across the PHP sources:

| Command | What it does |
| --- | --- |
| `composer run lint` | `phpcs --standard=phpcs.xml .` |
| `composer run lint:fix` | `phpcbf` — auto-fix what it can |
| `composer run test` | `vendor/bin/phpunit`: the tests stub the few WordPress and WooCommerce functions they need (`tests/Support`) |
| `php -l <file>` | Syntax-check a changed file |

The plugin targets **PHP 7.2**. Do not use syntax or functions newer than that
(`match`, enums, `str_contains`, named args, arrow functions, `readonly`, …).

## The one thing to get right: signature parity

The plugin's core job is reproducing a byte-exact, order-sensitive HMAC that the
server rebuilds independently. The server signs
`base64(hmac_sha256(implode('', Arr::except($request->validated(), [...]))))`, and
Laravel's `validated()` returns fields in **`rules()` order**, skipping absent
ones.

That means **the order of keys in `build_checkout_fields()` (and
`build_recurring_fields()` in the subscriptions bridge) must match the field order
in the API reference for that endpoint**, minus the fields that are not signed
(`token`, `signature`, `signature_v2`, and the unsigned passthroughs:
`payment_mode`, `installments_enabled`, `installments`, `external_reference` and
`return_state` on a one-off checkout).

When you touch a request:

1. Open the endpoint in the GetPayIn API reference and read its fields top to
   bottom.
2. Mirror that order in the `$signed` array. Version 1 (`signature`) hashes
   `array_values($signed)`, so the array's key order **is** that signature, and the
   linter cannot catch a reordering. Version 2 (`signature_v2`) sorts the fields by
   name, so its order does not matter, but its field **set** must be the same
   as version 1's: every signed field except `token`, the signatures and the
   unsigned passthroughs. `Paylink_Signature::sign_request()` builds both, trims
   the values the way GetPayIn does, and names the endpoint by its operation name.
3. Send unsigned passthroughs in the `$unsigned` array; they travel in the body
   but must stay out of the signature.

The canonical orders are documented at the top of `class-getpayin-api.php`.

## Webhooks sign by opt-out — the mirror-image trap

Requests sign by opt-**in**: the `$signed` array lists exactly what gets signed.
Webhooks are the opposite. `PaymentIntegrationWebhookJob` copies the whole payload
and `unset()`s a fixed exclusion list before hashing:

```php
$signatureData = $data;
unset($signatureData['event'], …['event_triggered_at'], …['timezone'], …['auth_code'], …['refund_amount'], …['refund_currency']);
$data['signature'] = $integration->buildSignatureString($signatureData);
```

So **whether a new webhook field is signed depends on where in that job it is
added** — before the `unset()` it is signed; after `buildSignatureString()` it is
not. `auth_code` is the existing example of the second case: sent in the payload,
deliberately unsigned.

`Paylink_Signature::callback_fields()` rebuilds what a callback signs from an explicit
list of names rather than iterating the whole payload, precisely so a stray or
unsigned field can't shift a position or be believed. When the server adds a signed
webhook field, add it to that list (in the position the server puts it for
version 1) — and only if the server signs it.

| Server behaviour | `Paylink_Signature::callback_fields()` |
| --- | --- |
| Signed | **must** list it |
| Sent unsigned | **must not** list it |

Anything the plugin acts on must come from a signed field, after the signature
verifies. Never read an alias of `invoice_id` or `invoice_status`, and read a
webhook's `event` only when `signature_v2` verified it, since version 1 does not
sign it.

## Renewals are webhook-driven

GetPayIn owns the subscription schedule, so the bridge records renewals from
`subscription.charged` webhooks rather than charging on WooCommerce's clock. The
`woocommerce_scheduled_subscription_payment_paylink` handler intentionally defers
to the webhook, and renewal orders are de-duplicated on the GetPayIn invoice id.
Keep webhook-driven changes inside the `applying_webhook` guard so a status change
is not echoed straight back to the mandate API.

## Style

`composer run lint` (phpcs / WPCS) is the source of truth. Beyond that:

- Explicit types where the codebase already uses them; match sibling files.
- Prefer a doc comment explaining _why_ over an inline comment restating _what_.
- Send amounts to GetPayIn as decimal strings in major units (`"10.50"`), never as
  minor units or JSON numbers, and sign the string as sent.

## Releasing

1. Bump the version in **two** places — they must agree:
   - the `Version:` header in `getpayin-woocommerce.php`, and
   - the `PAYLINK_VERSION` constant.
2. Update `CHANGELOG.md`.
3. If the update server is in play, publish the matching manifest (see
   `docs/HUB-LARAVEL-SPEC.md`).
4. Tag the release `v<version>`.
