<?php
/**
 * Admin screen: the audit ledger.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Ledger;
use GCC\Card;
use GCC\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Read-only view of every balance movement.
 */
class Ledger_Screen {

	/**
	 * Render the screen.
	 */
	public static function render() {
		$type     = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$card_id  = isset( $_GET['card_id'] ) ? absint( wp_unslash( $_GET['card_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$user_id  = isset( $_GET['user_id'] ) ? absint( wp_unslash( $_GET['user_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$paged    = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification

		$per_page = 50;
		$entries  = Ledger::query(
			array(
				'type'     => $type,
				'card_id'  => $card_id,
				'user_id'  => $user_id,
				'per_page' => $per_page,
				'page'     => $paged,
			)
		);

		$total = self::count( $type, $card_id, $user_id );
		$pages = (int) ceil( $total / $per_page );

		?>
		<div class="wrap gcc-wrap">
			<h1><?php esc_html_e( 'Balance Ledger', 'giftcard-credit' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Every change to a gift card or store credit balance, newest first. Entries are never edited or deleted.', 'giftcard-credit' ); ?></p>

			<form method="get" class="gcc-filter">
				<input type="hidden" name="page" value="gcc-ledger">
				<select name="type">
					<option value=""><?php esc_html_e( 'All types', 'giftcard-credit' ); ?></option>
					<?php foreach ( Ledger::TYPES as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $type, $option ); ?>>
							<?php echo esc_html( Ledger::label( $option ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<input type="number" name="card_id" value="<?php echo esc_attr( $card_id ? $card_id : '' ); ?>" placeholder="<?php esc_attr_e( 'Card ID', 'giftcard-credit' ); ?>" class="small-text">
				<input type="number" name="user_id" value="<?php echo esc_attr( $user_id ? $user_id : '' ); ?>" placeholder="<?php esc_attr_e( 'User ID', 'giftcard-credit' ); ?>" class="small-text">
				<button class="button"><?php esc_html_e( 'Filter', 'giftcard-credit' ); ?></button>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Date', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Type', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Card', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'User', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Amount', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Balance after', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Order', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Notes', 'giftcard-credit' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $entries ) ) : ?>
						<tr><td colspan="8"><?php esc_html_e( 'No ledger entries yet.', 'giftcard-credit' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $entries as $entry ) : ?>
							<tr>
								<td><?php echo esc_html( $entry->created_at ); ?></td>
								<td><?php echo esc_html( Ledger::label( $entry->type ) ); ?></td>
								<td>
									<?php if ( $entry->card_id ) : ?>
										<code><?php echo esc_html( $entry->reference ); ?></code>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $entry->user_id ) : ?>
										<?php
										$user = get_userdata( $entry->user_id );
										echo $user ? esc_html( $user->display_name ) : esc_html( '#' . $entry->user_id );
										?>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td class="num <?php echo (float) $entry->amount < 0 ? 'gcc-negative' : 'gcc-positive'; ?>">
									<?php echo wp_kses_post( wc_price( $entry->amount ) ); ?>
								</td>
								<td class="num"><?php echo wp_kses_post( wc_price( $entry->balance_after ) ); ?></td>
								<td>
									<?php if ( $entry->order_id ) : ?>
										<a href="<?php echo esc_url( admin_url( 'post.php?post=' . $entry->order_id . '&action=edit' ) ); ?>">
											<?php echo esc_html( '#' . $entry->order_id ); ?>
										</a>
									<?php else : ?>
										&mdash;
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $entry->notes ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $pages > 1 ) : ?>
				<div class="tablenav bottom">
					<div class="tablenav-pages">
						<?php
						echo wp_kses_post(
							paginate_links(
								array(
									'base'    => add_query_arg( 'paged', '%#%' ),
									'current' => $paged,
									'total'   => $pages,
								)
							)
						);
						?>
					</div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Count ledger rows matching the filters.
	 *
	 * @param string $type    Type filter.
	 * @param int    $card_id Card filter.
	 * @param int    $user_id User filter.
	 * @return int
	 */
	protected static function count( $type, $card_id, $user_id ) {
		global $wpdb;

		$table = Install::ledger_table();
		$where = array( '1=1' );
		$vars  = array();

		if ( $type && in_array( $type, Ledger::TYPES, true ) ) {
			$where[] = 'type = %s';
			$vars[]  = $type;
		}

		if ( $card_id ) {
			$where[] = 'card_id = %d';
			$vars[]  = $card_id;
		}

		if ( $user_id ) {
			$where[] = 'user_id = %d';
			$vars[]  = $user_id;
		}

		$clause = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL
		$sql = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";

		return (int) ( $vars ? $wpdb->get_var( $wpdb->prepare( $sql, $vars ) ) : $wpdb->get_var( $sql ) );
	}
}