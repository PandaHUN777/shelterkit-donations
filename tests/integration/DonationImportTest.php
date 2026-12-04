<?php
/**
 * The donation CSV import takes rows without an email, such as a
 * point-of-sale export of gifts taken at an event, and recognises a row it
 * has already imported by its transaction ID (#78).
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Exporter;
use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use WP_UnitTestCase;

final class DonationImportTest extends WP_UnitTestCase {

	private const OPTIONS = [ 'create_donors' => true, 'skip_errors' => false, 'skip_duplicates' => true ];

	/** @var string[] CSV files written by the test. */
	private array $files = [];

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-exporter.php';
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/donations.php';
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	/**
	 * Import rows as a CSV file.
	 *
	 * @param string[] $headers Header row.
	 * @param array[]  $rows    Data rows.
	 */
	private function import( array $headers, array $rows, array $options = self::OPTIONS ): array {
		$path   = wp_tempnam( 'sd-donation-import.csv' );
		$handle = fopen( $path, 'w' );
		fputcsv( $handle, $headers, ',', '"', '' );
		foreach ( $rows as $row ) {
			fputcsv( $handle, $row, ',', '"', '' );
		}
		fclose( $handle );
		$this->files[] = $path;
		return CSV_Importer::process( 'donations', $path, $options );
	}

	/** @return int[] */
	private function donation_ids(): array {
		return get_posts( [ 'post_type' => 'skdon_donation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ] );
	}

	private function donor_of( int $donation_id ): int {
		return (int) get_post_meta( $donation_id, '_skdon_donor_id', true );
	}

	// ─── Donors ────────────────────────────────────────────────────

	public function test_gifts_with_no_email_and_no_name_go_to_the_shared_anonymous_donor(): void {
		$result = $this->import(
			[ 'date', 'amount', 'allocation', 'transaction_id' ],
			[
				[ '2026-06-14', '20.00', 'general-fund', 'pay-1' ],
				[ '2026-06-14', '20.00', 'general-fund', 'pay-2' ], // Same day, amount and fund: another gift.
			]
		);

		$this->assertSame( 2, $result['created'], wp_json_encode( $result ) );
		[ $first, $second ] = $this->donation_ids();
		$anonymous          = $this->donor_of( $first );

		$this->assertTrue( (bool) get_post_meta( $anonymous, '_skdon_is_anonymous', true ), 'The shared Anonymous donor.' );
		$this->assertSame( $anonymous, $this->donor_of( $second ), 'One record for every unnamed gift.' );
		$this->assertTrue( (bool) get_post_meta( $first, '_skdon_is_anonymous', true ), 'The gift is anonymous too.' );
	}

	public function test_a_donor_without_an_email_is_found_by_name(): void {
		$this->import(
			[ 'date', 'amount', 'donor_name', 'first_name', 'last_name' ],
			[
				[ '2026-06-14', '25', 'Dana Lopez', '', '' ],
				[ '2026-06-15', '30', '', 'Dana', 'Lopez' ],
			]
		);

		[ $first, $second ] = $this->donation_ids();
		$dana               = $this->donor_of( $first );

		$this->assertSame( 'Dana Lopez', get_post_meta( $dana, '_skdon_display_name', true ) );
		$this->assertFalse( (bool) get_post_meta( $dana, '_skdon_is_anonymous', true ) );
		$this->assertSame( $dana, $this->donor_of( $second ), 'first_name and last_name find the same donor.' );
		$this->assertFalse( (bool) get_post_meta( $first, '_skdon_is_anonymous', true ) );
	}

	public function test_an_email_is_still_checked_when_given(): void {
		$result = $this->import( [ 'email', 'date', 'amount' ], [ [ 'not-an-email', '2026-06-14', '25' ] ] );

		$this->assertSame( 0, $result['created'] );
		$this->assertStringContainsString( 'Invalid email', $result['error_details'][0]['message'] );
	}

	public function test_other_imports_still_need_an_email(): void {
		$validator = new \Starter_Shelter\Admin\Import_Export\CSV_Validator( 'memberships' );

		$this->assertContains( 'email', $validator->validate_headers( [ 'membership_type', 'tier', 'amount', 'start_date', 'end_date' ] ) );
	}

	// ─── Amounts ───────────────────────────────────────────────────

	public function test_amounts_are_read_as_written_and_a_refund_is_refused(): void {
		$result = $this->import(
			[ 'date', 'amount', 'transaction_id' ],
			[
				[ '2026-06-14', '$1,250.00', 'pay-1' ],
				[ '2026-06-14', '-$20.00', 'pay-2' ],
			]
		);

		$this->assertSame( 1, $result['created'] );
		$this->assertEquals( 1250, (float) get_post_meta( $this->donation_ids()[0], '_skdon_amount', true ) );
		$this->assertStringContainsString( 'Invalid amount', $result['error_details'][0]['message'] );
		$this->assertSame( 3, $result['error_details'][0]['row'] );
	}

	// ─── Already imported ──────────────────────────────────────────

	public function test_a_transaction_id_is_kept_and_a_second_import_of_the_file_adds_nothing(): void {
		$headers = [ 'date', 'amount', 'allocation', 'transaction_id' ];
		$rows    = [
			[ '2026-06-14', '$20.00', 'general-fund', 'pay-1' ],
			[ '2026-06-14', '$20.00', 'general-fund', 'pay-2' ],
		];

		$this->import( $headers, $rows );
		$again = $this->import( $headers, $rows );

		$this->assertSame( 0, $again['created'] );
		$this->assertSame( 2, $again['duplicates'] );
		$ids = $this->donation_ids();
		$this->assertCount( 2, $ids );
		$this->assertSame( 'pay-1', get_post_meta( $ids[0], '_skdon_transaction_id', true ) );
		$this->assertSame( 'pay-2', get_post_meta( $ids[1], '_skdon_transaction_id', true ) );
	}

	public function test_one_payment_can_carry_gifts_to_two_funds(): void {
		$result = $this->import(
			[ 'date', 'amount', 'allocation', 'transaction_id' ],
			[
				[ '2026-06-14', '20', 'general-fund', 'pay-1' ],
				[ '2026-06-14', '20', 'medical-care', 'pay-1' ],
				[ '2026-06-14', '20', 'medical-care', 'pay-1' ], // The same line twice.
			]
		);

		$this->assertSame( 2, $result['created'] );
		$this->assertSame( 1, $result['duplicates'] );
	}

	public function test_a_transaction_id_is_matched_with_its_case(): void {
		$result = $this->import(
			[ 'date', 'amount', 'transaction_id' ],
			[
				[ '2026-06-14', '20', 'AbC123' ],
				[ '2026-06-14', '20', 'abc123' ],
			]
		);

		$this->assertSame( 2, $result['created'] );
	}

	public function test_rows_without_a_transaction_id_are_matched_as_before(): void {
		$headers = [ 'email', 'date', 'amount', 'allocation' ];
		$row     = [ 'pat@example.test', '2026-06-14', '25.00', 'general-fund' ];
		$this->import( $headers, [ $row ] );

		$stored = get_post_meta( $this->donation_ids()[0], CSV_Importer::HASH_META_KEY, true );
		$this->assertSame(
			CSV_Importer::compute_row_hash( 'donations', array_combine( $headers, $row ), [ 'email', 'amount', 'date', 'allocation' ] ),
			$stored,
			'The hash a file imported before this change carries.'
		);
		$this->assertSame( 0, $this->import( $headers, [ $row ] )['created'] );
	}

	public function test_the_screens_batched_import_skips_a_file_imported_before(): void {
		$path = wp_tempnam( 'square-export.csv' );
		file_put_contents( $path, "date,amount,donor_name,allocation,transaction_id\n2026-06-14,$20.00,,general-fund,pay-1\n2026-06-14,$20.00,,general-fund,pay-2\n2026-06-14,$45.00,Dana Lopez,medical-care,pay-3\n" );
		$this->files[] = $path;
		// What the Donations card posts, with its options left as they are.
		$options = [ 'create_donors' => true, 'skip_errors' => true, 'skip_duplicates' => true, 'file_name' => 'square-export.csv' ];

		foreach ( [ 1, 2 ] as $run ) {
			$started = CSV_Importer::start_import( 'donations', $path, $options );
			do {
				$batch = CSV_Importer::process_batch( $started['import_key'] );
			} while ( ! $batch['done'] );
			$results[ $run ] = $batch['results'];
		}

		$this->assertSame( 3, $results[1]['created'], wp_json_encode( $results[1] ) );
		$this->assertSame( 0, $results[2]['created'] );
		$this->assertSame( 3, $results[2]['duplicates'] );
		$this->assertCount( 3, $this->donation_ids() );
	}

	public function test_a_square_item_detail_export_prepared_as_the_readme_says_imports(): void {
		// Square's Item Detail header, with "Net Sales" renamed to amount and
		// "Customer Name" to donor_name, and an allocation column added.
		$headers = [ 'Date', 'Time', 'Time Zone', 'Category', 'Item', 'Qty', 'Price Point Name', 'SKU', 'Modifiers Applied', 'Gross Sales', 'Discounts', 'amount', 'Tax', 'Transaction ID', 'Payment ID', 'Device Name', 'Notes', 'Details', 'Event Type', 'Location', 'Dining Option', 'Customer ID', 'donor_name', 'Customer Reference ID', 'Unit', 'Count', 'Itemization Type', 'Fulfillment Note', 'Channel', 'Token', 'Card Brand', 'PAN Suffix', 'allocation' ];
		$sale    = static fn( string $item, string $net, string $transaction, string $customer, string $fund ): array => [
			'2026-06-14', '10:15:00', 'Eastern Time (US & Canada)', 'Donations', $item, '1', 'Regular', '', '', $net, '$0.00', $net, '$0.00',
			$transaction, $transaction . '-payment', 'Booth iPad', 'Thank you!', '', 'Payment', 'Summer Festival', '', '', $customer, '', 'ea', '1', 'Custom Amount', '', 'Point of Sale', '', 'Visa', '4242', $fund,
		];

		$result = $this->import( $headers, [
			$sale( 'General Fund', '$20.00', 'txn-1', '', 'general-fund' ),
			$sale( 'General Fund', '$20.00', 'txn-2', '', 'general-fund' ),
			$sale( 'Medical Care', '$45.00', 'txn-3', 'Dana Lopez', 'medical-care' ),
		] );

		$this->assertSame( 3, $result['created'], wp_json_encode( $result ) );
		[ $first, , $third ] = $this->donation_ids();
		$this->assertSame( 'txn-1', get_post_meta( $first, '_skdon_transaction_id', true ), 'Square\'s Transaction ID, read as it is.' );
		$this->assertTrue( (bool) get_post_meta( $this->donor_of( $first ), '_skdon_is_anonymous', true ) );
		$this->assertSame( 'Dana Lopez', get_post_meta( $this->donor_of( $third ), '_skdon_display_name', true ) );
		$this->assertEquals( 45, (float) get_post_meta( $third, '_skdon_amount', true ) );
		$this->assertSame( 'medical-care', get_post_meta( $third, '_skdon_allocation', true ) );
		$this->assertSame( '', get_post_meta( $third, '_skdon_dedication', true ), 'Square\'s Notes are not a dedication.' );
	}

	public function test_without_the_option_a_second_import_adds_the_gifts_again(): void {
		$headers = [ 'date', 'amount', 'transaction_id' ];
		$rows    = [ [ '2026-06-14', '20', 'pay-1' ] ];
		$options = [ 'skip_duplicates' => false ] + self::OPTIONS;

		$this->import( $headers, $rows, $options );
		$this->import( $headers, $rows, $options );

		$this->assertCount( 2, $this->donation_ids() );
	}

	// ─── Export and re-import ──────────────────────────────────────

	public function test_an_export_restores_the_transaction_id_and_a_donor_without_an_email(): void {
		$this->import( [ 'date', 'amount', 'donor_name', 'transaction_id' ], [ [ '2026-06-14', '25', 'Dana Lopez', 'pay-1' ] ] );
		$id    = $this->donation_ids()[0];
		$donor = $this->donor_of( $id );

		$csv = CSV_Exporter::build_csv( 'donations' );
		$this->assertStringContainsString( 'Transaction ID', $csv );
		$this->assertStringContainsString( 'pay-1', $csv );

		// A purge of both records, then the restore.
		wp_delete_post( $id, true );
		wp_delete_post( $donor, true );
		$path = wp_tempnam( 'sd-donation-export.csv' );
		file_put_contents( $path, $csv );
		$this->files[] = $path;
		$result        = CSV_Importer::process( 'donations', $path, self::OPTIONS );

		$this->assertSame( 1, $result['created'], wp_json_encode( $result ) );
		$restored = $this->donation_ids()[0];
		$this->assertSame( 'pay-1', get_post_meta( $restored, '_skdon_transaction_id', true ) );
		$this->assertSame( 'Dana Lopez', get_post_meta( $this->donor_of( $restored ), '_skdon_display_name', true ), 'Not the Anonymous donor.' );
	}

	public function test_a_record_given_a_transaction_id_elsewhere_is_recognised_once_its_hash_is_filled_in(): void {
		$created = wp_get_ability( 'shelter-donations/create' );
		\Starter_Shelter\Helpers\set_internal_processing( true );
		$result = $created->execute( [ 'donor_email' => 'pat@example.test', 'amount' => 20, 'allocation' => 'general-fund', 'transaction_id' => 'pay-9' ] );
		\Starter_Shelter\Helpers\set_internal_processing( false );

		$hash = CSV_Importer::compute_post_hash( 'donations', (int) $result['donation_id'], [ 'email', 'amount', 'date', 'allocation' ] );
		$this->assertSame(
			CSV_Importer::compute_row_hash( 'donations', [ 'transaction_id' => 'pay-9', 'amount' => '20', 'allocation' => 'general-fund' ], [ 'transaction_id', 'amount', 'allocation' ] ),
			$hash
		);
	}
}
