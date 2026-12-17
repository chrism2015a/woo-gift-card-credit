<?php
// Reproduction 4: guest, order assembled without fee kind breakdown, repeated settle.
require __DIR__ . '/_gcc_harness_tmp.inc';

echo "\n\n=== GUEST / NO-KIND / DOUBLE-SETTLE REPRO ===\n";

// Case A: guest settles, then process_payment runs twice (double submit / block retry).
gcc_reset();
$card = gcc_make_card( 50.0 );
WC()->cart->goods_total = 2.00;
WC()->cart->add_fee( 'Shipping', 1.80 );
\GCC\Cart::load_code_from_request( $card->code );
$order = gcc_order_from_cart( 0 );
$gw = new \GCC\Gateways\Gateway();
$r1 = $gw->process_payment( $order->get_id() );
$f1 = \GCC\Card::get( $card->id );
echo "A) after 1st settle: balance={$f1->balance} status={$f1->status}\n";
$r2 = $gw->process_payment( $order->get_id() );
$f2 = \GCC\Card::get( $card->id );
echo "A) after 2nd settle: balance={$f2->balance} status={$f2->status} result={$r2['result']}\n";

// Case B: order built by hand with a fee line that has NO _gcc_kind meta (admin/direct).
gcc_reset();
$card = gcc_make_card( 50.0 );
WC()->cart->goods_total = 2.00;
WC()->cart->add_fee( 'Shipping', 1.80 );
\GCC\Cart::load_code_from_request( $card->code );

// Build an order manually: copy the cart fee but strip the kind meta, mimicking
// an order assembled outside the cart-sync flow.
$order = new \WC_Order( array( 'user_id' => 0 ) );
foreach ( WC()->cart->get_fees() as $fee ) {
        $item = new \WC_Order_Item_Fee( 'fee', $fee->get_name() );
        $item->set_amount( $fee->amount );
        foreach ( $fee->meta_data as $k => $v ) {
                if ( '_gcc_kind' === $k || '_gcc_card_id' === $k ) { continue; }
                $item->add_meta_data( $k, $v );
        }
        $order->add_item( $item );
}
$order->set_total( WC()->cart->get_total( 'edit' ) );
$order->save();
\GCC\Cart::capture_redemption( $order->get_id(), array(), $order );
echo "B) captured _gcc_card_amount=" . $order->get_meta( '_gcc_card_amount' ) . "\n";
$gw = new \GCC\Gateways\Gateway();
$rb = $gw->process_payment( $order->get_id() );
$fb = \GCC\Card::get( $card->id );
echo "B) after settle: balance={$fb->balance} status={$fb->status} result={$rb['result']}\n";

// Case C: settle() called directly with the card's WHOLE balance (the old bug shape).
gcc_reset();
$card = gcc_make_card( 50.0 );
WC()->cart->goods_total = 2.00;
\GCC\Cart::load_code_from_request( $card->code );
$order = gcc_order_from_cart( 0 );
// Force a settle that tries to take 50 (whole balance) — what a buggy caller might do.
\GCC\Wallet::settle( $order, 50.0, 0.0 );
$fc = \GCC\Card::get( $card->id );
echo "C) after forced full settle: balance={$fc->balance} status={$fc->status}\n";