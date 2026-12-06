<?php
/**
 * Membership levels: what each is called (#77), and the variation each is
 * sold as (#86).
 *
 * Individual and business levels share slugs (Contributing, Supporting, …),
 * and their labels were read from a key the levels don't have, so every
 * screen showed the slug, and the two types were counted together.
 *
 * Every membership bought through the form went on the product's first
 * variation, because the variations' names ("Patron - $750") never matched
 * the slug the form sends. The record then took the level of that
 * variation: a $1,000 Benefactor membership was recorded as Single. Each
 * level is now linked to its own variation by slug, the record takes the
 * level chosen on the form, and Data Tools corrects the memberships
 * recorded before.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Data_Integrity;
use Starter_Shelter\Admin\Dashboard_Widget;
use Starter_Shelter\Admin\List_Columns;
use Starter_Shelter\Admin\Product_Sync_Checker;
use Starter_Shelter\Admin\Record_Edit_Tracker;
use Starter_Shelter\Admin\Settings;
use Starter_Shelter\Core\Activator;
use Starter_Shelter\Core\Config;
use Starter_Shelter\Core\Membership_Levels;
use Starter_Shelter\Helpers;
use Starter_Shelter\WooCommerce\Cart_Handler;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

use function Starter_Shelter\Abilities\Reports\dashboard_stats;
use function Starter_Shelter\REST\get_tiers;

final class MembershipLevelsTest extends WP_Ajax_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		Record_Edit_Tracker::reset();
		$this->clear_log();
	}

	public function tear_down(): void {
		Activity_Log::leave_run();
		Config::delete_override( 'tiers', 'tiers' );
		Product_Sync_Checker::invalidate_cache();
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	// ─── Helpers ───────────────────────────────────────────────────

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

	/** @return string[] The log's entries a screen shows: runs, and entries outside a run. */
	private function visible_log(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}skdon_activity_log ORDER BY id ASC" );
		$rows = array_filter( $rows, static fn ( $r ) => null === $r->run_id || str_starts_with( (string) $r->event_type, 'tool_' ) );
		return array_values( array_map( [ Activity_Log::class, 'render_message' ], $rows ) );
	}

	/**
	 * The membership products as a fresh install creates them.
	 *
	 * @return array{individual: \WC_Product, business: \WC_Product}
	 */
	private function products(): array {
		delete_option( 'skdon_products_created' );
		Activator::maybe_create_products();
		return [
			'individual' => Membership_Levels::product( 'individual' ),
			'business'   => Membership_Levels::product( 'business' ),
		];
	}

	/**
	 * A membership product as an earlier version, or the shelter, named its
	 * variations.
	 *
	 * @param array<string, float> $names Variation name => price.
	 */
	private function old_product( string $type, array $names ): \WC_Product {
		$attribute = new \WC_Product_Attribute();
		$attribute->set_name( 'Membership Level' );
		$attribute->set_options( array_keys( $names ) );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new \WC_Product_Variable();
		$product->set_name( 'business' === $type ? 'Business Memberships' : 'Shelter Memberships' );
		$product->set_sku( 'business' === $type ? 'shelter-memberships-business' : 'shelter-memberships' );
		$product->set_attributes( [ $attribute ] );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_tax_status( 'none' );
		$product_id = $product->save();

		foreach ( $names as $name => $price ) {
			$variation = new \WC_Product_Variation();
			$variation->set_parent_id( $product_id );
			$variation->set_regular_price( (string) $price );
			$variation->set_virtual( true );
			$variation->set_attributes( [ 'membership-level' => $name ] );
			$variation->save();
		}
		\WC_Product_Variable::sync( $product_id );

		update_option( Membership_Levels::PRODUCT_OPTIONS[ $type ], $product_id );
		return wc_get_product( $product_id );
	}

	/** @return array<string, string> Each variation's name => the level it is linked to. */
	private function linked( string $type ): array {
		$linked = [];
		foreach ( Membership_Levels::product( $type )->get_children() as $id ) {
			$variation = wc_get_product( $id );
			$linked[ (string) $variation->get_attribute( 'membership-level' ) ] = (string) $variation->get_meta( Membership_Levels::VARIATION_META );
		}
		return $linked;
	}

	/** The variation the form's add-to-cart picks for a level. */
	private function variation_for( \WC_Product $product, string $slug, string $product_type ): int {
		$found = ( new \ReflectionMethod( Cart_Handler::class, 'find_variation' ) )->invoke( null, $product, [ 'tier' => $slug ], $product_type );
		$this->assertIsArray( $found );
		return (int) $found['variation_id'];
	}

	/**
	 * Save Settings → Data's level tables as the screen posts them.
	 *
	 * @param array<string, array{label: string, amount: float}> $individual By slug.
	 * @param array<string, array{label: string, amount: float}> $business   By slug.
	 */
	private function save_levels( array $individual, array $business ): void {
		$fields = static fn ( array $levels ): array => [
			'slugs'   => array_map( 'strval', array_keys( $levels ) ),
			'labels'  => array_column( $levels, 'label' ),
			'amounts' => array_map( 'strval', array_column( $levels, 'amount' ) ),
		];
		$_POST = [
			'sd_ind_tiers' => $fields( $individual ),
			'sd_biz_tiers' => $fields( $business ),
		];
		( new \ReflectionMethod( Settings::class, 'save_data_tab' ) )->invoke( null );
		$_POST = [];
	}

	/**
	 * A paid order for one membership, with the line as checkout writes it.
	 *
	 * @param array<string, mixed> $values The cart item's values, as the form put them.
	 */
	private function checkout( int $variation_id, float $price, array $values, string $email = 'pat.member@example.test' ): \WC_Order {
		$order = wc_create_order();
		$order->set_billing_first_name( 'Pat' );
		$order->set_billing_last_name( 'Member' );
		$order->set_billing_email( $email );
		$item_id = $order->add_product( wc_get_product( $variation_id ), 1, [ 'subtotal' => $price, 'total' => $price ] );
		$item    = $order->get_item( $item_id );
		Cart_Handler::save_cart_item_to_order( $item, 'cart_key', $values, $order );
		$item->save();
		$order->calculate_totals( false );
		$order->save();
		$order->update_status( 'completed' );
		return wc_get_order( $order->get_id() );
	}

	private function record_of( \WC_Order $order ): int {
		$ids = get_posts( [
			'post_type'   => 'skdon_membership',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => '_skdon_wc_order_id',
			'meta_value'  => $order->get_id(),
		] );
		$this->assertCount( 1, $ids, 'One membership from the order.' );
		return (int) $ids[0];
	}

	/**
	 * A membership, recorded through the ability, as Quick Add records one.
	 *
	 * @param array<string, mixed> $input Overrides.
	 */
	private function membership( string $email, array $input = [] ): int {
		$result = wp_get_ability( 'shelter-memberships/create' )->execute( array_merge( [
			'donor_email' => $email,
			'donor_name'  => ucfirst( (string) strtok( $email, '@' ) ) . ' Member',
			'tier'        => 'single',
			'amount'      => 10,
		], $input ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return (int) $result['membership_id'];
	}

	/**
	 * Run an AJAX handler and return its JSON reply.
	 *
	 * @param array<string, mixed> $post The request.
	 * @return array<string, mixed>
	 */
	private function ajax( callable $handler, array $post ): array {
		$_POST                = $post;
		$_REQUEST             = $post;
		$this->_last_response = '';
		ob_start();
		try {
			$handler();
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			// wp_send_json_*() ends here.
			unset( $e );
		}
		if ( ob_get_level() > 0 && '' === $this->_last_response ) {
			$this->_last_response = (string) ob_get_clean();
		}
		return (array) json_decode( $this->_last_response, true );
	}

	// ─── What a level is called (#77) ──────────────────────────────

	public function test_a_level_is_called_what_its_type_calls_it(): void {
		$this->assertSame( 'Contributing Membership', Helpers\get_tier_label( 'contributing' ) );
		$this->assertSame( 'Contributing Business Membership', Helpers\get_tier_label( 'contributing', 'business' ), 'Not the individual level that shares its slug.' );
		$this->assertSame( 'Patron Business Membership', Helpers\get_tier_label( 'patron', 'business_membership' ) );
		$this->assertSame( 'Single Membership', Helpers\get_tier_label( 'single', 'business' ), 'A record whose type and level disagree still gets a name.' );
		$this->assertSame( 'Gold Star', Helpers\get_tier_label( 'gold-star' ), 'A level since removed: its slug, in words.' );

		$this->assertSame( 1000.0, Helpers\get_tier_amount( 'benefactor' ) );
		$this->assertCount( 7, Helpers\get_tier_benefits( 'benefactor', 'business' ) );
	}

	public function test_a_label_set_in_settings_is_the_one_shown(): void {
		$tiers                                 = Config::get_item( 'tiers', 'tiers' );
		$tiers['individual']['patron']['label'] = 'Friend of the Shelter';
		// A level written by hand in the older shape.
		$tiers['individual']['legacy'] = [ 'name' => 'Legacy Circle', 'price' => 30 ];
		Config::save_override( 'tiers', 'tiers', $tiers );

		$this->assertSame( 'Friend of the Shelter', Helpers\get_tier_label( 'patron' ) );
		$this->assertSame( 'Patron Business Membership', Helpers\get_tier_label( 'patron', 'business' ) );
		$this->assertSame( 'Legacy Circle', Helpers\get_tier_label( 'legacy' ) );
		$this->assertSame( 30.0, Membership_Levels::get( 'legacy' )['amount'] );
	}

	public function test_screens_show_the_level_with_its_type(): void {
		$individual = $this->membership( 'pat@example.test', [ 'tier' => 'patron', 'amount' => 750 ] );
		$business   = $this->membership( 'shop@example.test', [ 'tier' => 'patron', 'amount' => 750, 'membership_type' => 'business', 'business_name' => 'Corner Shop' ] );

		$this->assertStringContainsString( 'Patron Membership (', get_the_title( $individual ) );
		$this->assertStringContainsString( 'Patron Business Membership (', get_the_title( $business ) );
		$this->assertContains( 'Pat Member joined: Patron Membership', $this->logged( $individual ) );
		$this->assertContains( 'Shop Member joined: Patron Business Membership', $this->logged( $business ) );

		// The list's Tier column showed the slug, and never the price.
		ob_start();
		List_Columns::render_column( 'tier', $business );
		$column = (string) ob_get_clean();
		$this->assertStringContainsString( 'Patron Business Membership', $column );
		$this->assertStringContainsString( esc_html( Helpers\format_currency( 750.0 ) ), $column );

		$activity = ( new \ReflectionMethod( Dashboard_Widget::class, 'get_recent_activity' ) )->invoke( null );
		$texts    = implode( "\n", array_column( $activity, 'text' ) );
		$this->assertStringContainsString( 'joined: Patron Business Membership', $texts );
		$this->assertStringContainsString( 'joined: Patron Membership', $texts );
	}

	public function test_rest_lists_a_types_levels(): void {
		$request = new \WP_REST_Request( 'GET', '/shelter/v1/tiers' );
		$request->set_param( 'type', 'business' );

		$levels = get_tiers( $request )->get_data();

		$this->assertSame( [ 'contributing', 'supporting', 'donor', 'sustaining', 'patron', 'benefactor' ], array_column( $levels, 'slug' ), 'It read the wrong key, and listed none.' );
		$this->assertSame( 'Contributing Business Membership', $levels[0]['label'] );
		$this->assertSame( Helpers\format_currency( 50.0 ), $levels[0]['price_formatted'] );
	}

	public function test_reports_count_individual_and_business_levels_apart(): void {
		$this->membership( 'one@example.test', [ 'tier' => 'contributing', 'amount' => 50 ] );
		$this->membership( 'shop@example.test', [ 'tier' => 'contributing', 'amount' => 50, 'membership_type' => 'business', 'business_name' => 'Corner Shop' ] );
		$this->membership( 'cafe@example.test', [ 'tier' => 'contributing', 'amount' => 50, 'membership_type' => 'business', 'business_name' => 'Cafe' ] );

		$by_tier = dashboard_stats( [ 'period' => 'all_time' ] )['memberships']['by_tier'];

		$this->assertSame(
			[ 'type' => 'individual', 'tier' => 'contributing', 'label' => 'Contributing Membership', 'count' => 1, 'revenue' => 50.0 ],
			$by_tier['individual:contributing']
		);
		$this->assertSame(
			[ 'type' => 'business', 'tier' => 'contributing', 'label' => 'Contributing Business Membership', 'count' => 2, 'revenue' => 100.0 ],
			$by_tier['business:contributing'],
			'One row for the two types, before.'
		);
	}

	// ─── The variation each level is sold as (#86) ─────────────────

	public function test_each_level_is_sold_as_its_own_variation(): void {
		$products = $this->products();

		foreach ( [ 'individual' => 'membership', 'business' => 'business_membership' ] as $type => $product_type ) {
			$seen = [];
			foreach ( Membership_Levels::all( $type ) as $slug => $level ) {
				$variation = wc_get_product( $this->variation_for( $products[ $type ], $slug, $product_type ) );
				$this->assertSame( $slug, $variation->get_meta( Membership_Levels::VARIATION_META ), "The {$type} level {$slug}." );
				$this->assertSame( $level['label'], $variation->get_attribute( 'membership-level' ) );
				$this->assertEqualsWithDelta( $level['amount'], (float) $variation->get_regular_price(), 0.001 );
				$seen[] = $variation->get_id();
			}
			$this->assertCount( count( Membership_Levels::all( $type ) ), array_unique( $seen ), 'Before, every level got the first variation.' );
		}
	}

	public function test_variations_named_the_old_ways_are_linked_once(): void {
		$this->old_product( 'individual', [ 'Single - $10' => 10, 'Family Membership - $25' => 25, 'Patron - $750' => 750, 'Benefactor' => 1000 ] );
		$this->old_product( 'business', [ 'Contributing Business Membership - $50' => 50, 'Benefactor Business - $1,000' => 1000 ] );

		// Until an admin page runs the migration, the name still finds it.
		$patron = Membership_Levels::find_variation_id( Membership_Levels::product( 'individual' ), 'patron', 'individual' );
		$this->assertSame( 'Patron - $750', wc_get_product( $patron )->get_attribute( 'membership-level' ) );

		Membership_Levels::maybe_migrate();

		$this->assertSame(
			[
				'Single - $10'            => 'single',
				'Family Membership - $25' => 'family',
				'Patron - $750'           => 'patron',
				'Benefactor'              => 'benefactor',
				'Contributing Membership' => 'contributing',
				'Supporting Membership'   => 'supporting',
				'Donor Membership'        => 'donor',
				'Sustaining Membership'   => 'sustaining',
			],
			$this->linked( 'individual' ),
			'Four linked by name, four created.'
		);
		$this->assertSame(
			[
				'Contributing Business Membership - $50' => 'contributing',
				'Benefactor Business - $1,000'           => 'benefactor',
				'Supporting Business Membership'         => 'supporting',
				'Donor Business Membership'              => 'donor',
				'Sustaining Business Membership'         => 'sustaining',
				'Patron Business Membership'             => 'patron',
			],
			$this->linked( 'business' )
		);
		$this->assertSame( '1', get_option( 'skdon_membership_levels_version' ) );

		$created = Membership_Levels::find_variation_id( Membership_Levels::product( 'individual' ), 'sustaining', 'individual' );
		$this->assertTrue( wc_get_product( $created )->is_purchasable(), 'A created variation can be sold.' );
		$this->assertSame( $created, $this->variation_for( Membership_Levels::product( 'individual' ), 'sustaining', 'membership' ) );
	}

	public function test_a_level_added_or_repriced_in_settings_gets_its_variation(): void {
		$products   = $this->products();
		$individual = Membership_Levels::all( 'individual' );
		$business   = Membership_Levels::all( 'business' );

		$individual['single']['amount'] = 15;
		$individual['champion']         = [ 'label' => 'Champion Membership', 'amount' => 2500 ];
		$this->save_levels( $individual, $business );

		$champion = $this->variation_for( Membership_Levels::product( 'individual' ), 'champion', 'membership' );
		$this->assertSame( 'champion', wc_get_product( $champion )->get_meta( Membership_Levels::VARIATION_META ) );
		$this->assertSame( '2500', wc_get_product( $champion )->get_regular_price() );
		$this->assertSame( '15', wc_get_product( $this->variation_for( $products['individual'], 'single', 'membership' ) )->get_regular_price() );
		$options = Membership_Levels::product( 'individual' )->get_attributes()['membership-level']->get_options();
		$this->assertContains( 'Champion Membership', $options, 'WooCommerce sells only a value on the parent\'s list.' );
	}

	public function test_saving_levels_in_settings_keeps_their_benefits(): void {
		$individual                     = Membership_Levels::all( 'individual' );
		$individual['patron']['label']  = 'Friend of the Shelter';
		$benefits                       = $individual['patron']['benefits'];

		$this->save_levels( $individual, Membership_Levels::all( 'business' ) );

		$this->assertSame( 'Friend of the Shelter', Membership_Levels::get( 'patron' )['label'] );
		$this->assertSame( $benefits, Membership_Levels::get( 'patron' )['benefits'], 'Dropped on every save, before.' );
		$this->assertCount( 7, Membership_Levels::get( 'benefactor', 'business' )['benefits'] );
	}

	public function test_the_sync_check_reports_a_level_with_no_variation_and_repair_adds_it(): void {
		$this->old_product( 'individual', [ 'Single - $10' => 10, 'Family - $25' => 25 ] );

		$messages = static fn (): array => array_column(
			array_filter(
				( static function (): array {
					Product_Sync_Checker::invalidate_cache();
					return Product_Sync_Checker::check()['issues'];
				} )(),
				static fn ( $i ) => 'shelter-memberships' === $i['context']
			),
			'message'
		);

		$this->assertContains( 'No variation closely matches config entry "Patron Membership" (slug: patron).', $messages() );
		$this->assertSame( [], preg_grep( '/"Single Membership"|"Family Membership"/', $messages() ), 'Those two are found, as checkout finds them.' );

		Product_Sync_Checker::repair();

		$this->assertSame( [], preg_grep( '/No variation closely matches|config expects|was not matched/', $messages() ) );
		$this->assertCount( 8, $this->linked( 'individual' ) );
	}

	// ─── The level recorded at checkout (#86) ──────────────────────

	public function test_checkout_records_the_level_chosen_on_the_form(): void {
		$products = $this->products();

		// As every form purchase was put in the cart before: on the first
		// variation, with the level chosen in the line's details.
		$first = $products['individual']->get_children()[0];
		$order = $this->checkout( $first, 1000, [ 'skdon_product_type' => 'membership', 'skdon_custom_price' => 1000.0, 'skdon_membership_tier' => 'benefactor' ] );
		$id    = $this->record_of( $order );

		$this->assertSame( 'benefactor', get_post_meta( $id, '_skdon_tier', true ), 'Recorded as Single, before.' );
		$this->assertStringContainsString( 'Benefactor Membership (', get_the_title( $id ) );

		$order = $this->checkout(
			$this->variation_for( $products['business'], 'patron', 'business_membership' ),
			750,
			[ 'skdon_product_type' => 'business_membership', 'skdon_custom_price' => 750.0, 'skdon_membership_tier' => 'patron', 'skdon_business_name' => 'Corner Shop' ],
			'shop@example.test'
		);
		$id = $this->record_of( $order );
		$this->assertSame( 'patron', get_post_meta( $id, '_skdon_tier', true ) );
		$this->assertSame( 'business', get_post_meta( $id, '_skdon_membership_type', true ) );
		$this->assertStringContainsString( 'Patron Business Membership (', get_the_title( $id ) );
	}

	public function test_a_membership_bought_on_the_product_page_takes_its_variations_level(): void {
		$products = $this->products();

		// WooCommerce's own product page sets no level on the line.
		$order = $this->checkout( $this->variation_for( $products['individual'], 'sustaining', 'membership' ), 500, [], 'page@example.test' );

		$this->assertSame( 'sustaining', get_post_meta( $this->record_of( $order ), '_skdon_tier', true ) );
	}

	public function test_add_to_cart_takes_only_a_level_of_the_type(): void {
		$this->products();
		$nonce = wp_create_nonce( 'sd_add_to_cart' );

		$reply = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], [ 'nonce' => $nonce, 'product_type' => 'membership', 'tier' => 'platinum', 'amount' => '5000' ] );
		$this->assertFalse( $reply['success'] );
		$this->assertSame( 'Please choose a membership level.', $reply['data']['message'] );

		delete_transient( 'skdon_cart_rate_' . get_current_user_id() );
		$reply = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], [ 'nonce' => $nonce, 'product_type' => 'business_membership', 'tier' => 'single', 'amount' => '10' ] );
		$this->assertFalse( $reply['success'], 'Single is an individual level only.' );
	}

	public function test_add_to_cart_charges_the_levels_price(): void {
		$products = $this->products();
		wc_load_cart();

		$reply = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], [
			'nonce'        => wp_create_nonce( 'sd_add_to_cart' ),
			'product_type' => 'membership',
			'tier'         => 'benefactor',
			'amount'       => '10',
		] );
		$this->assertTrue( $reply['success'], (string) ( $reply['data']['message'] ?? '' ) );

		$items = array_values( WC()->cart->get_cart() );
		$this->assertCount( 1, $items );
		$this->assertSame( $this->variation_for( $products['individual'], 'benefactor', 'membership' ), (int) $items[0]['variation_id'] );
		$this->assertSame( 'benefactor', $items[0]['skdon_membership_tier'] );
		$this->assertSame( 1000.0, $items[0]['skdon_custom_price'], 'Not the $10 the request asked for.' );
	}

	// ─── Memberships recorded at the wrong level, before 4.2.0 ─────

	public function test_memberships_recorded_at_the_wrong_level_are_listed_then_corrected(): void {
		$products = $this->products();
		$first    = $products['individual']->get_children()[0];
		$form     = static fn ( string $level ): array => [ 'skdon_product_type' => 'membership', 'skdon_custom_price' => 1.0, 'skdon_membership_tier' => $level ];

		// Recorded at the first level, as before 4.2.0, with its title.
		$wrong = $this->record_of( $this->checkout( $first, 1000, $form( 'benefactor' ), 'wrong@example.test' ) );
		$year  = get_the_date( 'Y', $wrong );
		update_post_meta( $wrong, '_skdon_tier', 'single' );
		wp_update_post( [ 'ID' => $wrong, 'post_title' => "Wrong Member - Single ({$year})" ] );

		// Recorded before 3.1.0, with only its order.
		$older = $this->record_of( $this->checkout( $first, 25, $form( 'family' ), 'older@example.test' ) );
		update_post_meta( $older, '_skdon_tier', 'single' );
		delete_post_meta( $older, '_skdon_wc_order_item_id' );
		wp_update_post( [ 'ID' => $older, 'post_title' => "Older Member - Single Membership ({$year})" ] );

		// Left alone: chosen and recorded alike, and one with no level chosen.
		$right = $this->record_of( $this->checkout( $first, 10, $form( 'single' ), 'right@example.test' ) );
		$page  = $this->record_of( $this->checkout( $first, 10, [], 'page@example.test' ) );

		$listed = Membership_Levels::misrecorded();
		$this->assertSame( [ $wrong, $older ], array_column( $listed, 'record' ) );
		$this->assertSame( [ 'benefactor', 'family' ], array_column( $listed, 'chosen' ) );

		$this->clear_log();
		$reply = $this->ajax( [ Data_Integrity::class, 'ajax_correct_levels' ], [ 'nonce' => wp_create_nonce( 'sd_data_integrity' ) ] );

		$this->assertTrue( $reply['success'] );
		$this->assertSame( '2 memberships are now recorded at the level chosen.', $reply['data']['message'] );
		$this->assertSame( 'benefactor', get_post_meta( $wrong, '_skdon_tier', true ) );
		$this->assertSame( "Wrong Member - Benefactor Membership ({$year})", get_post_field( 'post_title', $wrong ) );
		$this->assertSame( 'family', get_post_meta( $older, '_skdon_tier', true ) );
		$this->assertSame( "Older Member - Family Membership ({$year})", get_post_field( 'post_title', $older ) );
		$this->assertSame( 'single', get_post_meta( $right, '_skdon_tier', true ) );
		$this->assertSame( 'single', get_post_meta( $page, '_skdon_tier', true ) );
		$this->assertSame( [], Membership_Levels::misrecorded() );

		$this->assertSame( [ 'Recorded 2 memberships at the level chosen on the form' ], $this->visible_log(), 'One entry, not an edit per membership.' );
		$this->assertContains( "Pat Member's membership recorded at the level chosen: Benefactor Membership, not Single Membership", $this->logged( $wrong ) );
	}

	public function test_correcting_needs_an_administrator(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );

		$reply = $this->ajax( [ Data_Integrity::class, 'ajax_correct_levels' ], [ 'nonce' => wp_create_nonce( 'sd_data_integrity' ) ] );

		$this->assertFalse( $reply['success'] );
	}
}
