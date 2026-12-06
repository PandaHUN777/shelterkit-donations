<?php
/**
 * Automatic emails wait on a copy of the site (#98).
 *
 * A staging copy or a restored backup has the same members, the daily
 * reminder job and any statement send under way. Its WP-Cron would email
 * real members from the copy. The live site's address is recorded, and the
 * emails nobody presses a button for go only from it.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Admin\Statements_Page;
use Starter_Shelter\Cron\Renewal_Reminder;
use Starter_Shelter\Cron\Statement_Run;
use Starter_Shelter\Emails\Live_Site;
use Starter_Shelter\Helpers;
use WP_UnitTestCase;
use WPDieException;

final class LiveSiteTest extends WP_UnitTestCase {

	/** @var array<int, array{to: string, subject: string}> */
	private array $sent = [];

	private string $home;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		$this->home = (string) get_option( 'home' );
		delete_option( Live_Site::OPTION );
		delete_option( Renewal_Reminder::START_OPTION );
		delete_option( Statement_Run::OPTION );
		Statement_Run::unschedule();

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = [ 'to' => (string) $atts['to'], 'subject' => (string) $atts['subject'] ];
			return true;
		}, 10, 2 );
		WC()->mailer();
	}

	public function tear_down(): void {
		update_option( 'home', $this->home );
		Activity_Log::leave_run();
		Statement_Run::unschedule();
		delete_option( Statement_Run::OPTION );
		unset( $_GET['skdon_live_site'], $_REQUEST['_wpnonce'], $_REQUEST['_wp_http_referer'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * The site, recorded as live where it is now, then copied to another
	 * address as staging tools copy one: the old address replaced with the
	 * new one everywhere in the database, with and without the scheme.
	 */
	private function copy_to( string $url ): void {
		$this->assertNull( Live_Site::paused(), 'The live site sends.' );
		$pairs   = [
			$this->home                                     => $url,
			(string) wp_parse_url( $this->home, PHP_URL_HOST ) => (string) wp_parse_url( $url, PHP_URL_HOST ),
		];
		$replace = static function ( $value ) use ( &$replace, $pairs ) {
			return is_array( $value ) ? array_map( $replace, $value ) : ( is_string( $value ) ? strtr( $value, $pairs ) : $value );
		};
		foreach ( [ 'home', 'siteurl', Live_Site::OPTION ] as $option ) {
			$raw = get_option( $option );
			if ( false !== $raw ) {
				update_option( $option, $replace( $raw ) );
			}
		}
		$this->assertSame( $url, get_option( 'home' ) );
	}

	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( Helpers\site_today(), wp_timezone() ) )->modify( "{$offset} days" )->format( 'Y-m-d' );
	}

	/** A member whose membership, bought at checkout, ends in 30 days. */
	private function member_due( string $email ): int {
		$donor_id = (int) Helpers\get_or_create_donor( $email, 'Member ' . strtok( $email, '@' ) );
		$result   = wp_get_ability( 'shelter-memberships/create' )->execute( [
			'donor_id' => $donor_id,
			'tier'     => 'single',
			'amount'   => 45,
			'date'     => ( new \DateTimeImmutable( $this->day( 30 ), wp_timezone() ) )->modify( '-1 year' )->format( 'Y-m-d' ),
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->sent = [];
		return (int) $result['membership_id'];
	}

	/** A donor with a gift this statement year. */
	private function giver( string $email ): int {
		$donor_id = (int) Helpers\get_or_create_donor( $email, 'Giver ' . strtok( $email, '@' ) );
		$result   = wp_get_ability( 'shelter-donations/create' )->execute( [
			'donor_id'      => $donor_id,
			'amount'        => 30,
			'allocation'    => 'general-fund',
			'donation_date' => Helpers\statement_year() . '-06-01 12:00:00',
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->sent = [];
		return $donor_id;
	}

	/** @return object[] */
	private function log_rows( string $event_type ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}skdon_activity_log WHERE event_type = %s ORDER BY id ASC", $event_type ) );
	}

	/** Run the queued batch as Action Scheduler does: taken off the queue, then run. */
	private function run_queued_batch( string $run ): void {
		$this->assertSame( 1, $this->pending_batches() );
		Statement_Run::unschedule();
		Statement_Run::process_batch( $run );
	}

	private function pending_batches(): int {
		return count( as_get_scheduled_actions( [ 'hook' => Statement_Run::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ], 'ids' ) );
	}

	private function render_notice(): string {
		ob_start();
		Live_Site::render_notice();
		return (string) ob_get_clean();
	}

	// ─── What counts as a copy ─────────────────────────────────────

	/**
	 * @return array<string, array{0: string, 1: string, 2: array, 3: ?string}>
	 */
	public static function sites(): array {
		$live = [ 'address' => 'shelter.example', 'environment' => 'production' ];
		return [
			'live site'                                => [ 'production', 'shelter.example', $live, null ],
			'nothing recorded yet'                     => [ 'production', 'shelter.example', [], null ],
			'a copy at another address'                => [ 'production', 'staging.shelter.example', $live, 'address' ],
			'staging, nothing recorded'                => [ 'staging', 'staging.shelter.example', [], 'environment' ],
			'staging at the live address'              => [ 'staging', 'shelter.example', $live, 'environment' ],
			'local, confirmed as live'                 => [ 'local', 'shelter.test', [ 'address' => 'shelter.test', 'environment' => 'local' ], null ],
			'a copy of a confirmed local site'         => [ 'local', 'other.test', [ 'address' => 'shelter.test', 'environment' => 'local' ], 'address' ],
			'confirmed on staging, now production'     => [ 'production', 'shelter.example', [ 'address' => 'shelter.example', 'environment' => 'staging' ], null ],
		];
	}

	/**
	 * @dataProvider sites
	 */
	public function test_what_counts_as_a_copy( string $environment, string $address, array $recorded, ?string $expected ): void {
		$this->assertSame( $expected, Live_Site::decide( $environment, $address, $recorded ) );
	}

	public function test_the_address_ignores_the_scheme_case_and_a_trailing_slash(): void {
		$this->assertSame( 'example.org', Live_Site::address( 'http://example.org' ) );
		$this->assertSame( 'example.org', Live_Site::address( 'https://Example.org/' ) );
		$this->assertSame( 'example.org:8080/shelter', Live_Site::address( 'http://example.org:8080/shelter/' ) );
	}

	public function test_a_copy_made_with_search_and_replace_still_pauses(): void {
		$this->copy_to( 'http://staging.example.org' );

		$this->assertSame( 'example.org', Live_Site::recorded()['address'], 'The record survives the replace.' );
		$this->assertSame( 'address', Live_Site::paused()['reason'] ?? null );
	}

	public function test_a_production_site_records_itself_as_live(): void {
		$this->assertSame( [], Live_Site::recorded() );
		$this->assertNull( Live_Site::paused() );
		$this->assertSame( [ 'address' => Live_Site::address(), 'environment' => 'production' ], Live_Site::recorded() );

		// Moving to https is the same site.
		update_option( 'home', str_replace( 'http://', 'https://', $this->home ) );
		$this->assertNull( Live_Site::paused() );
	}

	// ─── Renewal reminders ─────────────────────────────────────────

	public function test_reminders_wait_on_a_copy_until_it_is_confirmed_as_live(): void {
		$id = $this->member_due( 'due@example.test' );
		$this->copy_to( 'http://staging.example.org' );
		delete_option( Renewal_Reminder::START_OPTION );

		Renewal_Reminder::process_reminders();

		$this->assertSame( [], $this->sent, 'No reminder from the copy.' );
		$this->assertFalse( Renewal_Reminder::was_reminder_sent( $id ), 'Not marked sent: the live site still sends it.' );
		$this->assertFalse( get_option( Renewal_Reminder::START_OPTION ), 'A copy records no first-run date.' );
		$rows = $this->log_rows( 'automatic_emails_paused' );
		$this->assertCount( 1, $rows );
		$this->assertSame(
			'Renewal reminders paused: 1 was due. This site\'s address is staging.example.org, but automatic emails were set up to go from example.org.',
			Activity_Log::render_message( $rows[0] )
		);

		Live_Site::confirm();
		Renewal_Reminder::process_reminders();

		$this->assertSame( [ 'due@example.test' ], array_column( $this->sent, 'to' ) );
		$this->assertTrue( Renewal_Reminder::was_reminder_sent( $id ) );
		$confirmed = $this->log_rows( 'live_site_confirmed' );
		$this->assertCount( 1, $confirmed );
		$this->assertSame( 'Confirmed as the live site: automatic emails go from staging.example.org', Activity_Log::render_message( $confirmed[0] ) );
	}

	public function test_a_quiet_day_on_a_copy_logs_nothing(): void {
		$this->copy_to( 'http://staging.example.org' );

		Renewal_Reminder::process_reminders();

		$this->assertSame( [], $this->log_rows( 'automatic_emails_paused' ) );
	}

	public function test_a_reminder_an_administrator_sends_still_goes(): void {
		$id = $this->member_due( 'by-hand@example.test' );
		$this->copy_to( 'http://staging.example.org' );

		$this->assertTrue( Renewal_Reminder::send( $id, true ) );
		$this->assertSame( [ 'by-hand@example.test' ], array_column( $this->sent, 'to' ) );
	}

	// ─── Year-end statements ───────────────────────────────────────

	public function test_a_statement_send_under_way_waits_on_a_copy_and_carries_on_when_confirmed(): void {
		$this->giver( 'ana@example.test' );
		$this->giver( 'ben@example.test' );
		$year = Helpers\statement_year();
		$this->assertSame( 2, Statement_Run::start( $year ) );
		$run = (string) Statement_Run::state()['run'];

		// Copied with the batch still queued; the copy's runner picks it up.
		$this->copy_to( 'http://staging.example.org' );
		$this->run_queued_batch( $run );

		$this->assertSame( [], $this->sent );
		$this->assertNotEmpty( Statement_Run::state()['paused'] ?? '' );
		$this->assertSame( 0, $this->pending_batches(), 'Nothing queued while paused.' );
		$rows = $this->log_rows( 'automatic_emails_paused' );
		$this->assertCount( 1, $rows );
		$this->assertSame( $run, $rows[0]->run_id, 'Filed under the send.' );
		$this->assertStringStartsWith( "Sending the {$year} statements paused after 0 of 2. This site's address is staging.example.org", Activity_Log::render_message( $rows[0] ) );

		set_current_screen( 'dashboard' );
		ob_start();
		Statements_Page::render_page();
		$screen = (string) ob_get_clean();
		$this->assertStringContainsString( "Sending the {$year} statements paused after 0 of 2, because automatic emails are paused on this site.", $screen );

		$again = Statement_Run::start( $year );
		$this->assertWPError( $again );
		$this->assertSame( 'paused', $again->get_error_code(), 'A new send waits too.' );

		Live_Site::confirm();
		$this->assertSame( 1, $this->pending_batches(), 'Confirming carries the send on.' );
		$this->run_queued_batch( $run );

		$to = array_column( $this->sent, 'to' );
		sort( $to );
		$this->assertSame( [ 'ana@example.test', 'ben@example.test' ], $to );
		$this->assertNotSame( '', (string) ( Statement_Run::state()['finished'] ?? '' ) );
	}

	public function test_a_statement_an_administrator_sends_still_goes(): void {
		$donor = $this->giver( 'cy@example.test' );
		$this->copy_to( 'http://staging.example.org' );

		$this->assertTrue( Helpers\send_annual_statement( $donor, Helpers\statement_year() ) );
		$this->assertSame( [ 'cy@example.test' ], array_column( $this->sent, 'to' ) );
	}

	// ─── The notice and its button ─────────────────────────────────

	public function test_the_notice_says_why_and_offers_the_button(): void {
		set_current_screen( 'dashboard' );
		$this->assertNull( Live_Site::paused() );
		$this->assertSame( '', $this->render_notice(), 'Nothing to say on the live site.' );

		update_option( 'home', 'http://staging.example.org' );
		$html = $this->render_notice();
		$this->assertStringContainsString( 'automatic emails are paused.', $html );
		$this->assertStringContainsString( 'This site&#039;s address is staging.example.org, but automatic emails were set up to go from example.org.', $html );
		$this->assertStringContainsString( 'name="action" value="skdon_confirm_live_site"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );

		set_current_screen( 'edit-post' );
		$this->assertSame( '', $this->render_notice(), 'Not on other plugins\' screens.' );

		set_current_screen( 'dashboard' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->assertSame( '', $this->render_notice(), 'Only for those who can confirm.' );
	}

	public function test_the_button_confirms_for_an_administrator_only(): void {
		$this->copy_to( 'http://staging.example.org' );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Live_Site::CONFIRM );
		try {
			Live_Site::handle_confirm();
			$this->fail( 'Only an administrator can confirm.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 403, $e->getCode() );
		}
		$this->assertNotNull( Live_Site::paused() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_REQUEST['_wpnonce']         = wp_create_nonce( Live_Site::CONFIRM );
		$_REQUEST['_wp_http_referer'] = '/wp-admin/index.php';
		$redirect                     = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			Live_Site::handle_confirm();
			$this->fail( 'Confirming should redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'skdon_live_site=confirmed', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
		$this->assertNull( Live_Site::paused() );
		$this->assertSame( 'staging.example.org', Live_Site::recorded()['address'] );

		set_current_screen( 'dashboard' );
		$_GET['skdon_live_site'] = 'confirmed';
		$this->assertStringContainsString( 'Automatic emails now go from this site, staging.example.org.', $this->render_notice() );
	}
}
