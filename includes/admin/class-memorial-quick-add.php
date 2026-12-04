<?php
/**
 * Memorial Quick Add: enter one or more memorial gifts received by mail or
 * in person, on one screen.
 *
 * Reached from a Quick Add button beside Add New on the Memorials list. Each
 * memorial is created with the same ability checkout uses, so it counts
 * toward the donor's lifetime giving, is filed under its year and appears
 * on the memorial wall. No WooCommerce order is created. Nobody is emailed
 * unless staff tick it: the donor's confirmation and the family's
 * notification each have their own checkbox, off by default.
 *
 * The screen, the donor and the submission are shared with the other Quick
 * Add screens (Quick_Add); this class holds what a memorial adds to them.
 *
 * @package Starter_Shelter
 * @subpackage Admin
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Core\Config;
use Starter_Shelter\Core\Family_Notification;
use Starter_Shelter\Helpers;

/**
 * The Memorial Quick Add screen.
 */
final class Memorial_Quick_Add extends Quick_Add {

	public const PAGE         = 'shelterkit-donations-quick-add';
	protected const NONCE     = 'skdon_quick_add_memorials';
	protected const POST_TYPE = 'skdon_memorial';

	// ─── Words ─────────────────────────────────────────────────────

	/**
	 * The screen's heading.
	 */
	protected static function title(): string {
		return __( 'Quick Add Memorials', 'shelterkit-donations' );
	}

	protected static function list_label(): string {
		return __( 'All Memorials', 'shelterkit-donations' );
	}

	protected static function intro(): string {
		return __( 'For memorial gifts received by mail or in person. Each one counts toward the donor\'s lifetime giving and appears on the memorial wall, as a gift made online does. No one is emailed unless you tick it.', 'shelterkit-donations' );
	}

	protected static function add_row_label(): string {
		return __( '+ Add another memorial', 'shelterkit-donations' );
	}

	protected static function submit_label(): string {
		return __( 'Add memorials', 'shelterkit-donations' );
	}

	protected static function empty_message(): string {
		return __( 'Enter at least one memorial.', 'shelterkit-donations' );
	}

	protected static function no_permission_message(): string {
		return __( 'You do not have permission to add memorials.', 'shelterkit-donations' );
	}

	protected static function row_legend(): string {
		/* translators: %s: the memorial's number on this screen. */
		return __( 'Memorial %s', 'shelterkit-donations' );
	}

	protected static function anonymous_label(): string {
		return __( 'Keep the donor\'s name off the memorial', 'shelterkit-donations' );
	}

	protected static function added_message( int $count ): string {
		/* translators: %d: number of memorials added. */
		return sprintf( _n( 'Added %d memorial.', 'Added %d memorials.', $count, 'shelterkit-donations' ), $count );
	}

	protected static function failed_message( array $result ): string {
		return sprintf(
			/* translators: 1: honoree's name; 2: why it failed. */
			__( 'The memorial for %1$s wasn\'t added: %2$s', 'shelterkit-donations' ),
			$result['honoree_name'],
			$result['error'] ?? ''
		);
	}

	/**
	 * "In memory of Rex, $25.00, from Pat Alpha (new donor). Confirmation
	 * emailed.", with the reason when an email wasn't sent.
	 *
	 * @param array $result A row's result.
	 */
	protected static function describe( array $result ): string {
		if ( 'honor' === $result['dedication_type'] ) {
			$dedication = __( 'In honor of', 'shelterkit-donations' );
		} else {
			$dedication = __( 'In memory of', 'shelterkit-donations' );
		}
		$text = sprintf(
			/* translators: 1: "In memory of" or "In honor of"; 2: honoree's name; 3: amount; 4: donor's name. */
			__( '%1$s %2$s, %3$s, from %4$s', 'shelterkit-donations' ),
			$dedication,
			$result['honoree_name'],
			Helpers\format_currency( (float) $result['amount'] ),
			$result['donor_name'] ?? ''
		);
		if ( ! empty( $result['donor_created'] ) ) {
			$text .= ' ' . __( '(new donor)', 'shelterkit-donations' );
		}
		$parts = [ $text . '.' ];

		/* translators: %s: why it wasn't sent. */
		$confirmation_not_sent = __( 'Confirmation not sent: %s', 'shelterkit-donations' );
		$parts[]               = self::email_outcome( $result, 'donor_email', __( 'Confirmation emailed.', 'shelterkit-donations' ), $confirmation_not_sent );

		/* translators: %s: why it wasn't sent. */
		$family_not_sent = __( 'Family not emailed: %s', 'shelterkit-donations' );
		$parts[]         = self::email_outcome( $result, 'family_email', __( 'Family emailed.', 'shelterkit-donations' ), $family_not_sent );

		return implode( ' ', array_filter( $parts ) );
	}

