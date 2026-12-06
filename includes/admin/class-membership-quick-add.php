<?php
/**
 * Membership Quick Add: enter one or more memberships paid by mail, in
 * person or at an event, on one screen.
 *
 * Reached from a Quick Add button beside Add New on the Memberships list.
 * Each membership is created with the same ability checkout uses: it starts
 * on the day it was paid and runs a year, counts toward the member's
 * lifetime giving and its campaign, and appears on the members wall unless
 * the member asked otherwise. As at checkout, one paid before the member's
 * current membership of the same type ends renews it, starting the day
 * after (#87). No WooCommerce order is created. The welcome, or for a
 * renewal the renewal thanks, goes only when staff tick it.
 *
 * A member may have no email address: some renew by mail. The screen says
 * so, because neither the welcome nor the renewal reminder can reach them.
 * A business's logo is added afterwards on the membership's own screen.
 *
 * @package Starter_Shelter
 * @subpackage Admin
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Core\Config;
use Starter_Shelter\Helpers;

/**
 * The Membership Quick Add screen.
 */
final class Membership_Quick_Add extends Quick_Add {

	public const PAGE         = 'shelterkit-donations-quick-add-memberships';
	protected const NONCE     = 'skdon_quick_add_memberships';
	protected const POST_TYPE = 'skdon_membership';

	// ─── Words ─────────────────────────────────────────────────────

	/**
	 * The screen's heading.
	 */
	protected static function title(): string {
		return __( 'Quick Add Memberships', 'shelterkit-donations' );
	}

	protected static function list_label(): string {
		return __( 'All Memberships', 'shelterkit-donations' );
	}

	protected static function intro(): string {
		// As long as Settings → General says (#99).
		if ( ! \Starter_Shelter\Core\Membership_Length::memberships_expire() ) {
			return __( 'For memberships paid by mail, in person or at an event. Each one starts on the day it was paid and doesn\'t expire, and counts toward the member\'s lifetime giving, as a membership bought online does. A member who already has one has it replaced by the new one. No one is emailed unless you tick it.', 'shelterkit-donations' );
		}
		return __( 'For memberships paid by mail, in person or at an event. Each one starts on the day it was paid and runs a year, and counts toward the member\'s lifetime giving, as a membership bought online does. A member who pays before their current membership of the same type ends renews it: the new one starts the day after it ends. No one is emailed unless you tick it.', 'shelterkit-donations' );
	}

	protected static function add_row_label(): string {
		return __( '+ Add another membership', 'shelterkit-donations' );
	}

	protected static function submit_label(): string {
		return __( 'Add memberships', 'shelterkit-donations' );
	}

	protected static function empty_message(): string {
		return __( 'Enter at least one membership.', 'shelterkit-donations' );
	}

	protected static function no_permission_message(): string {
		return __( 'You do not have permission to add memberships.', 'shelterkit-donations' );
	}

	protected static function row_legend(): string {
		/* translators: %s: the membership's number on this screen. */
		return __( 'Membership %s', 'shelterkit-donations' );
	}

	protected static function donor_heading(): string {
		return __( 'Member', 'shelterkit-donations' );
	}

	protected static function donor_hint(): string {
		if ( ! \Starter_Shelter\Core\Membership_Length::memberships_expire() ) {
			return __( 'Without an email address, the welcome email can\'t reach them.', 'shelterkit-donations' );
		}
		return __( 'Without an email address, neither the welcome email nor the renewal reminder can reach them.', 'shelterkit-donations' );
	}

	protected static function anonymous_label(): string {
		return __( 'Keep them off the Members Wall', 'shelterkit-donations' );
	}

	protected static function added_message( int $count ): string {
		/* translators: %d: number of memberships added. */
		return sprintf( _n( 'Added %d membership.', 'Added %d memberships.', $count, 'shelterkit-donations' ), $count );
	}

