<?php
/**
 * Importing a membership or memorial file a second time from the Import /
 * Export screen adds nothing, now that the screen turns the duplicate check
 * on (#78). The donations case is in DonationImportTest.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use WP_UnitTestCase;

final class ImportDuplicatesTest extends WP_UnitTestCase {

	/** What a card posts with its options left as they are. */
	private const SCREEN_OPTIONS = [ 'create_donors' => true, 'skip_errors' => true, 'skip_duplicates' => true, 'file_name' => 'records.csv' ];

	private string $path = '';

	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-csv-importer.php';
	}

	public function tear_down(): void {
		if ( $this->path ) {
			wp_delete_file( $this->path );
		}
		parent::tear_down();
	}

	/** Import a file as the screen does, in batches, and return the totals. */
	private function import_from_screen( string $type, string $csv ): array {
		if ( ! $this->path ) {
			$this->path = wp_tempnam( 'records.csv' );
			file_put_contents( $this->path, $csv );
		}
		$started = CSV_Importer::start_import( $type, $this->path, self::SCREEN_OPTIONS );
		do {
			$batch = CSV_Importer::process_batch( $started['import_key'] );
		} while ( ! $batch['done'] );
		return $batch['results'];
	}

	private function records( string $post_type ): int {
		return count( get_posts( [ 'post_type' => $post_type, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) );
	}

	public function test_a_membership_file_imported_twice_adds_its_memberships_once(): void {
		$csv = "email,membership_type,tier,amount,start_date,end_date,business_name\n"
			. "pat@example.test,individual,family,25,2026-01-15,2027-01-15,\n"
			. "sam@example.test,business,contributing,50,2026-02-01,2027-02-01,Beta Bakery\n";

		$first  = $this->import_from_screen( 'memberships', $csv );
		$second = $this->import_from_screen( 'memberships', $csv );

		$this->assertSame( 2, $first['created'], wp_json_encode( $first ) );
		$this->assertSame( 0, $second['created'] );
		$this->assertSame( 2, $second['duplicates'] );
		$this->assertSame( 2, $this->records( 'skdon_membership' ) );
	}

	public function test_a_memorial_file_imported_twice_adds_its_memorials_once(): void {
		// "human" is an older type the template used to suggest; the
		// ability's schema takes only person and pet.
		$csv = "email,honoree_name,amount,date,memorial_type\n"
			. "pat@example.test,Rex,50,2026-03-01,pet\n"
			. "sam@example.test,Ruth Beta,100,2026-03-02,human\n";

		$first  = $this->import_from_screen( 'memorials', $csv );
		$second = $this->import_from_screen( 'memorials', $csv );

		$this->assertSame( 2, $first['created'], wp_json_encode( $first ) );
		$ruth = get_posts( [ 'post_type' => 'skdon_memorial', 'post_status' => 'any', 'meta_key' => '_skdon_honoree_name', 'meta_value' => 'Ruth Beta', 'fields' => 'ids' ] );
		$this->assertSame( 'person', get_post_meta( $ruth[0] ?? 0, '_skdon_memorial_type', true ), 'Read as person.' );
		$this->assertSame( 0, $second['created'] );
		$this->assertSame( 2, $second['duplicates'] );
		$this->assertSame( 2, $this->records( 'skdon_memorial' ) );
	}
}
