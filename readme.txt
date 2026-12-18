=== Gift Card & Store Credit for WooCommerce ===
Contributors: chrism2015a
Tags: woocommerce, gift card, gift cards, store credit, wallet
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.11.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell gift cards and redeem them at WooCommerce checkout, taking only what the order spends and keeping the rest of the balance on the card. Shoppers can also move a card's balance to store credit.

== Description ==

Gift Card & Store Credit lets you sell gift cards and lets customers spend them at checkout. Only the amount an order actually spends leaves the card; the rest of the balance stays on the card, available on their next purchase. Checkout shows the balance still due after the gift cards and store credit have been applied. Customers who prefer a single balance can move a card's balance into store credit on their account.

= Features =

* Sell gift cards as ordinary WooCommerce products
* Unique, readable gift card codes with a configurable character set
* Registered as a WooCommerce payment method: works on the classic checkout, the block checkout and the order-pay page
* Redeem at checkout by code, or from cards already on the account
* "Apply this card" links: redeem a card straight from the URL (`?code=GC-…`) on the cart, checkout or order-pay page
* Part-spend a card and combine several cards on one order
* Pay with a card as a payment method, even when it covers the whole order
* Only the order's share is spent; the rest of the balance stays on the card
* Checkout shows the balance due after the gift cards and store credit are applied
* Shoppers can move a card's balance to store credit from their account
* Store credit can also be granted or adjusted manually by an admin
* Full refund support that reverses cards and credit correctly
* Append-only ledger recording every balance movement
* Optional expiry dates with a daily expiry job
* Shortcodes for balance display, a redeem form and "my cards"
* Works with High-Performance Order Storage (HPOS)

= Shortcodes =

`[gcc_balance]` shows the shopper's available balance.
`[gcc_redeem_form]` shows a code entry form.
`[gcc_my_cards]` lists the shopper's unused cards.

== Installation ==

