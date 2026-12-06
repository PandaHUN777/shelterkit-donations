<?php
/**
 * Memberships that don't expire (#99).
 *
 * Under Settings → General, Membership length can be "Doesn't expire": a new
 * membership then ends on 9999-12-31, so every check for a current
 * membership counts it and no renewal reminder reaches it. Nothing may add
 * time to that date: a day on is year 10000, which MySQL reads as no date.
 *
 * A member who buys another membership of the same type isn't renewing: the
 * newer one replaces the earlier one, which ends the day before and becomes
 * a past membership. A refund, or the newer one being removed, brings the
 * earlier one back.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use Starter_Shelter\Admin\List_Columns;
use Starter_Shelter\Admin\Quick_Actions;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Admin\Settings;
use Starter_Shelter\Core\Entity_Hydrator;
use Starter_Shelter\Core\Membership_Length;
use Starter_Shelter\Cron\Renewal_Reminder;
use Starter_Shelter\Helpers;
use Starter_Shelter\WooCommerce\Refund_Handler;
use WP_UnitTestCase;
use WPDieException;

use function Starter_Shelter\Abilities\Memberships\recognition_wall;

final class MembershipNoExpiryTest extends WP_UnitTestCase {

	private const OPTION = 'starter_shelter_options';

	private string $path = '';

	/** @var string[] Subjects of the emails sent. */
	private array $sent = [];

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		delete_option( self::OPTION );
		delete_option( Renewal_Reminder::START_OPTION );
		$this->clear_log();

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = (string) $atts['subject'];
			return true;
		}, 10, 2 );
		WC()->mailer();
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		if ( $this->path ) {
			wp_delete_file( $this->path );
		}
		unset( $_GET['tab'], $_GET[ Membership_Length::DONE_ARG ], $_GET[ Membership_Length::COUNT_ARG ], $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	// ─── Helpers ───────────────────────────────────────────────────

	private function set_length( string $length ): void {
		update_option( self::OPTION, array_merge( (array) get_option( self::OPTION, [] ), [ Membership_Length::SETTING => $length ] ) );
	}

	/** A day counted from today in the site's time zone, as Y-m-d. */
	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( Helpers\site_today(), wp_timezone() ) )->modify( "{$offset} days" )->format( 'Y-m-d' );
	}

	/**
	 * A membership, recorded through the ability, as checkout and Quick Add
	 * record one.
	 *
	 * @param array<string, mixed> $input Overrides.
	 */
	private function membership( string $email, string $paid, array $input = [] ): int {
		$result = wp_get_ability( 'shelter-memberships/create' )->execute( array_merge( [
			'donor_email' => $email,
			'donor_name'  => ucfirst( (string) strtok( $email, '@' ) ) . ' Member',
			'tier'        => 'single',
			'amount'      => 10,
			'date'        => $paid,
		], $input ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return (int) $result['membership_id'];
	}

	private function end_of( int $id ): string {
		return (string) get_post_meta( $id, '_skdon_end_date', true );
	}

	private function product( string $sku, float $price ): \WC_Product {
		$existing = wc_get_product( wc_get_product_id_by_sku( $sku ) );
		if ( $existing ) {
			return $existing;
		}
		$product = new \WC_Product_Simple();
		$product->set_name( 'Product ' . $sku );
		$product->set_regular_price( (string) $price );
		$product->set_sku( $sku );
		$product->save();
		return $product;
	}

	/** A paid order for one individual membership, recorded as checkout records it. */
	private function membership_order( string $email, string $level ): \WC_Order {
		$order   = wc_create_order();
		$order->set_billing_first_name( 'Pat' );
		$order->set_billing_last_name( 'Member' );
		$order->set_billing_email( $email );
		$item_id = $order->add_product( $this->product( 'shelter-memberships', 25 ), 1, [ 'subtotal' => 25, 'total' => 25 ] );
		$item    = $order->get_item( $item_id );
		$item->add_meta_data( 'membership-level', $level, true );
		$item->save();
		$order->calculate_totals( false );
		$order->save();
		$order->update_status( 'completed' );
		return wc_get_order( $order->get_id() );
	}

	private function clear_log(): void {
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );
	}

	/** @return string[] The log's entries for a record, as the screen words them. */
	private function logged( int $object_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}skdon_activity_log WHERE object_id = %d ORDER BY id ASC", $object_id ) );
		return array_map( [ Activity_Log::class, 'render_message' ], $rows );
	}

	/** @return string[] The members on the Members Wall. */
	private function wall(): array {
		return array_column( recognition_wall()['items'], 'display_name' );
	}

	/**
	 * Run an admin-post handler and return the query of the page it
	 * redirects to.
	 *
	 * @return array<string, string>
	 */
	private function redirect_query( callable $handler ): array {
		$redirect = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			$handler();
			$this->fail( 'The handler should redirect.' );
		} catch ( \RuntimeException $e ) {
			wp_parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
			return $query;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
	}

	// ─── The setting ───────────────────────────────────────────────

	public function test_a_new_membership_lasts_a_year_unless_set_not_to_expire(): void {
		$this->assertTrue( Membership_Length::memberships_expire(), 'A year, as before, until the setting is changed.' );
		$this->assertSame( '2027-03-01', $this->end_of( $this->membership( 'year@example.test', '2026-03-01' ) ) );

		$this->set_length( Membership_Length::NO_EXPIRY );

		$this->assertFalse( Membership_Length::memberships_expire() );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $this->membership( 'lasting@example.test', '2026-03-01' ) ) );
	}

	public function test_the_setting_keeps_only_the_lengths_it_offers(): void {
		Settings::register_settings();
		update_option( self::OPTION, [ '_tab' => 'general', Membership_Length::SETTING => 'none' ] );
		$this->assertSame( 'none', get_option( self::OPTION )[ Membership_Length::SETTING ] );

		update_option( self::OPTION, [ '_tab' => 'general', Membership_Length::SETTING => 'forever' ] );
		$this->assertSame( 'year', get_option( self::OPTION )[ Membership_Length::SETTING ] );
	}

	public function test_a_membership_that_does_not_expire_is_current_and_stays_on_the_wall(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$id = $this->membership( 'founder@example.test', '2019-05-01' );

		$this->assertTrue( Entity_Hydrator::get( 'skdon_membership', $id )['is_active'] );
		$this->assertSame( [ 'Founder Member' ], $this->wall(), 'Seven years on, still a member.' );
		$this->assertSame( "Doesn't expire", Helpers\format_membership_end( $this->end_of( $id ) ) );
	}

	// ─── Nothing adds time to it ───────────────────────────────────

	public function test_no_reminder_is_sent_for_a_membership_that_does_not_expire(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$id = $this->membership( 'lasting@example.test', $this->day( -300 ) );

		Renewal_Reminder::process_reminders();
		$this->assertSame( [], $this->sent, 'The daily job never reaches it.' );

		$sent = Renewal_Reminder::send( $id, true );
		$this->assertWPError( $sent, 'Not even by hand.' );
		$this->assertSame( 'does_not_expire', $sent->get_error_code() );
		$this->assertSame( [], $this->sent );
	}

	public function test_extend_and_renew_leave_a_membership_that_does_not_expire_alone(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$lasting = $this->membership( 'lasting@example.test', '2026-01-10' );
		$this->set_length( Membership_Length::ONE_YEAR );
		$dated = $this->membership( 'dated@example.test', '2026-01-10' );

		$query = wp_parse_url( Quick_Actions::handle_membership_bulk_actions( 'https://example.test/wp-admin/edit.php', 'sd_extend_30_days', [ $lasting, $dated ] ), PHP_URL_QUERY );
		wp_parse_str( (string) $query, $args );
		$this->assertSame( '1', $args['sd_count'], 'The dated one is extended.' );
		$this->assertSame( '1', $args['skdon_lasting'], 'The other is counted apart, for the notice.' );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $lasting ), 'Not 10000-01-30, which MySQL reads as no date.' );
		$this->assertSame( '2027-02-09', $this->end_of( $dated ) );

		$_GET['id']           = (string) $lasting;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sd_extend_' . $lasting );
		$single               = $this->redirect_query( [ Quick_Actions::class, 'handle_extend_membership' ] );
		unset( $_GET['id'] );
		$this->assertSame( '0', $single['sd_count'] );
		$this->assertSame( '1', $single['skdon_lasting'] );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $lasting ) );

		$renewed = wp_get_ability( 'shelter-memberships/renew' )->execute( [ 'membership_id' => $lasting, 'amount' => 10, 'order_id' => 1 ] );
		$this->assertWPError( $renewed );
		$this->assertSame( 'membership_does_not_expire', $renewed->get_error_code() );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $lasting ) );
	}

	public function test_the_list_offers_no_reminder_or_extension_for_a_membership_that_does_not_expire(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$lasting = $this->membership( 'lasting@example.test', '2026-01-10' );
		$this->set_length( Membership_Length::ONE_YEAR );
		$dated = $this->membership( 'dated@example.test', '2026-01-10' );

		$actions = List_Columns::add_row_actions( [], get_post( $lasting ) );
		$this->assertArrayNotHasKey( 'send_reminder', $actions );
		$this->assertArrayNotHasKey( 'extend', $actions );
		$actions = List_Columns::add_row_actions( [], get_post( $dated ) );
		$this->assertArrayHasKey( 'send_reminder', $actions );
		$this->assertArrayHasKey( 'extend', $actions );

		ob_start();
		List_Columns::render_column( 'expiry', $lasting );
		List_Columns::render_column( 'tier', $lasting );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Doesn&#039;t expire', $html );
		$this->assertStringNotContainsString( '/year', $html );
	}

	// ─── A newer membership replaces the earlier one ───────────────

	public function test_a_second_membership_replaces_the_first(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first = $this->membership( 'pat@example.test', '2025-01-10' );
		$this->clear_log();

		$second = $this->membership( 'pat@example.test', '2026-06-01', [ 'tier' => 'family', 'amount' => 25 ] );

		$this->assertSame( '2026-05-31', $this->end_of( $first ), 'It ends the day before the newer one starts.' );
		$this->assertSame( $second, (int) get_post_meta( $first, Membership_Length::REPLACED_BY_META, true ) );
		$this->assertFalse( Entity_Hydrator::get( 'skdon_membership', $first )['is_active'] );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $second ) );
		$this->assertSame( [ 'Pat Member' ], $this->wall(), 'Listed once.' );

		// The list says so, and offers nothing that would make it current again.
		ob_start();
		List_Columns::render_column( 'status', $first );
		$this->assertStringContainsString( '>Replaced<', (string) ob_get_clean() );
		$actions = List_Columns::add_row_actions( [], get_post( $first ) );
		$this->assertArrayNotHasKey( 'send_reminder', $actions );
		$this->assertArrayNotHasKey( 'extend', $actions );
		$this->assertSame( 'family', recognition_wall()['items'][0]['tier'], 'At the newer level.' );

		Record_Edit_Tracker::flush();
		$this->assertSame(
			[ sprintf( "Pat Member's membership ended: replaced by their newer one, #%d (%s)", $second, Helpers\get_tier_label( 'family' ) ) ],
			$this->logged( $first ),
			'One entry, and no "edited" entry for the end date it describes.'
		);
	}

	public function test_an_earlier_membership_recorded_later_does_not_replace_the_current_one(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$current = $this->membership( 'pat@example.test', '2026-06-01' );

		// Imported afterwards: an older membership, from a paper record.
		$older = $this->membership( 'pat@example.test', '2024-02-01' );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $current ) );
		$this->assertSame( '2026-05-31', $this->end_of( $older ) );
	}

	public function test_an_individual_and_a_business_membership_do_not_replace_each_other(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$individual = $this->membership( 'pat@example.test', '2025-01-10' );
		$business   = $this->membership( 'pat@example.test', '2026-06-01', [
			'membership_type' => 'business',
			'tier'            => 'contributing',
			'amount'          => 50,
			'business_name'   => 'Biscuit Bakery',
		] );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $individual ) );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $business ) );
		$this->assertFalse( metadata_exists( 'post', $individual, Membership_Length::REPLACED_BY_META ) );
	}

	public function test_a_dated_membership_is_not_replaced(): void {
		$dated = $this->membership( 'pat@example.test', '2026-01-10' );
		$this->set_length( Membership_Length::NO_EXPIRY );
		$this->membership( 'pat@example.test', '2026-06-01' );

		$this->assertSame( '2027-01-10', $this->end_of( $dated ), 'Left to end on its date; the button under Settings converts it.' );
	}

	public function test_refunding_the_newer_membership_brings_the_earlier_one_back(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first        = $this->membership( 'pat@example.test', '2025-01-10' );
		$order        = $this->membership_order( 'pat@example.test', 'family' );
		[ $second ]   = Refund_Handler::records_for_order( $order->get_id() );
		$second_start = (string) get_post_meta( $second, '_skdon_start_date', true );
		$ends         = ( new \DateTimeImmutable( $second_start ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$this->assertSame( $ends, $this->end_of( $first ), 'Checkout replaced it.' );

		$refund = wc_create_refund( [
			'order_id'   => $order->get_id(),
			'amount'     => 25,
			'line_items' => [ (int) array_key_first( $order->get_items() ) => [ 'qty' => 1, 'refund_total' => 25 ] ],
		] );
		$this->assertSame( Refund_Handler::STATUS, get_post_status( $second ) );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $first ), 'Current again.' );
		$this->assertFalse( metadata_exists( 'post', $first, Membership_Length::REPLACED_BY_META ) );
		$this->assertSame( [ 'Pat Member' ], $this->wall() );
		$this->assertContains(
			sprintf( "Pat Member's membership is current again: #%d, which replaced it, no longer counts", $second ),
			$this->logged( $first )
		);

		// The refund deleted and the order completed again: replaced again.
		$refund_id = $refund->get_id();
		$refund->delete( true );
		do_action( 'woocommerce_refund_deleted', $refund_id, $order->get_id() );
		wc_get_order( $order->get_id() )->update_status( 'completed' );

		$this->assertSame( 'publish', get_post_status( $second ) );
		$this->assertSame( $ends, $this->end_of( $first ) );
		$this->assertSame( $second, (int) get_post_meta( $first, Membership_Length::REPLACED_BY_META, true ) );
	}

	public function test_cancelling_the_newer_order_brings_the_earlier_one_back(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first = $this->membership( 'pat@example.test', '2025-01-10' );
		$order = $this->membership_order( 'pat@example.test', 'family' );
		$this->assertNotSame( Membership_Length::NEVER, $this->end_of( $first ) );

		$order->update_status( 'cancelled' );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $first ) );
	}

	public function test_trashing_or_deleting_the_newer_membership_brings_the_earlier_one_back(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first  = $this->membership( 'pat@example.test', '2025-01-10' );
		$second = $this->membership( 'pat@example.test', '2026-06-01' );

		wp_trash_post( $second );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $first ) );

		// Restored from the trash, WordPress makes it a draft: it counts
		// again once it's published.
		wp_untrash_post( $second );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $first ) );
		wp_publish_post( $second );
		$this->assertSame( '2026-05-31', $this->end_of( $first ) );

		wp_delete_post( $second, true );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $first ) );
		$this->assertFalse( metadata_exists( 'post', $first, Membership_Length::REPLACED_BY_META ) );
	}

	public function test_an_end_date_changed_by_hand_is_not_brought_back(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first  = $this->membership( 'pat@example.test', '2025-01-10' );
		$second = $this->membership( 'pat@example.test', '2026-06-01' );
		update_post_meta( $first, '_skdon_end_date', '2026-03-31' );

		wp_trash_post( $second );

		$this->assertSame( '2026-03-31', $this->end_of( $first ) );
		$this->assertFalse( metadata_exists( 'post', $first, Membership_Length::REPLACED_BY_META ) );
	}

	public function test_of_three_the_two_earlier_come_back_as_one(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first  = $this->membership( 'pat@example.test', '2024-01-10' );
		$second = $this->membership( 'pat@example.test', '2025-01-10' );
		$third  = $this->membership( 'pat@example.test', '2026-01-10' );
		$this->assertSame( '2025-01-09', $this->end_of( $first ), 'Replaced by the second, which the third replaced.' );
		$this->assertSame( '2026-01-09', $this->end_of( $second ) );

		wp_trash_post( $third );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $second ), 'Still one current membership.' );
		$this->assertSame( '2025-01-09', $this->end_of( $first ) );
	}

	// ─── Making the current ones not expire ────────────────────────

	public function test_make_current_lasting_changes_only_current_dated_memberships(): void {
		$current = $this->membership( 'current@example.test', $this->day( -100 ) );
		$ended   = $this->membership( 'ended@example.test', '2020-04-01' );
		$gone    = $this->membership( 'gone@example.test', $this->day( -50 ) );
		$this->assertIsArray( wp_get_ability( 'shelter-memberships/cancel' )->execute( [ 'membership_id' => $gone ] ) );
		// One member with two of the same type, as releases before 4.2.0
		// recorded an early renewal (#87): the later one is kept.
		$earlier = $this->membership( 'two@example.test', $this->day( -200 ) );
		$later   = $this->membership( 'two@example.test', $this->day( -20 ), [ 'start_date' => $this->day( -20 ) ] );
		$this->set_length( Membership_Length::NO_EXPIRY );
		$this->clear_log();

		$this->assertSame( [ $current, $earlier, $later ], Membership_Length::dated_current() );
		$this->assertSame( 3, Membership_Length::make_current_lasting() );

		$this->assertSame( Membership_Length::NEVER, $this->end_of( $current ) );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $later ) );
		$this->assertSame( $this->day( -21 ), $this->end_of( $earlier ) );
		$this->assertSame( '2021-04-01', $this->end_of( $ended ), 'An ended membership stays ended.' );
		$this->assertSame( '', $this->end_of( $gone ), 'A cancelled one stays cancelled.' );
		$this->assertSame( [], Membership_Length::dated_current() );

		global $wpdb;
		$rows    = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}skdon_activity_log ORDER BY id ASC" );
		$visible = array_values( array_filter( $rows, static fn ( $r ) => null === $r->run_id || str_starts_with( $r->event_type, 'tool_' ) ) );
		$this->assertCount( 1, $visible, 'One entry, each change under it.' );
		$this->assertSame( 'Made 3 current memberships not expire', Activity_Log::render_message( $visible[0] ) );
		$this->assertContains( 'Membership for Current Member set not to expire', array_map( [ Activity_Log::class, 'render_message' ], $rows ) );
	}

	public function test_the_settings_screen_offers_the_button_while_dated_memberships_remain(): void {
		$_GET['tab'] = 'general';
		$this->membership( 'current@example.test', $this->day( -100 ) );
		$page = static function (): string {
			ob_start();
			Settings::render_settings_page();
			return (string) ob_get_clean();
		};

		$this->assertStringNotContainsString( 'Make it not expire', $page(), 'Not while memberships last a year.' );

		$this->set_length( Membership_Length::NO_EXPIRY );
		$html = $page();
		$this->assertStringContainsString( 'Make it not expire', $html );
		$this->assertStringContainsString( Helpers\format_date( $this->day( 265 ) ), $html, 'Says when the first one ends.' );

		Membership_Length::make_current_lasting();
		$this->assertStringNotContainsString( 'Make it not expire', $page() );
	}

	public function test_the_button_is_for_administrators(): void {
		$id = $this->membership( 'current@example.test', $this->day( -100 ) );
		$this->set_length( Membership_Length::NO_EXPIRY );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Membership_Length::MAKE_LASTING );
		try {
			Membership_Length::handle_make_lasting();
			$this->fail( 'A shop manager is refused.' );
		} catch ( WPDieException $e ) {
			$this->assertNotSame( Membership_Length::NEVER, $this->end_of( $id ) );
		}

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Membership_Length::MAKE_LASTING );
		$query = $this->redirect_query( [ Membership_Length::class, 'handle_make_lasting' ] );
		$this->assertSame( 'done', $query[ Membership_Length::DONE_ARG ] );
		$this->assertSame( '1', $query[ Membership_Length::COUNT_ARG ] );
		$this->assertSame( Membership_Length::NEVER, $this->end_of( $id ) );
	}

	public function test_the_button_does_nothing_while_memberships_last_a_year(): void {
		$id = $this->membership( 'current@example.test', $this->day( -100 ) );
		$_REQUEST['_wpnonce'] = wp_create_nonce( Membership_Length::MAKE_LASTING );

		$query = $this->redirect_query( [ Membership_Length::class, 'handle_make_lasting' ] );

		$this->assertSame( '0', $query[ Membership_Length::COUNT_ARG ] );
		$this->assertNotSame( Membership_Length::NEVER, $this->end_of( $id ) );
	}

	// ─── Import ────────────────────────────────────────────────────

	/** @return array<string, string> Each imported member's start and end dates. */
	private function import( string $rows ): array {
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
		$this->path = wp_tempnam( 'memberships.csv' );
		file_put_contents( $this->path, "email,membership_type,tier,amount,start_date,end_date\n" . $rows );
		$started = CSV_Importer::start_import( 'memberships', $this->path, [ 'create_donors' => true, 'skip_duplicates' => true, 'file_name' => 'memberships.csv' ] );
		do {
			$batch = CSV_Importer::process_batch( $started['import_key'] );
		} while ( ! $batch['done'] );
		$this->assertSame( 0, (int) ( $batch['results']['errors'] ?? 0 ), wp_json_encode( $batch['results'] ) );

		$dates = [];
		foreach ( get_posts( [ 'post_type' => 'skdon_membership', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
			$email           = (string) get_post_meta( (int) get_post_meta( $id, '_skdon_donor_id', true ), '_skdon_email', true );
			$dates[ $email ] = get_post_meta( $id, '_skdon_start_date', true ) . ' ' . $this->end_of( $id );
		}
		ksort( $dates );
		return $dates;
	}

	public function test_an_import_keeps_the_dates_in_the_file(): void {
		$dates = $this->import(
			"dated@example.test,individual,single,10,2025-03-01,2026-02-15\n"
			. "lasting@example.test,individual,single,10,2025-03-01,9999-12-31\n"
			. "blank@example.test,individual,single,10,2025-03-01,\n"
		);

		$this->assertSame( [
			'blank@example.test'   => '2025-03-01 2026-03-01',
			'dated@example.test'   => '2025-03-01 2026-02-15',
			'lasting@example.test' => '2025-03-01 ' . Membership_Length::NEVER,
		], $dates, 'Each used to start on the day of the import and end a year later.' );
	}

	public function test_an_import_with_no_end_date_follows_the_setting(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );

		$this->assertSame(
			[ 'blank@example.test' => '2025-03-01 ' . Membership_Length::NEVER ],
			$this->import( "blank@example.test,individual,single,10,2025-03-01,\n" )
		);
	}

	// ─── What members see ──────────────────────────────────────────

	public function test_my_memberships_shows_no_end_date_price_per_year_or_reminders(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$first  = $this->membership( 'pat@example.test', '2025-01-10' );
		$second = $this->membership( 'pat@example.test', '2026-06-01', [ 'tier' => 'family', 'amount' => 25 ] );

		$active_memberships  = [ Entity_Hydrator::get( 'skdon_membership', $second ) ];
		$expired_memberships = [ Entity_Hydrator::get( 'skdon_membership', $first ) ];
		$list_publicly       = true;
		$renewal_reminders   = true;
		update_option( self::OPTION, array_merge( (array) get_option( self::OPTION ), [ 'membership_page' => self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] ) ] ) );

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/myaccount/my-memberships.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Doesn&#039;t expire.', $html );
		$this->assertStringNotContainsString( '/year', $html );
		$this->assertStringNotContainsString( 'value="renewal_reminders"', $html, 'Nothing to be reminded of.' );
		$this->assertStringContainsString( 'Replaced by a newer membership: ' . esc_html( Helpers\get_tier_label( 'family' ) ) . '.', $html );
		$this->assertStringNotContainsString( 'Rejoin', $html, 'Not beside a current membership.' );
	}

	public function test_the_welcome_email_says_the_membership_does_not_expire(): void {
		$this->set_length( Membership_Length::NO_EXPIRY );
		$id      = $this->membership( 'pat@example.test', '2026-06-01' );
		$heading = 'Welcome';
		$data    = [ 'membership' => Entity_Hydrator::get( 'skdon_membership', $id ), 'donor' => [ 'first_name' => 'Pat' ] ];

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/emails/membership-welcome-plain.php';
		$text = (string) ob_get_clean();

		$this->assertStringContainsString( "Expiration Date: Doesn&#039;t expire\n", $text );
		$this->assertStringNotContainsString( '9999', $text );
	}
}
