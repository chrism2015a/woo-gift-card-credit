<?php
/**
 * Admin screen: store credit balances.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Credit;
use GCC\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Lists users holding credit and lets admins adjust it.
 */
class Credit_Screen {

	/**
	 * Render the screen.
	 */
	public static function render() {
		\GCC\Admin\Redirect::notice( 'gcc_credit_set', __( 'Store credit updated.', 'giftcard-credit' ) );

		$rows    = self::query();
		$search  = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification

		?>
		<div class="wrap gcc-wrap">
			<h1><?php esc_html_e( 'Store Credit', 'giftcard-credit' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Balances left on customer accounts after a gift card was part-paid, plus any manual credit.', 'giftcard-credit' ); ?></p>

			<form method="get" class="gcc-filter">
				<input type="hidden" name="page" value="gcc-credit">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by name or email…', 'giftcard-credit' ); ?>">
				<button class="button"><?php esc_html_e( 'Search', 'giftcard-credit' ); ?></button>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Customer', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Credit balance', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Unused cards', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Updated', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Adjust', 'giftcard-credit' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="5"><?php esc_html_e( 'No store credit has been issued yet.', 'giftcard-credit' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php
							$user = get_userdata( $row->user_id );
							$cards = Credit::get_cards_for_user( $row->user_id );
							$cards_total = 0.0;

							foreach ( $cards as $card ) {
								$cards_total += $card->get_available();
							}
							?>
							<tr>
								<td>
									<?php if ( $user ) : ?>
										<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $user->ID ) ); ?>">
											<?php echo esc_html( $user->display_name ); ?>
										</a>
										<br><span class="description"><?php echo esc_html( $user->user_email ); ?></span>
									<?php else : ?>
										<?php echo esc_html( '#' . $row->user_id ); ?>
									<?php endif; ?>
								</td>
								<td class="num"><?php echo wp_kses_post( wc_price( $row->balance ) ); ?></td>
								<td class="num"><?php echo wp_kses_post( wc_price( $cards_total ) ); ?></td>
								<td><?php echo esc_html( $row->updated_at ); ?></td>
								<td>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="gcc-inline-form">
										<?php wp_nonce_field( 'gcc_set_credit' ); ?>
										<input type="hidden" name="action" value="gcc_set_credit">
										<input type="hidden" name="user_id" value="<?php echo esc_attr( $row->user_id ); ?>">
										<input type="text" name="delta" placeholder="+10 / -5" size="6" required>
										<input type="text" name="notes" placeholder="<?php esc_attr_e( 'Reason', 'giftcard-credit' ); ?>">
										<button class="button"><?php esc_html_e( 'Apply', 'giftcard-credit' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Query users with a non-zero balance.
	 *
	 * @return array
	 */
	protected static function query() {
		global $wpdb;

		$table = Install::credit_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (array) $wpdb->get_results(
			"SELECT * FROM {$table} WHERE balance != 0 ORDER BY balance DESC, updated_at DESC LIMIT 200"
		);
	}
}