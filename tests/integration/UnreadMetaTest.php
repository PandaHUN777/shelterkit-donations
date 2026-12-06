<?php
/**
 * Nothing is saved that nothing reads (#93).
 *
 * Cancelling stored the reason on the membership and set the donor's
 * `_skdon_is_member` to false, and Extend 30 days added an admin note to
 * the membership. Nothing read any of them. The Activity Log already
 * records each change, with the reason and who made it, and shows it in the
 * record's History.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Quick_Actions;
use WP_UnitTestCase;

use function Starter_Shelter\Abilities\Memberships\create;
use function Starter_Shelter\Helpers\get_or_create_donor;

final class UnreadMetaTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		if ( ! function_exists( 'Starter_Shelter\\Abilities\\Memberships\\create' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/abilities/memberships.php';
		}
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		$_GET     = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	/** @return array{0: int, 1: int} The donor and their membership. */
	private function member(): array {
		$donor = get_or_create_donor( 'pat@example.test', 'Pat Member' );
		return [ $donor, create( [ 'donor_id' => $donor, 'tier' => 'single', 'amount' => 10, 'date' => '2026-01-15' ] )['membership_id'] ];
	}

	/** The newest log entry of a kind. */
	private function latest( string $event_type ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}skdon_activity_log WHERE event_type = %s ORDER BY id DESC LIMIT 1", $event_type ) );
	}

	public function test_a_cancellation_reason_is_logged_not_stored_on_the_membership(): void {
		[ $donor, $membership ] = $this->member();

		$result = wp_get_ability( 'shelter-memberships/cancel' )->execute( [ 'membership_id' => $membership, 'reason' => 'Moving away.' ] );

		$this->assertSame( 'cancelled', $result['status'] );
		$this->assertFalse( metadata_exists( 'post', $membership, '_skdon_cancellation_reason' ) );
		$this->assertFalse( metadata_exists( 'post', $donor, '_skdon_is_member' ) );
		$entry = $this->latest( 'membership_cancelled' );
		$this->assertNotNull( $entry );
		$this->assertSame( $membership, (int) $entry->object_id );
		$this->assertSame( 'Pat Member cancelled membership: Moving away.', Activity_Log::render_message( $entry ), 'Shown in the membership\'s History.' );
	}

	public function test_extending_a_membership_adds_no_note_to_it(): void {
		[ , $membership ]     = $this->member();
		$end                  = (string) get_post_meta( $membership, '_skdon_end_date', true );
		$_GET['id']           = (string) $membership;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sd_extend_' . $membership );
		$redirect             = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};

		add_filter( 'wp_redirect', $redirect );
		try {
			Quick_Actions::handle_extend_membership();
			$this->fail( 'It redirects back to the list.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'sd_action=extended', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}

		$this->assertGreaterThan( $end, (string) get_post_meta( $membership, '_skdon_end_date', true ), 'Extended.' );
		$this->assertFalse( metadata_exists( 'post', $membership, '_skdon_admin_notes' ) );
		$this->assertNotNull( $this->latest( 'membership_extended' ), 'The log records it, and who did it.' );
	}
}
