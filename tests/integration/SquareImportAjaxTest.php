<?php
/**
 * The Import Donations from Square card, through the import's AJAX
 * handlers (#80): the preview and the import read Square's export
 * converted, with the card's settings, and the converted file is deleted.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use Starter_Shelter\Admin\Import_Export\Import_Ajax_Handler;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

require_once __DIR__ . '/SquareExportTest.php';

final class SquareImportAjaxTest extends WP_Ajax_UnitTestCase {

	/** @var string[] Files the test wrote. */
	private array $files = [];

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/donations.php';
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		$_POST  = [];
		$_FILES = [];
		parent::tear_down();
	}

	/**
	 * Call an import handler as admin-ajax would, with a Square export as
	 * the upload, and return its JSON.
	 *
	 * @param string  $method Handler method.
	 * @param string  $nonce  Nonce action.
	 * @param array[] $lines  Lines of the export.
	 * @param array   $post   Request fields.
	 */
	private function ajax( string $method, string $nonce, array $lines, array $post, array $header = SquareExportTest::HEADER ): array {
		$upload        = SquareExportTest::export_file( $lines, $header );
		$this->files[] = $upload;

		$_FILES   = [ 'file' => [ 'name' => 'items-2026-06-14.csv', 'tmp_name' => $upload, 'error' => UPLOAD_ERR_OK ] ];
		$_POST    = array_merge( [ 'nonce' => wp_create_nonce( $nonce ), 'import_type' => 'donations' ], $post );
		$_REQUEST = $_POST;

		$this->_last_response = '';
		ob_start();
		try {
			Import_Ajax_Handler::$method();
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			// wp_send_json() ends here; the die handler kept the output.
		}
		$response = json_decode( $this->_last_response, true );
		$this->assertIsArray( $response, "{$method} answered with JSON." );
		return $response;
	}

	/** @return string[] Converted files left in the temp folder. */
	private function leftovers(): array {
		return glob( get_temp_dir() . 'square-import*' ) ?: [];
	}

	private function lines(): array {
		return [
			SquareExportTest::line( [ 'Net Sales' => '$25.00', 'Customer Name' => 'Pat Donor', 'Transaction ID' => 'T1' ] ),
			SquareExportTest::line( [ 'Category' => 'Merch', 'Item' => 'T-Shirt', 'Net Sales' => '$20.00' ] ),
			SquareExportTest::line( [ 'Category' => '', 'Item' => 'Custom Amount', 'Price Point Name' => '', 'Itemization Type' => 'Custom Amount', 'Net Sales' => '$3.00', 'Transaction ID' => 'T2' ] ),
		];
	}

	public function test_the_preview_shows_the_gifts_and_says_what_was_left_out(): void {
		$before   = $this->leftovers();
		$response = $this->ajax( 'preview', 'sd_preview_import', $this->lines(), [ 'source' => 'square' ] );

		$this->assertTrue( $response['success'], wp_json_encode( $response ) );
		$this->assertSame( [ 'date', 'amount', 'donor_name', 'allocation', 'transaction_id' ], $response['data']['headers'] );
		$this->assertSame( 1, $response['data']['totalRows'] );
		$this->assertSame( 1, $response['data']['validRows'] );
		$this->assertStringContainsString( 'Found 1 gift to import.', $response['data']['note'] );
		$this->assertStringContainsString( '2 other sales were left out.', $response['data']['note'], 'The custom amount too, with its box left unchecked.' );
		$this->assertSame( $before, $this->leftovers(), 'The converted file is deleted.' );
	}

	public function test_the_cards_settings_change_what_is_imported(): void {
		$before  = $this->leftovers();
		$started = $this->ajax(
			'start_batch_import',
			'sd_process_import',
			$this->lines(),
			[
				'source'          => 'square',
				'source_settings' => [ 'square_category' => 'Donations', 'square_custom_amounts' => '1', 'square_campaign' => 'Fall Festival' ],
				'create_donors'   => '1',
				'skip_errors'     => '1',
				'skip_duplicates' => '1',
			]
		);
		$this->assertTrue( $started['success'], wp_json_encode( $started ) );
		$this->assertSame( 2, $started['data']['total_rows'] );

		do {
			$batch = CSV_Importer::process_batch( $started['data']['import_key'] );
		} while ( ! $batch['done'] );

		$this->assertSame( 2, $batch['results']['created'], wp_json_encode( $batch['results'] ) );
		$ids = get_posts( [ 'post_type' => 'skdon_donation', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] );
		foreach ( $ids as $id ) {
			$this->assertSame( [ 'Fall Festival' ], wp_get_object_terms( $id, 'skdon_campaign', [ 'fields' => 'names' ] ) );
		}
		$this->assertSame( $before, $this->leftovers(), 'The converted file is deleted.' );
	}

	public function test_a_file_that_is_not_squares_export_is_refused_with_a_reason(): void {
		$response = $this->ajax( 'preview', 'sd_preview_import', [ [ 'pat@example.test', '25', '2026-06-14' ] ], [ 'source' => 'square' ], [ 'email', 'amount', 'date' ] );

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'Item Detail export', $response['data'] );
	}

	public function test_a_square_export_is_read_only_as_donations(): void {
		$before   = $this->leftovers();
		$response = $this->ajax( 'preview', 'sd_preview_import', $this->lines(), [ 'source' => 'square', 'import_type' => 'memberships' ] );

		$this->assertFalse( $response['success'] );
		$this->assertSame( $before, $this->leftovers() );
	}

	public function test_without_a_source_the_file_is_read_as_it_is(): void {
		$response = $this->ajax( 'preview', 'sd_preview_import', $this->lines(), [] );

		$this->assertFalse( $response['success'], 'Square\'s own columns are not the import\'s.' );
		$this->assertStringContainsString( 'Missing required columns: amount', $response['data'] );
	}
}
