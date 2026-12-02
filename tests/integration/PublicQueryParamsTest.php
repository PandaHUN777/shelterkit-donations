<?php
/**
 * Public query parameters: read in one place, unslashed.
 *
 * The Memorial Wall's search, filters and page, the My Account pages'
 * page numbers and the donation form's ?campaign= read $_GET directly.
 * WordPress adds slashes to $_GET, and the wall's search didn't remove
 * them: a search for "O'Brien" looked for "O\'Brien", found nothing, and
 * showed "O\'Brien" in the search box. Helpers\query_param() now reads them
 * all, as ShelterKit Pets does.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use WP_UnitTestCase;

use function Starter_Shelter\Helpers\query_param;

final class PublicQueryParamsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		// The abilities' Provider loads this on wp_abilities_api_init.
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/memorials.php';
		\Starter_Shelter\Core\CPT_Registry::register_post_meta();
	}

	public function tear_down(): void {
		$_GET = [];
		parent::tear_down();
	}

	/** Set a query parameter as a request does: WordPress slashes $_GET as it loads. */
	private function get( string $key, $value ): void {
		$_GET[ $key ] = wp_slash( $value );
	}

	private function memorial( string $honoree ): int {
		$id = self::factory()->post->create( [ 'post_type' => 'skdon_memorial', 'post_status' => 'publish', 'post_title' => $honoree ] );
		update_post_meta( $id, '_skdon_honoree_name', $honoree );
		update_post_meta( $id, '_skdon_memorial_type', 'person' );
		update_post_meta( $id, '_skdon_donation_date', '2026-03-01 10:00:00' );
		return $id;
	}

	public function test_a_search_with_an_apostrophe_finds_the_memorial(): void {
		$this->memorial( "Max O'Brien" );
		$this->memorial( 'Biscuit' );
		$this->get( 'memorial-search', "O'Brien" );

		$html = do_blocks( '<!-- wp:shelter-donations/memorial-wall /-->' );

		$this->assertStringContainsString( 'Max O&#039;Brien', $html, 'The search finds it.' );
		$this->assertStringNotContainsString( 'Biscuit', $html, 'And only it.' );
		$this->assertStringContainsString( 'value="O&#039;Brien"', $html, 'The search box shows what was typed, without the slash.' );
	}

	public function test_query_param_reads_a_public_parameter(): void {
		$this->assertSame( '', query_param( 'missing' ) );
		$this->assertSame( 'all', query_param( 'missing', 'all' ), 'Absent: the default.' );

		$this->get( 'empty', '' );
		$this->assertSame( '', query_param( 'empty', 'all' ), 'Present but empty is not absent.' );

		$this->get( 'name', "O'Brien" );
		$this->assertSame( "O'Brien", query_param( 'name' ), 'Unslashed.' );

		$this->get( 'tags', '<b>bold</b>  text' );
		$this->assertSame( 'bold text', query_param( 'tags' ), 'Sanitised as text.' );

		$_GET['list'] = [ 'a', 'b' ];
		$this->assertSame( 'all', query_param( 'list', 'all' ), 'An array is not a value it can use.' );
	}

	public function test_the_campaign_parameter_resolves_through_it(): void {
		$campaign = self::factory()->term->create( [ 'taxonomy' => 'skdon_campaign', 'name' => 'Spring' ] );

		$this->get( 'campaign', (string) $campaign );
		$this->assertSame( $campaign, \Starter_Shelter\Helpers\resolve_campaign_id_from_request() );

		$this->get( 'campaign', 'nonsense' );
		$this->assertSame( 0, \Starter_Shelter\Helpers\resolve_campaign_id_from_request() );

		$_GET['campaign'] = [ (string) $campaign ];
		$this->assertSame( 0, \Starter_Shelter\Helpers\resolve_campaign_id_from_request(), 'Not an array.' );
	}
}