	// ─── A memorial's fields ───────────────────────────────────────

	/**
	 * This screen's own fields in a new row, as they start.
	 */
	protected static function blank_fields(): array {
		return [
			'dedication_type'  => 'memory',
			'honoree_name'     => '',
			'memorial_type'    => 'person',
			'pet_species'      => '',
			'tribute_message'  => '',
			'notify_family'    => false,
			'family_name'      => '',
			'family_email'     => '',
			'family_address'   => '',
			'family_send_card' => false,
			'email_family'     => false,
		];
	}

	protected static function parse_fields( array $r ): array {
		return [
			'dedication_type'  => 'honor' === self::text_field( $r, 'dedication_type' ) ? 'honor' : 'memory',
			'honoree_name'     => sanitize_text_field( self::text_field( $r, 'honoree_name' ) ),
			'memorial_type'    => sanitize_key( self::text_field( $r, 'memorial_type' ) ?: 'person' ),
			'pet_species'      => sanitize_key( self::text_field( $r, 'pet_species' ) ),
			'tribute_message'  => sanitize_textarea_field( self::text_field( $r, 'tribute_message' ) ),
			'notify_family'    => self::flag_field( $r, 'notify_family' ),
			'family_name'      => sanitize_text_field( self::text_field( $r, 'family_name' ) ),
			'family_email'     => sanitize_text_field( self::text_field( $r, 'family_email' ) ),
			'family_address'   => sanitize_textarea_field( self::text_field( $r, 'family_address' ) ),
			'family_send_card' => self::flag_field( $r, 'family_send_card' ),
			'email_family'     => self::flag_field( $r, 'email_family' ),
		];
	}

	protected static function has_entries( array $row ): bool {
		return '' !== $row['honoree_name'] || '' !== $row['amount'];
	}

	protected static function validate_fields( array $row, array $errors ): array {
		$own = [];

		if ( '' === $row['honoree_name'] ) {
			$own['honoree_name'] = __( 'Enter the name of the person or pet the gift remembers.', 'shelterkit-donations' );
		}
		if ( ! array_key_exists( $row['memorial_type'], self::memorial_types() ) ) {
			$own['memorial_type'] = __( 'Choose person or pet.', 'shelterkit-donations' );
		}
		if ( '' !== $row['pet_species'] && 'pet' === $row['memorial_type'] && ! array_key_exists( $row['pet_species'], self::pet_species() ) ) {
			$own['pet_species'] = __( 'Choose a species from the list.', 'shelterkit-donations' );
		}

		$amount = self::parse_amount( $row['amount'] );
		if ( null === $amount || $amount <= 0 ) {
			$own['amount'] = __( 'Enter an amount greater than zero.', 'shelterkit-donations' );
		}

		if ( $row['notify_family'] && '' !== $row['family_email'] && ! is_email( $row['family_email'] ) ) {
			$own['family_email'] = __( 'Enter a valid email address, or leave it empty.', 'shelterkit-donations' );
		} elseif ( $row['email_family'] && ! ( $row['notify_family'] && is_email( $row['family_email'] ) ) ) {
			$own['family_email'] = __( 'Enter the family\'s email address to email them, or untick “Email the family now”.', 'shelterkit-donations' );
		}

		if ( $row['email_donor'] && ! isset( $errors['donor_id'] ) && ! is_email( self::donor_email( $row ) ) ) {
			$own['email_donor'] = __( 'This donor has no email address. Add one, or untick “Email the donor a confirmation”.', 'shelterkit-donations' );
		}

		return $own;
	}

