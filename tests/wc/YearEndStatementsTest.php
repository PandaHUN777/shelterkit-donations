<?php
/**
 * Year-End Giving Statements sends a year's statements to everyone who gave,
 * in the background (#94).
 *
 * Statements were sent one donor at a time from the Donors list. In January
 * a shelter sends hundreds, so the list is fixed when the send starts and
 * Action Scheduler works through it a batch at a time.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Admin\Shared\Donor_Lookup;
use Starter_Shelter\Admin\Statements_Page;
use Starter_Shelter\Cron\Statement_Run;
use Starter_Shelter\Helpers;
use WP_UnitTestCase;

final class YearEndStatementsTest extends WP_UnitTestCase {

	/** @var array<int, array{to: string, subject: string}> */
	private array $sent = [];

	private int $year;

	/** @var array<string, int> Donors by name. */
	private array $donors = [];

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		delete_option( Statement_Run::OPTION );
		Statement_Run::unschedule();

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = [ 'to' => (string) $atts['to'], 'subject' => (string) $atts['subject'] ];
			return true;
		}, 10, 2 );
		WC()->mailer();

		$this->year = Helpers\statement_year();
		$day        = "{$this->year}-06-01 12:00:00";

		// Each kind of gift a statement counts, as the plugin records them.
		$this->donors['ana'] = $this->donor( 'ana@example.test', 'Ana Giver' );
		$this->ability( 'shelter-donations/create', [ 'donor_id' => $this->donors['ana'], 'amount' => 30, 'allocation' => 'general-fund', 'donation_date' => $day ] );

		$this->donors['ben'] = $this->donor( 'ben@example.test', 'Ben Member' );
		$this->ability( 'shelter-memberships/create', [ 'donor_id' => $this->donors['ben'], 'tier' => 'single', 'amount' => 45, 'date' => "{$this->year}-06-01" ] );

		$this->donors['cy'] = $this->donor( 'cy@example.test', 'Cy Tribute' );
		$this->ability( 'shelter-memorials/create', [ 'donor_id' => $this->donors['cy'], 'honoree_name' => 'Rex', 'memorial_type' => 'pet', 'amount' => 25, 'donation_date' => $day ] );

		// Gave only the year before: not part of this year's send.
		$this->donors['old'] = $this->donor( 'old@example.test', 'Old Friend' );
		$this->ability( 'shelter-donations/create', [ 'donor_id' => $this->donors['old'], 'amount' => 10, 'allocation' => 'general-fund', 'donation_date' => ( $this->year - 1 ) . '-06-01 12:00:00' ] );

		// A gift with no donor named, filed under the shared Anonymous donor.
		$anonymous = Donor_Lookup::find_or_create( [ 'is_anonymous' => true, 'import_source' => 'quick_add' ] );
		$this->assertIsArray( $anonymous );
		$this->donors['anonymous'] = (int) $anonymous['id'];
		$this->ability( 'shelter-donations/create', [ 'donor_id' => $this->donors['anonymous'], 'amount' => 5, 'allocation' => 'general-fund', 'donation_date' => $day ] );

		// Already has this year's statement, from Send Statement on the Donors list.
		$this->donors['dee'] = $this->donor( 'dee@example.test', 'Dee Early' );
		$this->ability( 'shelter-donations/create', [ 'donor_id' => $this->donors['dee'], 'amount' => 20, 'allocation' => 'general-fund', 'donation_date' => $day ] );
		$this->assertTrue( Helpers\send_annual_statement( $this->donors['dee'], $this->year ) );

		$this->sent = [];
		$this->clear_log();
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		Statement_Run::unschedule();
		delete_option( Statement_Run::OPTION );
		unset( $_GET['year'] );
		parent::tear_down();
	}

	private function donor( string $email, string $name ): int {
		return (int) Helpers\get_or_create_donor( $email, $name );
	}

	private function ability( string $name, array $input ): void {
		$result = wp_get_ability( $name )->execute( $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : $name );
	}

	/** @return object[] */
	private function log_rows(): array {
		global $wpdb;
		return $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}skdon_activity_log ORDER BY id ASC" );
	}

	private function clear_log(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );
	}

	private function pending_batches(): int {
		return count( as_get_scheduled_actions( [ 'hook' => Statement_Run::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING ], 'ids' ) );
	}

	/** Run the queued batches as Action Scheduler would, one after another. */
	private function run_batches(): void {
		for ( $i = 0; $i < 20 && '' === (string) ( Statement_Run::state()['finished'] ?? '' ); $i++ ) {
			Statement_Run::process_batch( Statement_Run::state()['run'] );
		}
	}

	public function test_the_plan_counts_who_gave_and_who_can_be_sent_one(): void {
		$plan = Statement_Run::plan( $this->year );

		$expected = [ $this->donors['ana'], $this->donors['ben'], $this->donors['cy'] ];
		sort( $expected );
		$this->assertSame( $expected, $plan['to_send'], 'A donation, a membership begun and a memorial each count.' );
		$this->assertSame( [ $this->donors['dee'] ], $plan['already'] );
		$this->assertSame( [ $this->donors['anonymous'] ], $plan['no_email'] );
		$this->assertNotContains( $this->donors['old'], array_merge( $plan['to_send'], $plan['already'], $plan['no_email'] ) );
	}

	public function test_starting_queues_a_batch_and_logs_one_run(): void {
		$this->assertSame( 3, Statement_Run::start( $this->year ) );

		$this->assertSame( 1, $this->pending_batches() );
		$this->assertTrue( Statement_Run::in_progress() );
		$this->assertSame( [], $this->sent, 'Nothing is sent in the request that starts it.' );

		$rows = $this->log_rows();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'tool_started', $rows[0]->event_type );
	}

	public function test_the_batches_send_each_statement_once(): void {
		add_filter( 'starter_shelter_statement_batch_size', static fn () => 2 );
		Statement_Run::start( $this->year );

		Statement_Run::process_batch( Statement_Run::state()['run'] );
		$this->assertCount( 2, $this->sent, 'The first batch.' );
		$this->assertSame( 2, $this->pending_batches(), 'It queued the next batch.' );

		$this->run_batches();

		$this->assertCount( 3, $this->sent );
		$this->assertEqualsCanonicalizing( [ 'ana@example.test', 'ben@example.test', 'cy@example.test' ], array_column( $this->sent, 'to' ) );
		foreach ( $this->sent as $email ) {
			$this->assertStringContainsString( "Your {$this->year} Giving Summary", $email['subject'] );
		}
		foreach ( [ 'ana', 'ben', 'cy' ] as $name ) {
			$this->assertNotSame( '', Helpers\statement_sent_on( $this->donors[ $name ], $this->year ) );
		}

		$state = Statement_Run::state();
		$this->assertNotSame( '', $state['finished'] );
		$this->assertSame( [ 3, 0, 0 ], [ $state['sent'], $state['skipped'], $state['failed'] ] );
		$this->assertFalse( Statement_Run::in_progress() );

		$visible = array_values( array_filter( $this->log_rows(), static fn ( $r ) => null === $r->run_id || str_starts_with( $r->event_type, 'tool_' ) ) );
		$this->assertCount( 1, $visible, 'One entry, with each email under it.' );
		$this->assertSame( "Year-end giving statements for {$this->year}: 3 sent, 0 skipped, 0 failed", Activity_Log::render_message( $visible[0] ) );
		$this->assertSame( [], array_filter( $this->log_rows(), static fn ( $r ) => 'record_edited' === $r->event_type ), 'Recording a sent statement is not an edit to the donor.' );
	}

	public function test_a_second_send_for_the_year_finds_no_one(): void {
		Statement_Run::start( $this->year );
		$this->run_batches();

		$started = Statement_Run::start( $this->year );

		$this->assertWPError( $started );
		$this->assertSame( 'nothing_to_send', $started->get_error_code() );
	}

	public function test_a_donor_sent_one_during_the_send_is_skipped(): void {
		add_filter( 'starter_shelter_statement_batch_size', static fn () => 1 );
		Statement_Run::start( $this->year );
		$last = max( Statement_Run::state()['donors'] );
		$this->assertTrue( Helpers\send_annual_statement( $last, $this->year ), 'Send Statement on the Donors list, meanwhile.' );
		$this->sent = [];

		$this->run_batches();

		$this->assertCount( 2, $this->sent );
		$this->assertSame( 1, Statement_Run::state()['skipped'] );
	}

	public function test_a_send_under_way_is_not_started_twice(): void {
		Statement_Run::start( $this->year );

		$again = Statement_Run::start( $this->year );

		$this->assertWPError( $again );
		$this->assertSame( 'in_progress', $again->get_error_code() );
	}

	public function test_a_send_that_stopped_can_be_started_again(): void {
		add_filter( 'starter_shelter_statement_batch_size', static fn () => 1 );
		Statement_Run::start( $this->year );
		Statement_Run::process_batch( Statement_Run::state()['run'] );
		Statement_Run::unschedule(); // A batch failed, and nothing was queued after it.

		$this->assertFalse( Statement_Run::in_progress() );
		$this->assertSame( 2, Statement_Run::start( $this->year ), 'Only the donors still waiting.' );
		$this->run_batches();
		$this->assertCount( 3, $this->sent );
	}

	public function test_the_screen_shows_who_a_send_would_reach(): void {
		$_GET['year'] = (string) $this->year;
		ob_start();
		Statements_Page::render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( "5 donors gave in {$this->year}.", $html );
		$this->assertStringContainsString( '1 already has their statement', $html );
		$this->assertStringContainsString( '1 has no email address', $html );
		$this->assertStringContainsString( 'value="Send 3 statements"', $html );
	}

	public function test_the_screen_offers_only_years_that_have_ended(): void {
		$this->assertSame( $this->year, Statements_Page::years()[0] );
		$this->assertNotContains( $this->year + 1, Statements_Page::years() );
	}
}
