<?php
/**
 * Small fixes from #89: a campaign ID a visitor sends, and products made at
 * activation.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Core\Activator;
use Starter_Shelter\WooCommerce\Cart_Handler;
use WP_UnitTestCase;

use function Starter_Shelter\Helpers\campaign_id;
use function Starter_Shelter\Helpers\resolve_campaign_id_from_request;

final class SmallFixesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		unset( $_REQUEST['sd_campaign'], $_GET['campaign'] );
		parent::tear_down();
	}

	// ─── A campaign ID a visitor sends ─────────────────────────────

	public function test_only_a_whole_number_naming_a_campaign_is_a_campaign(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign', 'name' => 'Spring Drive' ] );
		$category = self::factory()->term->create( [ 'taxonomy' => 'category' ] );

		$this->assertSame( $campaign, campaign_id( (string) $campaign ) );
		$this->assertSame( $campaign, campaign_id( $campaign ) );
		$this->assertSame( 0, campaign_id( '-' . $campaign ), 'absint() made -5 campaign 5, a real and unrelated campaign.' );
		$this->assertSame( 0, campaign_id( $campaign . 'abc' ) );
		$this->assertSame( 0, campaign_id( '' ) );
		$this->assertSame( 0, campaign_id( [ (string) $campaign ] ) );
		$this->assertSame( 0, campaign_id( (string) $category ), 'A term, but not a campaign.' );
		$this->assertSame( 0, campaign_id( (string) ( $campaign + 1000 ) ) );
	}

	public function test_a_negative_campaign_in_a_link_files_the_gift_under_no_campaign(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign' ] );

		$_REQUEST['sd_campaign'] = '-' . $campaign;
		$this->assertArrayNotHasKey( 'skdon_campaign_id', Cart_Handler::add_cart_item_data( [], 1, 0 ), 'An add-to-cart link.' );

		$_REQUEST['sd_campaign'] = (string) $campaign;
		$this->assertSame( $campaign, Cart_Handler::add_cart_item_data( [], 1, 0 )['skdon_campaign_id'] );
	}

	public function test_a_negative_campaign_from_a_form_files_the_gift_under_no_campaign(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign' ] );
		$build    = new \ReflectionMethod( Cart_Handler::class, 'build_cart_item_data' );

		$this->assertArrayNotHasKey( 'skdon_campaign_id', $build->invoke( null, [ 'amount' => '25', 'campaign_id' => '-' . $campaign ], 'donation' ), 'The form\'s request, sent by hand.' );
		$this->assertSame( $campaign, $build->invoke( null, [ 'amount' => '25', 'campaign_id' => (string) $campaign ], 'donation' )['skdon_campaign_id'] );
	}

	public function test_a_negative_campaign_on_the_donation_page_picks_no_campaign(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign' ] );

		$_GET['campaign'] = '-' . $campaign;
		$this->assertSame( 0, resolve_campaign_id_from_request() );

		$_GET['campaign'] = (string) $campaign;
		$this->assertSame( $campaign, resolve_campaign_id_from_request() );
	}

	// ─── Products made at activation ───────────────────────────────

	public function test_activated_before_woocommerce_initialises_it_waits_to_make_the_products(): void {
		global $wp_actions;
		Activator::reset_product_flags();

		// As when WP-CLI activates WooCommerce and this plugin together:
		// WooCommerce is loaded but never initialised in that request, and
		// each wc_get_product() logged a "called incorrectly" notice (#89).
		$initialised = $wp_actions['woocommerce_init'] ?? 0;
		unset( $wp_actions['woocommerce_init'] );
		try {
			Activator::activate();
			$this->assertFalse( get_option( 'skdon_products_created' ), 'Nothing made yet.' );
			$this->assertSame( 10, has_action( 'woocommerce_init', [ Activator::class, 'maybe_create_products' ] ), 'Made when WooCommerce initialises.' );
		} finally {
			$wp_actions['woocommerce_init'] = $initialised;
			remove_action( 'woocommerce_init', [ Activator::class, 'maybe_create_products' ] );
		}

		Activator::activate();
		$this->assertTrue( (bool) get_option( 'skdon_products_created' ), 'With WooCommerce initialised, as on the Plugins screen, at once.' );
		$this->assertGreaterThan( 0, (int) get_option( 'skdon_donation_product_id' ) );
	}
}
