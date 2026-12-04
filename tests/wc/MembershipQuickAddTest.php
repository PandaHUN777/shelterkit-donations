<?php
/**
 * Membership Quick Add: memberships paid by mail, in person or at an event,
 * entered one or several at a time from the Memberships list (#75).
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Membership_Quick_Add;
use WP_UnitTestCase;

final class MembershipQuickAddTest extends WP_UnitTestCase {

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
			'level'  => 'individual:family',
			'amount' => '',
			'date'   => wp_date( 'Y-m-d' ),
		];
	}

	private function membership_ids(): array {
		return get_posts( [ 'post_type' => 'skdon_membership', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
	}

	private function logged( string $event ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}skdon_activity_log WHERE event_type = %s", $event ) );
	}

	// ─── Adding ────────────────────────────────────────────────────

	public function test_several_memberships_are_added_at_once_and_counted_once_each(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign', 'name' => 'Spring Drive' ] );

		$outcome = Membership_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat ] ), // Empty amount: the level's price.
			$this->row( [ 'donor_name' => 'Sam Beta', 'donor_email' => 'sam@example.test', 'level' => 'business:contributing', 'business_name' => 'Beta Bakery', 'amount' => '75', 'campaign_id' => (string) $campaign ] ),
			$this->row( [] ), // Added and left empty.
		] );

		$this->assertArrayHasKey( 'results', $outcome, wp_json_encode( $outcome ) );
		$this->assertCount( 2, $outcome['results'], 'The empty row is not a membership.' );
		[ $family, $business ] = $this->membership_ids();

		$this->assertSame( $this->pat, (int) get_post_meta( $family, '_skdon_donor_id', true ) );
		$this->assertSame( 'family', get_post_meta( $family, '_skdon_tier', true ) );
		$this->assertSame( 'individual', get_post_meta( $family, '_skdon_membership_type', true ) );
		$this->assertEquals( 25, (float) get_post_meta( $family, '_skdon_amount', true ), 'The level\'s price.' );
		$this->assertSame( wp_date( 'Y-m-d' ), get_post_meta( $family, '_skdon_start_date', true ) );
		$this->assertEquals( 25, (float) get_post_meta( $this->pat, '_skdon_lifetime_giving', true ), 'Counted toward the member\'s giving, once.' );

		$sam = (int) get_post_meta( $business, '_skdon_donor_id', true );
		$this->assertSame( 'sam@example.test', get_post_meta( $sam, '_skdon_email', true ), 'A new member, by email.' );
		$this->assertSame( 'contributing', get_post_meta( $business, '_skdon_tier', true ) );
		$this->assertSame( 'business', get_post_meta( $business, '_skdon_membership_type', true ), 'Not the individual level of the same slug.' );
		$this->assertSame( 'Beta Bakery', get_post_meta( $business, '_skdon_business_name', true ) );
		$this->assertEquals( 75, (float) get_post_meta( $business, '_skdon_amount', true ), 'The amount typed.' );
		$this->assertSame( [ $campaign ], wp_get_object_terms( $business, 'skdon_campaign', [ 'fields' => 'ids' ] ) );

		$this->assertSame( [], wc_get_orders( [ 'limit' => -1, 'return' => 'ids' ] ), 'No WooCommerce order.' );
		$this->assertSame( 2, $this->logged( 'membership_created' ), 'Each is logged as created, once.' );
		$this->assertSame( [], $this->sent, 'Nothing ticked, so no one is emailed.' );
	}

	public function test_an_earlier_payment_starts_and_ends_on_its_own_day(): void {
		Membership_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'date' => '2025-12-03' ] ) ] );
		$id = $this->membership_ids()[0];

		$this->assertSame( '2025-12-03', get_post_meta( $id, '_skdon_start_date', true ) );
		$this->assertSame( '2026-12-03', get_post_meta( $id, '_skdon_end_date', true ) );
		$this->assertSame( '2025-12-03', get_the_date( 'Y-m-d', $id ) );
	}

	public function test_a_member_already_on_file_gets_a_new_membership(): void {
		Membership_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'date' => '2025-12-03' ] ) ] );
		Membership_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'level' => 'individual:supporting' ] ) ] );

		$ids = $this->membership_ids();
		$this->assertCount( 2, $ids, 'As at checkout: the renewal is a membership of its own.' );
		$this->assertSame( 'supporting', get_post_meta( $ids[1], '_skdon_tier', true ) );
		$this->assertEquals( 125, (float) get_post_meta( $this->pat, '_skdon_lifetime_giving', true ) );
	}

	public function test_kept_off_the_wall_when_asked(): void {
		Membership_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'is_anonymous' => '1' ] ) ] );

		$this->assertTrue( (bool) get_post_meta( $this->membership_ids()[0], '_skdon_is_anonymous', true ) );
	}

	public function test_the_welcome_goes_only_when_ticked(): void {
		$outcome = Membership_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat, 'email_donor' => '1' ] ),
			$this->row( [ 'donor_name' => 'Sam Beta', 'donor_email' => 'sam@example.test' ] ),
		] );

		$this->assertTrue( $outcome['results'][0]['donor_email'] );
		$this->assertArrayNotHasKey( 'donor_email', $outcome['results'][1] );
		$this->assertCount( 1, $this->sent, 'One welcome, the one ticked.' );
		$this->assertStringStartsWith( 'pat@example.test: Welcome to the', $this->sent[0] );
	}

	// ─── Mistakes ──────────────────────────────────────────────────

	public function test_one_mistake_adds_nothing_and_keeps_what_was_typed(): void {
		$lee     = $this->donor( 'Lee Gamma' );
		$outcome = Membership_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat ] ),
			$this->row( [ 'donor_id' => (string) $lee, 'level' => 'business:patron', 'amount' => 'abc', 'email_donor' => '1' ] ),
			$this->row( [ 'donor_id' => (string) $this->pat, 'level' => 'individual:no-such-level' ] ),
		] );

		$this->assertSame( [], $this->membership_ids(), 'All or nothing: the valid first row isn\'t added either.' );
		$this->assertSame( [ 1, 2 ], array_keys( $outcome['errors'] ) );
		$this->assertEqualsCanonicalizing( [ 'business_name', 'amount', 'email_donor' ], array_keys( $outcome['errors'][1] ) );
		$this->assertSame( [ 'level' ], array_keys( $outcome['errors'][2] ) );
		$this->assertSame( 'abc', $outcome['rows'][1]['amount'], 'What was typed comes back.' );
		$this->assertSame( 'business:patron', $outcome['rows'][1]['level'] );
	}

	public function test_a_business_name_left_from_an_individual_level_is_not_saved(): void {
		Membership_Quick_Add::submit( [ $this->row( [ 'donor_id' => (string) $this->pat, 'business_name' => 'Typed Then Changed' ] ) ] );

		$this->assertSame( '', get_post_meta( $this->membership_ids()[0], '_skdon_business_name', true ) );
	}

	// ─── The screens ───────────────────────────────────────────────

	public function test_the_memberships_list_has_a_quick_add_button(): void {
		set_current_screen( 'edit-skdon_membership' );
		Membership_Quick_Add::add_list_button();
		ob_start();
		do_action( 'admin_footer' );
		$html = (string) ob_get_clean();
		$GLOBALS['current_screen'] = null;

		$this->assertStringContainsString( '"Quick Add"', $html );
		$this->assertStringContainsString( 'page=' . Membership_Quick_Add::PAGE, str_replace( '\\/', '/', $html ) );
	}

	public function test_the_screen_offers_both_kinds_of_level_and_shows_each_mistake_by_its_field(): void {
		$html = $this->page();
		$this->assertStringContainsString( 'Quick Add Memberships', $html );
		$this->assertStringContainsString( '<h3>Member</h3>', $html );
		$this->assertStringContainsString( 'neither the welcome email nor the renewal reminder can reach them', $html );
		$this->assertStringNotContainsString( '[no_donor]', $html, 'A membership always has a member.' );
		$this->assertStringContainsString( '<optgroup label="Individual">', $html );
		$this->assertStringContainsString( '<optgroup label="Business">', $html );
		$this->assertMatchesRegularExpression( '/value="individual:family" data-type="individual" data-price="\$25\.00"/', $html );
		$this->assertStringContainsString( 'value="business:contributing" data-type="business"', $html );
		$this->assertStringContainsString( 'name="qa[0][business_name]"', $html );

		$_POST    = [
			'skdon_quick_add' => '1',
			'_wpnonce'        => wp_create_nonce( 'skdon_quick_add_memberships' ),
			'qa'              => [ $this->row( [ 'donor_id' => (string) $this->pat, 'level' => 'business:donor' ] ) ],
		];
		$_REQUEST = $_POST;
		Membership_Quick_Add::load();
		$html = $this->page();
		$_POST = $_REQUEST = [];

		$this->assertStringContainsString( 'Nothing was added.', $html );
		$this->assertStringContainsString( 'Enter the business&#039;s name.', $html );
		$this->assertMatchesRegularExpression( '/value="business:donor"[^>]*selected/', $html, 'The level chosen stays chosen.' );
	}

	public function test_what_was_added_is_shown_with_a_word_when_no_email_can_reach_the_member(): void {
		$lee     = $this->donor( 'Lee Gamma' );
		$outcome = Membership_Quick_Add::submit( [
			$this->row( [ 'donor_id' => (string) $this->pat ] ),
			$this->row( [ 'donor_id' => (string) $lee, 'level' => 'business:contributing', 'business_name' => 'Gamma Garage' ] ),
		] );
		set_transient( 'skdon_quick_add_tok2', [ 'user' => get_current_user_id(), 'screen' => Membership_Quick_Add::PAGE, 'results' => $outcome['results'] ], 60 );

		$_GET['added'] = 'tok2';
		$html          = $this->page();

		$this->assertStringContainsString( 'Added 2 memberships.', $html );
		$this->assertStringContainsString( 'Family Membership for Pat Alpha, $25.00, until ', $html );
		$this->assertStringContainsString( 'Contributing Business Membership for Gamma Garage (Lee Gamma), $50.00, until ', $html );
		$this->assertSame( 1, substr_count( $html, 'No email address, so no renewal reminder can reach them.' ), 'Only Lee has no email.' );
	}

	private function page(): string {
		ob_start();
		Membership_Quick_Add::render_page();
		return (string) ob_get_clean();
	}
}
