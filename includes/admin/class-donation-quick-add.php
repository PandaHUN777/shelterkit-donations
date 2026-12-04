<?php
/**
 * Donation Quick Add: enter one or more donations received by mail, in
 * person or at an event, on one screen.
 *
 * Reached from a Quick Add button beside Add New on the Donations list. Each
 * donation is created with the same ability checkout uses, so it counts
 * toward the donor's lifetime giving, its fund and its campaign, and appears
 * in the reports. No WooCommerce order is created. The donor is emailed a
 * receipt only when staff tick it.
 *
 * A donation may have no donor named: cash from a donation jar, or a gift
 * whose giver left no name. It is filed under the shared Anonymous donor
 * record, as imports file such gifts.
 *
 * @package Starter_Shelter
 * @subpackage Admin
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Core\Allocations;
use Starter_Shelter\Helpers;

/**
 * The Donation Quick Add screen.
 */
final class Donation_Quick_Add extends Quick_Add {

	public const PAGE               = 'shelterkit-donations-quick-add-donations';
	protected const NONCE           = 'skdon_quick_add_donations';
	protected const POST_TYPE       = 'skdon_donation';
	protected const ALLOWS_NO_DONOR = true;

	/** The dedication's limit, as the donation's schema sets it. */
	private const DEDICATION_MAX = 500;

	// ─── Words ─────────────────────────────────────────────────────

	/**
	 * The screen's heading.
	 */
	protected static function title(): string {
		return __( 'Quick Add Donations', 'shelterkit-donations' );
	}

	protected static function list_label(): string {
		return __( 'All Donations', 'shelterkit-donations' );
	}

	protected static function intro(): string {
		return __( 'For donations received by mail, in person or at an event. Each one counts toward the donor\'s lifetime giving, its fund and its campaign, as a gift made online does. No one is emailed unless you tick it.', 'shelterkit-donations' );
	}

	protected static function add_row_label(): string {
		return __( '+ Add another donation', 'shelterkit-donations' );
	}

	protected static function submit_label(): string {
		return __( 'Add donations', 'shelterkit-donations' );
	}

	protected static function empty_message(): string {
		return __( 'Enter at least one donation.', 'shelterkit-donations' );
	}

	protected static function no_permission_message(): string {
		return __( 'You do not have permission to add donations.', 'shelterkit-donations' );
	}

	protected static function row_legend(): string {
		/* translators: %s: the donation's number on this screen. */
		return __( 'Donation %s', 'shelterkit-donations' );
	}

	protected static function anonymous_label(): string {
		return __( 'The donor asked to give anonymously', 'shelterkit-donations' );
	}

	protected static function added_message( int $count ): string {
		/* translators: %d: number of donations added. */
		return sprintf( _n( 'Added %d donation.', 'Added %d donations.', $count, 'shelterkit-donations' ), $count );
	}

	protected static function failed_message( array $result ): string {
		return sprintf(
			/* translators: 1: amount; 2: why it failed. */
			__( 'The donation of %1$s wasn\'t added: %2$s', 'shelterkit-donations' ),
			Helpers\format_currency( (float) $result['amount'] ),
			$result['error'] ?? ''
		);
	}

	/**
	 * "$25.00 to the General Fund, from Pat Alpha (new donor). Receipt
	 * emailed.", with the reason when the receipt wasn't sent.
	 *
	 * @param array $result A row's result.
	 */
	protected static function describe( array $result ): string {
		if ( ! empty( $result['no_donor'] ) ) {
			$text = sprintf(
				/* translators: 1: amount; 2: the fund's name. */
				__( '%1$s to %2$s, with no donor named', 'shelterkit-donations' ),
				Helpers\format_currency( (float) $result['amount'] ),
				$result['fund']
			);
		} else {
			$text = sprintf(
				/* translators: 1: amount; 2: the fund's name; 3: donor's name. */
				__( '%1$s to %2$s, from %3$s', 'shelterkit-donations' ),
				Helpers\format_currency( (float) $result['amount'] ),
				$result['fund'],
				$result['donor_name'] ?? ''
			);
			// Not for a gift with no donor named: the first one creates the
			// shared Anonymous record, which isn't a donor staff entered.
			if ( ! empty( $result['donor_created'] ) ) {
				$text .= ' ' . __( '(new donor)', 'shelterkit-donations' );
			}
		}

		/* translators: %s: why it wasn't sent. */
		$not_sent = __( 'Receipt not sent: %s', 'shelterkit-donations' );
		return implode( ' ', array_filter( [
			$text . '.',
			self::email_outcome( $result, 'donor_email', __( 'Receipt emailed.', 'shelterkit-donations' ), $not_sent ),
		] ) );
	}

	// ─── A donation's fields ───────────────────────────────────────

	/**
	 * This screen's own fields in a new row, as they start.
	 */
	protected static function blank_fields(): array {
		return [
			'allocation' => self::default_fund(),
			'dedication' => '',
		];
	}

	protected static function parse_fields( array $r ): array {
		return [
			'allocation' => sanitize_key( self::text_field( $r, 'allocation' ) ),
			'dedication' => sanitize_textarea_field( self::text_field( $r, 'dedication' ) ),
		];
	}

