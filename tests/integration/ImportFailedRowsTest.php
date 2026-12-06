<?php
/**
 * An import reports every row it couldn't import (#84).
 *
 * Under "Skip rows with errors", ticked by default, a failed row was
 * counted as skipped, together with duplicates, and left out of the error
 * report, so nothing said which rows failed or why. Unticking the box
 * didn't stop the import either. The box is gone: failed rows are always
 * left out, counted on their own and listed in the error report.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use Starter_Shelter\Core\Config;
use WP_UnitTestCase;

final class ImportFailedRowsTest extends WP_UnitTestCase {

	/**
	 * Row 3 fails validation, row 4 repeats row 2, row 5 is blank, row 6
	 * ends with a comma, and row 7 has a value past the last column.
	 */
	private const CSV = "amount,date,allocation,transaction_id\n"
		. "25.00,2026-06-01,general-fund,t-1\n"
		. "abc,2026-06-02,general-fund,t-2\n"
		. "25.00,2026-06-01,general-fund,t-1\n"
		. "\n"
		. "30.00,2026-06-03,general-fund,t-3,\n"
		. "40.00,2026-06-04,general-fund,t-4,oops\n"
		. "50.00,2026-06-05,general-fund,t-5\n";

	private string $path = '';

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/donations.php';
		$this->path = wp_tempnam( 'sd-failed-rows.csv' );
		file_put_contents( $this->path, self::CSV );
	}

	public function tear_down(): void {
		wp_delete_file( $this->path );
		parent::tear_down();
	}

	/**
	 * An error report's lines, read as CSV.
	 *
	 * @param string $csv The report, which starts with a byte-order mark.
	 * @return array<int, string[]>
	 */
	private function lines( string $csv ): array {
		return array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '\\' ), explode( "\n", trim( substr( $csv, 3 ) ) ) );
	}

	/** @return string[] The imported gifts' transaction IDs. */
	private function imported(): array {
		$ids = get_posts( [ 'post_type' => 'skdon_donation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
		return array_map( static fn( int $id ): string => (string) get_post_meta( $id, '_skdon_transaction_id', true ), $ids );
	}

	public function test_the_import_screen_counts_failed_rows_apart_and_reports_each_one(): void {
		// As the screen ran it before: with the box ticked.
		$started = CSV_Importer::start_import( 'donations', $this->path, [ 'create_donors' => true, 'skip_errors' => true, 'skip_duplicates' => true, 'file_name' => 'gifts.csv' ] );
		do {
			$batch = CSV_Importer::process_batch( $started['import_key'] );
			$this->assertIsArray( $batch, 'A row with a value past the last column stopped the import: array_combine() throws in PHP 8.' );
		} while ( ! $batch['done'] );
		$results = $batch['results'];

		$this->assertSame( [ 't-1', 't-3', 't-5' ], $this->imported(), 'The good rows, including the one ending with a comma and the one after the long row.' );
		$this->assertSame( 3, $results['created'] );
		$this->assertSame( 1, $results['duplicates'] );
		$this->assertSame( 1, $results['skipped'], 'Only the duplicate. The failed rows were counted here, and a blank line is nothing.' );
		$this->assertSame( 2, $results['errors'], 'The failed rows, on their own, whatever the old box said.' );

		$details = $results['error_details'];
		$this->assertSame( [ 0, 1 ], array_keys( $details ), 'The first failed row went to key -1, with no row or message.' );
		$this->assertSame( [ 3, 7 ], array_column( $details, 'row' ) );
		$this->assertStringContainsString( 'amount', strtolower( $details[0]['message'] ) );
		$this->assertSame( 'This row has more values than the file has columns.', $details[1]['message'] );
		$this->assertSame( [ 'abc', '2026-06-02', 'general-fund', 't-2' ], $details[0]['row_data'] );

		$csv = CSV_Importer::get_error_csv( $started['import_key'] );
		$this->assertNotNull( $csv, 'The report was saved for download.' );
		$lines = $this->lines( (string) $csv );
		$this->assertSame( [ 'Row', 'Error', 'amount', 'date', 'allocation', 'transaction_id', 'Column 5' ], $lines[0], 'Named as the file names its columns; numbered past the last one.' );
		$this->assertSame( [ '3', $details[0]['message'], 'abc', '2026-06-02', 'general-fund', 't-2' ], $lines[1] );
		$this->assertSame( [ '7', $details[1]['message'], '40.00', '2026-06-04', 'general-fund', 't-4', 'oops' ], $lines[2] );
		$this->assertCount( 3, $lines );
	}

	public function test_a_single_request_import_reports_failed_rows_too(): void {
		$results = CSV_Importer::process( 'donations', $this->path, [ 'create_donors' => true, 'skip_errors' => true, 'skip_duplicates' => true ] );

		$this->assertSame( [ 't-1', 't-3', 't-5' ], $this->imported() );
		$this->assertSame( 2, $results['errors'] );
		$this->assertSame( 1, $results['skipped'] );
		$this->assertSame( [ 3, 7 ], array_column( $results['error_details'], 'row' ) );
		$this->assertSame( [ 'abc', '2026-06-02', 'general-fund', 't-2' ], $results['error_details'][0]['row_data'] );
	}

	public function test_the_preview_shows_the_long_row_as_one_that_wont_import(): void {
		$preview = CSV_Importer::preview( 'donations', $this->path );

		$this->assertSame( 6, $preview['totalRows'], 'A blank line is not a row.' );
		$this->assertSame( 4, $preview['validRows'], 'The duplicate is valid; the duplicate check runs on import.' );
		$this->assertSame( [ true, false, true, true, false, true ], array_column( $preview['rows'], 'valid' ) );
		$this->assertSame( 'This row has more values than the file has columns.', $preview['rows'][4]['error'], 'It stopped the preview, which runs when a file is chosen.' );
		$this->assertSame( '40.00', $preview['rows'][4]['data']['amount'] );
	}

	public function test_no_import_card_offers_the_box(): void {
		foreach ( (array) Config::get_path( 'import-export', 'entity_types' ) as $type => $entity ) {
			$this->assertNotContains( 'skip_errors', array_column( (array) ( $entity['import']['options'] ?? [] ), 'key' ), $type );
		}
	}

	public function test_a_report_saved_before_the_update_still_downloads(): void {
		set_transient( 'skdon_import_old_errors', [ [ 'row' => 4, 'message' => 'Invalid date.', 'row_data' => [ '25', 'soon' ] ] ], HOUR_IN_SECONDS );

		$lines = $this->lines( (string) CSV_Importer::get_error_csv( 'skdon_import_old' ) );

		$this->assertSame( [ [ 'Row', 'Error', 'Column 1', 'Column 2' ], [ '4', 'Invalid date.', '25', 'soon' ] ], $lines );
	}
}
