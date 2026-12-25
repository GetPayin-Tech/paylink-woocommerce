# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.3.0]

### Added

- **Signature version 2.** Every request the plugin sends (checkout, subscription
  checkout and the subscription pause, resume and cancel calls) now carries
  `signature_v2` next to `signature`, signed over trimmed values and named for the
  endpoint it is for. Every browser return and webhook that carries `signature_v2` is
  verified with it, covering the event name on a webhook, and is refused when it does
  not verify. The old `signature` is checked only when `signature_v2` is absent.
- **Your order number travels with every payment.** The checkout request now carries
  the WooCommerce order number as `external_reference`. A notification or return that
  carries a different reference than the order it was matched to is refused, and the
  order is left unchanged.

- **A return link must bring back the value it was issued with.** The checkout request
  now carries a random value for the order (`return_state`), kept on the order, and a
  browser return whose `state` differs is refused. It is an extra check on the link;
  the signature is still what proves the result.
  The value is saved on the order before the checkout request is sent, so a retry after
  a failed request keeps the same value and the same Idempotency-Key.

- **Authorize mode captures and releases from the order.** With Payment action set to
  Authorize, moving the held order to Processing or Completed captures the payment
  for the order total, and moving it to Cancelled releases the hold. A capture that
  GetPayIn refuses puts the order back on hold with a note.

- **Refunds from the order screen.** The Refund button on an order now refunds through
  GetPayIn, in full or for part of the amount, and records the refund on the order. The
  refund-by-email instructions are gone. A refund made in the GetPayIn dashboard is
  recorded on the order too, and a refund the plugin made itself is not recorded twice.
  When the answer to a refund is lost (a timeout, for example) and you try again for the
  same amount, the retry reuses the first request's key, so GetPayIn answers with the first
  refund instead of taking the money out again. The key is kept after any failed answer and
  forgotten after a success or a day. When the answer was lost but GetPayIn's notification
  of the refund arrives, the refund is recorded on the order with a note, and a retry of that
  amount is then refused here instead of being sent; the message says a new refund of the
  same amount can be made in the GetPayIn dashboard. Until that notification arrives,
  WooCommerce shows the refund as failed.

- **A warning when webhooks cannot arrive.** GetPayIn delivers webhooks only to a public
  https address and does not follow redirects. The settings screen now warns when the
  store's webhook URL is not https, or when the Site Address and WordPress Address
  differ in scheme or host, which usually means a redirect.

- **Link orders to GetPayIn customers (off by default).** For a logged-in customer the
  plugin finds or creates the matching GetPayIn customer by a stable reference, keeps its
  id in the user's meta, updates it when the billing name, email or phone changes, and
  sends `customer_id` with the order. Guests, names GetPayIn does not accept and any
  customer lookup or create failure fall back to the billing name and email.
- **References name the store.** The references of customers and products
  (`wc_<store id>_user_<id>`, `wc_<store id>_product_<id>`) start with an id of this store,
  made once and kept in the `getpayin_site_id` option, because every store of a GetPayIn
  company shares one list of customers and products.

- **Send order lines as GetPayIn products (off by default).** Each line is saved as a
  GetPayIn product (price in minor units, the order currency, up to eight https images)
  and the order is sent as `items`, signed in both signature versions. Items are used
  only when the lines add up to the order total exactly; shipping, fees, coupons, tax or
  any sync failure send the order as a single amount, as before.

- **Saved cards (off by default).** Logged-in shoppers can save the card they pay with
  and pay with it later. The card is kept as a WooCommerce payment token only from the
  signed `card_token.created` webhook. Paying with a saved card prepares 3-D Secure,
  charges with an Idempotency-Key (made of the order, the card, the amount and an
  attempt number, so a declined card can be tried again under a new key). When the answer
  to a charge is lost, paying again sends the same request again, with the same key, and
  GetPayIn answers with the result of the first charge or, when the first request never
  arrived, charges for the first time. A few minutes after a lost answer the plugin also
  sends the request again in the background (WP-Cron, a few times with growing waits): a
  paid answer completes the order, a decline lets the shopper try again, and when GetPayIn
  still has not answered a note is left on the order. A timeout, a conflict or a rate limit
  is never treated as a decline, and neither is a repeat refused before GetPayIn looks at
  the key (a 422 with `errors`, a 401, 403 or 404): only a 422 without `errors`, a bank
  decline, closes the attempt. The order stays Pending while the attempt is open. The
  shopper reads that the payment is being confirmed and may try again with the same card;
  when a repeat is answered "already submitted" the shopper is told the earlier payment is
  still being confirmed, and is not sent to another payment method. The background send can
  be the first charge: with no shopper present, it can run up to about 2.5 hours after
  checkout while WP-Cron runs on time, and later on a quiet store, where WP-Cron runs only
  when a page is visited. It never runs for an order that is no longer
  waiting for payment (cancelled, for example) or after another payment method was opened
  on the order, and leaves a note instead. When the bank asks for a security check it
  cannot be done in the background: the attempt is closed with a note, and the shopper
  must pay again. When the shopper starts paying a newer order by any method, the background
  send on their other open orders is stopped and each gets a note. The plugin sends the shopper to the bank's
  confirmation page when it is asked for, and finishes the charge on return; a second
  return that arrives while one is finishing it is sent on without finishing it again.
  Deleting a saved card in My account revokes it at GetPayIn. Needs the Capture payment action, and the webhook URL
  registered in the GetPayIn dashboard: the result of a saved-card charge is sent only
  there, even when Callback URLs is on.

