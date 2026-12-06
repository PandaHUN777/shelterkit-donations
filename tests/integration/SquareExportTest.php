<?php
/**
 * Square's Item Detail export, read as donations (#80).
 *
 * The export has one line per item sold, merchandise and donations alike,
 * in Square's own columns. Square_Export picks out the donation lines and
 * writes them in the donations import's columns.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use Starter_Shelter\Admin\Import_Export\Square_Export;
use Starter_Shelter\Core\Config;
use WP_UnitTestCase;

final class SquareExportTest extends WP_UnitTestCase {

	/** Square's Item Detail header, as a real export has it. */
	public const HEADER = [
		'Date', 'Time', 'Time Zone', 'Category', 'Item', 'Qty', 'Price Point Name', 'SKU', 'Modifiers Applied',
		'Gross Sales', 'Discounts', 'Net Sales', 'Tax', 'Transaction ID', 'Payment ID', 'Device Name', 'Notes',
		'Details', 'Event Type', 'Location', 'Dining Option', 'Customer ID', 'Customer Name', 'Customer Reference ID',
		'Unit', 'Count', 'Itemization Type', 'Fulfillment Note', 'Channel', 'Token', 'Card Brand', 'PAN Suffix',
	];

	/** What the screen sends with its options left as they are. */
	private const SCREEN_OPTIONS = [ 'create_donors' => true, 'skip_duplicates' => true, 'file_name' => 'items.csv' ];

	/** @var string[] Files the test wrote. */
	private array $files = [];

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/donations.php';
		// The site and Square in the same time zone, as usually: line()'s
		// sales are in Eastern Time.
		update_option( 'timezone_string', 'America/New_York' );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	/**
	 * A line of Square's export: the given cells, and what Square writes in
	 * the others.
	 *
	 * @param array<string, string> $cells Header => value.
	 * @return array<string, string>
	 */
	public static function line( array $cells ): array {
		$net = $cells['Net Sales'] ?? '$10.00';
		return array_merge(
			array_fill_keys( self::HEADER, '' ),
			[
				'Date'             => '2026-06-14',
				'Time'             => '10:00:00',
				'Time Zone'        => 'Eastern Time (US & Canada)',
				'Category'         => 'Donations',
				'Item'             => 'Donation',
				'Qty'              => '1',
				'Price Point Name' => 'Regular',
				'Gross Sales'      => $net,
				'Discounts'        => '$0.00',
				'Net Sales'        => $net,
				'Tax'              => '$0.00',
				'Transaction ID'   => 'txn-' . wp_generate_password( 8, false ),
				'Payment ID'       => 'pay-' . wp_generate_password( 8, false ),
				'Event Type'       => 'Payment',
				'Location'         => 'Fall Festival Booth',
				'Itemization Type' => 'Physical Item',
				'Channel'          => 'Square Point of Sale',
			],
			$cells
		);
	}

	/**
	 * Write a Square export.
	 *
	 * @param array[]  $lines  Lines, as line() makes them.
	 * @param string[] $header The header row.
	 * @return string Its path.
	 */
	public static function export_file( array $lines, array $header = self::HEADER ): string {
		$path   = wp_tempnam( 'items.csv' );
		$handle = fopen( $path, 'w' );
		fputcsv( $handle, $header, ',', '"', '' );
		foreach ( $lines as $line ) {
			fputcsv( $handle, array_values( $line ), ',', '"', '' );
		}
		fclose( $handle );
		return $path;
	}

	/**
	 * Convert an export, and return what convert() counted and the rows it wrote.
	 *
	 * @return array{0: array|\WP_Error, 1: array[]}
	 */
	private function convert( array $lines, array $settings = [], array $header = self::HEADER ): array {
		$source        = self::export_file( $lines, $header );
		$dest          = wp_tempnam( 'square-import.csv' );
		$this->files[] = $source;
		$this->files[] = $dest;

		$counts = Square_Export::convert( $source, $dest, $settings );
		$rows   = [];
		if ( ! is_wp_error( $counts ) ) {
			$handle  = fopen( $dest, 'r' );
			$columns = fgetcsv( $handle, null, ',', '"', '\\' );
			while ( ( $data = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
				$rows[] = array_combine( $columns, $data );
			}
			fclose( $handle );
		}
		return [ $counts, $rows ];
	}

	/** Import a converted export as the screen does, in batches. */
	private function import( array $lines, array $settings = [] ): array {
		$source = self::export_file( $lines );
		$dest   = wp_tempnam( 'square-import.csv' );
		array_push( $this->files, $source, $dest );
		$this->assertIsArray( Square_Export::convert( $source, $dest, $settings ) );

		$started = CSV_Importer::start_import( 'donations', $dest, self::SCREEN_OPTIONS );
		do {
			$batch = CSV_Importer::process_batch( $started['import_key'] );
		} while ( ! $batch['done'] );
		return $batch['results'];
	}

	/** @return int[] */
	private function donation_ids(): array {
		return get_posts( [ 'post_type' => 'skdon_donation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
	}

	// ─── Which lines are gifts ─────────────────────────────────────

	public function test_the_donations_category_is_imported_and_other_sales_are_left_out(): void {
		[ $counts, $rows ] = $this->convert( [
			self::line( [ 'Category' => 'Merch', 'Item' => 'T-Shirt', 'Price Point Name' => 'Large', 'Net Sales' => '$20.00' ] ),
			self::line( [ 'Net Sales' => '$25.00', 'Customer Name' => 'Pat Donor', 'Transaction ID' => 't1' ] ),
			self::line( [ 'Category' => ' donations ', 'Net Sales' => '$5.00', 'Transaction ID' => 't2', 'Time' => '13:05:09' ] ),
		] );

		$this->assertSame( [ 'lines' => 3, 'donation_lines' => 2, 'gifts' => 2, 'other' => 1, 'refunds' => 0, 'default_fund' => 2, 'zone' => '', 'unknown_zone' => '' ], $counts );
		$this->assertSame(
			[
				[ 'date' => '2026-06-14 10:00:00', 'amount' => '25.00', 'donor_name' => 'Pat Donor', 'allocation' => 'general-fund', 'transaction_id' => 't1' ],
				[ 'date' => '2026-06-14 13:05:09', 'amount' => '5.00', 'donor_name' => '', 'allocation' => 'general-fund', 'transaction_id' => 't2' ],
			],
			$rows
		);
	}

	public function test_an_item_or_variation_named_after_a_fund_is_a_gift_to_that_fund(): void {
		[ $counts, $rows ] = $this->convert( [
			self::line( [ 'Price Point Name' => 'Medical Care' ] ),
			self::line( [ 'Category' => 'Fundraising', 'Item' => 'Spay/Neuter Clinic Donation' ] ),
			self::line( [ 'Category' => '', 'Item' => 'Donate - Food & Supplies' ] ),
			self::line( [ 'Category' => '', 'Item' => 'Gift', 'Price Point Name' => 'facility' ] ),
			self::line( [ 'Category' => 'Merch', 'Item' => 'Rescue Operations T-Shirt' ] ),
		] );

		$this->assertSame( 4, $counts['gifts'] );
		$this->assertSame( 1, $counts['other'], 'A fund\'s name in a longer item name is not a gift.' );
		$this->assertSame( 0, $counts['default_fund'] );
		$this->assertSame( [ 'medical-care', 'spay-neuter-clinic', 'food-supplies', 'facility' ], array_column( $rows, 'allocation' ) );
	}

	public function test_with_no_category_only_items_named_after_a_fund_are_gifts(): void {
		[ $counts, $rows ] = $this->convert(
			[
				self::line( [] ),
				self::line( [ 'Item' => 'Medical Care Donation' ] ),
			],
			[ 'square_category' => '' ]
		);

		$this->assertSame( 1, $counts['gifts'] );
		$this->assertSame( 1, $counts['other'] );
		$this->assertSame( 'medical-care', $rows[0]['allocation'] );
	}

	public function test_custom_amounts_are_gifts_only_when_the_box_is_checked(): void {
		$lines = [
			self::line( [ 'Category' => '', 'Item' => 'Custom Amount', 'Price Point Name' => '', 'Itemization Type' => 'Custom Amount', 'Net Sales' => '$7.50' ] ),
		];

		[ $off ]       = $this->convert( $lines );
		[ $on, $rows ] = $this->convert( $lines, [ 'square_custom_amounts' => true ] );

		$this->assertSame( 1, $off['other'] );
		$this->assertSame( 1, $on['gifts'] );
		$this->assertSame( [ '7.50', 'general-fund' ], [ $rows[0]['amount'], $rows[0]['allocation'] ] );
	}

	public function test_the_lines_of_one_sale_to_one_fund_are_one_gift(): void {
		[ $counts, $rows ] = $this->convert( [
			self::line( [ 'Transaction ID' => 't1', 'Net Sales' => '$10.00' ] ),
			self::line( [ 'Category' => 'Merch', 'Item' => 'Calendar', 'Transaction ID' => 't1', 'Net Sales' => '$15.00' ] ),
			self::line( [ 'Transaction ID' => 't1', 'Net Sales' => '$1,005.25' ] ),
			self::line( [ 'Transaction ID' => 't1', 'Price Point Name' => 'Medical Care', 'Net Sales' => '$20.00' ] ),
		] );

		$this->assertSame( 3, $counts['donation_lines'] );
		$this->assertSame( 2, $counts['gifts'] );
		$this->assertSame(
			[ [ '1015.25', 'general-fund', 't1' ], [ '20.00', 'medical-care', 't1' ] ],
			array_map( static fn( array $r ): array => [ $r['amount'], $r['allocation'], $r['transaction_id'] ], $rows )
		);
	}

	public function test_refunds_are_left_out(): void {
		[ $counts, $rows ] = $this->convert( [
			self::line( [ 'Transaction ID' => 't1', 'Net Sales' => '$25.00' ] ),
			self::line( [ 'Transaction ID' => 't1', 'Net Sales' => '-$25.00', 'Event Type' => 'Refund' ] ),
			self::line( [ 'Category' => 'Merch', 'Item' => 'T-Shirt', 'Net Sales' => '-$20.00', 'Event Type' => 'Refund' ] ),
		] );

		$this->assertSame( 1, $counts['refunds'], 'Only a donation\'s refund is counted; a merch refund is another sale.' );
		$this->assertSame( 1, $counts['other'] );
		$this->assertSame( [ '25.00' ], array_column( $rows, 'amount' ) );
	}

	// ─── What each gift carries ────────────────────────────────────

	public function test_a_campaign_is_added_to_every_gift(): void {
		[ , $without ] = $this->convert( [ self::line( [] ) ] );
		[ , $with ]    = $this->convert( [ self::line( [] ), self::line( [] ) ], [ 'square_campaign' => ' Fall Festival ' ] );

		$this->assertArrayNotHasKey( 'campaign', $without[0] );
		$this->assertSame( [ 'Fall Festival', 'Fall Festival' ], array_column( $with, 'campaign' ) );
		$this->assertSame( 'campaign', array_keys( $with[0] )[4], 'Among the five columns the preview shows.' );
	}

	public function test_a_sale_without_a_transaction_id_is_known_by_its_payment_id(): void {
		[ , $rows ] = $this->convert( [ self::line( [ 'Transaction ID' => '', 'Payment ID' => 'pay-1' ] ) ] );

		$this->assertSame( 'pay-1', $rows[0]['transaction_id'] );
	}

	public function test_a_us_style_date_is_read(): void {
		[ , $rows ] = $this->convert( [ self::line( [ 'Date' => '06/14/2026', 'Time' => '13:05:09' ] ) ] );

		$this->assertSame( '2026-06-14 13:05:09', $rows[0]['date'] );
	}

	public function test_a_sale_is_moved_from_squares_time_zone_to_the_sites(): void {
		// Square's times were read in the site's time zone (#89): a late
		// sale in California landed on the wrong day, and month, on a site
		// set to New York.
		[ $counts, $rows ] = $this->convert(
			[
				self::line( [ 'Date' => '2026-06-30', 'Time' => '22:30:00', 'Time Zone' => 'Pacific Time (US & Canada)' ] ),
				self::line( [ 'Date' => '2026-12-01', 'Time' => '09:00:00', 'Time Zone' => 'London' ] ),
			]
		);

		$this->assertSame( [ '2026-07-01 01:30:00', '2026-12-01 04:00:00' ], array_column( $rows, 'date' ), 'Summer and winter time on both sides.' );
		$this->assertSame( 'Pacific Time (US & Canada)', $counts['zone'] );
		$this->assertStringContainsString( 'Square\'s times are in Pacific Time (US & Canada). They are converted to the site\'s time zone.', Square_Export::summary( $counts, [] ) );
	}

	public function test_a_time_zone_it_does_not_know_is_read_as_the_sites_and_the_preview_says_so(): void {
		[ $counts, $rows ] = $this->convert( [ self::line( [ 'Time' => '13:05:09', 'Time Zone' => 'Mars Standard Time' ] ) ] );

		$this->assertSame( '2026-06-14 13:05:09', $rows[0]['date'] );
		$this->assertSame( 'Mars Standard Time', $counts['unknown_zone'] );
		$this->assertStringContainsString( 'doesn\'t recognise Square\'s time zone, "Mars Standard Time"', Square_Export::summary( $counts, [] ) );
	}

	public function test_the_same_time_zone_changes_nothing_and_adds_no_note(): void {
		[ $counts, $rows ] = $this->convert( [ self::line( [ 'Time' => '13:05:09', 'Time Zone' => 'America/New_York' ] ), self::line( [ 'Time Zone' => '' ] ) ] );

		$this->assertSame( [ '2026-06-14 13:05:09', '2026-06-14 10:00:00' ], array_column( $rows, 'date' ), 'A zone named as PHP names it is read too; a blank one is the site\'s.' );
		$this->assertSame( '', $counts['zone'] );
		$this->assertStringNotContainsString( 'time zone', Square_Export::summary( $counts, [] ) );
	}

	public function test_every_time_zone_square_names_is_one_php_knows(): void {
		foreach ( array_keys( ( new \ReflectionClassConstant( Square_Export::class, 'ZONES' ) )->getValue() ) as $name ) {
			$this->assertNotNull( Square_Export::zone( $name ), $name );
		}
	}

	public function test_the_first_active_fund_takes_unnamed_gifts_when_the_general_fund_is_retired(): void {
		Config::save_override( 'settings', 'allocations', [ 'medical-care' => 'Medical Care', 'facility' => 'Facility Improvements' ] );

		try {
			[ $counts, $rows ] = $this->convert( [ self::line( [] ) ] );
		} finally {
			Config::delete_override( 'settings', 'allocations' );
		}

		$this->assertSame( 1, $counts['default_fund'] );
		$this->assertSame( 'medical-care', $rows[0]['allocation'] );
	}

	public function test_a_file_that_is_not_squares_export_is_refused(): void {
		[ $counts ] = $this->convert( [ [ 'pat@example.test', '25', '2026-06-14' ] ], [], [ 'email', 'amount', 'date' ] );

		$this->assertWPError( $counts );
		$this->assertSame( 'not_square_export', $counts->get_error_code() );
		$this->assertStringContainsString( '"Category"', $counts->get_error_message() );
	}

	public function test_a_header_with_a_byte_order_mark_is_read(): void {
		$header    = self::HEADER;
		$header[0] = "\xEF\xBB\xBF" . $header[0];

		[ $counts ] = $this->convert( [ self::line( [] ) ], [], $header );

		$this->assertIsArray( $counts );
		$this->assertSame( 1, $counts['gifts'] );
	}

	// ─── Importing it ──────────────────────────────────────────────

	public function test_the_gifts_import_and_exporting_the_same_days_again_adds_nothing(): void {
		$day_one = [
			self::line( [ 'Net Sales' => '$25.00', 'Customer Name' => 'Pat Donor', 'Transaction ID' => 'T1' ] ),
			self::line( [ 'Net Sales' => '$5.00', 'Transaction ID' => 'T2' ] ),
			self::line( [ 'Category' => 'Merch', 'Item' => 'T-Shirt', 'Net Sales' => '$20.00', 'Transaction ID' => 'T2' ] ),
		];
		$day_two = [
			self::line( [ 'Date' => '2026-06-15', 'Price Point Name' => 'Medical Care', 'Net Sales' => '$40.00', 'Transaction ID' => 'T3' ] ),
		];
		$settings = [ 'square_campaign' => 'Fall Festival' ];

		$first  = $this->import( $day_one, $settings );
		$second = $this->import( array_merge( $day_one, $day_two ), $settings );

		$this->assertSame( 2, $first['created'], wp_json_encode( $first ) );
		$this->assertSame( 1, $second['created'], wp_json_encode( $second ) );
		$this->assertSame( 2, $second['duplicates'] );

		[ $pat, $jar, $medical ] = $this->donation_ids();
		$this->assertSame( 'T1', get_post_meta( $pat, '_skdon_transaction_id', true ) );
		$this->assertSame( '2026-06-14 10:00:00', get_post_meta( $pat, '_skdon_donation_date', true ) );
		$this->assertSame( 'Pat Donor', get_the_title( (int) get_post_meta( $pat, '_skdon_donor_id', true ) ) );
		$this->assertSame( 'anonymous@example.com', get_post_meta( (int) get_post_meta( $jar, '_skdon_donor_id', true ), '_skdon_email', true ), 'No customer: the shared Anonymous donor.' );
		$this->assertEquals( 40.0, get_post_meta( $medical, '_skdon_amount', true ) );
		$this->assertSame( 'medical-care', get_post_meta( $medical, '_skdon_allocation', true ) );
		$this->assertSame( [ 'Fall Festival' ], wp_get_object_terms( $medical, 'skdon_campaign', [ 'fields' => 'names' ] ) );
	}

	// ─── What the preview says ─────────────────────────────────────

	public function test_the_summary_says_what_was_found_and_left_out(): void {
		$note = Square_Export::summary( [ 'lines' => 9, 'donation_lines' => 4, 'gifts' => 3, 'other' => 4, 'refunds' => 1, 'default_fund' => 2 ], [] );

		$this->assertStringContainsString( 'Found 3 gifts to import.', $note );
		$this->assertStringContainsString( 'added together as one gift', $note );
		$this->assertStringContainsString( '4 other sales were left out.', $note );
		$this->assertStringContainsString( '1 refund was left out.', $note );
		$this->assertStringContainsString( '2 gifts don\'t name a fund, so they go to General Fund.', $note );
	}

	public function test_when_nothing_is_a_donation_the_summary_names_the_category(): void {
		$none = [ 'lines' => 5, 'donation_lines' => 0, 'gifts' => 0, 'other' => 5, 'refunds' => 0, 'default_fund' => 0 ];

		$this->assertStringContainsString( 'None of the 5 lines in this export is a donation. A donation is an item in the "Gifts" category', Square_Export::summary( $none, [ 'square_category' => 'Gifts' ] ) );
		$this->assertStringNotContainsString( 'category', Square_Export::summary( $none, [ 'square_category' => '' ] ) );
	}
}
