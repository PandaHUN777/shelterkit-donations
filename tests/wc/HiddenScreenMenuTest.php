<?php
/**
 * A screen with no menu entry of its own shows the ShelterKit Donations
 * menu open, with its record type highlighted.
 *
 * Quick Add and Year-End Giving Statements were registered with no parent.
 * WordPress then finds them in the menu under '' as it draws the menu, and
 * sets the parent to '', undoing the parent_file filter: the menu showed
 * closed on them. They are now registered under ShelterKit Donations and
 * their entries removed on admin_head.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\Donation_Quick_Add;
use Starter_Shelter\Admin\Membership_Quick_Add;
use Starter_Shelter\Admin\Memorial_Quick_Add;
use Starter_Shelter\Admin\Menu;
use Starter_Shelter\Admin\Statements_Page;
use WP_UnitTestCase;

final class HiddenScreenMenuTest extends WP_UnitTestCase {

	/** The globals the admin menu is built in. */
	private const GLOBALS = [
		'menu',
		'submenu',
		'admin_page_hooks',
		'_registered_pages',
		'_parent_pages',
		'_wp_real_parent_file',
		'_wp_submenu_nopriv',
		'_wp_menu_nopriv',
		'pagenow',
		'typenow',
		'plugin_page',
		'parent_file',
		'submenu_file',
	];

	private array $saved = [];

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		foreach ( self::GLOBALS as $name ) {
			$this->saved[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]     = null;
		}
		$GLOBALS['menu']    = [];
		$GLOBALS['submenu'] = [];
	}

	public function tear_down(): void {
		foreach ( $this->saved as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		unset( $_GET['page'] );
		parent::tear_down();
	}

	public static function screens(): array {
		return [
			'Quick Add Memorials'        => [ Memorial_Quick_Add::class, 'edit.php?post_type=skdon_memorial' ],
			'Quick Add Donations'        => [ Donation_Quick_Add::class, 'edit.php?post_type=skdon_donation' ],
			'Quick Add Memberships'      => [ Membership_Quick_Add::class, 'edit.php?post_type=skdon_membership' ],
			'Year-End Giving Statements' => [ Statements_Page::class, 'edit.php?post_type=skdon_donor' ],
		];
	}

	/**
	 * @dataProvider screens
	 */
	public function test_the_menu_shows_open_on_the_screen( string $screen, string $list ): void {
		$screen::init();
		$this->assertNotFalse( has_action( 'admin_head', [ $screen, 'hide_menu_entry' ] ) );

		Menu::register_menu();
		$screen::register_page();

		// The request for the screen, as admin.php resolves it.
		$GLOBALS['pagenow']     = 'admin.php';
		$GLOBALS['typenow']     = '';
		$GLOBALS['plugin_page'] = $screen::PAGE;
		$_GET['page']           = $screen::PAGE;
		$this->assertNotNull( get_plugin_page_hook( $screen::PAGE, 'admin.php' ), 'The screen opens.' );

		$screen::hide_menu_entry();
		$this->assertNotContains( $screen::PAGE, array_column( $GLOBALS['submenu'][ Menu::MENU_SLUG ], 2 ), 'No menu entry of its own.' );

		// What wp-admin/menu-header.php does before it draws the menu.
		$GLOBALS['parent_file']  = apply_filters( 'parent_file', $GLOBALS['parent_file'] );
		$GLOBALS['submenu_file'] = apply_filters( 'submenu_file', $GLOBALS['submenu_file'], $GLOBALS['parent_file'] );
		get_admin_page_parent();

		$this->assertSame( Menu::MENU_SLUG, $GLOBALS['parent_file'], 'ShelterKit Donations is open.' );
		$this->assertSame( $list, $GLOBALS['submenu_file'], 'Its record type is highlighted.' );
	}
}