### Fixed

- **A customer update GetPayIn refuses leaves the order unlinked from that customer.**
  When the update of a linked customer is refused, the order is sent with the billing
  name and email instead of the customer id.
- **A refused currency on an order sent as products is retried as an amount.** When
  GetPayIn refuses the currency of an order sent as products, the checkout is sent once
  more as a single amount, and the order's cached GetPayIn products are dropped so the
  next checkout looks them up again.
- **Products are sent only in currencies with two decimals.** An order in a currency
  such as JPY or KWD is sent as a single amount.
- **A product price changed in GetPayIn is not charged, except for up to five
  minutes.** Before an order is sent as products, each product is fetched from GetPayIn and its price and currency compared
  with the order's. A difference is corrected, and when it cannot be corrected or the
  product cannot be checked, the order is sent as a single amount. What GetPayIn answered
  is trusted for five minutes per product before it is fetched again, so a price changed
  in the dashboard can take up to five minutes to be put back.
- **Customer, product and mandate lookups are signed correctly.** The query string of
  these requests is now percent-encoded, so the signature keeps its `+`, `/` and trailing
  `=` instead of being altered on the way.
- **A changed order total is never sent under the first request's key.** The
  Idempotency-Key of the checkout request now includes the order total and currency, also
  when the order is sent as products. An open checkout link is reused only while the
  order total and currency are the ones it was issued for, so a resumed cart with another
  total gets a new checkout.
- **An order paid by installment plan at checkout is updated.** Notifications of a plan
  carry a mandate id, and with WooCommerce Subscriptions active they still reach the
  order: it is held while the plan
  is active or suspended and completes when the plan is paid in full. An
  `installment.plan_completed` notification pays the order only when its invoice status is
  PAID; with any other status the status decides.
- **A late authorization on a cancelled order shows a neutral notice.** The shopper who
  comes back after the order was cancelled sees a notice that says the order was cancelled before the payment arrived.
- **An authorized payment keeps its order on hold.** The `invoice.authorized` webhook
  reports the invoice as unpaid; the order stays on hold, and an authorization that is
  reversed cancels the order.
- **A late authorization leaves a cancelled order cancelled.** A repeated or delayed
  `invoice.authorized` for an invoice that was released or reversed, or for a cancelled
  order, is ignored. For a cancelled order whose invoice was not released, an order note
  says the funds may still be held.
- **Subscription changes now need a webhook verified by `signature_v2`.**
- **A payment GetPayIn is still confirming is not reported as failed.** When the
  bank's answer is lost, GetPayIn holds the payment and sends the shopper back with an
  unpaid result, the same as a decline. The plugin now asks GetPayIn for the invoice
  status, whatever language the message is in: a payment that turns out paid completes
  the order, and anything else leaves the order as it is and sends the shopper to the
  order's pay page, which reuses the same invoice, with a message that the payment could
  not be confirmed yet and that the order updates automatically if they were charged. A
  hosted payment the bank declines arrives as an `invoice.not_paid` notification, which
  moves the order to Pending, not Failed.
- **The status check is cached for a minute per invoice.** A return or notification that
  is sent again many times no longer asks GetPayIn each time, so the store cannot drive
  itself into GetPayIn's rate limit. A failed check is never kept.
- **Requests ask GetPayIn for English.** Every API request carries `Accept-Language: en`,
  so the messages the plugin recognizes do not change with GetPayIn's language.
- **The order and its status are taken only from the fields the signature covers,
  after it verifies.** A browser return or a webhook names its invoice with
  `invoice_id` and its status with `invoice_status`. A return without a valid
  signature, or on a store without a Hash Token, does not reach an order.
- **A notification that carries your own order reference now verifies.** The
  version 1 signature of a return or webhook includes `external_reference` after
  `message` whenever the notification carries one, not only for subscriptions.
- **A shopper who changes their details before paying can still pay.** The
  Idempotency-Key sent on checkout creation now ends with a short hash of the fields
  sent, so a checkout with changed details (a corrected email or address, or a changed
  plugin setting) gets its own key, while a true retry of the same checkout still
  reuses the first invoice. Depending on the integration, GetPayIn either refuses a
  key reused with a different request or returns the first invoice again, so a
  changed checkout needs its own key.
