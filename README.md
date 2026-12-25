# GetPayIn for WooCommerce

![WordPress](https://img.shields.io/badge/WordPress-5.6%2B-21759b)
![WooCommerce](https://img.shields.io/badge/WooCommerce-5.0%2B-96588a)
![PHP](https://img.shields.io/badge/PHP-7.2%2B-777bb4)
![License](https://img.shields.io/badge/license-GPL--2.0--or--later-green)

Official WooCommerce payment gateway for **GetPayIn**. It sends shoppers to
GetPayIn's hosted, PCI-compliant checkout (Apple Pay, Google Pay, Visa,
Mastercard), then confirms the order from a signed webhook — so card data never
touches your store. Built on the GetPayIn **v2** integration API, it computes the
order-sensitive HMAC-SHA256 signatures for you and keeps them in lockstep with
the server.

- Hosted checkout redirect (`process_payment` → GetPayIn) with idempotent invoice creation
- **Embedded checkout (iframe)** — optionally keep shoppers on your store, with the hosted checkout embedded on the order-pay page (one-off payments only)
- Capture now, or **authorize** and capture later from the order
- Fixed **installments** (2–24) on the hosted checkout
- **Subscriptions** via WooCommerce Subscriptions — GetPayIn owns the schedule and dunning; renewals are recorded from webhooks
- Per-request **return & webhook URLs** — no dashboard round-trip
- Signed **webhook & return** verification (fail-closed)
- HPOS and Cart/Checkout **Blocks** compatible

> **Card data never reaches your server.** Payment is completed on GetPayIn's
> hosted checkout. Your `hash_token` is a signing secret — keep it on the server
> and out of logs.

## Requirements

- WordPress **5.6+**
- WooCommerce **5.0+**
- PHP **7.2+**
- An SSL certificate (required for live payments and for automatic callback URLs)
- **WooCommerce Subscriptions** — optional, only for recurring products

## Install

1. Download or clone this repository into `wp-content/plugins/paylink-woocommerce`.
2. Activate **GetPayIn for WooCommerce** under **Plugins**.
3. Configure it under **WooCommerce → Settings → Payments → GetPayIn**.

The gateway stays hidden at checkout until both an **Authentication Token** and a
**Hash Token** are saved.

## Quick start

1. In the GetPayIn dashboard, go to **Settings → Payment Integrations** and create
   an integration. Set its **Origin** to your store domain.
2. Copy the integration's **Authentication Token** and **Hash Token**.
3. In WooCommerce, open **Settings → Payments → GetPayIn**, paste both tokens into
   the matching (Test or Live) fields, tick **Enable GetPayIn**, and save.
4. Place a test order — you'll be redirected to the hosted checkout and returned
   to your store once payment completes.

- **Authentication Token** identifies the integration and is sent on every request.
- **Hash Token** is the secret used to sign requests and verify webhooks — it never leaves your server.

## Configuration

All options live on the gateway settings screen.

| Option | What it does |
| --- | --- |
| **Payment action** | `Capture` charges immediately; `Authorize` places a hold and marks the order **On hold**; moving the order to Processing or Completed captures the payment, and Cancelled releases the hold. Authorize requires authorize mode enabled on your account. |
| **Installments** | Offer a fixed number of installments (2–24) on the hosted checkout. Requires installments enabled on your account. |
| **Embedded checkout** | Off by default. When on, the hosted checkout is embedded in an iframe on the order-pay page instead of redirecting, so shoppers stay on your store. One-off payments only — subscriptions always redirect. Requires the integration **Origin** to exactly match your store URL. |
| **Callback URLs** | On by default. Over HTTPS, the plugin sends its own return and webhook URLs with every request, so you don't register them in the dashboard. They must resolve to your integration's registered domain. Turn off to use dashboard-configured URLs instead. |
| **Customers: Link orders to GetPayIn customers** | Off by default. See [Customers, products and saved cards](#customers-products-and-saved-cards). |
| **Products: Send order lines as GetPayIn products** | Off by default. See [Customers, products and saved cards](#customers-products-and-saved-cards). |
| **Saved cards: Let shoppers save a card** | Off by default. Works with the `Capture` payment action. See [Customers, products and saved cards](#customers-products-and-saved-cards). |
| **Test Mode** | Route to test credentials and surface the sandbox card reference. |
| **Debug Log** | Log requests/responses to **WooCommerce → Status → Logs** (source `paylink`), with tokens and signatures redacted. |

Tipping and multi-currency conversion are configured on your GetPayIn account and
appear automatically on the hosted checkout — no plugin setting needed.

### Callback URLs

With **Callback URLs** enabled the plugin sends these on each request:

| Purpose | URL |
| --- | --- |
| Webhook (server-to-server) | `https://yourdomain.com/?wc-api=paylink_webhook` |
| Customer return | `https://yourdomain.com/?wc-api=paylink_return` |

The server accepts callback URLs only over **HTTPS** and on the integration's
registered domain, so make sure the integration's **Origin** matches your store.
Prefer to manage them yourself? Turn the option off and register both URLs in the
dashboard.

## Embedded checkout (iframe)

With **Embedded checkout** enabled, one-off payments no longer redirect away from
your store: after the order is placed the shopper lands on the WooCommerce
order-pay page, which loads the hosted GetPayIn checkout inside an iframe.

1. `process_payment` sends `iframe=1` in the init request body, so the server bakes
   iframe mode into the (signed) checkout URL. The flag is never appended to the
   returned URL — that would break the signature.
2. The customer is redirected to the order-pay page, which embeds the checkout.
3. On completion the hosted checkout posts a `paylink_payment` message. It is not
   signed and is not proof of payment: it only moves the shopper to the right page,
   and the order is updated by the signed return and webhook. A small listener moves the top window to the order-received (success) or pay
   (retry) page. The message is accepted only from the GetPayIn checkout origin.

Because the checkout posts its completion message only to a parent on the
integration's registered Origin, the integration **Origin must exactly match your
store URL** for the embedded flow to work. Subscriptions always redirect (the
recurring init path does not sign the iframe flag).

## Subscriptions

With **WooCommerce Subscriptions** installed and **recurring payments enabled** on
your GetPayIn account, subscription products are billed automatically:

1. The customer authorizes the subscription once — first charge plus 3-D Secure —
   on the hosted checkout.
2. GetPayIn then charges the saved card on your subscription's schedule and sends
   signed `subscription.*` webhooks.
3. The plugin records each renewal as a WooCommerce renewal order and keeps the
   subscription status in sync.

Cancelling, pausing, or resuming the subscription in WooCommerce is mirrored to
GetPayIn's mandate.

> GetPayIn owns the billing schedule, not WooCommerce, so the **webhook is the
> source of truth** for renewals. Free trials and sign-up fees are not supported
> in this release.

## Webhooks and return verification

Every webhook and customer return is verified against your **Hash Token** with
HMAC-SHA256. The signatures travel **in the payload body** (there is no signature
header). There are two versions:

- **`signature_v2`** signs the text `<context>`, then one `field=value` line per
  signed field in ascending field order (context `webhook` or `redirect`). Values
  are escaped so none can add a field, and a webhook's `event` is signed too. When
  `signature_v2` is present it **must** verify; a bad one is refused even if
  `signature` would match.
- **`signature`** (version 1) is the concatenated field values with no separator, in
  the order they appear:

```
success, invoice_id, invoice_status, message
```

followed by whichever of these the message carries, in body order:
`external_reference` (whenever the payment has one), and for installment
checkouts `mandate_id`, `external_reference`, `subscription_status`. Version 1 is
checked only when `signature_v2` is absent.

`event`, `event_triggered_at`, `timezone`, `auth_code`, `card_token` on a return
link, `state`, and `refund_*` are not signed. The order and its status are read
from the signed fields only (`invoice_id`, `invoice_status`), and only after the
signature verifies. A webhook without a valid signature is rejected (HTTP 401);
with no Hash Token configured, the webhook handler returns 503.

The customer-return handler is **fail-closed**: if the signature does not verify,
or the return names another order, or its `state` is not the one issued for the
payment, the order is not updated by the redirect and the webhook remains
authoritative.

Requests the plugin sends carry both `signature` and `signature_v2`, signed over
trimmed values. Version 2 of a request names the endpoint (its operation name, for
example `integration.v2.init`) so a signature made for one endpoint is not valid
for another.

> Signatures carry no timestamp, so verification proves authenticity, not
> freshness. The plugin de-duplicates on the GetPayIn invoice id; renewal cycles
> each bill a new invoice id and are correlated by `mandate_id`.

GetPayIn delivers webhooks only to a public **https** address, does not follow
redirects, and counts only a 2xx answer as delivered. The settings screen warns
when your webhook URL is not https or when your Site Address and WordPress Address
differ, which usually means a redirect.

## Payments GetPayIn is still confirming

When the bank's answer to a payment is lost, GetPayIn holds the payment while it
checks, and may later report it paid. The shopper comes back with an unpaid result,
the same as a decline, and the wording differs by language, so the plugin never reads
it. It asks GetPayIn for the invoice status instead. If the invoice is paid, the order
completes. Otherwise the order stays as it is and the shopper goes to the order's pay
page with a neutral message ("We could not confirm this payment yet. If you were
charged, your order updates automatically."). The pay page reuses the same GetPayIn
invoice while the order is unpaid, and GetPayIn's own hold on a payment it is still
checking applies to that invoice. The webhook completes the order if the payment went
through. A hosted payment the bank declines arrives as an `invoice.not_paid` webhook, which
moves the order to Pending, not Failed, so the shopper can pay it again. Look at an order in
GetPayIn before you cancel or refund it.

## Test mode

Enable **Test Mode**, use the credentials GetPayIn provides, and pay with a
sandbox card (the settings screen lists them — e.g. Visa `4111 1111 1111 1111`,
any future expiry, any CVN). Watch the trace under **WooCommerce → Status → Logs**
with source `paylink`.

## Troubleshooting

**Gateway missing at checkout** — confirm WooCommerce is active, the gateway is
enabled, and both tokens are saved (it's hidden until then).

**"could not verify the payment confirmation" on return** — the redirect signature
did not match; the webhook is authoritative and will confirm the order.

**`ERR_NAME_NOT_RESOLVED` after paying** — the return URL points at a host that
doesn't resolve. With **Callback URLs** on, make sure the integration's **Origin**
matches your store domain; otherwise fix the dashboard URLs.

**"must be on the integration's registered domain"** — your store domain doesn't
match the integration's Origin/URL host. Align the Origin, or turn off **Callback
URLs** and register the URLs in the dashboard.

## Customers, products and saved cards

Each of these is a separate option, off by default. A store that does not turn them on
sends exactly what it sent before.

### Link orders to GetPayIn customers

For a logged-in customer the plugin finds the matching customer in GetPayIn by a stable
reference made from their WordPress user id (`wc_<store id>_user_<id>`), or creates it, and sends
its id (`customer_id`) with the order instead of the billing name and email. The id is
kept in the user's meta, and the customer is updated when their billing name, email or
phone changes. Guests are sent as before. So are names GetPayIn does not accept (letters
and spaces only, up to 95 characters each) and any order where the customer cannot be
found or created: a customer problem never stops a checkout.

All the stores of one GetPayIn company share one list of customers and products, so each
reference starts with an id of this store (eight letters and digits, made once and kept in
the `getpayin_site_id` option). Do not delete that option on a live store: references made
without it would create the customers and products again. A copy of a store (a staging site,
for example) that uses the same GetPayIn company copies the option too, and then both
stores use one id and name the same customers and products. Delete the `getpayin_site_id`
option once on the copy, before it takes a payment; it makes its own id on its next
request.

### Send order lines as GetPayIn products

Each product or variation in the order is saved as a GetPayIn product under the
reference `wc_<store id>_product_<id>`, with its name, its price in minor units (12345 is 123.45),
the order currency and up to eight https images, and the order is sent as those
products and quantities so GetPayIn can report on them. The price of a line is its price
in the order, divided by its quantity. The order is sent this way only when the lines add
up to the order total exactly. An order with shipping, a fee, a coupon or tax on top, a
fractional quantity, more than 50 different products, or any product that could not be
saved is sent as a single amount, as before, and so is any order in a currency that does
not have exactly two decimals. The price GetPayIn holds for each product is
checked and put back to the order's price when it was changed in
the GetPayIn dashboard (a product is fetched again at most every five minutes); when it cannot be checked or put back, the order is sent as a
single amount.

### Let shoppers save a card

With this on (and the **Capture** payment action), a logged-in shopper sees their saved
cards and a **Save card** box at checkout. The card is entered on the GetPayIn checkout
and kept by GetPayIn: no card number ever reaches your store. The plugin stores only a
WooCommerce payment token (brand, last four digits and expiry) after GetPayIn confirms
the card with a signed `card_token.created` webhook, so the webhook URL must be
reachable. The token on the browser return link is not signed and is never used.

Paying with a saved card asks GetPayIn to prepare 3-D Secure and then charges the card.
When the bank wants the shopper to confirm, the shopper is taken to the bank's page and
back to your store, and the payment is finished then. The order is paid only on
GetPayIn's answer or a verified webhook. A charge GetPayIn does not answer is not
treated as a decline: the order stays Pending, the shopper reads that the payment is being
confirmed and may try again with the same card, and the plugin also sends the same request again in the background a few minutes
later (WP-Cron, up to five times, with growing waits). Every send carries the same
Idempotency-Key, so GetPayIn answers with the result of the first charge instead of
charging again. The background send can be the first charge: with no shopper present, it
can run up to about 2.5 hours after checkout while WP-Cron runs on time, and later on a
quiet store, where WP-Cron runs only when a page is visited. It never runs for an order that is no
longer waiting for payment (a cancelled order, for example) or after another payment
method was opened on the order: a note on the order asks you to check GetPayIn instead.
Paying a newer order (after a cart change, for example) by any method stops it on the customer's other open orders, with a note on each.
If the bank asks for a security check during a background send, the attempt is closed
with a note and the shopper must pay again. A repeat refused before GetPayIn looks at the
key (a 422 with a list of errors, a 401, 403 or 404) leaves the attempt open; only a bank
decline closes it. When a repeat is answered "already submitted", the shopper is told the
earlier payment is still being confirmed, and is not sent to another payment method while
the attempt is open. If it still has not answered, the order stays Pending and a note is left
on the order: check it in GetPayIn before taking another payment. Deleting a saved card in **My account** revokes it at GetPayIn.

The result of a saved-card charge is sent only to the webhook URL registered in the
GetPayIn dashboard, never to the per-request webhook URL. Register
`https://yourdomain.com/?wc-api=paylink_webhook` there even when **Callback URLs** is on,
or a charge whose answer is lost is never confirmed on the order.

Saved cards need card saving to be enabled on your GetPayIn account. Without it GetPayIn
refuses the request and the plugin sends the checkout again without saving the card.

## Refunds

Use the **Refund** button on the order, in full or for part of the amount. The
plugin asks GetPayIn to return the money to the shopper's card (the amount is in the
order currency, in major units) and records the refund on the order. A refund made
in the GetPayIn dashboard is recorded on the order as well. If the answer is lost (a
timeout, for example), WooCommerce shows an error and drops its refund. Trying again
for the same amount within a day sends the same Idempotency-Key, so GetPayIn answers
with the first refund instead of refunding again. If GetPayIn's notification of that
refund arrives first, it is recorded on the order with a note, and a retry of that
amount is refused with a message instead of being sent. Refunds need a payment
method that supports them on your GetPayIn account.

## API reference

The full HTTP API — endpoints, fields, signing, and test cards — is documented in
the PayLink API reference:
<https://pay.getpayin.com/docs/payment_integration/index.html>

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) — in particular the note on signed-field
ordering, which must stay in lockstep with the server.

Security issues: see [SECURITY.md](SECURITY.md). Please do not open a public issue
for a vulnerability.

## License

GPL-2.0-or-later
