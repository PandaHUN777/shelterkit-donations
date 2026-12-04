<?php
/**
 * Donation Quick Add: donations received by mail, in person or at an event,
 * entered one or several at a time from the Donations list (#75).
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Donation_Quick_Add;
use Starter_Shelter\Admin\Memorial_Quick_Add;
use WP_UnitTestCase;

final class DonationQuickAddTest extends WP_UnitTestCase {

	/** @var string[] Recipients and subjects of the emails sent. */
	private array $sent = [];

	private int $pat;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->sent = [];
		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = $atts['to'] . ': ' . $atts['subject'];
			return true;
		}, 10, 2 );
		// The plugin's emails hook their triggers when WooCommerce builds them.
		WC()->mailer();
		\Starter_Shelter\Emails\Email_Factory::register_emails( [] );

		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );

		$this->pat = $this->donor( 'Pat Alpha', 'pat@example.test' );
	}

	public function tear_down(): void {
		$_GET = [];
		parent::tear_down();
	}

	private function donor( string $name, string $email = '' ): int {
		$id = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => $name ] );
		update_post_meta( $id, '_skdon_display_name', $name );
		update_post_meta( $id, '_skdon_email', $email );
		return $id;
	}

	/** A row as the form posts it, with what this test changes. */
	private function row( array $values ): array {
		return $values + [
			'allocation' => 'general-fund',
			'date'       => wp_date( 'Y-m-d' ),
		];
	}

	private function donation_ids(): array {
		return get_posts( [ 'post_type' => 'skdon_donation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
	}

	private function logged( string $event ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}skdon_activity_log WHERE event_type = %s", $event ) );
	}

	// ─── Adding ────────────────────────────────────────────────────

	public function test_several_donations_are_added_at_once_and_counted_once_each(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign', 'name' => 'Spring Drive' ] );

		$outcome = Donation_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '25', 'allocation' => 'medical-care' ] ),
			$this->row( [ 'donor_name' => 'Sam Beta', 'donor_email' => 'sam@example.test', 'amount' => '$1,250.00', 'dedication' => 'For Rex', 'campaign_id' => (string) $campaign ] ),
			$this->row( [] ), // Added and left empty.
		] );

		$this->assertArrayHasKey( 'results', $outcome, wp_json_encode( $outcome ) );
		$this->assertCount( 2, $outcome['results'], 'The empty row is not a donation.' );
		[ $first, $second ] = $this->donation_ids();

		$this->assertSame( $this->pat, (int) get_post_meta( $first, '_skdon_donor_id', true ) );
		$this->assertEquals( 25, (float) get_post_meta( $first, '_skdon_amount', true ) );
		$this->assertSame( 'medical-care', get_post_meta( $first, '_skdon_allocation', true ) );
		$this->assertEquals( 25, (float) get_post_meta( $this->pat, '_skdon_lifetime_giving', true ), 'Counted toward the donor\'s giving, once.' );

		$sam = (int) get_post_meta( $second, '_skdon_donor_id', true );
		$this->assertSame( 'sam@example.test', get_post_meta( $sam, '_skdon_email', true ), 'A new donor, by email.' );
		$this->assertTrue( $outcome['results'][1]['donor_created'] );
		$this->assertEquals( 1250, (float) get_post_meta( $second, '_skdon_amount', true ) );
		$this->assertSame( 'general-fund', get_post_meta( $second, '_skdon_allocation', true ) );
		$this->assertSame( 'For Rex', get_post_meta( $second, '_skdon_dedication', true ) );
		$this->assertSame( [ $campaign ], wp_get_object_terms( $second, 'skdon_campaign', [ 'fields' => 'ids' ] ), 'Counted toward its campaign.' );

		$this->assertSame( 0, (int) get_post_meta( $second, '_skdon_wc_order_id', true ), 'No WooCommerce order.' );
		$this->assertSame( [], wc_get_orders( [ 'limit' => -1, 'return' => 'ids' ] ) );
		$this->assertSame( 2, $this->logged( 'donation_created' ), 'Each is logged as created, once.' );
		$this->assertSame( [], $this->sent, 'Nothing ticked, so no one is emailed.' );
	}

	public function test_a_gift_with_no_donor_named_goes_to_the_shared_anonymous_donor(): void {
		$outcome = Donation_Quick_Add::submit( [
			$this->row( [ 'no_donor' => '1', 'amount' => '12.50' ] ),
			// A name typed before the box was ticked is not a donor.
			$this->row( [ 'no_donor' => '1', 'donor_name' => 'Left Over', 'amount' => '7' ] ),
		] );

		$this->assertArrayHasKey( 'results', $outcome, wp_json_encode( $outcome ) );
		[ $jar, $other ] = $this->donation_ids();
		$anonymous       = (int) get_post_meta( $jar, '_skdon_donor_id', true );

		$this->assertTrue( (bool) get_post_meta( $anonymous, '_skdon_is_anonymous', true ), 'The shared Anonymous donor.' );
		$this->assertSame( $anonymous, (int) get_post_meta( $other, '_skdon_donor_id', true ), 'One record for every unnamed gift.' );
		$this->assertTrue( (bool) get_post_meta( $jar, '_skdon_is_anonymous', true ), 'The gift is anonymous too.' );
		$this->assertEquals( 12.5, (float) get_post_meta( $jar, '_skdon_amount', true ) );
		$this->assertSame( [], get_posts( [ 'post_type' => 'skdon_donor', 'title' => 'Left Over', 'fields' => 'ids' ] ) );
	}

	public function test_a_receipt_goes_only_when_ticked(): void {
		$outcome = Donation_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '25', 'email_donor' => '1' ] ),
			$this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '30' ] ),
		] );

		$this->assertTrue( $outcome['results'][0]['donor_email'] );
		$this->assertArrayNotHasKey( 'donor_email', $outcome['results'][1] );
		$this->assertCount( 1, $this->sent, 'One receipt, the one ticked.' );
		$this->assertStringStartsWith( 'pat@example.test: Thank you for your donation', $this->sent[0] );
		$this->assertSame( 1, $this->logged( 'email_sent' ) );
	}

	public function test_an_earlier_date_is_kept(): void {
		Donation_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '25', 'date' => '2025-12-03' ] ) ] );
		$id = $this->donation_ids()[0];

		$this->assertSame( '2025-12-03 12:00:00', get_post_meta( $id, '_skdon_donation_date', true ) );
		$this->assertSame( '2025-12-03', get_the_date( 'Y-m-d', $id ) );
	}

	// ─── Mistakes ──────────────────────────────────────────────────

	public function test_one_mistake_adds_nothing_and_keeps_what_was_typed(): void {
		$outcome = Donation_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '25' ] ),
			$this->row( [ 'donor_name' => 'Sam Beta', 'amount' => 'abc', 'allocation' => 'no-such-fund', 'dedication' => str_repeat( 'x', 501 ), 'date' => '2999-01-01' ] ),
		] );

		$this->assertSame( [], $this->donation_ids(), 'All or nothing: the valid first row isn\'t added either.' );
		$this->assertSame( [ 1 ], array_keys( $outcome['errors'] ) );
		$this->assertEqualsCanonicalizing( [ 'amount', 'allocation', 'dedication', 'date' ], array_keys( $outcome['errors'][1] ) );
		$this->assertSame( 'abc', $outcome['rows'][1]['amount'], 'What was typed comes back.' );
	}

	public function test_a_receipt_needs_someone_to_send_it_to(): void {
		$lee     = $this->donor( 'Lee Gamma' );
		$outcome = Donation_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $lee, 'amount' => '25', 'email_donor' => '1' ] ),
			$this->row( [ 'donor_name' => 'Sam Beta', 'amount' => '25', 'email_donor' => '1' ] ),
			$this->row( [ 'no_donor' => '1', 'amount' => '25', 'email_donor' => '1' ] ),
		] );

		$this->assertArrayHasKey( 'email_donor', $outcome['errors'][0], 'A donor on file without an email…' );
		$this->assertArrayHasKey( 'email_donor', $outcome['errors'][1], '…a new donor entered without one…' );
		$this->assertArrayHasKey( 'email_donor', $outcome['errors'][2], '…or no donor at all.' );
	}

	public function test_a_name_already_on_file_is_asked_about(): void {
		$this->donor( 'Lee Gamma' );
		$row = $this->row( [ 'donor_name' => 'Lee Gamma', 'amount' => '25' ] );

		$this->assertArrayHasKey( 'donor_duplicate', Donation_Quick_Add::submit( [ $row ] )['errors'][0] );
		$this->assertArrayHasKey( 'results', Donation_Quick_Add::submit( [ $row + [ 'new_donor_confirmed' => '1' ] ] ) );
	}

	// ─── The screens ───────────────────────────────────────────────

	public function test_the_donations_list_has_a_quick_add_button(): void {
		set_current_screen( 'edit-skdon_donation' );
		Donation_Quick_Add::add_list_button();
		ob_start();
		do_action( 'admin_footer' );
		$html = (string) ob_get_clean();
		$GLOBALS['current_screen'] = null;

		$this->assertStringContainsString( '"Quick Add"', $html );
		$this->assertStringContainsString( 'page=' . Donation_Quick_Add::PAGE, str_replace( '\\/', '/', $html ) );
		$this->assertStringNotContainsString( 'page=' . Memorial_Quick_Add::PAGE . '"', str_replace( '\\/', '/', $html ), 'Its own screen, not the memorials\'.' );
	}

	public function test_the_screen_offers_the_funds_and_shows_each_mistake_by_its_field(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'Quick Add Donations', $html );
		$this->assertStringContainsString( 'name="qa[0][no_donor]"', $html );
		$this->assertStringContainsString( '<option value="medical-care"', $html );
		$this->assertMatchesRegularExpression( '/<option value="general-fund"\s+selected/', $html, 'A new row starts on the General Fund.' );
		$this->assertStringContainsString( 'name="qa[__INDEX__][amount]"', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="qa\[0\]\[email_donor\]"[^>]*checked/', $html, 'The receipt box is unticked by default.' );

		$_POST    = [
			'skdon_quick_add' => '1',
			'_wpnonce'        => wp_create_nonce( 'skdon_quick_add_donations' ),
			'qa'              => [ $this->row( [ 'donor_id' => (string) $this->pat, 'amount' => '' ] ) ],
		];
		$_REQUEST = $_POST;
		Donation_Quick_Add::load();
		$html = $this->page();
		$_POST = $_REQUEST = [];

		$this->assertStringContainsString( 'Nothing was added.', $html );
		$this->assertStringContainsString( 'Enter an amount greater than zero.', $html );
		$this->assertStringContainsString( 'aria-invalid="true"', $html );
	}

	public function test_what_was_added_is_shown_once_on_its_own_screen(): void {
		$outcome = Donation_Quick_Add::submit( [ $this->row( [ 'no_donor' => '1', 'amount' => '12.50' ] ) ] );
		set_transient( 'skdon_quick_add_tok1', [ 'user' => get_current_user_id(), 'screen' => Donation_Quick_Add::PAGE, 'results' => $outcome['results'] ], 60 );

		$_GET['added'] = 'tok1';
		ob_start();
		Memorial_Quick_Add::render_page();
		$elsewhere = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'Added 1 donation.', $elsewhere, 'Another screen leaves it alone.' );

		$html = $this->page();
		$this->assertStringContainsString( 'Added 1 donation.', $html );
		$this->assertStringContainsString( 'to General Fund, with no donor named.', $html, 'Not "(new donor)", though the first such gift creates the Anonymous record.' );
		$this->assertStringNotContainsString( 'Added 1 donation.', $this->page(), 'Shown once.' );
	}

	private function page(): string {
		ob_start();
		Donation_Quick_Add::render_page();
		return (string) ob_get_clean();
	}
}