	protected static function failed_message( array $result ): string {
		return sprintf(
			/* translators: 1: membership level; 2: amount; 3: why it failed. */
			__( 'The membership (%1$s, %2$s) wasn\'t added: %3$s', 'shelterkit-donations' ),
			$result['level_label'],
			Helpers\format_currency( (float) $result['amount'] ),
			$result['error'] ?? ''
		);
	}

	/**
	 * "Family Membership for Pat Alpha, $25.00, until December 3, 2027.
	 * Welcome emailed.", with when a renewal starts, the reason when the
	 * email wasn't sent, and a word when no email can reach the member.
	 *
	 * @param array $result A row's result.
	 */
	protected static function describe( array $result ): string {
		$amount  = Helpers\format_currency( (float) $result['amount'] );
		$until   = Helpers\format_date( (string) ( $result['end_date'] ?? '' ) );
		$lasting = Helpers\membership_never_ends( (string) ( $result['end_date'] ?? '' ) );
		if ( $lasting && '' !== ( $result['business_name'] ?? '' ) ) {
			$text = sprintf(
				/* translators: 1: membership level; 2: business's name; 3: member's name; 4: amount. */
				__( '%1$s for %2$s (%3$s), %4$s, not expiring', 'shelterkit-donations' ),
				$result['level_label'],
				$result['business_name'],
				$result['donor_name'] ?? '',
				$amount
			);
		} elseif ( $lasting ) {
			$text = sprintf(
				/* translators: 1: membership level; 2: member's name; 3: amount. */
				__( '%1$s for %2$s, %3$s, not expiring', 'shelterkit-donations' ),
				$result['level_label'],
				$result['donor_name'] ?? '',
				$amount
			);
		} elseif ( '' !== ( $result['business_name'] ?? '' ) ) {
			$text = sprintf(
				/* translators: 1: membership level; 2: business's name; 3: member's name; 4: amount; 5: the day it ends. */
				__( '%1$s for %2$s (%3$s), %4$s, until %5$s', 'shelterkit-donations' ),
				$result['level_label'],
				$result['business_name'],
				$result['donor_name'] ?? '',
				$amount,
				$until
			);
		} else {
			$text = sprintf(
				/* translators: 1: membership level; 2: member's name; 3: amount; 4: the day it ends. */
				__( '%1$s for %2$s, %3$s, until %4$s', 'shelterkit-donations' ),
				$result['level_label'],
				$result['donor_name'] ?? '',
				$amount,
				$until
			);
		}
		if ( ! empty( $result['donor_created'] ) ) {
			$text .= ' ' . __( '(new donor)', 'shelterkit-donations' );
		}

		$parts = [ $text . '.' ];
		if ( ! empty( $result['renews'] ) ) {
			$parts[] = sprintf(
				/* translators: %s: the day the renewal starts. */
				__( 'Renews the current membership, from %s.', 'shelterkit-donations' ),
				Helpers\format_date( (string) ( $result['start_date'] ?? '' ) )
			);
			/* translators: %s: why it wasn't sent. */
			$not_sent = __( 'Renewal thanks not sent: %s', 'shelterkit-donations' );
			$parts[]  = self::email_outcome( $result, 'donor_email', __( 'Renewal thanks emailed.', 'shelterkit-donations' ), $not_sent );
		} else {
			/* translators: %s: why it wasn't sent. */
			$not_sent = __( 'Welcome not sent: %s', 'shelterkit-donations' );
			$parts[]  = self::email_outcome( $result, 'donor_email', __( 'Welcome emailed.', 'shelterkit-donations' ), $not_sent );
		}
		if ( empty( $result['has_email'] ) && ! $lasting ) {
			$parts[] = __( 'No email address, so no renewal reminder can reach them.', 'shelterkit-donations' );
		}
		return implode( ' ', array_filter( $parts ) );
	}

	// ─── A membership's fields ─────────────────────────────────────

