<?php
/**
 * Where a batched import keeps its upload between requests.
 *
 * The CSV holds donors' names, emails and addresses. Before 3.3.0 it sat in
 * the uploads root, open to direct requests, and an import that never
 * finished left it there for good. WordPress.org asks for the plugin's own
 * uploads folder with a deny rule and unguessable names.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Admin\Import_Export\CSV_Importer;
use WP_UnitTestCase;

final class ImportUploadsTest extends WP_UnitTestCase {

	private string $dir;

	public function set_up(): void {
		parent::set_up();
		$this->dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'shelterkit-donations/imports';
	}

	public function tear_down(): void {
		foreach ( array_merge( glob( $this->dir . '/skdon_import_*.csv' ) ?: [], glob( trailingslashit( wp_upload_dir()['basedir'] ) . 'skdon_import_*.csv' ) ?: [] ) as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	private function csv(): string {
		$file = wp_tempnam( 'donations.csv' );
		file_put_contents( $file, "email,amount,date,first_name,last_name,allocation\npat@example.test,25.00,2026-03-01,Pat,Donor,general-fund\n" );
		return $file;
	}

	public function test_an_import_waits_in_the_plugins_closed_folder(): void {
		$file    = $this->csv();
		$started = CSV_Importer::start_import( 'donations', $file, [ 'file_name' => 'gifts.csv' ] );
		wp_delete_file( $file );

		$path = get_transient( $started['import_key'] )['filepath'];
		$this->assertSame( $this->dir, dirname( $path ), 'Not the uploads root.' );
		$this->assertMatchesRegularExpression( '/^skdon_import_[0-9a-f-]{36}\.csv$/', basename( $path ), 'A random UUID in the name.' );
		$this->assertFileExists( $path );
		$this->assertStringContainsString( 'Require all denied', (string) file_get_contents( $this->dir . '/.htaccess' ) );
		$this->assertFileExists( $this->dir . '/index.php', 'No directory listing.' );
	}

	public function test_a_finished_import_deletes_its_upload(): void {
		$file    = $this->csv();
		$started = CSV_Importer::start_import( 'donations', $file, [ 'file_name' => 'gifts.csv' ] );
		wp_delete_file( $file );
		$path = get_transient( $started['import_key'] )['filepath'];

		do {
			$batch = CSV_Importer::process_batch( $started['import_key'] );
		} while ( ! $batch['done'] );

		$this->assertFileDoesNotExist( $path );
	}

	public function test_uploads_unfinished_imports_left_are_deleted_after_a_day(): void {
		CSV_Importer::import_dir();
		$old_here = $this->dir . '/skdon_import_' . wp_generate_uuid4() . '.csv';
		$old_root = trailingslashit( wp_upload_dir()['basedir'] ) . 'skdon_import_' . wp_generate_uuid4() . '.csv';
		$recent   = $this->dir . '/skdon_import_' . wp_generate_uuid4() . '.csv';
		foreach ( [ $old_here, $old_root, $recent ] as $file ) {
			file_put_contents( $file, "email\nx@example.test\n" );
		}
		touch( $old_here, time() - 2 * DAY_IN_SECONDS );
		touch( $old_root, time() - 2 * DAY_IN_SECONDS );

		$this->assertSame( 2, CSV_Importer::delete_stale_uploads() );
		$this->assertFileDoesNotExist( $old_here );
		$this->assertFileDoesNotExist( $old_root, 'An earlier version left it in the uploads root.' );
		$this->assertFileExists( $recent, 'An import may still be running.' );
	}

	public function test_the_daily_cleanup_runs_it(): void {
		$this->assertSame( 10, has_action( 'skdon_cleanup_activity_log', [ CSV_Importer::class, 'delete_stale_uploads' ] ) );
	}
}
