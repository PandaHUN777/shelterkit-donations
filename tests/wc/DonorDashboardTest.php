<?php
/**
 * The Donor Dashboard shows the donor's dashboard (#42).
 *
 * It stayed on "Loading your dashboard…" for good: its start-up callback
 * didn't exist, and the client store it loaded would have replaced this
 * render's data with the results of requests to routes that don't exist.
 * It is now rendered in full on the server, with no script.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Core\Config;
use WP_UnitTestCase;

final class DonorDashboardTest extends WP_UnitTestCase {

	public function tear_down(): void {
		Config::delete_override( 'settings', 'retired_allocations' );
		parent::tear_down();
	}

	/**
	 * A published gift for a donor, made on a given day.
	 *
	 * @param string               $type   The record's post type.
	 * @param int                  $donor  The donor's record.
	 * @param string               $date   When it was given, Y-m-d.
	 * @param array<string, mixed> $fields Its fields, by name.
	 * @param string               $status Its post status.
	 */
	private function gift( string $type, int $donor, string $date, array $fields = [], string $status = 'publish' ): int {
		$id = self::factory()->post->create( [ 'post_type' => $type, 'post_status' => $status, 'post_date' => $date . ' 10:00:00' ] );
		update_post_meta( $id, '_skdon_donor_id', $donor );
		update_post_meta( $id, '_skdon_amount', 25 );
		foreach ( $fields as $field => $value ) {
			update_post_meta( $id, '_skdon_' . $field, $value );
		}
		return $id;
	}

	public function test_a_donor_sees_their_dashboard_with_nothing_left_to_load(): void {
		$user  = self::factory()->user->create( [ 'display_name' => 'Robin Giver' ] );
		$donor = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Robin Giver' ] );
		update_post_meta( $donor, '_skdon_user_id', $user );
		update_post_meta( $donor, '_skdon_first_name', 'Robin' );
		update_post_meta( $donor, '_skdon_lifetime_giving', 125 );
		wp_set_current_user( $user );

		// Three gifts; the earliest is the membership. A draft doesn't count.
		$gift = static function ( string $type, string $date_key, string $date, string $status = 'publish' ) use ( $donor ): void {
			$id = self::factory()->post->create( [ 'post_type' => $type, 'post_status' => $status ] );
			update_post_meta( $id, '_skdon_donor_id', $donor );
			update_post_meta( $id, '_skdon_amount', 25 );
			update_post_meta( $id, $date_key, $date );
		};
		$gift( 'skdon_donation', '_skdon_donation_date', '2025-03-10' );
		$gift( 'skdon_donation', '_skdon_donation_date', '2026-01-05' );
		$gift( 'skdon_membership', '_skdon_start_date', '2024-11-02' );
		$gift( 'skdon_memorial', '_skdon_donation_date', '2023-01-01', 'draft' );

		$html = do_blocks( '<!-- wp:shelter-donations/donor-dashboard /-->' );
		$text = preg_replace( '/\s+/', ' ', wp_strip_all_tags( $html ) );

		$this->assertStringContainsString( 'sd-dashboard-content', $html );
		$this->assertStringContainsString( '$125.00', $html, 'Lifetime giving, formatted on the server.' );
		$this->assertStringContainsString( '3 Total Gifts', $text, 'Counted from the records; the meta it read was never written.' );
		$this->assertStringContainsString( 'Nov 2024 Donor Since', $text );
		$this->assertStringNotContainsString( 'sd-dashboard-loading', $html, 'No loading state: nothing loads after the page.' );
		$this->assertStringNotContainsString( 'data-wp-', $html, 'No directives left for a script to get wrong.' );
	}

	public function test_its_links_go_somewhere_and_its_buttons_are_styled(): void {
		$user  = self::factory()->user->create();
		$donor = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Robin Giver' ] );
		update_post_meta( $donor, '_skdon_user_id', $user );
		$gift = self::factory()->post->create( [ 'post_type' => 'skdon_donation', 'post_status' => 'publish' ] );
		update_post_meta( $gift, '_skdon_donor_id', $donor );
		update_post_meta( $gift, '_skdon_amount', 25 );
		update_post_meta( $gift, '_skdon_donation_date', '2026-01-05' );
		update_option( 'starter_shelter_options', [ 'donation_page' => self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] ) ] );
		wp_set_current_user( $user );

		$html = do_blocks( '<!-- wp:shelter-donations/donor-dashboard /-->' );

		$this->assertStringContainsString( esc_url( wc_get_account_endpoint_url( 'giving-history' ) ), $html, 'View All Gifts went to my-account/donations/, a 404 (#64).' );
		$this->assertStringNotContainsString( 'donations/', str_replace( esc_url( wc_get_account_endpoint_url( 'giving-history' ) ), '', $html ) );
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/blocks/donor-dashboard/style.css' );
		foreach ( [ 'sd-view-all', 'sd-quick-actions', 'sd-primary', 'sd-secondary' ] as $class ) {
			$this->assertStringContainsString( $class, $html, "The markup uses .{$class}…" );
			$this->assertStringContainsString( '.' . $class, $css, '…which the stylesheet styles. The old names matched no rule, so the link sat under the buttons.' );
		}
	}

	public function test_recent_gifts_lists_every_gift_labelled_by_what_it_was_for(): void {
		// Recent Gifts listed donations only, each labelled "General" from a
		// field nothing writes, while the gift count beside it counted
		// memberships and memorial gifts too (#92).
		Config::save_override( 'settings', 'retired_allocations', [ 'old-roof' => 'Roof Appeal' ] );
		$user  = self::factory()->user->create();
		$donor = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Robin Giver' ] );
		$other = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Sam Other' ] );
		update_post_meta( $donor, '_skdon_user_id', $user );
		wp_set_current_user( $user );

		$this->gift( 'skdon_donation', $donor, '2026-11-01', [ 'allocation' => 'general-fund' ] );
		$this->gift( 'skdon_donation', $donor, '2026-10-01', [ 'allocation' => 'old-roof' ] );
		$this->gift( 'skdon_donation', $donor, '2026-09-01' );
		$this->gift( 'skdon_membership', $donor, '2026-08-01', [ 'tier' => 'patron', 'membership_type' => 'individual' ] );
		$this->gift( 'skdon_membership', $donor, '2026-07-01', [ 'tier' => 'patron', 'membership_type' => 'business' ] );
		$this->gift( 'skdon_memorial', $donor, '2026-06-01', [ 'honoree_name' => 'Bella', 'dedication_type' => 'memory' ] );
		$this->gift( 'skdon_memorial', $donor, '2026-05-01', [ 'honoree_name' => 'Grandma Jo', 'dedication_type' => 'honor' ] );
		$this->gift( 'skdon_donation', $donor, '2026-11-15', [ 'allocation' => 'medical-care' ], 'skdon_refunded' );
		$this->gift( 'skdon_donation', $other, '2026-11-20', [ 'allocation' => 'emergency-fund' ] );

		$html = do_blocks( '<!-- wp:shelter-donations/donor-dashboard {"recentGiftsCount":10} /-->' );
		preg_match_all( '/class="sd-gift-type">([^<]*)</', $html, $labels );

		$this->assertSame(
			[
				'General Fund',
				'Roof Appeal',
				'General Fund', // No fund recorded: the field's default, as everywhere else.
				'Patron Membership',
				'Patron Business Membership',
				'In memory of Bella',
				'In honor of Grandma Jo',
			],
			$labels[1],
			'Every kind of gift, newest first, each labelled by what it was for. A retired fund keeps its name. A refunded gift is not counted, so not listed, and nobody else\'s gift appears.'
		);
	}

	public function test_recent_gifts_shows_only_as_many_as_the_block_asks_for(): void {
		$user  = self::factory()->user->create();
		$donor = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Robin Giver' ] );
		update_post_meta( $donor, '_skdon_user_id', $user );
		wp_set_current_user( $user );
		$this->gift( 'skdon_donation', $donor, '2026-03-01', [ 'allocation' => 'general-fund' ] );
		$this->gift( 'skdon_membership', $donor, '2026-02-01', [ 'tier' => 'patron' ] );
		$this->gift( 'skdon_memorial', $donor, '2026-01-01', [ 'honoree_name' => 'Bella' ] );

		$html = do_blocks( '<!-- wp:shelter-donations/donor-dashboard {"recentGiftsCount":2} /-->' );
		preg_match_all( '/class="sd-gift-type">([^<]*)</', $html, $labels );

		$this->assertSame( [ 'General Fund', 'Patron Membership' ], $labels[1], 'The two newest, across the three kinds of gift.' );
	}

	public function test_the_recent_activity_report_can_list_one_donors_gifts(): void {
		$donor = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish' ] );
		$other = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish' ] );
		$mine  = [
			$this->gift( 'skdon_donation', $donor, '2026-03-01', [ 'allocation' => 'general-fund' ] ),
			$this->gift( 'skdon_memorial', $donor, '2026-02-01', [ 'honoree_name' => 'Bella' ] ),
		];
		$theirs = $this->gift( 'skdon_membership', $other, '2026-04-01', [ 'tier' => 'patron', 'membership_type' => 'business' ] );
		$this->assertNotNull( wp_get_ability( 'shelter-reports/recent-activity' ), 'Loads the abilities\' functions.' );

		$items = \Starter_Shelter\Abilities\Reports\recent_activity( [ 'limit' => 10, 'donor_id' => $donor ] )['items'];
		$this->assertSame( $mine, array_column( $items, 'id' ) );
		$this->assertSame( [ 'general-fund', null ], array_column( $items, 'allocation' ) );
		$this->assertSame( [ null, 'memory' ], array_column( $items, 'dedication_type' ), 'A memorial gift with no type is in memory, as everywhere else.' );

		$all = \Starter_Shelter\Abilities\Reports\recent_activity( [ 'limit' => 10 ] )['items'];
		$this->assertSame( [ $theirs, ...$mine ], array_column( $all, 'id' ), 'Without donor_id, everyone\'s gifts, as before.' );
		$this->assertSame( 'business', $all[0]['membership_type'] );
	}

	public function test_the_block_loads_no_script(): void {
		$block = \WP_Block_Type_Registry::get_instance()->get_registered( 'shelter-donations/donor-dashboard' );

		$this->assertNotNull( $block );
		$this->assertSame( [], $block->view_script_module_ids );
	}
}