	/**
	 * This screen's own fields in a new row, as they start.
	 */
	protected static function blank_fields(): array {
		$levels = self::levels();
		return [
			'level'         => (string) ( array_key_first( $levels ) ?? '' ),
			'business_name' => '',
		];
	}

	protected static function parse_fields( array $r ): array {
		[ $type, $slug ] = array_pad( explode( ':', self::text_field( $r, 'level' ), 2 ), 2, '' );
		return [
			'level'         => sanitize_key( $type ) . ':' . sanitize_key( $slug ),
			'business_name' => sanitize_text_field( self::text_field( $r, 'business_name' ) ),
		];
	}

	protected static function has_entries( array $row ): bool {
		return '' !== $row['amount'] || '' !== $row['business_name'];
	}

	protected static function validate_fields( array $row, array $errors ): array {
		$own   = [];
		$level = self::levels()[ $row['level'] ] ?? null;

		if ( ! $level ) {
			$own['level'] = __( 'Choose a membership level from the list.', 'shelterkit-donations' );
		} elseif ( 'business' === $level['type'] && '' === $row['business_name'] ) {
			$own['business_name'] = __( 'Enter the business\'s name.', 'shelterkit-donations' );
		}

		// Left empty, the amount is the level's price.
		if ( '' !== $row['amount'] ) {
			$amount = self::parse_amount( $row['amount'] );
			if ( null === $amount || $amount <= 0 ) {
				$own['amount'] = __( 'Enter an amount greater than zero, or leave it empty for the level\'s price.', 'shelterkit-donations' );
			}
		} elseif ( $level && $level['amount'] <= 0 ) {
			$own['amount'] = __( 'This level has no price. Enter the amount paid.', 'shelterkit-donations' );
		}

		if ( $row['email_donor'] && ! isset( $errors['donor_id'] ) && ! is_email( self::donor_email( $row ) ) ) {
			$own['email_donor'] = __( 'This member has no email address. Add one, or untick “Email the member”.', 'shelterkit-donations' );
		}

		return $own;
	}

	protected static function result_base( array $row ): array {
		$level = self::levels()[ $row['level'] ] ?? [ 'label' => $row['level'], 'type' => 'individual' ];
		return [
			'level_label'   => $level['label'],
			'amount'        => self::amount( $row ),
			'business_name' => 'business' === $level['type'] ? $row['business_name'] : '',
		];
	}

	protected static function create_record( array $row, int $donor_id ): array|\WP_Error {
		$level = self::levels()[ $row['level'] ];
		$input = [
			'donor_id'        => $donor_id,
			'tier'            => $level['slug'],
			'membership_type' => $level['type'],
			'amount'          => self::amount( $row ),
			'is_anonymous'    => $row['is_anonymous'],
			'date'            => self::received_at( $row ),
		];
		if ( '' !== $row['donor_name'] && 0 === $row['donor_id'] ) {
			$input['donor_name'] = $row['donor_name'];
		}
		if ( 'business' === $level['type'] ) {
			$input['business_name'] = $row['business_name'];
		}
		if ( $row['campaign_id'] > 0 ) {
			$input['campaign_id'] = $row['campaign_id'];
		}

		$created = self::run_ability( 'shelter-memberships/create', $input );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return [
			'record_id'     => (int) $created['membership_id'],
			'membership_id' => (int) $created['membership_id'],
			'start_date'    => (string) ( $created['start_date'] ?? '' ),
			'end_date'      => (string) ( $created['end_date'] ?? '' ),
			'renews'        => (int) ( $created['renews'] ?? 0 ),
			'has_email'     => Helpers\donor_can_be_emailed( $donor_id ),
		];
	}

	protected static function send_emails( array $row, array $result ): array {
		if ( ! $row['email_donor'] ) {
			return [];
		}
		$outcome = Helpers\send_membership_email( $result['membership_id'] );
		return [ 'donor_email' => true === $outcome ? true : $outcome->get_error_message() ];
	}

