<?php
/**
 * Where the plugin's admin notices show (WordPress.org Guideline 11).
 *
 * "Some donation products need to be created" showed on every admin screen
 * until the products existed. Each notice now shows only on the Dashboard,
 * the Plugins screen or the plugin's own screens.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use WP_UnitTestCase;

final class AdminNoticeScopeTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// No products yet: the notice has something to say.
		foreach ( [ 'skdon_donation_product_id', 'skdon_membership_product_id', 'skdon_memorial_product_id', 'skdon_products_created' ] as $option ) {
			delete_option( $option );
		}
	}

	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function notice_on( string $screen ): string {
		set_current_screen( $screen );
		ob_start();
		starter_shelter_product_setup_notice();
		return (string) ob_get_clean();
	}

	public function test_the_product_setup_notice_needs_setting_up_somewhere(): void {
		$this->assertTrue( \Starter_Shelter\Core\Activator::products_need_setup(), 'Otherwise the other tests prove nothing.' );
	}

	/**
	 * @dataProvider screens
	 */
	public function test_the_product_setup_notice_shows_only_where_it_helps( string $screen, bool $shows ): void {
		$html = $this->notice_on( $screen );
		$shows
			? $this->assertStringContainsString( 'Set up products', $html, $screen )
			: $this->assertSame( '', $html, "Not on $screen." );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function screens(): array {
		return [
			'dashboard'       => [ 'dashboard', true ],
			'plugins'         => [ 'plugins', true ],
			'settings'        => [ 'shelterkit-donations_page_shelterkit-donations-settings', true ],
			'memorials list'  => [ 'edit-skdon_memorial', true ],
			'posts list'      => [ 'edit-post', false ],
			'a page'          => [ 'page', false ],
			'general options' => [ 'options-general', false ],
			'woocommerce'     => [ 'woocommerce_page_wc-settings', false ],
		];
	}
}