1. Upload the `woo-gift-card-credit` folder to `wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Open Gift Cards → Settings to configure code format and rules.
4. Edit a product and tick "Mark as gift card" to make it sellable.

== Frequently Asked Questions ==

= What happens to the leftover balance on a partially used card? =

It stays on the card, ready for the shopper's next purchase. If they prefer a single balance, they can move the card's balance to store credit from their account ("Move to store credit").

= Can customers use store credit without an account? =

Only if you allow guest redemption in the settings. By default store credit requires a logged-in account.

= Is the data deleted when I deactivate the plugin? =

No. Deactivation leaves all tables and balances intact. Data is only removed on uninstall if you explicitly opt in with the `gcc_purge_data_on_uninstall` filter.

= Can I email a gift card with a one-click "apply" link? =

Yes. Append `?code=<the card code>` to your cart or checkout URL (for example `/checkout/?code=GC-XXXX-XXXX-XXXX-XXXX`) and the card is added to the shopper's wallet when the page loads, with a notice confirming it was applied. The code survives the canonical redirect and a page reload will not apply it twice.

= Does it work with HPOS? =

Yes, the plugin declares compatibility with WooCommerce custom order tables.

= Can a customer pay with a gift card that covers the whole order? =

Yes. The "Gift Card / Store Credit" payment method stays available while a card is applied, even when the card has already reduced the cart total to zero, and the order is settled through the gateway. Any unused remainder is kept on the account as store credit.

= Is the gift card a real WooCommerce payment method? =

Yes. It is added to WooCommerce's `woocommerce_payment_gateways` list, so it appears under WooCommerce → Settings → Payments, settles orders, supports refunds and works on the order-pay page. It is also registered with the WooCommerce Blocks `PaymentMethodRegistry`, which is what makes it appear on the block-based Cart and Checkout. Gift Cards → Settings shows a status notice confirming both registrations are live.

== Changelog ==

= 1.11.0 =
Gift cards and store credit now actually come off the order total, and the whole redemption path works the way a real WooCommerce store behaves.

In 1.10.10 and earlier the redemption was a single cart fee added *after* WooCommerce had worked the total out. Real WooCommerce clears that kind of line on every recalculation and does not recalculate when one is added, so in practice gift cards never came off the order total, the "Have a gift card?" box always reported the card could not be applied, and a shopper with a card on their account still saw the gift card payment option — choosing it either failed with a generic error or, if a card was applied, marked the whole order as paid when it was not.

- **Totals:** the redemption now travels inside the `woocommerce_cart_total` filter as separate fee lines — a "Gift card" line and a "Store credit" line — so cards and credit come off the final total, including shipping, with VAT left alone. The cart and checkout show the lines above the total.
- **Taking the balance:** the money leaves the card or the credit balance when the order is paid or put on hold, whichever payment method settled the rest. When the redemption covers the whole order WooCommerce skips the payment step entirely, and a provider confirming the payment later fires the same settlement hooks.
- **Failed or cancelled orders:** no longer add balance back to a card when nothing was taken from it. Cancelling a paid order still returns it.
- **Gift card payment option:** only offered when there is still a balance to pay; when it refuses a payment the shopper now sees the actual reason instead of a generic error.
- **Account cards:** a logged-in customer's own cards are applied automatically, as the checkout notice already promised.
- **Harness:** the WooCommerce stand-in now behaves like WooCommerce (published totals, fee clearing on recalculation), and the suite was extended to cover the new line-based redemption: 184 passed / 0 failed.
= 1.10.10 =
Fixes the generic "There was an error processing your order" message shown when a gift card / store credit payment fails.

WooCommerce only treats `result => 'success'` as a completed payment and only recognises `result => 'failure'` as a failed one. The gateway was returning `result => 'fail'`, which neither checkout frontend understands: classic checkout got no JSON response and fell back to its generic error string, and block checkout (Store API legacy bridge) coerced the unknown status to a failure without a message.

- **Fix:** every gateway failure now returns `result => 'failure'` with a singular `message` key (what the Store API bridge reads) alongside the `messages` list, via a new `failure()` helper.
- **Fix:** an exception escaping `process_payment()` is now logged with its stack trace *and* converted into a proper `'failure'` result with a shopper-visible message, instead of being rethrown — a rethrow reached neither frontend as JSON and produced exactly the generic message shoppers reported.
- **Regression tests added** (2): every failure branch (missing order, no redemption on the order, inflated amount) returns the `'failure'` contract with a specific message; the exception path returns a `'failure'` result instead of rethrowing.
- Suite: 170 → 172 passed / 0 failed.
= 1.10.9 =
Adds a plugin-native "Log checkout failures" toggle so the diagnostic logging works without enabling WooCommerce's own logging.

The 1.10.8 diagnostic logging relied on WooCommerce's logger, which only writes to `wp-content/uploads/wc-logs/` when WooCommerce logging is enabled — and that setting is not always available (some WooCommerce versions/themes hide it). The plugin now controls its own logging.

- **New setting:** `debug_log` (default **on**) under Gift Cards → Settings → Diagnostics → "Log checkout failures". When off, the `capture_redemption` / `process_payment` failure logs are suppressed.
- **Regression tests added** (2): the log can be switched off and back on from settings; the Diagnostics section and debug log field are registered on the settings screen.
- Suite: 154 → 160 passed / 0 failed.
= 1.10.8 =
Adds diagnostic logging to the checkout payment path so a "There was an error processing your order" failure is captured with a stack trace.

A store reported the generic WooCommerce "error processing your order" message on checkout with no checkout log and no fatal recorded, so the underlying exception could not be identified after the fact.

- **Root cause (of the missing diagnosis):** `Cart::capture_redemption()` and `Gateway::process_payment()` let any exception escape unlogged. WooCommerce only writes a checkout log when logging is enabled, so without it the stack trace was lost.
- **Fix:** both methods are now wrapped in a `try`/`catch` that records the exception (message, file, line, full trace, and order context) to the WooCommerce logger under the `gcc-gift-card` source, then rethrows. The next failure will carry a stack trace in `wp-content/uploads/wc-logs/` instead of only the generic message.
- **Regression tests added** (2): a forced `get_items()` failure inside capture and inside payment is logged with the `gcc-gift-card` source and rethrown.
- Suite: 144 → 154 passed / 0 failed.
= 1.10.7 =
Stops a part-used gift card from being drained to "fully used" when the order it is paid on carries no redemption fee.

A shopper spent part of a gift card, then on a later order the card read as fully used even though a healthy balance remained.

- **Root cause:** when an order carried no redemption fee line, `Cart::capture_redemption()` fell back to the static `self::$card_use` / `self::$credit_use` left over from the last cart sync. Those statics describe whichever cart was synced last, so they can be the card's whole balance from an earlier, larger cart. Charging that stale amount drained the card to zero and flipped it to `redeemed`.
- **Fix:** the fallback is now clamped to what the order can actually absorb — its total plus any non-gift-card fee lines it carries (shipping, gift wrap) — via a new `Cart::other_fee_total()` helper. The recorded fee total is no longer inflated to match the stale amount, so the gateway's ceiling check stays honest.
- **Regression test added** ("A stale wallet amount never drains the card on an order without the fee"): a £50 card is synced against a £50 cart, then an order worth £2 with no fee line is captured and settled; the capture is clamped to £2, the card keeps £48 and stays `active`.
- Suite: 139 → 144 passed / 0 failed.
= 1.10.6 =
Fixes a partially-used gift card reading as "fully used" on a later visit.

A shopper spent £3.80 of a £50 gift card on one order, then came back to spend the rest. The second attempt reported the card as fully used even though a healthy balance remained.

- **Settlement now takes only the fee the order actually carried.** `Wallet::settle()` charges each card the amount the capture earmarked for it (`captured_card_spend()`), never the card's whole balance, so a part-used card keeps its remainder instead of being drained to zero and flipped to `redeemed`.
- **Regression test added** ("A part-used card stays redeemable on a later visit"): a £50 card pays a £3.80 order, then — on a fresh cart and a new order in the same database — applies again and settles £12, leaving £34.20 and staying `active`.
- Suite: 139 passed / 0 failed (up from 131).
= 1.10.5 =
- **Tests: covered the gift-card product / order-completion flow.** `Orders::issue_for_order()` (which mints a card when an order containing a gift-card product completes) had no test coverage. Added a `WC_Product` fake and `wc_get_product()` to the harness, plus three regression tests: a gift-card product with quantity 2 issues two cards on completion, a plain product issues none, and the admin save persists the gift-card product flags.
- **Fixed a latent bug in the test harness.** The `code_exists()` SQL shape matcher in `verify_all.php` was missing the inner `REPLACE()` replacement argument, so any card-code uniqueness check against a non-empty table silently matched every row. This blocked multi-card generation in tests; the matcher now mirrors the real query.
- **Tests:** suite now 131 passed / 0 failed (up from 105).

= 1.10.4 =
- **Fixed a gift card being marked fully used after a repeated settlement.** On the block checkout (and on any double submit) `process_payment()` can run more than once for the same order. The second run re-entered `Wallet::settle()` and took from the card again, so a £50 card spent on a £3.80 order lost its £46.20 remainder and read as "fully used" on the next attempt. Settlement is now idempotent: a `_gcc_settled` order meta flag makes a repeated settle a no-op, mirroring the existing `_gcc_restored` refund guard.
- **Tests:** added a regression test that settles the same order twice and asserts the card keeps its £46.20 balance, stays active and redeemable. Suite: 105 passed / 0 failed.
= 1.10.3 =
- **Fixed a misleading "applied" notice on URL redemptions.** A `?code=GC-…` link could be accepted by the wallet while the order stayed untouched (e.g. when the cart total is zero at sync time, such as buying a gift card itself), yet checkout still said *"Gift card … applied to your order."* while the total remained full price. `Cart::load_code_from_request()` now verifies the redemption fee actually landed on the cart — mirroring the existing AJAX guard — and otherwise drops the code and reports that the card could not be applied.
- **Tests:** added a regression test asserting a URL redemption that cannot land a fee reports an error, leaves no fee on the cart, and does not silently keep the card in the wallet. Suite: 100 passed / 0 failed.
= 1.10.2 =
- Fix: fatal error on checkout when a third-party plugin replaces cart fee items with plain objects — `is_gcc_fee()` now reads the fee meta defensively (`method_exists` check) instead of assuming `get_meta()` exists, so checkout no longer dies with "Call to undefined method stdClass::get_meta()".
- Test: new regression test swaps the redemption fee for a `stdClass` and verifies the balance-due line still renders.
= 1.10.1 =
- Fix: the payment-completion order note carried a literal `\u0027` escape instead of an apostrophe; it now reads correctly.
- Harden the remaining-balance guard in the gateway note loop against a missing `remaining` key.
= 1.10.0 =
- New: the checkout page now shows the balance due after the gift cards and store credit have been deducted — how much was applied and what is still left to pay (or £0.00 when the order is fully covered).
- New public helpers `Cart::balance_due()`, `Cart::card_use()`, `Cart::credit_use()` and the `Cart::balance_due_notice()` renderer, hooked into the checkout notice area with a dedicated `gcc-checkout-due` style.
- Suite: 95 checks, including three new tests for the balance-due line (partial, fully covered, and no redemption on the cart).
= 1.9.1 =
- Fix: gateway settlement no longer drains a card's whole balance when the order only spent part of it. A £50 card used on a £3.80 order now settles £3.80 and keeps £46.20 on the card, so the card stays active for the next purchase.
- Settlement takes each card's recorded spend from the order's `_gcc_redemption` capture meta (`Wallet::settle()` + new `captured_card_spend()` helper), clamped to the card's balance; previously it consumed the full balance.
- No store credit is created automatically at settlement any more. Shoppers who prefer a single balance can still move a card's balance to store credit from their account.
- Suite: 86 checks, including a regression test for the partially-used-card settlement.
= 1.9.0 =
- Confirmation balance: the thank-you page and order emails now show the remaining balance on each applied gift card, so shoppers can see what is left after the order.
- New hooks: `woocommerce_email_order_meta` and `woocommerce_order_details_after_order_table` render the card balances via `Cart::confirmation_balance()`.
- Suite: 79 checks covering credit-only checkout end to end, refund, and confirmation rendering.
= 1.8.0 =
Gift cards and store credit now travel through the cart as a single negative fee line instead of hidden fixed-price coupons, so the redemption covers goods *and* shipping/fees in one mechanism.

### Changed
- **Redemption is one negative cart fee, not a coupon.** Applying a card (or store credit) adds a single `Gift card / store credit` fee line whose amount is the whole redemption, capped at the cart total including shipping and other fees. The old hidden `gcc_` fixed-price coupons are gone; the fee carries `_gcc_fee` / `_gcc_amount` meta so the line is identifiable on later recalculations.
- **The order records the redemption.** `capture_redemption()` reads the fee line(s) on the order and stores `_gcc_card_amount`, `_gcc_credit_amount`, the fee total and a `_gcc_redemption` breakdown, so refunds and the gateway check against recorded amounts rather than the post-fee grand total.
- **Gateway ceiling uses the recorded fee.** `process_payment()` validates the charged amount against the larger of the recorded redemption fee and the grand total, so a fully-covered order (a $0 total) no longer trips a false "exceeds the order total" rejection.
- **Settle drains the whole card and banks the remainder.** Settling an order consumes the card's full balance; anything the fee did not spend becomes store credit on the account.

### Fixed
- The redemption fee line is now marked with its `_gcc_fee` meta after the cart hands it back, so `is_gcc_fee()` finds it on the next sync and repeated recalculations stay stable (one fee line, stable amount).
- `verify_all.php` simulation fixes: `LIKE ... ESCAPE` pattern extraction, the `1=1` tautology in `WHERE`, numeric column comparisons, and a `$row->$m[1]` precedence bug that silently dropped rows.

### Tests
- `verify_all.php` rewritten as a self-contained suite (inline WordPress/WooCommerce simulation + the real plugin): **64 passed, 0 failed**.
= 1.7.1 =
Fixes for the "gift card removes itself when it covers the whole order" report, plus two adjacent bugs found while verifying it.

### Fixed
- **The card no longer drops off a fully-covered order.** `do_sync()` runs on `woocommerce_after_calculate_totals`, i.e. after the totals and discounts were already computed, so `get_total('edit')` there returned the *discounted* total. A card covering the whole order looked like a £0 order, the early return fired, and the coupon applied on the previous request was removed — the card flickered off and on as the cart recalculated. The plugin's own coupon discounts are now added back before the total is compared, so the undiscounted order total is what drives the redemption maths.
- **The wallet is recovered inside `do_sync()` itself.** On Store API requests (the block checkout) `woocommerce_init` runs before the session is available, so the old `woocommerce_init`-only restore left the wallet empty and sync cleared the coupons and gave up. `do_sync()` now calls `Wallet::restore_session()` up front, so the wallet is always in step with the session-held codes.
- **`min_order_total` no longer locks every shopper out.** The check refused *every* code whenever a minimum was set, comparing nothing. It now only refuses when the cart total is actually below the minimum.
- **Disabled coupons are reported, not silently swallowed.** `apply_coupon()` refuses when WooCommerce's "Enable the use of coupon codes" setting is off; the plugin previously returned success anyway, telling the shopper the card was applied while the total stayed full price. `apply_card_coupon()` now returns the real result, and the redeem AJAX endpoint reports the failure and rolls the code back instead of claiming success.

### Tests
- New sections 25–28 in `verify_all.php`: full-coverage card survives repeated recalculations, wallet recovered from the session inside `do_sync()`, `min_order_total` accepts above / refuses below the minimum, no coupon lands (and the total stays full price) when coupons are disabled, and store credit + card still combine to zero on one order. 142 assertions pass.
= 1.7.0 =
Gift cards and store credit are now first-class WooCommerce payment methods, and the plugin says so where you can check it.

They already were, functionally — the gateway is added to `woocommerce_payment_gateways` and separately to the Blocks `PaymentMethodRegistry`. What was missing was any way to *see* that, so a store with a broken registration looked exactly like "the gift card is not an option at checkout" with no clue why.

### Added
- `Gateway::GATEWAY_ID` constant (`gcc_giftcard`), so the id that keys the order's `_payment_method`, the gateway settings option and the block integration name lives in one place instead of a string literal in the constructor.
- `Plugin::registration_status()` reports whether each registration is live: the WooCommerce gateway list (classic checkout, order-pay page, refunds) and the Blocks `PaymentMethodRegistry` (block Cart and Checkout, which never reads `woocommerce_payment_gateways`).
- `Blocks::is_registered()` and `Blocks::gateway_id()` for the same question from the block side.
- A registration status notice on **Gift Cards → Settings**: green when both are live, amber with the missing one named when not.
- README section "Registered as a WooCommerce payment method" and a readme.txt FAQ entry documenting the two registrations and why both are required.

### Tests
- New section 24 covers payment method registration: the gateway id constant matches the instance, the gateway class is added to `woocommerce_payment_gateways` (and not added when the gateway is disabled), both registrations report as live, and the settings screen renders the status naming the gateway id. Full suite: **128 passed, 0 failed**.
= 1.6.1 =
### Fixed
- **A gift card that covers the whole order can now be used as the payment method.** Cards already applied to the cart were subtracted from the shopper's spendable balance (so the balance line stops double-counting money that is already being spent), but the gateway's availability check used that same reduced figure. When a card covered the order in full the balance went to zero and the "Gift Card / Store Credit" method disappeared at the exact moment it was needed — the shopper saw no way to pay with the card. Availability now counts applied cards as well as the uncommitted balance.
- `Gateway::is_available()` no longer fatals when `min_order_total` is set and there is no cart object.

### Changed
- Release tooling: `bin/release.sh` keeps the `Version:` header, the `GCC_VERSION` constant and the `Stable tag:` in `readme.txt` in lockstep, and the README's releasing section now documents the versioning contract (`x.x.N` bug fixes, `x.N.0` new features, `N.0.0` breaking changes) and the exact locations that must move together.

### Tests
- New section 23 covers gateway availability end to end: the method is offered while a card is on the account, stays available once the card has driven the cart total to zero, survives the `woocommerce_available_payment_gateways` filter, pays a fully covered order (card drained, remainder kept as store credit), is hidden from a shopper with nothing to spend, and is hidden by `min_order_total`. Full suite: **118 passed, 0 failed**.
= 1.6.0 =
### Added
- **URL redemption ("apply this card" links).** Appending `?code=<card code>` to the cart, checkout or order-pay URL now validates the card and adds it to the shopper's wallet on first load, so emailed gift cards and QR codes can carry a one-click apply link. The page then shows a success or error notice (`Gift card … applied to your order.`) above the wallet/checkout box.
- `Cart::CODE_QUERY_VAR`, `Cart::allow_code_query_arg()` (registers `code` as a public + canonical query var so `redirect_canonical()` stops stripping it), `Cart::maybe_autoload_code()` on `template_redirect`, and `Cart::load_code_from_request()` which performs the redemption and records the outcome.
- Codes already handled during a request are remembered per-request, so a reload or a canonical redirect cannot apply the same card twice.

### Changed
- The URL redemption path now echoes back the code exactly as it was sent rather than the internal normalized form.

### Tests
- New section 22 covers URL redemption end to end: code created with a grouped code, `code` registered as a public/canonical query var, the code surviving the canonical redirect, existing query vars left alone, a messy (`lowercase`, space-separated) `?code=` value normalising to the stored card, session persistence, reload idempotency, the shopper-facing success notice, unknown codes refused, another account's card refused, the linked card reducing the cart total, and no redemption when `?code=` is absent. Full suite: **110 passed, 0 failed**.
= 1.5.1 =
### Fixed
- The cart and checkout totals now label a gift card / store credit redemption as "Gift card" or "Store credit" instead of the raw hidden coupon code (`Coupon: gcc_xxxxx`), so the shopper can clearly see their gift card was accepted and how much it covered.
- Removed the misleading "[Remove]" link from the gift card / store credit line in the cart and checkout totals. Removal is handled by the wallet UI; removing the hidden coupon directly would not refund the card and would leave the wallet out of sync.

### Tests
- Added regression tests for the cart/checkout coupon labelling and the misleading remove link. Full suite: 96 passed, 0 failed.

= 1.5.0 =
### Fixed
- Gift card and store credit are now actually charged at checkout. Previously `Cart::capture_redemption()` clamped the recorded card amount to the order's *post-discount* grand total, even though the card/credit had already been applied to the cart as hidden coupons that reduced that total. This broke the two most common cases: a card that fully covered the order (leftover → $0 total → card clamped to $0, gateway saw "nothing applied") and a card-plus-credit order on a larger cart (card+credit summed above the remaining total, gateway rejected with "The gift card amount exceeds the order total").
- The gateway's total-overrun check now compares the charged amount against the order's discount total (with the grand total as a floor for hand-built orders), so legitimate partial and full-coverage redemptions go through.

### Added
- Storefront wallet management: a new "Gift cards & credit" tab in the WooCommerce My Account area (and a `[gcc_account]` shortcode) that lists the shopper's cards, shows their store credit balance, and lets a customer move a gift card's balance into store credit with one click.
- `Credit::transfer_from_card()` is now wired to a front-end AJAX action (`gcc_move_to_credit`) with ownership checks, so customers can consolidate a card they are not ready to spend without redeeming it against an order.

### Changed
- Front-end script and styles now enqueue on the My Account wallet endpoint and single product pages too (not just cart and checkout), so the wallet actions and gift options work everywhere they appear.
- Removed the unused `card_is_payment_method` setting and its dead conditional in the gateway payment fields.

### Tests
- Added regression tests for the payment fix (card fully covers order; card plus credit on a larger cart) and the new storefront wallet UI. Full suite: 91 passed, 0 failed.
= 1.4.4 =
- Fix: store credit is no longer silently dropped when a gift card is also applied to the same order. The cart sync now measures credit against the undiscounted total before applying card coupons, so card + credit combine correctly (e.g. $200 cart with a $100 card and $25 credit now totals $75).
= 1.4.3 =
Applied gift cards no longer double-count as spendable balance.

After applying a card at checkout the balance line still claimed the shopper had
the card's full amount available, so the same money appeared both as "applied to
this order" and as spendable balance. The card list also gave no indication of
which card was committed.

- The redeem form now asks "Have a gift card?" for everyone.
- Applied cards are subtracted from the displayed balance; once the order is
  placed any unused remainder returns to the account as store credit.
- Applied cards are marked "Applied to your order" in the wallet list and the
  [gcc_my_cards] table, and styled as committed rather than hidden.
- Removing the card puts its balance back.
= 1.4.2 =
Gift card codes now stay applied through checkout.

The AJAX redeem stored the entered code in a per-request memory array, so the
moment the page reloaded or the checkout form was submitted, the redemption was
gone: the totals ignored the card, the order was taken in full, and it looked
like the code was never used.

- Applied codes are now persisted in the WooCommerce session and restored on
  every request, so cart totals, the order capture, and the checkout UI all
  see the same redemption the shopper built up.
- Codes are always re-validated against the database on restore, so a card that
  expired, was cancelled, or spent elsewhere drops out cleanly.
- Removing a code clears it from the session too, and redeemed codes are
  forgotten once the order completes.
= 1.4.1 =
Gift card and store credit options now appear at checkout for every logged-in customer.

A member whose wallet was empty at page load — no assigned gift cards and no
store credit — was hidden the entire redemption box by an early return in
`Cart::checkout_notice()`, so they had no way to type a card code that was sent
to them but not yet attached to their account, and no way to see spendable
credit.

- The redemption code field now renders for all logged-in customers, even with
  an empty wallet; only the balance line stays hidden when there is nothing to
  show.
- Guests are still gated behind the "allow guest redemption" setting.
= 1.4.0 =
Shows the redemption box and an itemized balance to logged-in customers.

Logged-in customers saw a single blended line — "You have $340.00 available in
gift cards and store credit" — with no way to act on it. The code-entry form was
rendered only for guests, so a member could not redeem a card that had not been
assigned to their account, and the store credit balance was not distinguishable
from gift cards.

- The code field now renders for everyone. Members get "Have another gift card?"
  and can redeem a card that is not in their wallet.
- The balance line itemizes gift cards and store credit separately, and states
  that the amount will be applied to the order.
- A member with an empty wallet still sees no balance line; a guest with guest
  redemption disabled still sees nothing.
= 1.3.2 =
Fixes the Settings page rendering with no fields — just a heading and a Save
button.

`Settings_Screen::register()` builds all five sections and twenty fields, but
nothing ever called it. `Menu::register()` was hooked to `admin_menu`; the
settings registration was not hooked at all, so the Settings API rendered an
empty form. Every gift card setting remained unreachable, including
"Allow guests to redeem unassigned cards".

Adds an `admin_init` hook that calls `Settings_Screen::register()`, plus tests
asserting the hook is wired and that registration produces sections, fields and
the guest checkbox. The existing field tests could not catch this: they call
`register()` directly instead of going through WordPress.
= 1.3.1 =
Restores the missing **Settings** screen in the admin menu.

The Settings submenu was registered with `gcc-settings` as its parent slug, but no
menu in the plugin claims that slug — the only top-level menu is `gcc-cards`.
WordPress silently drops a submenu whose parent does not exist, so the screen
never appeared and every gift card setting was unreachable, including
"Allow guests to redeem unassigned cards".

Changes the parent slug to `gcc-cards` and adds a test asserting every submenu
attaches to the top-level menu, so this cannot regress silently.
= 1.3.0 =
Lets guests redeem gift cards at checkout, and adds the code field they were
missing.

Two related gaps made gift cards unusable for anyone not signed in:

* `redeem_guests` now defaults to on, so a shopper holding a card they were sent
  no longer has to create an account to spend it.
* Checkout now renders the redemption form for guests. The form previously only
  existed as the `[gcc_redeem_form]` shortcode, so a guest with a code had no
  field to type it into — the gateway could be enabled and still be unreachable.

Ownership rules are unchanged and now covered by tests: a guest sees and can
spend only cards that are not tied to an account, a card owned by another
account is refused, and a guest payment never creates or consumes account
credit. Members are not shown the redundant code field.
= 1.2.0 =
Adds support for the block-based Cart and Checkout, where the gift card payment
method was previously invisible.

The block checkout renders payment methods from its own JavaScript registry rather
than from `woocommerce_payment_gateways`, so a gateway that is only registered the
classic way never appears there. Two changes were needed:

* Register a Blocks payment method integration
  (`GCC\Blocks\PaymentMethod`) on `woocommerce_blocks_payment_method_type_registration`,
  exposing the gateway title, description and the shopper's available balance.
* Enqueue `assets/js/blocks/giftcard.js`, which calls
  `wcBlocksRegistry.registerPaymentMethod()` so the option actually renders, showing
  the available balance beneath the method.

Also flips the `cart_checkout_blocks` feature compatibility declaration from
incompatible to compatible, since the plugin now supports the block checkout.

The classic shortcode checkout is unchanged.
= 1.1.3 =
* Fixed an infinite loop that froze checkout for any shopper with a balance. `Cart::sync()`
  cleared and re-applied its own hidden coupon on every totals recalculation, and WooCommerce
  recalculates totals whenever a coupon is applied or removed — so the two triggered each other
  until PHP ran out of memory. This is why the gift card option never appeared on the checkout.
* Fixed a fatal error from calling the non-existent `WC_Coupon::set_individual()`; the setter is
  `set_individual_use()`. It was reached on every auto-applied coupon.
* Gift card and store credit coupons are now reused rather than recreated on each sync, so a card
  keeps its coupon id (and usage history) across cart updates.
= 1.1.2 =
* Fixed store credit being deducted twice on checkout: `process_payment()` drained the
  credit and then `Wallet::settle()` drained it again, so a $50 order against a $100
  balance left $0 instead of $50.
* Fixed credit-only orders being impossible to refund: `Wallet::refund()` returned early
  whenever no gift card had been used, skipping the credit restore entirely.
* Added `Credit::has_balance()` as a public read-only sufficiency check, reusing the same
  tolerance as `subtract()`.
= 1.1.1 =
* Fixed the readme changelog entry running into the previous version heading.
* Fixed the release script exiting silently when invoked from a clean checkout.
= 1.1.0 =
* Added physical and e-gift (digital) card types, selectable per card and per product.
* Added configurable code alphabets, including long random numeric codes.
* Added an optional Luhn check digit to generated codes; codes keep their configured length.
* Added a card type filter and column to the All Cards screen.
* Added a Gift card panel on the product edit screen for the gift card flag and card type.
* Physical cards no longer have their code emailed, since they are posted to the recipient.
* Fixed a fatal error from calling the non-existent wc_format_date() instead of wc_format_datetime().
* Fixed the ledger screen failing to load due to a missing Install import.
* Fixed the product gift card options never being saved or displayed.

= 1.0.0 =
* Initial release.
* Gift card issuance, redemption, store credit and ledger.