	protected static function result_base( array $row ): array {
		return [
			'honoree_name'    => $row['honoree_name'],
			'dedication_type' => $row['dedication_type'],
			'amount'          => (float) self::parse_amount( $row['amount'] ),
		];
	}

	protected static function create_record( array $row, int $donor_id ): array|\WP_Error {
		$input = [
			'donor_id'        => $donor_id,
			'honoree_name'    => $row['honoree_name'],
			'memorial_type'   => $row['memorial_type'],
			'dedication_type' => $row['dedication_type'],
			'amount'          => (float) self::parse_amount( $row['amount'] ),
			'is_anonymous'    => $row['is_anonymous'],
			'donation_date'   => self::received_at( $row ),
		];
		if ( '' !== $row['donor_name'] && 0 === $row['donor_id'] ) {
			$input['donor_name'] = $row['donor_name'];
		}
		if ( 'pet' === $row['memorial_type'] && '' !== $row['pet_species'] ) {
			$input['pet_species'] = $row['pet_species'];
		}
		if ( '' !== $row['tribute_message'] ) {
			$input['tribute_message'] = $row['tribute_message'];
		}
		if ( $row['campaign_id'] > 0 ) {
			$input['campaign_id'] = $row['campaign_id'];
		}
		if ( $row['notify_family'] ) {
			// Empty values left out: the schema checks the email's format.
			$input['notify_family'] = array_filter( [
				'enabled'   => true,
				'name'      => $row['family_name'],
				'email'     => $row['family_email'],
				'address'   => $row['family_address'],
				'send_card' => $row['family_send_card'],
			], static fn( $value ) => '' !== $value );
		}

		$created = self::run_ability( 'shelter-memorials/create', $input );
		if ( is_wp_error( $created ) ) {
			return $created;
		}
		return [
			'record_id'   => (int) $created['memorial_id'],
			'memorial_id' => (int) $created['memorial_id'],
		];
	}