- **A payment on an earlier GetPayIn invoice of the same order is still matched to
  the order.** When an order's details change and it gets a new invoice, the plugin
  keeps the earlier invoice ids too, so a shopper who pays in a checkout page that
  was still open marks the order paid. An order note says which invoice replaced
  which.
- **Payment notifications are matched to their order reliably on stores that use
  the legacy (post-based) order storage**, for one-off orders and subscriptions.
- **A paid order stays paid** when a notification for an unpaid or pending
  invoice of the same order arrives later, and the order's GetPayIn details name
  the invoice that paid it.
- **An order paid twice gets a note.** When a second GetPayIn invoice of an
  already paid order reports a payment or a hold, the order note names both
  invoices so one can be refunded or released.
- **The debug log hides more.** A card token, an auth code and the return state are masked
  in the logged return and webhook payloads, as signatures are. Answers from GetPayIn are
  logged the same way: card tokens, access tokens, bank confirmation links and transaction
  ids are masked, and a customer's name, email and phone are left out.
- **Signed values are trimmed the way GetPayIn trims them.** Besides spaces, invisible
  characters such as a no-break space, a zero-width space, a byte order mark, the
  left-to-right and right-to-left marks and an ideographic space are removed from both ends
  before signing, so a name or address that carries one no longer fails verification.
- **Stricter checks on payment notifications.** A notification that carries only the old
  `signature` is accepted only when its result fields have the shape GetPayIn sends, and
  is trusted for the invoice and its status, not for any extra field.

## [1.2.0]

### Fixed

- **The payment option customers select at checkout** now looks the same in both
  checkouts. The accepted wallet and card logos (Apple Pay, Google Pay, Visa,
  Mastercard) are rendered beside the option label via the gateway icon, the block
  checkout decodes HTML entities in the title and description instead of printing
  them raw, and the "what happens next" line reflects the **Embedded checkout**
  setting rather than always promising a redirect. Logos and notice text now come
  from one source shared by the classic gateway and the blocks integration, and the
  block script no longer logs to the browser console.

- **Brand logos replaced with the official acceptance marks.** The previous
  `apple-pay.svg`, `google-pay.svg`, `visa.svg` and `mastercard.svg` were placeholders —
  the scheme name set in Arial inside an outlined box. They are now the supplied Apple
  Pay, Google Pay, Visa and MasterCard marks, each trimmed and centred on one shared
  260×120 chip (a 130×60 artboard at 2×, covering 3.75× device pixel ratio at the
  largest display size), so a single CSS height serves the whole strip and the per-logo
  Mastercard exception is gone. Palette-encoded PNGs, roughly 3 KB each.

### Changed

- The default **Title** is now the short "Credit card or wallet" — the brand logos
  carry the scheme names. Stores that saved the old scheme-list title keep it; shorten
  it in the gateway settings to avoid repeating what the logos already show.

### Added

- **Embedded checkout (iframe)** — a new setting loads the hosted GetPayIn checkout inside an iframe on the order-pay page instead of redirecting away from the store. One-off payments only; the flag (`iframe=1`) is sent in the init request body so the server bakes it into the signed checkout URL. On completion the checkout posts a signed `paylink_payment` message that moves the shopper to the order-received (success) or pay (retry) page. Subscriptions always redirect, and the integration Origin must exactly match the store URL.

## [1.1.0]

### Added

- Migrated to the GetPayIn **v2** integration API.
- **Payment action** setting: capture immediately, or authorize (hold) and capture later from the dashboard.
- Fixed **installments** (2–24) on the hosted checkout.
- **WooCommerce Subscriptions** support — recurring billing driven by GetPayIn's schedule, with webhook-recorded renewals and two-way cancel / pause / resume sync between the subscription and the mandate.
- Per-request **return & webhook URLs** (new **Callback URLs** setting), removing the dashboard-configuration requirement.
- An **Idempotency-Key** on checkout creation, so a retried order never duplicates an invoice.
- The order screen now shows the subscription **mandate id** and status.

### Fixed

- **Callback signature verification** now matches the server contract exactly — the ordered field subset, with the signature read from the payload body rather than a (non-existent) header. Previously, valid webhooks and returns could be rejected.

### Changed

- Checkout requests now carry `payment_mode` and installment fields; the signed field order tracks the v2 endpoint.

## [1.0.1]

### Fixed

- Customer return handler now fails closed when the signature is missing or invalid.
- Webhook handler refuses requests when the Hash Token is unset, and rejects non-POST methods.
- Text-domain inconsistencies corrected and output escaping added.

### Changed

- HPOS-friendly order lookup via `meta_query`.

### Removed

- Publicly accessible diagnostic scripts.
- The non-functional refund stub.

### Security

- Sensitive fields redacted from debug logs.

## [1.0.0]

### Added

- Initial release.