	protected static function has_entries( array $row ): bool {
		return '' !== $row['amount'] || '' !== $row['dedication'];
	}

	protected static function validate_fields( array $row, array $errors ): array {
		$own = [];

		$amount = self::parse_amount( $row['amount'] );
		if ( null === $amount || $amount <= 0 ) {
			$own['amount'] = __( 'Enter an amount greater than zero.', 'shelterkit-donations' );
		}

		if ( ! Allocations::is_active( $row['allocation'] ) ) {
			$own['allocation'] = __( 'Choose a fund from the list.', 'shelterkit-donations' );
		}

		if ( mb_strlen( $row['dedication'] ) > self::DEDICATION_MAX ) {
			$own['dedication'] = sprintf(
				/* translators: %d: the most characters a dedication can have. */
				__( 'Keep the dedication to %d characters.', 'shelterkit-donations' ),
				self::DEDICATION_MAX
			);
		}

		if ( $row['email_donor'] ) {
			if ( $row['no_donor'] ) {
				$own['email_donor'] = __( 'A gift with no donor named has no one to send a receipt to. Untick “Email the donor a receipt”.', 'shelterkit-donations' );
			} elseif ( ! isset( $errors['donor_id'] ) && ! is_email( self::donor_email( $row ) ) ) {
				$own['email_donor'] = __( 'This donor has no email address. Add one, or untick “Email the donor a receipt”.', 'shelterkit-donations' );
			}
		}

		return $own;
	}

	protected static function result_base( array $row ): array {
		return [
			'amount' => (float) self::parse_amount( $row['amount'] ),
			'fund'   => Allocations::active()[ $row['allocation'] ] ?? $row['allocation'],
		];
	}

	protected static function create_record( array $row, int $donor_id ): array|\WP_Error {
		$input = [
			'donor_id'      => $donor_id,
			'amount'        => (float) self::parse_amount( $row['amount'] ),
			'allocation'    => $row['allocation'],
			// A gift with no donor named is anonymous whatever the box says.
			'is_anonymous'  => $row['no_donor'] || $row['is_anonymous'],
			'donation_date' => self::received_at( $row ),
		];
		if ( '' !== $row['donor_name'] && 0 === $row['donor_id'] && ! $row['no_donor'] ) {
			$input['donor_name'] = $row['donor_name'];
		}
		if ( '' !== $row['dedication'] ) {
			$input['dedication'] = $row['dedication'];
		}
		if ( $row['campaign_id'] > 0 ) {
			$input['campaign_id'] = $row['campaign_id'];
		}

		$created = self::run_ability( 'shelter-donations/create', $input );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return [
			'record_id'   => (int) $created['donation_id'],
			'donation_id' => (int) $created['donation_id'],
		];
	}

	protected static function send_emails( array $row, array $result ): array {
		if ( ! $row['email_donor'] ) {
			return [];
		}
		$outcome = Helpers\send_donation_receipt( $result['donation_id'] );
		return [ 'donor_email' => true === $outcome ? true : $outcome->get_error_message() ];
	}

	// ─── Rendering ─────────────────────────────────────────────────

	/**
	 * This screen's own fields in a row, after the donor's.
	 *
	 * @param string $i      Row index, or __INDEX__ in the template.
	 * @param array  $row    Its values.
	 * @param array  $errors Its errors, by field.
	 */
	protected static function render_fields( string $i, array $row, array $errors ): void {
		[ $name, , $error, $invalid ] = self::field_helpers( $i, $errors );
		$funds = Allocations::active();

		self::render_received(
			$i,
			$row,
			$errors,
			__( 'Amount', 'shelterkit-donations' ),
			__( 'Date received', 'shelterkit-donations' ),
			static function () use ( $name, $error, $invalid, $row, $funds ): void {
				?>
				<label><?php esc_html_e( 'Fund', 'shelterkit-donations' ); ?>
					<select name="<?php echo esc_attr( $name( 'allocation' ) ); ?>"<?php $invalid( 'allocation' ); ?>>
						<?php foreach ( $funds as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $row['allocation'], (string) $slug ); ?>><?php echo esc_html( (string) $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php $error( 'allocation' ); ?>
				</label>
				<?php
			}
		);
		?>
		<div class="sd-qa-section">
			<label class="sd-qa-block"><?php esc_html_e( 'Dedication (optional)', 'shelterkit-donations' ); ?>
				<textarea name="<?php echo esc_attr( $name( 'dedication' ) ); ?>" rows="2" maxlength="<?php echo esc_attr( (string) self::DEDICATION_MAX ); ?>"<?php $invalid( 'dedication' ); ?>><?php echo esc_textarea( $row['dedication'] ); ?></textarea>
				<?php $error( 'dedication' ); ?>
			</label>
		</div>
		<?php
		self::render_email_donor( $i, $row, $errors, __( 'Email the donor a receipt', 'shelterkit-donations' ) );
	}

	// ─── Choices ───────────────────────────────────────────────────

	/**
	 * The fund a new row starts on: the General Fund when the shelter has
	 * one, otherwise the first fund listed.
	 */
	private static function default_fund(): string {
		$funds = Allocations::active();
		if ( isset( $funds['general-fund'] ) ) {
			return 'general-fund';
		}
		return (string) ( array_key_first( $funds ) ?? '' );
	}
}