	protected static function send_emails( array $row, array $result ): array {
		$sent = [];
		if ( $row['email_donor'] ) {
			$outcome             = Helpers\send_memorial_confirmation( $result['memorial_id'] );
			$sent['donor_email'] = true === $outcome ? true : $outcome->get_error_message();
		}
		if ( $row['email_family'] ) {
			$outcome              = Family_Notification::send( $result['memorial_id'] );
			$sent['family_email'] = true === $outcome ? true : $outcome->get_error_message();
		}
		return $sent;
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
		?>
		<div class="sd-qa-section">
			<h3><?php esc_html_e( 'Memorial', 'shelterkit-donations' ); ?></h3>
			<div class="sd-qa-grid">
				<label><?php esc_html_e( 'Gift', 'shelterkit-donations' ); ?>
					<select name="<?php echo esc_attr( $name( 'dedication_type' ) ); ?>">
						<option value="memory" <?php selected( $row['dedication_type'], 'memory' ); ?>><?php esc_html_e( 'In memory of', 'shelterkit-donations' ); ?></option>
						<option value="honor" <?php selected( $row['dedication_type'], 'honor' ); ?>><?php esc_html_e( 'In honor of', 'shelterkit-donations' ); ?></option>
					</select>
				</label>
				<label><?php esc_html_e( 'Name', 'shelterkit-donations' ); ?>
					<input type="text" name="<?php echo esc_attr( $name( 'honoree_name' ) ); ?>" value="<?php echo esc_attr( $row['honoree_name'] ); ?>" maxlength="100"<?php $invalid( 'honoree_name' ); ?>>
					<?php $error( 'honoree_name' ); ?>
				</label>
				<fieldset class="sd-qa-type">
					<legend><?php esc_html_e( 'Who', 'shelterkit-donations' ); ?></legend>
					<?php foreach ( self::memorial_types() as $value => $label ) : ?>
						<label><input type="radio" class="sd-qa-type-input" name="<?php echo esc_attr( $name( 'memorial_type' ) ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" <?php checked( $row['memorial_type'], (string) $value ); ?>> <?php echo esc_html( (string) $label ); ?></label>
					<?php endforeach; ?>
					<?php $error( 'memorial_type' ); ?>
				</fieldset>
				<label class="sd-qa-species"><?php esc_html_e( 'Species', 'shelterkit-donations' ); ?>
					<select name="<?php echo esc_attr( $name( 'pet_species' ) ); ?>"<?php $invalid( 'pet_species' ); ?>>
						<option value=""><?php esc_html_e( '—', 'shelterkit-donations' ); ?></option>
						<?php foreach ( self::pet_species() as $value => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $row['pet_species'], (string) $value ); ?>><?php echo esc_html( (string) $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php $error( 'pet_species' ); ?>
				</label>
			</div>
			<label class="sd-qa-block"><?php esc_html_e( 'Tribute message (optional)', 'shelterkit-donations' ); ?>
				<textarea name="<?php echo esc_attr( $name( 'tribute_message' ) ); ?>" rows="2"><?php echo esc_textarea( $row['tribute_message'] ); ?></textarea>
			</label>
		</div>

		<?php self::render_received( $i, $row, $errors, __( 'Amount', 'shelterkit-donations' ), __( 'Date received', 'shelterkit-donations' ) ); ?>

		<div class="sd-qa-section">
			<label class="sd-qa-check"><input type="checkbox" class="sd-qa-family-toggle" name="<?php echo esc_attr( $name( 'notify_family' ) ); ?>" value="1" <?php checked( $row['notify_family'] ); ?>> <?php esc_html_e( 'The donor asked for the family to be told', 'shelterkit-donations' ); ?></label>
			<div class="sd-qa-family">
				<div class="sd-qa-grid">
					<label><?php esc_html_e( 'Family member\'s name', 'shelterkit-donations' ); ?>
						<input type="text" name="<?php echo esc_attr( $name( 'family_name' ) ); ?>" value="<?php echo esc_attr( $row['family_name'] ); ?>">
					</label>
					<label><?php esc_html_e( 'Their email', 'shelterkit-donations' ); ?>
						<input type="email" name="<?php echo esc_attr( $name( 'family_email' ) ); ?>" value="<?php echo esc_attr( $row['family_email'] ); ?>"<?php $invalid( 'family_email' ); ?>>
						<?php $error( 'family_email' ); ?>
					</label>
					<label class="sd-qa-wide"><?php esc_html_e( 'Their mailing address', 'shelterkit-donations' ); ?>
						<textarea name="<?php echo esc_attr( $name( 'family_address' ) ); ?>" rows="2"><?php echo esc_textarea( $row['family_address'] ); ?></textarea>
					</label>
				</div>
				<label class="sd-qa-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'family_send_card' ) ); ?>" value="1" <?php checked( $row['family_send_card'] ); ?>> <?php esc_html_e( 'Mail them a card', 'shelterkit-donations' ); ?></label>
				<label class="sd-qa-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'email_family' ) ); ?>" value="1" <?php checked( $row['email_family'] ); ?>> <?php esc_html_e( 'Email the family now', 'shelterkit-donations' ); ?></label>
			</div>
		</div>

		<?php
		self::render_email_donor( $i, $row, $errors, __( 'Email the donor a confirmation', 'shelterkit-donations' ) );
	}

	// ─── Choices ───────────────────────────────────────────────────

	/**
	 * Person or pet, as the settings name them.
	 *
	 * @return array<string, string>
	 */
	private static function memorial_types(): array {
		$types = (array) Config::get_item( 'settings', 'memorial_types', [] );
		return $types ?: [ 'person' => __( 'Person', 'shelterkit-donations' ), 'pet' => __( 'Pet', 'shelterkit-donations' ) ];
	}

	/**
	 * The pet species the settings list.
	 *
	 * @return array<string, string>
	 */
	private static function pet_species(): array {
		return (array) Config::get_item( 'settings', 'pet_species', [] );
	}
}
