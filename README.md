# Gift Card & Store Credit for WooCommerce

Sells gift cards and redeems them at WooCommerce checkout, taking only the amount the order actually spends and **keeping the rest of the balance on the card** for the next purchase. Shoppers can also move a card's balance to store credit on their account.

Requires WordPress 6.4+ and WooCommerce 7.0+. Tested against WooCommerce 11.3.

## What it does

**Buying a gift card** — mark any product as a gift card, customers buy it like normal product, a unique code is generated on order completion, and the code is emailed to the buyer or a named recipient.

**Redeeming** — a shopper enters a code at checkout (or picks from cards already on their account). The value is applied as a discount. Cards can be part-spent, combined up to a configurable limit, and stacked with store credit.

**The balance stays on the card** — this is the core behaviour. If a $100 card pays for a $60 order, the card drops to $40 and stays active for the shopper's next order. Only the amount the order actually spent leaves the card. Shoppers who prefer one balance can explicitly move a card's remainder into store credit from their account ("Move to store credit"); nothing is converted automatically.

**Checkout shows the balance due** — once the cards and store credit on the order are applied, checkout shows how much was applied and the balance still due, so shoppers know exactly what is left to pay by another method (or that nothing is).

**Refunds reverse cleanly** — cancelling or refunding an order puts the spent amount back on the card.

## Registered as a WooCommerce payment method

A gift card is not just a cart discount — it is a real payment method, registered in the two places WooCommerce looks for one:

| Registration | What it enables | Where |
| --- | --- | --- |
| `woocommerce_payment_gateways` filter | Classic checkout, the order-pay page, refunds, and the gateway's own settings under **WooCommerce → Settings → Payments** | `Plugin::add_gateway()` |
| Blocks `PaymentMethodRegistry` | The block-based Cart and Checkout, which render payment methods from their own JavaScript registry and never see `woocommerce_payment_gateways` | `Blocks::register_payment_method()` + `assets/js/blocks/giftcard.js` |

Both must be present. Missing the second one is the classic "the gift card works everywhere except the block checkout" symptom, because the gateway is silently absent there with no error.

The gateway id is `Gateway::GATEWAY_ID` (`gcc_giftcard`). It keys the order's `_payment_method`, the gateway settings option and the block integration name, so it must not change once released.

**Gift Cards → Settings** shows a registration status notice: if either registration is missing it says so instead of leaving you to guess why checkout has no gift card option.

## How the money is tracked

Two separate stores, both backed by custom tables:

| Table | Purpose |
| --- | --- |
| `wp_gcc_gift_cards` | One row per card: code, owner, initial amount, remaining balance, status, expiry |
| `wp_gcc_store_credit` | One row per user: their spendable credit balance |
| `wp_gcc_ledger` | Append-only record of every movement |

The ledger is never updated or deleted. Balances are derived from it, so if a balance is ever disputed you can reconstruct exactly what happened and when. Entry types are `issued`, `redeemed`, `refunded`, `adjusted`, `expired`, `credit_granted`, `credit_used` and `credit_expired`.

Rounding uses `wc_get_rounding_precision()` throughout, so amounts agree with the rest of WooCommerce rather than drifting by a cent.

## Installation

1. Upload the `woo-gift-card-credit` folder to `wp-content/plugins/`.
2. Activate the plugin.
3. Go to **Gift Cards → Settings**.

To make a product sellable as a gift card, edit the product and tick *Mark as gift card*.

## Shortcodes

| Shortcode | Shows |
| --- | --- |
| `[gcc_balance]` | The shopper's available balance, split into cards vs. credit |
| `[gcc_redeem_form]` | A code entry form |
| `[gcc_my_cards]` | The logged-in shopper's unused cards |

## Hooks

```php
// Stop a code being accepted, e.g. block a promotional prefix.
add_filter( 'gcc_code_is_acceptable', '__return_false', 10, 2 );

// Change the available character sets.
add_filter( 'gcc_code_alphabets', function ( $alphabets ) {
    $alphabets['digits'] = '0123456789';
    return $alphabets;
} );

// React to credit landing on an account.
add_action( 'gcc_credit_added', function ( $balance, $amount, $user_id, $args ) {
    // ...
}, 10, 4 );

// Purge all data on uninstall (off by default).
add_filter( 'gcc_purge_data_on_uninstall', '__return_true' );
```

Uninstalling leaves the data in place unless you opt in, so a mistaken deactivation does not destroy balances.

## Template overrides

Copy any file from `templates/` into `yourtheme/giftcard-credit/` to customise it.

## Releasing

Version numbers follow `major.minor.patch`:

| Change | Bump | Example |
| --- | --- | --- |
| Bug fix or small change | patch → `x.x.N` | `1.0.0` → `1.0.1` |
| New feature, backwards compatible | minor → `x.N.0` | `1.0.1` → `1.1.0` |
| Breaking change | major → `N.0.0` | `1.1.0` → `2.0.0` |

Every release moves all three version locations together — the `Version:` header and the `GCC_VERSION` constant in `giftcard-credit.php`, and the `Stable tag:` line in `readme.txt`. Never edit them by hand: `bin/release.sh` rewrites all three, prepends the notes to the `== Changelog ==` section of `readme.txt`, commits, tags, pushes and publishes a GitHub release. It refuses to move backwards or to ship a half-bumped version.

```bash
./bin/release.sh 1.0.1 "Fix duplicate redemption on checkout reload"
./bin/release.sh 1.1.0 --notes-file notes.md   # multi-line notes
```