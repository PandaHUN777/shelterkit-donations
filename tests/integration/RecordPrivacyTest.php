<?php
/**
 * What the public, and users who aren't administrators, can read or change.
 *
 * A memorial holds the family's email and postal address, the donor, the
 * amount and the order. Until 3.2.1 anonymous visitors got all of it from
 * the Memorial Wall's page HTML, the public list and get abilities and the
 * plugin's /memorials route; `get` answered for drafts and trashed
 * memorials; core REST listed every donor, donation and membership; and an
 * Editor could change or delete any record over REST.
 *
 * Each test seeds one memorial whose private values are distinctive strings
 * and checks that none of them reaches the surface under test.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Core\Record_Privacy;
use WP_REST_Request;
use WP_UnitTestCase;

use function Starter_Shelter\Abilities\Memorials\get as get_memorial;
use function Starter_Shelter\Abilities\Memorials\list_memorials;
use function Starter_Shelter\Blocks\get_donor_value;
use function Starter_Shelter\Blocks\get_entity_value;
use function Starter_Shelter\REST\get_rate_limit_key;

final class RecordPrivacyTest extends WP_UnitTestCase {

	/** Values that must never reach the public. */
	private const PRIVATE_VALUES = [
		'family-privacy@example.org',
		'17 Private Lane',
		'The Privacy Family',
		'Jordan Hidden-Donor',
		'987654',
		'123.45',
	];

	private int $admin;
	private int $donor;
	private int $memorial;

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/rest/class-candles-controller.php';
		// The abilities' Provider loads this on wp_abilities_api_init.
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/memorials.php';
		// The test library's post type reset takes registered meta with it,
		// so after another test core REST would return no meta at all, and
		// the meta test would pass against the leak. Every request registers
		// it in production.
		\Starter_Shelter\Core\CPT_Registry::register_post_meta();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';

		$this->admin    = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$this->donor    = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_title' => 'Jordan Hidden-Donor' ] );
		update_post_meta( $this->donor, '_skdon_email', 'jordan-donor@example.org' );
		$this->memorial = $this->memorial();
	}

	public function tear_down(): void {
		delete_transient( 'skdon_candle_rate_' . get_rate_limit_key() );
		parent::tear_down();
	}

	/**
	 * A memorial carrying every kind of private value: an anonymous donor,
	 * the amount, the order and a family to tell.
	 */
	private function memorial( string $status = 'publish', array $post = [] ): int {
		$id = self::factory()->post->create( array_merge( [ 'post_type' => 'skdon_memorial', 'post_status' => $status, 'post_title' => 'Biscuit' ], $post ) );
		foreach ( [
			'honoree_name'          => 'Biscuit',
			'memorial_type'         => 'pet',
			'tribute_message'       => 'The best boy.',
			'donation_date'         => '2026-03-01 10:00:00',
			'amount'                => 123.45,
			'donor_id'              => $this->donor,
			'donor_display_name'    => 'Jordan Hidden-Donor',
			'is_anonymous'          => true,
			'wc_order_id'           => 987654,
			'notify_family_enabled' => true,
			'notify_family_name'    => 'The Privacy Family',
			'notify_family_email'   => 'family-privacy@example.org',
			'notify_family_address' => '17 Private Lane',
		] as $field => $value ) {
			update_post_meta( $id, '_skdon_' . $field, $value );
		}
		return $id;
	}

	private function assert_nothing_private( $output, string $where ): void {
		$json = (string) wp_json_encode( $output );
		foreach ( self::PRIVATE_VALUES as $value ) {
			$this->assertStringNotContainsString( $value, $json, "$where leaks \"$value\"." );
		}
	}

	private function assert_public_fields_only( array $item, string $where, array $extra = [] ): void {
		$this->assertSame( [], array_values( array_diff( array_keys( $item ), Record_Privacy::PUBLIC_MEMORIAL_FIELDS, $extra ) ), "$where returns private fields." );
	}

	// ── The memorial abilities ────────────────────────────────────────────

	public function test_the_public_list_returns_public_fields_only(): void {
		wp_set_current_user( 0 );
		$result = list_memorials( [ 'per_page' => 100 ] );

		$this->assertSame( 1, $result['total'] );
		$this->assert_public_fields_only( $result['items'][0], 'The public list' );
		$this->assert_nothing_private( $result, 'The public list' );
		$this->assertSame( 'Biscuit', $result['items'][0]['honoree_name'] );
	}

	public function test_an_administrator_still_gets_the_whole_record(): void {
		wp_set_current_user( $this->admin );
		$item = list_memorials( [ 'per_page' => 100 ] )['items'][0];

		$this->assertSame( 'family-privacy@example.org', $item['notify_family_email'] );
		$this->assertSame( $this->donor, (int) $item['donor_id'] );
	}

	public function test_the_public_cannot_filter_by_donor(): void {
		$other = self::factory()->post->create( [ 'post_type' => 'skdon_donor' ] );
		$second = $this->memorial();
		update_post_meta( $second, '_skdon_donor_id', $other );

		// Filtering by donor would tie an anonymous memorial to its giver.
		wp_set_current_user( 0 );
		$this->assertSame( 2, list_memorials( [ 'donor_id' => $this->donor ] )['total'], 'The filter is ignored for the public.' );

		wp_set_current_user( $this->admin );
		$this->assertSame( 1, list_memorials( [ 'donor_id' => $this->donor ] )['total'] );
	}

	public function test_the_public_get_answers_for_a_published_memorial_with_public_fields(): void {
		wp_set_current_user( 0 );
		$memorial = get_memorial( [ 'memorial_id' => $this->memorial ] );

		$this->assertIsArray( $memorial );
		$this->assert_public_fields_only( $memorial, 'The public get' );
		$this->assert_nothing_private( $memorial, 'The public get' );
	}

	/**
	 * @return array<string, array{0: string, 1?: array}>
	 */
	public static function hidden_memorials(): array {
		return [
			'draft'    => [ 'draft' ],
			'pending'  => [ 'pending' ],
			'private'  => [ 'private' ],
			'trash'    => [ 'trash' ],
			'refunded' => [ 'skdon_refunded' ],
			'password' => [ 'publish', [ 'post_password' => 'secret' ] ],
		];
	}

	/**
	 * @dataProvider hidden_memorials
	 */
	public function test_the_public_get_answers_as_missing_for_a_memorial_not_on_the_site( string $status, array $post = [] ): void {
		$id = $this->memorial( $status, $post );

		wp_set_current_user( 0 );
		$result = get_memorial( [ 'memorial_id' => $id ] );
		$this->assertWPError( $result );
		$this->assertSame( 'memorial_not_found', $result->get_error_code(), 'The same answer as an ID that never existed.' );

		wp_set_current_user( $this->admin );
		$this->assertSame( 'family-privacy@example.org', get_memorial( [ 'memorial_id' => $id ] )['notify_family_email'] );
	}

	// ── REST, as visitors reach it ────────────────────────────────────────

	public function test_the_abilities_rest_route_returns_public_fields_only(): void {
		wp_set_current_user( 0 );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/shelter-memorials/list/run' );
		$request->set_query_params( [ 'input' => [ 'per_page' => 100 ] ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assert_nothing_private( $response->get_data(), 'GET wp-abilities/v1/…/shelter-memorials/list/run' );
	}

	public function test_the_plugin_memorials_route_returns_public_fields_only(): void {
		wp_set_current_user( $this->admin );
		$response = rest_do_request( new WP_REST_Request( 'GET', '/shelter-donations/v1/memorials' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_public_fields_only( $response->get_data()['items'][0], 'GET shelter-donations/v1/memorials', [ 'tribute_excerpt' ] );
		$this->assert_nothing_private( $response->get_data(), 'GET shelter-donations/v1/memorials, even for an administrator' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function private_types(): array {
		return [
			'donors'      => [ 'skdon_donor' ],
			'donations'   => [ 'skdon_donation' ],
			'memberships' => [ 'skdon_membership' ],
		];
	}

	/**
	 * @dataProvider private_types
	 */
	public function test_core_rest_lists_private_records_to_administrators_only( string $type ): void {
		$id = self::factory()->post->create( [ 'post_type' => $type, 'post_title' => 'Jordan Hidden-Donor' ] );

		foreach ( [ 0, self::factory()->user->create( [ 'role' => 'editor' ] ) ] as $user ) {
			wp_set_current_user( $user );
			$this->assertGreaterThanOrEqual( 401, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/$type" ) )->get_status(), "GET /wp/v2/$type as user $user" );
			$this->assertGreaterThanOrEqual( 401, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/$type/$id" ) )->get_status(), "GET /wp/v2/$type/$id as user $user" );
		}

		wp_set_current_user( $this->admin );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/$type" ) )->get_status() );
	}

	public function test_core_rest_keeps_a_memorials_private_meta_from_the_public(): void {
		wp_set_current_user( 0 );
		$response = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/skdon_memorial/{$this->memorial}" ) );

		$this->assertSame( 200, $response->get_status(), 'A published memorial is public.' );
		$this->assert_nothing_private( $response->get_data()['meta'] ?? [], 'GET /wp/v2/skdon_memorial/{id} meta' );
	}

	public function test_an_editor_cannot_change_records_over_rest(): void {
		$donation = self::factory()->post->create( [ 'post_type' => 'skdon_donation' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );

		foreach ( [ "/wp/v2/skdon_donation/$donation", "/wp/v2/skdon_memorial/{$this->memorial}" ] as $route ) {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_body_params( [ 'status' => 'draft' ] );
			$this->assertSame( 403, rest_do_request( $request )->get_status(), "POST $route as an Editor" );
		}
		$this->assertSame( 'publish', get_post_status( $donation ) );
		$this->assertSame( 'publish', get_post_status( $this->memorial ) );
	}

	// ── The page, candles and bindings ────────────────────────────────────

	public function test_the_memorial_wall_page_html_carries_public_fields_only(): void {
		// An administrator's call returns whole records; the page must not.
		wp_set_current_user( $this->admin );
		$html = do_blocks( '<!-- wp:shelter-donations/memorial-wall /-->' );

		$this->assertStringContainsString( 'Biscuit', $html );
		foreach ( self::PRIVATE_VALUES as $value ) {
			$this->assertStringNotContainsString( $value, $html, "The wall's HTML leaks \"$value\"." );
		}
		$this->assertStringNotContainsString( 'notify_family', $html );
	}

	public function test_a_candle_can_be_lit_only_on_a_memorial_on_the_site(): void {
		wp_set_current_user( 0 );
		foreach ( [ 'draft', 'private', 'trash' ] as $status ) {
			$id = $this->memorial( $status );
			delete_transient( 'skdon_candle_rate_' . get_rate_limit_key() );
			$request = new WP_REST_Request( 'POST', '/shelter-donations/v1/candles/toggle' );
			$request->set_param( 'memorial_id', $id );
			$this->assertSame( 404, rest_do_request( $request )->get_status(), "A $status memorial." );
			$this->assertSame( 0, (int) get_post_meta( $id, '_skdon_candle_count', true ), 'No candle written.' );
		}
	}

	public function test_bindings_give_others_a_published_memorials_public_fields_only(): void {
		$block = (object) [ 'context' => [] ];
		$draft = $this->memorial( 'draft' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$this->assertSame( 'Biscuit', get_entity_value( [ 'entity' => 'memorial', 'field' => 'honoree_name', 'id' => $this->memorial ], $block, 'content' ) );
		$this->assertNull( get_entity_value( [ 'entity' => 'memorial', 'field' => 'notify_family_email', 'id' => $this->memorial ], $block, 'content' ) );
		$this->assertNull( get_entity_value( [ 'entity' => 'memorial', 'field' => 'honoree_name', 'id' => $draft ], $block, 'content' ), 'A draft.' );
		$this->assertNull( get_entity_value( [ 'entity' => 'donor', 'field' => 'email', 'id' => $this->donor ], $block, 'content' ) );
		$this->assertNull( get_entity_value( [ 'entity' => 'post', 'field' => 'post_title', 'id' => $this->memorial ], $block, 'content' ), 'Only the plugin\'s records.' );
		$this->assertNull( get_donor_value( [ 'field' => 'email', 'id' => $this->donor ], $block, 'content' ), 'Another donor.' );

		wp_set_current_user( $this->admin );
		$this->assertSame( 'family-privacy@example.org', get_entity_value( [ 'entity' => 'memorial', 'field' => 'notify_family_email', 'id' => $draft ], $block, 'content' ) );
		$this->assertSame( 'jordan-donor@example.org', get_donor_value( [ 'field' => 'email', 'id' => $this->donor ], $block, 'content' ) );
	}
}