	/**
	 * What was paid: the amount typed, or the level's price.
	 *
	 * @param array $row A parsed row.
	 */
	private static function amount( array $row ): float {
		if ( '' !== $row['amount'] ) {
			return (float) self::parse_amount( $row['amount'] );
		}
		return (float) ( self::levels()[ $row['level'] ]['amount'] ?? 0 );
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
		$levels = self::levels();
		$groups = [
			'individual' => __( 'Individual', 'shelterkit-donations' ),
			'business'   => __( 'Business', 'shelterkit-donations' ),
		];
		?>
		<div class="sd-qa-section">
			<h3><?php esc_html_e( 'Membership', 'shelterkit-donations' ); ?></h3>
			<div class="sd-qa-grid">
				<label><?php esc_html_e( 'Level', 'shelterkit-donations' ); ?>
					<select class="sd-qa-level" name="<?php echo esc_attr( $name( 'level' ) ); ?>"<?php $invalid( 'level' ); ?>>
						<?php foreach ( $groups as $type => $group_label ) : ?>
							<?php
							$in_group = array_filter( $levels, static fn( array $level ): bool => $type === $level['type'] );
							if ( ! $in_group ) {
								continue;
							}
							?>
							<optgroup label="<?php echo esc_attr( $group_label ); ?>">
								<?php foreach ( $in_group as $value => $level ) : ?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" data-type="<?php echo esc_attr( $level['type'] ); ?>" data-price="<?php echo esc_attr( $level['amount'] > 0 ? Helpers\format_currency( $level['amount'] ) : '' ); ?>" <?php selected( $row['level'], (string) $value ); ?>><?php echo esc_html( $level['label'] ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
					<?php $error( 'level' ); ?>
				</label>
				<label class="sd-qa-business"><?php esc_html_e( 'Business name', 'shelterkit-donations' ); ?>
					<input type="text" name="<?php echo esc_attr( $name( 'business_name' ) ); ?>" value="<?php echo esc_attr( $row['business_name'] ); ?>"<?php $invalid( 'business_name' ); ?>>
					<?php $error( 'business_name' ); ?>
				</label>
			</div>
			<p class="description sd-qa-business"><?php esc_html_e( 'Add the business\'s logo afterwards, on the membership\'s own screen.', 'shelterkit-donations' ); ?></p>
		</div>
		<?php
		self::render_received( $i, $row, $errors, __( 'Amount (empty for the level\'s price)', 'shelterkit-donations' ), __( 'Date paid', 'shelterkit-donations' ) );
		self::render_email_donor( $i, $row, $errors, __( 'Email the member', 'shelterkit-donations' ) );
	}

	// ─── Choices ───────────────────────────────────────────────────

	/**
	 * The membership levels, individual first, keyed "type:slug" so a slug
	 * both types use stays two levels.
	 *
	 * Labels are read as the settings store them (`label`); `name` is
	 * accepted for a level written by hand in an older shape.
	 *
	 * @return array<string, array{type: string, slug: string, label: string, amount: float}>
	 */
	private static function levels(): array {
		$tiers  = (array) Config::get_item( 'tiers', 'tiers', [] );
		$levels = [];
		foreach ( [ 'individual', 'business' ] as $type ) {
			foreach ( (array) ( $tiers[ $type ] ?? [] ) as $key => $tier ) {
				if ( ! is_array( $tier ) ) {
					continue;
				}
				$slug = sanitize_key( (string) ( $tier['slug'] ?? ( is_string( $key ) ? $key : '' ) ) );
				if ( '' === $slug ) {
					continue;
				}
				$levels[ $type . ':' . $slug ] = [
					'type'   => $type,
					'slug'   => $slug,
					'label'  => (string) ( $tier['label'] ?? $tier['name'] ?? ucwords( str_replace( '-', ' ', $slug ) ) ),
					'amount' => (float) ( $tier['amount'] ?? 0 ),
				];
			}
		}
		return $levels;
	}
}
