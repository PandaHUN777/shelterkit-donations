<?php
/**
 * A membership bought before the member's current one ends renews it (#87).
 *
 * Every purchase used to start a new membership on the day it was paid, so a
 * member who renewed early lost the time they had left, and the two
 * overlapped. A renewal is still a membership of its own, but it starts the
 * day after the last one of the same type ends, at the level bought. Once
 * the last has ended, a purchase is joining again, from the day it's paid.
 * The member is thanked for renewing rather than welcomed, and the renewal
 * counts in reports and on the giving statement on the day it was paid.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Legacy_Sync\Order_Processor;
use Starter_Shelter\Admin\Membership_Quick_Add;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Core\Entity_Hydrator;
use Starter_Shelter\Cron\Renewal_Reminder;
use Starter_Shelter\Helpers;
use Starter_Shelter\WooCommerce\My_Account;
use WP_UnitTestCase;

use function Starter_Shelter\Abilities\Memberships\recognition_wall;
use function Starter_Shelter\Abilities\Reports\dashboard_stats;

final class MembershipRenewalTest extends WP_UnitTestCase {

	/** @var string[] Subjects of the emails sent. */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		delete_option( 'starter_shelter_options' );
		delete_option( Renewal_Reminder::START_OPTION );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = (string) $atts['subject'];
			return true;
		}, 10, 2 );
		// The plugin's emails hook their triggers when WooCommerce builds them.
		WC()->mailer();
		\Starter_Shelter\Emails\Email_Factory::register_emails( [] );
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		parent::tear_down();
	}

	// ─── Helpers ───────────────────────────────────────────────────

	/** A day counted from today in the site's time zone, as Y-m-d. */
	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( Helpers\site_today(), wp_timezone() ) )->modify( "{$offset} days" )->format( 'Y-m-d' );
	}

	/** A day a year after another. */
	private function year_after( string $day ): string {
		return ( new \DateTimeImmutable( $day, wp_timezone() ) )->modify( '+1 year' )->format( 'Y-m-d' );
	}

	/** The day after another. */
	private function day_after( string $day ): string {
		return ( new \DateTimeImmutable( $day, wp_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' );
	}

	/**
	 * A membership bought as checkout records one, through the ability.
	 *
	 * @param array<string, mixed> $input Overrides.
	 * @return array<string, mixed> The ability's result.
	 */
	private function buy( string $email, array $input = [] ): array {
		$result = wp_get_ability( 'shelter-memberships/create' )->execute( array_merge( [
			'donor_email' => $email,
			'donor_name'  => 'Pat Member',
			'tier'        => 'single',
			'amount'      => 45,
		], $input ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	private function meta( int $id, string $field ): string {
		return (string) get_post_meta( $id, '_skdon_' . $field, true );
	}

	// ─── When it starts ────────────────────────────────────────────

	public function test_bought_before_the_current_one_ends_it_starts_the_day_after(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$this->assertSame( 0, $current['renews'], 'Nothing to renew.' );
		$this->assertSame( $this->year_after( $this->day( -300 ) ), $current['end_date'] );

		$renewal = $this->buy( 'pat@example.test' );

		$starts = $this->day_after( $current['end_date'] );
		$this->assertSame( $current['membership_id'], $renewal['renews'] );
		$this->assertSame( $starts, $renewal['start_date'], 'The day after the current one ends: no time lost.' );
		$this->assertSame( $this->year_after( $starts ), $renewal['end_date'] );
		$this->assertSame( $current['end_date'], $this->meta( $current['membership_id'], 'end_date' ), 'The current one is left as it was.' );

		$id = $renewal['membership_id'];
		$this->assertSame( 'publish', get_post_status( $id ) );
		$this->assertSame( Helpers\site_today(), get_the_date( 'Y-m-d', $id ), 'Recorded on the day it was paid.' );
		$this->assertSame( Helpers\site_today(), $this->meta( $id, 'paid_date' ) );
		$this->assertSame( Helpers\site_today(), Entity_Hydrator::get( 'skdon_membership', $id )['gift_date'] );
		$this->assertEquals( 90, (float) get_post_meta( (int) $renewal['donor_id'], '_skdon_lifetime_giving', true ), 'Both payments count.' );
	}

	public function test_a_second_renewal_follows_the_first(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$first   = $this->buy( 'pat@example.test' );
		$second  = $this->buy( 'pat@example.test' );

		$this->assertSame( $first['membership_id'], $second['renews'] );
		$this->assertSame( $this->day_after( $first['end_date'] ), $second['start_date'] );
		$this->assertSame( $current['membership_id'], $first['renews'] );
	}

	public function test_bought_after_the_last_one_ended_it_starts_the_day_it_is_paid(): void {
		$ended  = $this->buy( 'pat@example.test', [ 'date' => $this->day( -400 ) ] );
		$this->assertLessThan( Helpers\site_today(), $ended['end_date'] );

		$joined = $this->buy( 'pat@example.test' );

		$this->assertSame( 0, $joined['renews'] );
		$this->assertSame( Helpers\site_today(), $joined['start_date'] );
		$this->assertSame( '', $this->meta( $joined['membership_id'], 'paid_date' ) );
	}

	public function test_bought_on_the_last_day_it_is_a_renewal(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => ( new \DateTimeImmutable( Helpers\site_today(), wp_timezone() ) )->modify( '-1 year' )->format( 'Y-m-d' ) ] );
		$this->assertSame( Helpers\site_today(), $current['end_date'], 'Its last day.' );

		$this->assertSame( $current['membership_id'], $this->buy( 'pat@example.test' )['renews'] );
	}

	public function test_a_cancelled_membership_is_not_renewed(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -100 ) ] );
		$this->assertIsArray( wp_get_ability( 'shelter-memberships/cancel' )->execute( [ 'membership_id' => $current['membership_id'] ] ) );

		$this->assertSame( Helpers\site_today(), $this->buy( 'pat@example.test' )['start_date'] );
	}

	public function test_an_individual_and_a_business_membership_renew_only_themselves(): void {
		$individual = $this->buy( 'pat@example.test', [ 'date' => $this->day( -355 ) ] );
		$business   = $this->buy( 'pat@example.test', [ 'membership_type' => 'business', 'tier' => 'contributing', 'business_name' => 'Pat\'s Garage' ] );

		$this->assertSame( 0, $business['renews'] );
		$this->assertSame( Helpers\site_today(), $business['start_date'] );

		// The business membership doesn't count as renewing the individual one.
		$this->sent = [];
		$this->assertTrue( Renewal_Reminder::send( $individual['membership_id'] ) );
		$this->assertCount( 1, preg_grep( '/expires soon/', $this->sent ) );
	}

	public function test_dates_given_are_kept_as_history(): void {
		$this->buy( 'pat@example.test', [ 'date' => $this->day( -100 ) ] );

		// An import, or Legacy Order Sync, which gives the start date.
		$imported = $this->buy( 'pat@example.test', [ 'start_date' => $this->day( -50 ) ] );

		$this->assertSame( 0, $imported['renews'] );
		$this->assertSame( $this->day( -50 ), $imported['start_date'] );
	}

	public function test_a_new_level_takes_effect_when_the_current_one_ends(): void {
		$this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$this->buy( 'pat@example.test', [ 'tier' => 'patron', 'amount' => 750 ] );

		$wall = recognition_wall()['items'];
		$this->assertCount( 1, $wall, 'Listed once.' );
		$this->assertSame( 'single', $wall[0]['tier'], 'At the level in effect today.' );

		$stats = dashboard_stats( [ 'period' => 'all_time' ] )['memberships'];
		$this->assertSame( 1, $stats['active'], 'The renewal isn\'t active until it starts.' );
		$this->assertSame( 2, $stats['new'] );
	}

	public function test_the_wall_lists_a_member_once_when_two_memberships_overlap(): void {
		// As releases before 4.2.0 recorded an early renewal: from the day paid.
		$this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$this->buy( 'pat@example.test', [ 'start_date' => $this->day( -20 ), 'tier' => 'family', 'amount' => 25 ] );

		$wall = recognition_wall()['items'];
		$this->assertCount( 1, $wall );
		$this->assertSame( 'family', $wall[0]['tier'], 'The one that started last.' );
	}

	// ─── What it keeps ─────────────────────────────────────────────

	public function test_a_renewal_keeps_the_members_choice_not_to_be_listed(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ), 'is_anonymous' => true ] );
		$renewal = $this->buy( 'pat@example.test' );

		$this->assertTrue( (bool) get_post_meta( $renewal['membership_id'], '_skdon_is_anonymous', true ) );
		$this->assertTrue( (bool) get_post_meta( $current['membership_id'], '_skdon_is_anonymous', true ) );
	}

	public function test_a_business_renewal_keeps_its_approved_logo_and_details(): void {
		$logo    = self::factory()->attachment->create( [ 'post_mime_type' => 'image/png' ] );
		$current = $this->buy( 'shop@example.test', [
			'date'               => $this->day( -300 ),
			'membership_type'    => 'business',
			'tier'               => 'contributing',
			'business_name'      => 'Gamma Garage',
			'logo_attachment_id' => $logo,
		] );
		update_post_meta( $current['membership_id'], '_skdon_logo_status', 'approved' );
		update_post_meta( $current['membership_id'], '_skdon_business_website', 'https://gamma.example' );

		$renewal = $this->buy( 'shop@example.test', [ 'membership_type' => 'business', 'tier' => 'contributing' ] );
		$id      = $renewal['membership_id'];

		$this->assertSame( $current['membership_id'], $renewal['renews'] );
		$this->assertSame( 'Gamma Garage', $this->meta( $id, 'business_name' ) );
		$this->assertSame( (string) $logo, $this->meta( $id, 'logo_attachment_id' ) );
		$this->assertSame( 'approved', $this->meta( $id, 'logo_status' ), 'Not reviewed again.' );
		$this->assertSame( 'https://gamma.example', $this->meta( $id, 'business_website' ) );

		// A logo still to be reviewed stays where it was sent.
		update_post_meta( $id, '_skdon_logo_status', 'pending' );
		$pending = $this->buy( 'shop@example.test', [ 'membership_type' => 'business', 'tier' => 'contributing' ] );
		$this->assertSame( $id, $pending['renews'] );
		$this->assertSame( '', $this->meta( $pending['membership_id'], 'logo_attachment_id' ) );
		$this->assertSame( 'Gamma Garage', $this->meta( $pending['membership_id'], 'business_name' ) );

		// A new logo with the renewal is reviewed.
		$new_logo = self::factory()->attachment->create( [ 'post_mime_type' => 'image/png' ] );
		$next     = $this->buy( 'shop@example.test', [ 'membership_type' => 'business', 'tier' => 'contributing', 'logo_attachment_id' => $new_logo ] );
		$this->assertSame( (string) $new_logo, $this->meta( $next['membership_id'], 'logo_attachment_id' ) );
		$this->assertSame( '', $this->meta( $next['membership_id'], 'logo_status' ) );
	}

	// ─── How it's recorded ─────────────────────────────────────────

	public function test_the_member_is_thanked_for_renewing_not_welcomed(): void {
		$this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$this->assertCount( 1, preg_grep( '/^Welcome to the /', $this->sent ) );
		$this->sent = [];

		$this->buy( 'pat@example.test' );

		$this->assertSame( [ 'Thank you for renewing your ' . get_bloginfo( 'name' ) . ' membership' ], $this->sent );
	}

	public function test_the_renewal_email_says_when_it_starts_and_the_new_level(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$renewal = $this->buy( 'pat@example.test', [ 'tier' => 'family', 'amount' => 25 ] );
		$heading = 'Thank You for Renewing!';
		$data    = [ 'membership' => Entity_Hydrator::get( 'skdon_membership', $renewal['membership_id'] ), 'donor' => [ 'first_name' => 'Pat' ] ];

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/emails/membership-renewed-plain.php';
		$text = (string) ob_get_clean();

		$this->assertStringContainsString( 'Your renewal starts on ' . Helpers\format_date( $this->day_after( $current['end_date'] ) ), $text );
		$this->assertStringContainsString( 'Your membership becomes ' . Helpers\get_tier_label( 'family' ) . ' on that day.', $text );
	}

	public function test_the_log_says_renewed(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$renewal = $this->buy( 'pat@example.test' );

		$messages = static function ( int $id ): array {
			global $wpdb;
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}skdon_activity_log WHERE object_id = %d AND event_type = 'membership_created'", $id ) );
			return array_map( [ Activity_Log::class, 'render_message' ], $rows );
		};
		$label = Helpers\get_tier_label( 'single' );
		$this->assertSame( [ "Pat Member joined: {$label}" ], $messages( $current['membership_id'] ) );
		$this->assertSame( [ "Pat Member renewed: {$label}, from " . Helpers\format_date( $renewal['start_date'] ) ], $messages( $renewal['membership_id'] ) );
	}

	public function test_a_renewal_counts_on_the_statement_for_the_year_it_was_paid(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => '2025-01-15' ] );
		$renewal = $this->buy( 'pat@example.test', [ 'date' => '2025-12-20' ] );
		$this->assertSame( '2026-01-16', $renewal['start_date'] );
		$donor_id = (int) $renewal['donor_id'];

		$this->assertSame( 2, Helpers\statement_gift_queries( 2025, $donor_id )['memberships']->count(), 'Paid in 2025.' );
		$this->assertSame( 0, Helpers\statement_gift_queries( 2026, $donor_id )['memberships']->count() );
		$this->assertSame( '2025-01-15', Entity_Hydrator::get( 'skdon_membership', $current['membership_id'] )['gift_date'], 'Any other membership, on the day it began.' );
	}

	public function test_legacy_sync_leaves_a_renewals_start_date_alone(): void {
		$this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$renewal = $this->buy( 'pat@example.test' );

		Order_Processor::update_existing_record( $renewal['membership_id'], 'membership', [ 'date' => wp_date( 'Y-m-d H:i:s' ), 'tier' => 'single' ] );

		$this->assertSame( $renewal['start_date'], $this->meta( $renewal['membership_id'], 'start_date' ) );
		$this->assertNotSame( Helpers\site_today(), $renewal['start_date'] );
	}

	// ─── What the member sees ──────────────────────────────────────

	public function test_my_memberships_says_the_membership_is_renewed_and_when_the_renewal_starts(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -350 ) ] );
		$renewal = $this->buy( 'pat@example.test' );
		update_option( 'starter_shelter_options', [ 'membership_page' => self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] ) ] );

		$user = self::factory()->user->create( [ 'user_email' => 'pat@example.test' ] );
		update_post_meta( (int) $current['donor_id'], '_skdon_user_id', $user );
		wp_set_current_user( $user );

		ob_start();
		My_Account::render_my_memberships();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Renewed until ' . Helpers\format_date( $renewal['end_date'] ), $html );
		$this->assertStringContainsString( 'Renewal: starts ' . Helpers\format_date( $renewal['start_date'] ), $html );
		$this->assertStringNotContainsString( 'Expires in', $html, 'Already renewed.' );
		$this->assertStringNotContainsString( '>Renew<', $html );
		$this->assertLessThan( strpos( $html, 'Renewal: starts' ), strpos( $html, 'Renewed until' ), 'The current one first.' );

		$dashboard = Helpers\current_membership( (int) $current['donor_id'] );
		$this->assertSame( $current['membership_id'], $dashboard['id'], 'The dashboards show the one in effect.' );
		$this->assertSame( $renewal['end_date'], $dashboard['renewed_until'] );
	}

	public function test_quick_add_says_a_row_renewed_and_sends_the_renewal_thanks(): void {
		$current = $this->buy( 'pat@example.test', [ 'date' => $this->day( -300 ) ] );
		$this->sent = [];

		$outcome = Membership_Quick_Add::submit( [ [
			'donor_id'    => (string) $current['donor_id'],
			'level'       => 'individual:single',
			'amount'      => '',
			'date'        => Helpers\site_today(),
			'email_donor' => '1',
		] ] );

		$result = $outcome['results'][0];
		$this->assertSame( $current['membership_id'], $result['renews'] );
		$this->assertTrue( $result['donor_email'] );
		$this->assertSame( [ 'Thank you for renewing your ' . get_bloginfo( 'name' ) . ' membership' ], $this->sent );
	}
}
