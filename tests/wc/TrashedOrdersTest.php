<?php
/**
 * An order moved to the trash, or deleted, stops its gifts counting (#91).
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Data_Integrity;
use Starter_Shelter\WooCommerce\Refund_Handler;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

final class TrashedOrdersTest extends WP_Ajax_UnitTestCase {

	private const HPOS_OPTION = 'woocommerce_custom_orders_table_enabled';

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_option_' . self::HPOS_OPTION );
		Activity_Log::leave_run();
		$_POST = [];
		parent::tear_down();
	}

	/** @return array<string, array{0: string}> */
	public static function storages(): array {
		return [
			'posts storage' => [ 'no' ],
			'HPOS'          => [ 'yes' ],
		];
	}

	/**
	 * Read and write orders in posts storage or HPOS. Through the option's
	 * value as read: WooCommerce refuses to save a switch while orders are
	 * out of sync, and the tests' orders never are synced.
	 */
	private function use_storage( string $hpos ): void {
		add_filter( 'pre_option_' . self::HPOS_OPTION, static fn () => $hpos );
		$this->assertSame(
			'yes' === $hpos,
			\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
			'The order storage switched.'
		);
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

	/**
	 * A paid order, recorded the way checkout records it.
	 *
	 * @param array<int, array{0: string, 1: float}> $lines SKU and amount.
	 */
	private function paid_order( array $lines ): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Pat' );
		$order->set_billing_last_name( 'Donor' );
		$order->set_billing_email( 'pat.donor@example.test' );
		foreach ( $lines as [ $sku, $amount ] ) {
			$order->add_product( $this->product( $sku, $amount ), 1, [ 'subtotal' => $amount, 'total' => $amount ] );
		}
		$order->calculate_totals( false );
		$order->save();
		$order->update_status( 'completed' );
		return wc_get_order( $order->get_id() );
	}

	/** @return int[] */
	private function records( int $order_id ): array {
		$records = Refund_Handler::records_for_order( $order_id );
		$this->assertNotEmpty( $records, 'The order recorded its gifts.' );
		return $records;
	}

	private function donor( int $record ): int {
		return (int) get_post_meta( $record, '_skdon_donor_id', true );
	}

	private function lifetime( int $record ): float {
		return (float) get_post_meta( $this->donor( $record ), '_skdon_lifetime_giving', true );
	}

	private function donations_total(): float {
		return (float) \Starter_Shelter\Abilities\Reports\dashboard_stats( [ 'period' => 'year' ] )['donations']['total'];
	}

	private function statement_total( int $record ): float {
		return (float) \Starter_Shelter\Abilities\Reports\annual_summary( [ 'donor_id' => $this->donor( $record ) ] )['grand_total'];
	}

	/** @return string[] The entries logged for a record, oldest first. */
	private function logged( int $record ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}skdon_activity_log WHERE object_id = %d AND event_type LIKE %s ORDER BY id ASC",
			$record,
			'gift_%'
		) );
		return array_map( [ Activity_Log::class, 'render_message' ], $rows );
	}

	private function counts( int $record, float $amount ): void {
		$this->assertSame( 'publish', get_post_status( $record ) );
		$this->assertSame( $amount, $this->lifetime( $record ), 'Lifetime giving counts it.' );
		$this->assertSame( $amount, $this->statement_total( $record ), 'The giving statement counts it.' );
	}

	private function does_not_count( int $record ): void {
		$this->assertSame( Refund_Handler::STATUS, get_post_status( $record ) );
		$this->assertSame( 0.0, $this->lifetime( $record ), 'Lifetime giving leaves it out.' );
		$this->assertSame( 0.0, $this->statement_total( $record ), 'The giving statement leaves it out.' );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_an_order_moved_to_the_trash_stops_its_gifts_counting_and_restoring_it_brings_them_back( string $hpos ): void {
		$this->use_storage( $hpos );
		$order    = $this->paid_order( [ [ 'shelter-donations', 40 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );
		$this->counts( $gift, 40.0 );
		$before = $this->donations_total();

		$order->delete( false );

		$this->assertSame( 'trash', wc_get_order( $id )->get_status(), 'The order is in the trash, and nothing saved it back out.' );
		$this->does_not_count( $gift );
		$this->assertSame( $before - 40, $this->donations_total(), 'Reports leave it out.' );
		$this->assertSame( 40.0, (float) get_post_meta( $gift, '_skdon_amount', true ), 'The gift keeps its amount for the history.' );

		$this->assertTrue( wc_get_order( $id )->untrash() );

		$this->assertSame( 'completed', wc_get_order( $id )->get_status() );
		$this->counts( $gift, 40.0 );
		$this->assertSame( $before, $this->donations_total() );
		$this->assertSame(
			[
				"Order #{$id} moved to the trash: Pat Donor's gift of $40.00 no longer counts",
				"Order #{$id} restored from the trash: Pat Donor's gift of $40.00 counts again",
			],
			array_slice( $this->logged( $gift ), -2 )
		);
	}

	public function test_the_orders_list_trashing_and_restoring_the_post_is_followed_with_posts_storage(): void {
		$this->use_storage( 'no' );
		$order    = $this->paid_order( [ [ 'shelter-donations', 25 ], [ 'shelter-donations-x', 50 ] ] );
		$id       = $order->get_id();
		[ $first, $second ] = $this->records( $id );

		// What the legacy orders list does: no WooCommerce order hook fires.
		$this->assertNotFalse( wp_trash_post( $id ) );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->does_not_count( $first );
		$this->does_not_count( $second );

		$this->assertNotFalse( wp_untrash_post( $id ) );
		$this->assertSame( 'wc-completed', get_post_status( $id ), 'Back in the status it had.' );
		$this->counts( $first, 75.0 );
		$this->assertSame( 'publish', get_post_status( $second ) );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_deleting_an_order_stops_its_gifts_counting_and_keeps_the_records( string $hpos ): void {
		$this->use_storage( $hpos );
		$order    = $this->paid_order( [ [ 'shelter-donations', 30 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );

		$order->delete( true );

		$this->assertFalse( wc_get_order( $id ) );
		$this->does_not_count( $gift );
		$this->assertSame( $id, (int) get_post_meta( $gift, '_skdon_wc_order_id', true ), 'The record still says which order it came from.' );
		$this->assertSame( [ "Order #{$id} deleted: Pat Donor's gift of $30.00 no longer counts" ], array_slice( $this->logged( $gift ), -1 ) );
		$this->assertSame( [], Refund_Handler::orphaned_records(), 'Nothing is left for Data Tools to flag.' );
	}

	public function test_the_orders_list_deleting_the_post_is_followed_with_posts_storage(): void {
		$this->use_storage( 'no' );
		$order    = $this->paid_order( [ [ 'shelter-donations', 30 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );

		$this->assertNotFalse( wp_trash_post( $id ) );
		$this->assertNotFalse( wp_delete_post( $id, true ) );

		$this->assertNull( get_post( $id ) );
		$this->does_not_count( $gift );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_a_cancelled_order_trashed_and_restored_stays_void( string $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->paid_order( [ [ 'shelter-donations', 20 ] ] );
		$id    = $order->get_id();
		$order->update_status( 'cancelled' );
		$order    = wc_get_order( $id );
		[ $gift ] = $this->records( $id );
		$this->does_not_count( $gift );
		$logged = count( $this->logged( $gift ) );

		$order->delete( false );
		$this->assertTrue( wc_get_order( $id )->untrash() );

		$this->assertSame( 'cancelled', wc_get_order( $id )->get_status() );
		$this->does_not_count( $gift );
		$this->assertCount( $logged, $this->logged( $gift ), 'Nothing changed, so nothing is logged.' );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_apply_past_refunds_reaches_orders_trashed_before_this_update( string $hpos ): void {
		$this->use_storage( $hpos );
		$order    = $this->paid_order( [ [ 'shelter-donations', 60 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );

		$this->without_trash_hooks( static fn () => $order->delete( false ) );
		$this->assertSame( 'trash', wc_get_order( $id )->get_status() );
		$this->counts( $gift, 60.0 );

		$result = Refund_Handler::reconcile_all();

		$this->assertSame( 1, $result['changed'] );
		$this->does_not_count( $gift );
	}

	/**
	 * @dataProvider storages
	 */
	public function test_gifts_whose_order_was_deleted_before_this_update_are_flagged_and_can_stop_counting( string $hpos ): void {
		$this->use_storage( $hpos );
		$kept     = $this->paid_order( [ [ 'shelter-donations', 15 ] ] );
		$order    = $this->paid_order( [ [ 'shelter-donations', 45 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );
		[ $kept_gift ] = $this->records( $kept->get_id() );
		$trashed  = $this->paid_order( [ [ 'shelter-donations-x', 10 ] ] );
		$this->without_trash_hooks( static fn () => $trashed->delete( false ) );

		$this->without_trash_hooks( static fn () => $order->delete( true ) );
		$this->assertSame( 'publish', get_post_status( $gift ), 'Before this update, its gift went on counting.' );

		$this->assertSame( [ $gift ], Refund_Handler::orphaned_records(), 'Only the gift whose order is gone; one in the trash still exists.' );

		$this->assertSame( 1, Refund_Handler::void_orphaned_records() );

		$this->assertSame( Refund_Handler::STATUS, get_post_status( $gift ) );
		$this->assertSame( 'publish', get_post_status( $kept_gift ) );
		$this->assertSame( [], Refund_Handler::orphaned_records() );
		$this->assertSame( [ "Order #{$id} no longer exists: Pat Donor's gift of $45.00 no longer counts" ], array_slice( $this->logged( $gift ), -1 ) );
		$this->assertSame( 0, Refund_Handler::void_orphaned_records(), 'Running it again changes nothing.' );
	}

	public function test_the_order_records_tab_lists_gifts_whose_order_was_deleted(): void {
		$this->use_storage( 'no' );
		ob_start();
		Data_Integrity::render_page();
		$this->assertStringContainsString( 'Gifts whose order was deleted', (string) ob_get_clean() );

		$order    = $this->paid_order( [ [ 'shelter-donations', 45 ] ] );
		[ $gift ] = $this->records( $order->get_id() );
		$this->without_trash_hooks( static fn () => $order->delete( true ) );

		ob_start();
		Data_Integrity::render_page();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( "Donation #{$gift}: $45.00", $html );
		$this->assertStringContainsString( 'id="sd-void-orphans"', $html );
	}

	public function test_stopping_them_counting_takes_an_administrator_and_is_one_tool_entry(): void {
		$this->use_storage( 'no' );
		$order    = $this->paid_order( [ [ 'shelter-donations', 45 ] ] );
		$id       = $order->get_id();
		[ $gift ] = $this->records( $id );
		$this->without_trash_hooks( static fn () => $order->delete( true ) );
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}skdon_activity_log" );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		$this->assertFalse( $this->void_orphans()['success'] );
		$this->assertSame( 'publish', get_post_status( $gift ) );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->assertSame( [ 'success' => true, 'data' => [ 'message' => '1 gift no longer counts.' ] ], $this->void_orphans() );
		$this->does_not_count( $gift );

		$rows    = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}skdon_activity_log ORDER BY id ASC" );
		$visible = array_values( array_filter( $rows, static fn ( $r ) => null === $r->run_id || str_starts_with( $r->event_type, 'tool_' ) ) );
		$this->assertCount( 1, $visible, 'One entry; the gift is listed under it.' );
		$this->assertSame( 'Gifts whose order was deleted: 1 no longer counts', Activity_Log::render_message( $visible[0] ) );
	}

	/** The Order Records button, as admin-ajax runs it. */
	private function void_orphans(): array {
		$_POST    = [ 'nonce' => wp_create_nonce( 'sd_data_integrity' ) ];
		$_REQUEST = $_POST;
		$this->_last_response = '';
		ob_start();
		try {
			Data_Integrity::ajax_void_orphans();
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			// wp_send_json() ends here.
		}
		$response = json_decode( $this->_last_response, true );
		$this->assertIsArray( $response );
		return $response;
	}

	/**
	 * Run something with the plugin's trash and delete hooks off: as on a
	 * site before this update.
	 */
	private function without_trash_hooks( callable $run ): void {
		$hooks = [
			[ 'woocommerce_trash_order', 'order_trashed', 10 ],
			[ 'woocommerce_before_delete_order', 'order_deleting', 10 ],
			[ 'trashed_post', 'order_post_trashed', 10 ],
			[ 'untrashed_post', 'order_post_restored', 10 ],
			[ 'before_delete_post', 'order_post_deleting', 5 ],
		];
		foreach ( $hooks as [ $hook, $method, $priority ] ) {
			$this->assertNotFalse( has_action( $hook, [ Refund_Handler::class, $method ] ) );
			remove_action( $hook, [ Refund_Handler::class, $method ], $priority );
		}
		try {
			$run();
		} finally {
			Refund_Handler::init();
		}
	}
}
