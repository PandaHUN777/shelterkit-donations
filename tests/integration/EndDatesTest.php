<?php
/**
 * An end date is the last day a membership or campaign is active, in the
 * site's time zone (#93).
 *
 * Most checks compared strtotime( $end_date ) with time(), which reads the
 * stored local day as midnight UTC: in New York a membership showed as
 * expired, and a campaign as ended, from 7 or 8 pm the evening before its
 * end date. The test runs in two zones twelve hours either side of UTC, so
 * whatever the time, in one of them the local day isn't the UTC day.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Helpers;
use WP_UnitTestCase;

final class EndDatesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/** A day counted from today in the site's time zone. */
	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( 'today', wp_timezone() ) )->modify( "{$offset} days" )->format( 'Y-m-d' );
	}

	public static function zones(): array {
		return [
			'twelve hours behind UTC' => [ 'Etc/GMT+12' ],
			'twelve hours ahead of UTC' => [ 'Etc/GMT-12' ],
		];
	}

	/**
	 * @dataProvider zones
	 */
	public function test_an_end_date_is_the_last_active_day_in_the_sites_zone( string $zone ): void {
		update_option( 'timezone_string', $zone );
		$today     = $this->day( 0 );
		$yesterday = $this->day( -1 );
		$tomorrow  = $this->day( 1 );
		$this->assertSame( $today, Helpers\site_today() );

		$this->assertTrue( Helpers\is_membership_active( $today ), 'Active all of its last day.' );
		$this->assertFalse( Helpers\is_membership_active( $yesterday ), 'Ended the day after.' );
		$this->assertFalse( Helpers\is_membership_active( '' ), 'No end date: not a membership that runs.' );
		$this->assertTrue( Helpers\is_campaign_active( $today ) );
		$this->assertFalse( Helpers\is_campaign_active( $yesterday ) );
		$this->assertTrue( Helpers\is_campaign_active( '' ), 'No end date: runs until stopped.' );
		$this->assertTrue( Helpers\end_date_has_passed( $yesterday ) );
		$this->assertFalse( Helpers\end_date_has_passed( $today ) );

		$this->assertSame( 0, Helpers\get_days_until( $today ) );
		$this->assertSame( 1, Helpers\get_days_until( $tomorrow ) );
		$this->assertSame( -1, Helpers\get_days_until( $yesterday ) );
		$this->assertSame( 30, Helpers\get_days_until( $this->day( 30 ) ) );

		$this->assertTrue( Helpers\is_membership_expiring_soon( $today ) );
		$this->assertTrue( Helpers\is_membership_expiring_soon( $this->day( 30 ) ) );
		$this->assertFalse( Helpers\is_membership_expiring_soon( $this->day( 31 ) ) );
		$this->assertFalse( Helpers\is_membership_expiring_soon( $yesterday ) );
	}
}
