<?php
/**
 * Admin screen: gift card list, issue and adjust.
 *
 * @package GCC
 */

namespace GCC\Admin;

use GCC\Card;
use GCC\Ledger;
use GCC\Settings;
use GCC\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the "All Cards" table and its actions.
 */
class Cards_Screen {

	/**
	 * Rows per page.
	 *
	 * @var int
	 */
	const PER_PAGE = 30;

	/**
	 * Render the screen.
	 */
	public static function render() {
		self::maybe_notice();

		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$type   = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification
		
		$rows   = self::query( $status, $type, $search, $paged );

		$total  = self::count( $status, $type, $search );
		$pages  = (int) ceil( $total / self::PER_PAGE );

		?>
		<div class="wrap gcc-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Gift Cards', 'giftcard-credit' ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=gcc-cards&issue=1' ) ); ?>" class="page-title-action">
				<?php esc_html_e( 'Issue a card', 'giftcard-credit' ); ?>
			</a>
			<hr class="wp-header-end">

			<?php if ( isset( $_GET['issue'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification ?>
				<?php self::render_issue_form(); ?>
			<?php endif; ?>

			<form method="get" class="gcc-filter">
				<input type="hidden" name="page" value="gcc-cards">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search code or email…', 'giftcard-credit' ); ?>">
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'giftcard-credit' ); ?></option>
					<?php foreach ( Card::STATUSES as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $status, $option ); ?>>
							<?php echo esc_html( ucfirst( $option ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<select name="type">
					<option value=""><?php esc_html_e( 'All types', 'giftcard-credit' ); ?></option>
					<?php foreach ( Card::TYPES as $option ) : ?>
						<option value="<?php echo esc_attr( $option ); ?>" <?php selected( $type, $option ); ?>>
							<?php echo esc_html( \GCC\Card::type_label( $option ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<button class="button"><?php esc_html_e( 'Filter', 'giftcard-credit' ); ?></button>
			</form>

			<table class="widefat striped gcc-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Code', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Type', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Status', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Balance', 'giftcard-credit' ); ?></th>
						<th class="num"><?php esc_html_e( 'Initial', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Owner', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Recipient', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Expires', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Created', 'giftcard-credit' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'giftcard-credit' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="10"><?php esc_html_e( 'No gift cards found.', 'giftcard-credit' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $rows as $row ) : ?>
							<?php self::render_row( Card::from_row( $row ) ); ?>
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
									'format'  => '',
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
	 * Query cards.
	 *
	 * @param string $status Status filter.
	 * @param string $type   Card type filter.
	 * @param string $search Search term.
	 * @param int    $paged  Page number.
	 * @return array
	 */
	protected static function query( $status, $type, $search, $paged ) {
		global $wpdb;

		$table = Install::cards_table();
		$where = array( '1=1' );
		$vars  = array();

		if ( $status && in_array( $status, Card::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$vars[]  = $status;
		}
		if ( $type && in_array( $type, Card::TYPES, true ) ) {
			$where[] = 'type = %s';
			$vars[]  = $type;
		}

		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(code LIKE %s OR recipient_email LIKE %s OR recipient_name LIKE %s)';
			$vars[]  = $like;
			$vars[]  = $like;
			$vars[]  = $like;
		}

		$clause = implode( ' AND ', $where );
		$offset = ( $paged - 1 ) * self::PER_PAGE;

		$sql = "SELECT * FROM {$table} WHERE {$clause} ORDER BY id DESC LIMIT %d OFFSET %d";
		$vars[] = self::PER_PAGE;
		$vars[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $vars ) );
	}

	/**
	 * Count cards matching the filters.
	 *
	 * @param string $status Status filter.
	 * @param string $type   Card type filter.
	 * @param string $search Search term.
	 * @return int
	 */
	protected static function count( $status, $type, $search ) {
		global $wpdb;

		$table = Install::cards_table();
		$where = array( '1=1' );
		$vars  = array();

		if ( $status && in_array( $status, Card::STATUSES, true ) ) {
			$where[] = 'status = %s';
			$vars[]  = $status;
		}
		if ( $type && in_array( $type, Card::TYPES, true ) ) {
			$where[] = 'type = %s';
			$vars[]  = $type;
		}

		if ( '' !== $search ) {
			$like   = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '(code LIKE %s OR recipient_email LIKE %s OR recipient_name LIKE %s)';
			$vars[]  = $like;
			$vars[]  = $like;
			$vars[]  = $like;
		}

		$clause = implode( ' AND ', $where );

		// phpcs:ignore WordPress.DB.PreparedSQL
		$sql = "SELECT COUNT(*) FROM {$table} WHERE {$clause}";

		return (int) ( $vars ? $wpdb->get_var( $wpdb->prepare( $sql, $vars ) ) : $wpdb->get_var( $sql ) );
	}

	/**
	 * Render one table row.
	 *
	 * @param Card $card Card.
	 */
	protected static function render_row( Card $card ) {
		$user = $card->user_id ? get_userdata( $card->user_id ) : null;
		?>
		<tr>
			<td><code class="gcc-code"><?php echo esc_html( $card->code ); ?></code></td>
			<td><?php echo esc_html( Card::type_label( $card->type ) ); ?></td>
			<td><span class="gcc-status gcc-status-<?php echo esc_attr( $card->status ); ?>"><?php echo esc_html( ucfirst( $card->status ) ); ?></span></td>
			<td class="num"><?php echo wp_kses_post( $card->format_amount( $card->balance ) ); ?></td>
			<td class="num"><?php echo wp_kses_post( $card->format_amount( $card->initial_amount ) ); ?></td>
			<td>
				<?php if ( $user ) : ?>
					<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $user->ID ) ); ?>"><?php echo esc_html( $user->display_name ); ?></a>
				<?php else : ?>
					<em><?php esc_html_e( 'Unassigned', 'giftcard-credit' ); ?></em>
				<?php endif; ?>
			</td>
			<td>
				<?php echo esc_html( trim( $card->recipient_name . ' ' . $card->recipient_email ) ); ?>
			</td>
			<td><?php echo $card->expires_at ? esc_html( wc_format_datetime( $card->expires_at ) ) : '&mdash;'; // phpcs:ignore WordPress.Security.EscapeOutput ?></td>
			<td><?php echo esc_html( wc_format_datetime( $card->created_at ) ); ?></td>
			<td class="gcc-row-actions">
				<button type="button" class="button-small gcc-toggle-adjust" data-card="<?php echo esc_attr( $card->id ); ?>">
					<?php esc_html_e( 'Adjust', 'giftcard-credit' ); ?>
				</button>
				<div class="gcc-adjust-form" id="gcc-adjust-<?php echo esc_attr( $card->id ); ?>" hidden>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'gcc_adjust_card' ); ?>
						<input type="hidden" name="action" value="gcc_adjust_card">
						<input type="hidden" name="card_id" value="<?php echo esc_attr( $card->id ); ?>">
						<input type="text" name="delta" placeholder="<?php esc_attr_e( 'e.g. -10 or 25', 'giftcard-credit' ); ?>" size="8">
						<input type="text" name="notes" placeholder="<?php esc_attr_e( 'Reason', 'giftcard-credit' ); ?>">
						<button class="button button-primary"><?php esc_html_e( 'Apply', 'giftcard-credit' ); ?></button>
					</form>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the issue form.
	 */
	protected static function render_issue_form() {
		$amount = Settings::get( 'default_card_amount' );
		$type   = Settings::get( 'card_type' );
		?>
		<div class="gcc-issue-form">
			<h2><?php esc_html_e( 'Issue a gift card', 'giftcard-credit' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'gcc_issue_card' ); ?>
				<input type="hidden" name="action" value="gcc_issue_card">

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="gcc-amount"><?php esc_html_e( 'Amount', 'giftcard-credit' ); ?></label></th>
						<td><input type="number" step="0.01" min="0.01" name="amount" id="gcc-amount" value="<?php echo esc_attr( $amount ); ?>" class="small-text" required></td>
					</tr>
					<tr>
						<th scope="row"><label for="gcc-type"><?php esc_html_e( 'Card type', 'giftcard-credit' ); ?></label></th>
						<td>
							<select name="card_type" id="gcc-type">
								<?php foreach ( Card::type_choices() as $value => $label ) : ?>
									<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $type ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="gcc-email"><?php esc_html_e( 'Recipient email', 'giftcard-credit' ); ?></label></th>
						<td><input type="email" name="recipient_email" id="gcc-email" value="" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gcc-name"><?php esc_html_e( 'Recipient name', 'giftcard-credit' ); ?></label></th>
						<td><input type="text" name="recipient_name" id="gcc-name" value="" class="regular-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="gcc-notes"><?php esc_html_e( 'Internal note', 'giftcard-credit' ); ?></label></th>
						<td><input type="text" name="notes" id="gcc-notes" value="" class="large-text"></td>
					</tr>
				</table>

				<?php submit_button( __( 'Issue card', 'giftcard-credit' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Print a success notice from a redirect flag.
	 */
	protected static function maybe_notice() {
		Redirect::notice( 'gcc_issued', __( 'Gift card {code} created.', 'giftcard-credit' ) );
		Redirect::notice( 'gcc_adjusted', __( 'Balance updated for {code}.', 'giftcard-credit' ) );
	}
}