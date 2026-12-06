<?php
/**
 * Renewal reminders reach members (#90), skip members who renewed (#87),
 * and can be turned off (#93).
 *
 * The daily job looked for memberships "not cancelled" with a meta query
 * that matched only memberships with a status, and only cancelling saves
 * one, so no reminder was ever sent. Every membership here is created the
 * way checkout creates it, through the ability, with no status set by hand.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Quick_Actions;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Cron\Renewal_Reminder;
use Starter_Shelter\Emails\Reminder_Opt_Out;
use Starter_Shelter\Helpers;
use WP_UnitTestCase;
use WPDieException;

final class RenewalRemindersTest extends WP_UnitTestCase {

	/** @var array<int, array{to: string, subject: string, message: string}> */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		delete_option( Renewal_Reminder::START_OPTION );

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = [ 'to' => (string) $atts['to'], 'subject' => (string) $atts['subject'], 'message' => (string) $atts['message'] ];
			return true;
		}, 10, 2 );
		WC()->mailer();
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		unset( $_GET['id'], $_GET['skdon_reminders'], $_GET['skdon_key'], $_POST['skdon_reminders_choice'], $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	/** A day counted from today in the site's time zone, as Y-m-d. */
	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( Helpers\site_today(), wp_timezone() ) )->modify( "{$offset} days" )->format( 'Y-m-d' );
	}

	/**
	 * A membership as checkout records one, ending on a given day: bought a
	 * year before it.
	 */
	private function membership( int $donor_id, string $ends ): int {
		$paid   = ( new \DateTimeImmutable( $ends, wp_timezone() ) )->modify( '-1 year' )->format( 'Y-m-d' );
		$result = wp_get_ability( 'shelter-memberships/create' )->execute( [
			'donor_id' => $donor_id,
			'tier'     => 'single',
			'amount'   => 45,
			'date'     => $paid,
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$id = (int) $result['membership_id'];
		$this->assertSame( $ends, get_post_meta( $id, '_skdon_end_date', true ) );
		// get_post_meta() would return the field's registered default, 'active'.
		$this->assertFalse( metadata_exists( 'post', $id, '_skdon_status' ), 'Checkout saves no status.' );
		return $id;
	}

	/** Bought again today, before the current one ends: a renewal (#87). */
	private function renew( int $donor_id, int $current ): int {
		$result = wp_get_ability( 'shelter-memberships/create' )->execute( [
			'donor_id' => $donor_id,
			'tier'     => 'single',
			'amount'   => 45,
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( $current, $result['renews'] );
		return (int) $result['membership_id'];
	}

	private function member( string $email, string $ends ): int {
		$donor_id = (int) Helpers\get_or_create_donor( $email, 'Member ' . strtok( $email, '@' ) );
		return $this->membership( $donor_id, $ends );
	}

	/** @return string[] Who was sent a renewal reminder, since the last call. */
	private function reminded(): array {
		$to = array_column( array_filter( $this->sent, static fn ( $m ) => str_contains( $m['subject'], 'expires soon' ) ), 'to' );
		sort( $to );
		$this->sent = [];
		return $to;
	}

	private function clear_log(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );
	}

	/** @return object[] */
	private function log_rows(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}skdon_activity_log ORDER BY id ASC" );
	}

	// ─── The daily job ─────────────────────────────────────────────

	public function test_a_membership_bought_at_checkout_is_reminded(): void {
		$id = $this->member( 'due@example.test', $this->day( 30 ) );
		$this->sent = [];

		Renewal_Reminder::process_reminders();

		$this->assertSame( [ 'due@example.test' ], $this->reminded() );
		$this->assertTrue( Renewal_Reminder::was_reminder_sent( $id ) );

		Renewal_Reminder::process_reminders();
		$this->assertSame( [], $this->reminded(), 'Once.' );
	}

	public function test_the_first_run_starts_from_the_update(): void {
		$this->member( 'soon@example.test', $this->day( 10 ) );
		$this->member( 'due@example.test', $this->day( 30 ) );
		$this->sent = [];

		Renewal_Reminder::process_reminders();

		$this->assertSame( [ 'due@example.test' ], $this->reminded(), 'Members ending sooner were due before reminders worked: not all at once now.' );
		$this->assertSame( $this->day( 30 ), get_option( Renewal_Reminder::START_OPTION ) );
	}

	public function test_days_the_job_did_not_run_are_caught_up(): void {
		// The first run was five days ago, and the job hasn't run since.
		update_option( Renewal_Reminder::START_OPTION, $this->day( 25 ), false );
		$this->member( 'missed-1@example.test', $this->day( 26 ) );
		$this->member( 'missed-2@example.test', $this->day( 28 ) );
		$this->member( 'today@example.test', $this->day( 30 ) );
		$this->member( 'before-start@example.test', $this->day( 24 ) );
		$this->member( 'not-yet@example.test', $this->day( 31 ) );
		$this->sent = [];
		$this->clear_log();

		Renewal_Reminder::process_reminders();

		$this->assertSame( [ 'missed-1@example.test', 'missed-2@example.test', 'today@example.test' ], $this->reminded() );

		$runs = array_values( array_filter( $this->log_rows(), static fn ( $r ) => str_starts_with( $r->event_type, 'tool_' ) ) );
		$this->assertCount( 1, $runs );
		$this->assertSame(
			sprintf( 'Renewal reminders: 3 sent, 0 skipped, 0 failed (memberships ending %s to %s)', $this->day( 25 ), $this->day( 30 ) ),
			Activity_Log::render_message( $runs[0] )
		);
	}

	public function test_a_cancelled_membership_is_not_reminded(): void {
		$id = $this->member( 'left@example.test', $this->day( 30 ) );
		$this->assertIsArray( wp_get_ability( 'shelter-memberships/cancel' )->execute( [ 'membership_id' => $id ] ) );
		$this->sent = [];

		Renewal_Reminder::process_reminders();

		$this->assertSame( [], $this->reminded() );
		$this->assertWPError( Renewal_Reminder::send( $id ) );
		$this->assertSame( 'cancelled', Renewal_Reminder::send( $id )->get_error_code() );
	}

	public function test_a_member_who_renewed_early_is_not_reminded(): void {
		$old      = $this->member( 'early@example.test', $this->day( 30 ) );
		$donor_id = (int) get_post_meta( $old, '_skdon_donor_id', true );
		$this->renew( $donor_id, $old );
		$this->sent = [];
		$this->clear_log();

		Renewal_Reminder::process_reminders();

		$this->assertSame( [], $this->reminded() );
		$this->assertSame( 'renewed', Renewal_Reminder::send( $old )->get_error_code() );
		$this->assertSame( [], $this->log_rows(), 'A day with nothing to send writes nothing.' );
	}

	public function test_a_member_who_turned_reminders_off_is_not_reminded(): void {
		$off      = $this->member( 'off@example.test', $this->day( 30 ) );
		$legacy   = $this->member( 'legacy-off@example.test', $this->day( 30 ) );
		Helpers\set_donor_renewal_reminders( (int) get_post_meta( $off, '_skdon_donor_id', true ), false );
		// Older releases kept the preference under another key.
		update_post_meta( (int) get_post_meta( $legacy, '_skdon_donor_id', true ), '_skdon_email_preferences', [ 'renewal_reminders' => false ] );
		$this->member( 'on@example.test', $this->day( 30 ) );
		$this->sent = [];

		Renewal_Reminder::process_reminders();

		$this->assertSame( [ 'on@example.test' ], $this->reminded() );
		$this->assertSame( 'opted_out', Renewal_Reminder::send( $off )->get_error_code() );
	}

	// ─── From the Memberships list ────────────────────────────────

	/**
	 * Follow a membership's Send Renewal Reminder link, and return the query
	 * of the page it redirects to.
	 *
	 * @return array<string, string>
	 */
	private function send_from_list( int $membership_id ): array {
		$_GET['id']           = (string) $membership_id;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sd_send_reminder_' . $membership_id );
		$redirect             = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			Quick_Actions::handle_send_reminder();
			$this->fail( 'Send Renewal Reminder should redirect.' );
		} catch ( \RuntimeException $e ) {
			wp_parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
			return $query;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
	}

	public function test_a_reminder_sent_from_the_list_counts_for_the_daily_job(): void {
		$id = $this->member( 'by-hand@example.test', $this->day( 30 ) );
		$this->sent = [];

		$this->assertSame( 'reminder_sent', $this->send_from_list( $id )['sd_action'] );
		$this->assertSame( [ 'by-hand@example.test' ], $this->reminded() );

		Renewal_Reminder::process_reminders();
		$this->assertSame( [], $this->reminded(), 'Not reminded a second time.' );

		$this->assertSame( 'reminder_sent', $this->send_from_list( $id )['sd_action'], 'Sent again when asked again.' );
		$this->assertSame( [ 'by-hand@example.test' ], $this->reminded() );
	}

	public function test_a_reminder_sent_from_the_list_before_the_fix_counts_too(): void {
		$id = $this->member( 'earlier@example.test', $this->day( 30 ) );
		// Where releases before 4.2.0 recorded it.
		update_post_meta( $id, '_skdon_reminder_sent_date', '2026-11-01 10:00:00' );
		$this->sent = [];

		Renewal_Reminder::process_reminders();

		$this->assertSame( [], $this->reminded() );
	}

	public function test_the_list_says_why_a_reminder_was_not_sent(): void {
		$old      = $this->member( 'renewed@example.test', $this->day( 30 ) );
		$donor_id = (int) get_post_meta( $old, '_skdon_donor_id', true );
		$this->renew( $donor_id, $old );

		$query = $this->send_from_list( $old );
		$this->assertSame( 'reminder_not_sent', $query['sd_action'] );
		$this->assertSame( 'renewed', $query['skdon_reason'] );

		$_GET['sd_action']    = $query['sd_action'];
		$_GET['sd_count']     = $query['sd_count'];
		$_GET['skdon_reason'] = $query['skdon_reason'];
		ob_start();
		Quick_Actions::display_action_notices();
		$notice = (string) ob_get_clean();
		unset( $_GET['sd_action'], $_GET['sd_count'], $_GET['skdon_reason'] );

		$this->assertStringContainsString( 'The renewal reminder wasn&#039;t sent. The member has already renewed.', $notice );
	}

	// ─── The email ────────────────────────────────────────────────

	public function test_the_reminder_links_to_the_membership_page_and_the_opt_out(): void {
		$page = self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Join Us' ] );
		update_option( 'starter_shelter_options', array_merge( (array) get_option( 'starter_shelter_options', [] ), [ 'membership_page' => $page ] ) );
		$id       = $this->member( 'links@example.test', $this->day( 30 ) );
		$donor_id = (int) get_post_meta( $id, '_skdon_donor_id', true );
		$this->sent = [];

		$this->assertTrue( Renewal_Reminder::send( $id ) );

		$html = $this->sent[0]['message'];
		$this->assertStringContainsString( 'href="' . esc_url( get_permalink( $page ) ) . '"', $html, 'Renew goes to the membership page.' );
		$this->assertStringNotContainsString( '/membership/', $html );
		$this->assertStringContainsString( 'href="' . esc_attr( Reminder_Opt_Out::url( $donor_id ) ) . '"', $html, 'The link to stop them.' );
	}

	public function test_the_plain_text_reminder_has_a_working_opt_out_link(): void {
		$plain = static fn ( $value, $email, $original, $key ) => 'email_type' === $key ? 'plain' : $value;
		add_filter( 'woocommerce_email_get_option', $plain, 10, 4 );
		$id       = $this->member( 'plain@example.test', $this->day( 30 ) );
		$donor_id = (int) get_post_meta( $id, '_skdon_donor_id', true );
		$this->sent = [];

		$this->assertTrue( Renewal_Reminder::send( $id ) );
		remove_filter( 'woocommerce_email_get_option', $plain, 10 );

		$message = $this->sent[0]['message'];
		$this->assertStringContainsString( 'To stop these reminders:', $message );
		$this->assertStringContainsString( Reminder_Opt_Out::url( $donor_id ), $message, 'The link\'s & survives plain text.' );
		$this->assertStringNotContainsString( '&#038;', $message );
	}

	// ─── Turning reminders off ────────────────────────────────────

	/** Open the link's page, or press its button, and return the page. */
	private function opt_out_page( int $donor_id, string $key, ?string $choice = null ): WPDieException {
		$_GET['skdon_reminders'] = (string) $donor_id;
		$_GET['skdon_key']       = $key;
		if ( null !== $choice ) {
			$_POST['skdon_reminders_choice'] = $choice;
			$_REQUEST['_wpnonce']            = wp_create_nonce( 'skdon_reminders_choice_' . $donor_id );
		}
		try {
			Reminder_Opt_Out::maybe_render();
			$this->fail( 'The page should render.' );
		} catch ( WPDieException $page ) {
			return $page;
		} finally {
			unset( $_POST['skdon_reminders_choice'] );
		}
	}

	public function test_the_link_in_the_email_turns_reminders_off_and_on(): void {
		$id       = $this->member( 'guest@example.test', $this->day( 30 ) );
		$donor_id = (int) get_post_meta( $id, '_skdon_donor_id', true );
		$key      = Reminder_Opt_Out::key( $donor_id );
		wp_set_current_user( 0 ); // A member who checked out as a guest.

		$page = $this->opt_out_page( $donor_id, $key );
		$this->assertSame( 200, $page->getCode() );
		$this->assertStringContainsString( 'value="off">Stop renewal reminders</button>', $page->getMessage() );
		$this->assertTrue( Helpers\donor_wants_renewal_reminders( $donor_id ), 'Opening the link changes nothing.' );

		$page = $this->opt_out_page( $donor_id, $key, 'off' );
		$this->assertFalse( Helpers\donor_wants_renewal_reminders( $donor_id ) );
		$this->assertStringContainsString( 'send you renewal reminders.', $page->getMessage() );
		$this->assertStringContainsString( 'value="on">Send me renewal reminders</button>', $page->getMessage() );

		$this->opt_out_page( $donor_id, $key, 'on' );
		$this->assertTrue( Helpers\donor_wants_renewal_reminders( $donor_id ) );
	}

	public function test_the_link_works_only_for_the_donor_it_was_sent_to(): void {
		$mine  = (int) get_post_meta( $this->member( 'mine@example.test', $this->day( 30 ) ), '_skdon_donor_id', true );
		$other = (int) get_post_meta( $this->member( 'other@example.test', $this->day( 30 ) ), '_skdon_donor_id', true );
		wp_set_current_user( 0 );

		$page = $this->opt_out_page( $other, Reminder_Opt_Out::key( $mine ), 'off' );

		$this->assertSame( 403, $page->getCode() );
		$this->assertTrue( Helpers\donor_wants_renewal_reminders( $other ) );
	}

	public function test_my_memberships_offers_reminders_and_no_auto_renew_switch(): void {
		$id                  = $this->member( 'account@example.test', $this->day( 200 ) );
		$active_memberships  = [ \Starter_Shelter\Core\Entity_Hydrator::get( 'skdon_membership', $id ) ];
		$expired_memberships = [];
		$list_publicly       = true;
		$renewal_reminders   = false;

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/myaccount/my-memberships.php';
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'auto_renew', $html, 'Nothing renews automatically, so nothing offers to (#87).' );
		$this->assertStringContainsString( 'value="renewal_reminders"', $html );
		$this->assertMatchesRegularExpression( '/name="skdon_renewal_reminders" value="1"\s*>/', $html, 'Unticked for a member who turned them off.' );
	}
}
