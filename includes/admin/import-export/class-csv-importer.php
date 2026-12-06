<?php
/**
 * CSV Importer - Abilities-first import for all entity types.
 *
 * Replaces the four separate import processors and their create helpers.
 *
 * Calls abilities directly (not through AJAX). The Abilities API provides:
 * - Input validation via JSON Schema (single source of truth)
 * - Permission checks (via set_internal_processing() flag)
 * - All side effects: donor stats, email notifications, hooks
 * - Output validation
 *
 * This means the importer does NOT duplicate any record-creation logic.
 * It is purely: parse CSV → resolve donor → build input → call ability.
 *
 * For donor imports specifically, there is no "create donor" ability
 * (donors are a side effect of other operations), so upsert_donor()
 * handles direct creation/update via Donor_Lookup.
 *
 * @package Starter_Shelter
 * @subpackage Admin\Import_Export
 * @since 2.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin\Import_Export;

use Starter_Shelter\Core\Config;
use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Shared\Donor_Lookup;
use Starter_Shelter\Helpers;
use function Starter_Shelter\Helpers\fputcsv_safe;

/**
 * Config-driven CSV importer.
 *
 * @since 2.0.0
 */
class CSV_Importer {

	/**
	 * Batch size for chunked imports.
	 */
	private const BATCH_SIZE = 50;

	/**
	 * Meta key for the import deduplication hash.
	 *
	 * Stored as post meta on every imported record. When re-importing,
	 * rows whose hash matches an existing record are skipped.
	 *
	 * The hash is: md5( entity_type + sorted key=value pairs from hash_columns ).
	 * This means two rows are "the same" only if every hash column matches exactly.
	 *
	 * @since 2.1.0
	 * @var string
	 */
	public const HASH_META_KEY = '_skdon_import_hash';

	/**
	 * Process a CSV import for any entity type.
	 *
	 * A row that can't be imported is left out and reported, with its row
	 * number, the reason and the row as read. A `skip_errors` option is
	 * ignored: the import never stopped at a failed row (#84).
	 *
	 * @since 2.0.0
	 *
	 * @param string $entity_type Key from import-export.json entity_types.
	 * @param string $filepath    Path to the uploaded CSV file.
	 * @param array  $options {
	 *     Import options.
	 *
	 *     @type bool $create_donors   Create donors if not found (default true).
	 *     @type bool $update_existing Update existing records (donors only, default true).
	 * }
	 * @return array{
	 *     created: int,
	 *     updated: int,
	 *     skipped: int,
	 *     errors: int,
	 *     duplicates: int,
	 *     error_details: array<int, array{ row: int, message: string, row_data: array }>
	 * }
	 */
	public static function process( string $entity_type, string $filepath, array $options = [] ): array {
		$config = Config::get_path( 'import-export', "entity_types.{$entity_type}.import" );

		if ( ! $config ) {
			return self::error_result( __( 'Invalid import type.', 'shelterkit-donations' ) );
		}

		// Verify the ability exists (except for donor imports which don't use one).
		$ability_name = $config['ability'] ?? null;
		$is_donor     = ( 'upsert_donor' === ( $config['handler'] ?? null ) );

		if ( ! $is_donor && ! empty( $ability_name ) ) {
			if ( ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $ability_name ) ) {
				return self::error_result(
					sprintf(
						/* translators: %s: ability name */
						__( 'Required ability "%s" is not registered. Ensure WordPress 6.9+ and abilities are loaded.', 'shelterkit-donations' ),
						$ability_name
					)
				);
			}
		}

		$validator        = new CSV_Validator( $entity_type );
		$create_donors    = $options['create_donors'] ?? true;
		$update_existing  = $options['update_existing'] ?? true;
		$skip_duplicates  = $options['skip_duplicates'] ?? true;

		// Resolve hash columns from config (used for dedup).
		$hash_columns = $config['hash_columns'] ?? [];

		// Pre-load existing hashes for this entity type if dedup is active.
		$existing_hashes = [];
		if ( $skip_duplicates && ! empty( $hash_columns ) && ! $is_donor ) {
			$post_type       = Config::get_path( 'import-export', "entity_types.{$entity_type}.post_type" ) ?? '';
			$existing_hashes = self::load_existing_hashes( $post_type );
		}

		// Open and validate CSV structure.
		$csv = self::open_csv( $filepath, $validator, $entity_type );
		if ( is_wp_error( $csv ) ) {
			return self::error_result( $csv->get_error_message() );
		}

		$handle  = $csv['handle'];
		$headers = $csv['headers'];

		$results = [
			'created'       => 0,
			'updated'       => 0,
			'skipped'       => 0,
			'errors'        => 0,
			'duplicates'    => 0,
			'error_details' => [],
		];

		// One log entry for the whole file; the records it creates are
		// attached to it rather than listed one by one (#37).
		$run_id = Activity_Log::begin_run( 'csv_import', [
			'entity_type' => $entity_type,
			'file'        => (string) ( $options['file_name'] ?? '' ),
		] );

		// Enable internal processing so abilities accept non-WooCommerce callers.
		Helpers\set_internal_processing( true );

		$row_number = 1; // Row 1 was headers.
		try {
			while ( ( $data = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
				++$row_number;

				if ( self::is_blank( $data ) ) {
					continue;
				}

				$row = self::combine( $headers, $data );
				if ( is_wp_error( $row ) ) {
					self::record_error( $results, $row_number, $row->get_error_message(), $data );
					continue;
				}

				// Validate row structure (CSV-level checks: types, required fields, enums).
				$errors = $validator->validate_row( $row );
				if ( ! empty( $errors ) ) {
					self::record_error( $results, $row_number, implode( '; ', $errors ), $data );
					continue;
				}

				// Check import hash for duplicate detection (non-donor entities only).
				$hash = ( ! $is_donor && ! empty( $hash_columns ) )
					? self::compute_row_hash( $entity_type, $row, self::hash_columns_for( $config, $row ) )
					: null;
				if ( $skip_duplicates && null !== $hash && isset( $existing_hashes[ $hash ] ) ) {
					++$results['duplicates'];
					++$results['skipped'];
					continue;
				}

				// Process the row.
				$result = $is_donor
					? self::upsert_donor( $row, $update_existing )
					: self::import_entity_row( $row, $config, $create_donors, $hash );

				self::tally_result( $results, $result, $row_number, $data );

				// Track the hash of successfully created records so later rows
				// in the same CSV don't duplicate each other.
				if ( null !== $hash && ! is_wp_error( $result ) && ( $result['created'] ?? false ) ) {
					$existing_hashes[ $hash ] = true;
				}
			}
		} finally {
			Helpers\set_internal_processing( false );
			Activity_Log::finish_run( $run_id, self::run_summary( $results, $row_number - 1 ) );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.
		return $results;
	}

	/**
	 * An import's counts for its activity log entry.
	 *
	 * @param array $results Importer results.
	 * @param int   $rows    Rows read.
	 * @return array<string, int>
	 */
	private static function run_summary( array $results, int $rows ): array {
		return [
			'rows'       => $rows,
			'created'    => (int) $results['created'],
			'updated'    => (int) $results['updated'],
			'skipped'    => (int) $results['skipped'] - (int) $results['duplicates'],
			'duplicates' => (int) $results['duplicates'],
			'errors'     => (int) $results['errors'],
		];
	}

	/**
	 * Generate a preview of the CSV file without creating records.
	 *
	 * @since 2.0.0
	 *
	 * @param string $entity_type Key from import-export.json.
	 * @param string $filepath    Path to the CSV file.
	 * @param int    $limit       Maximum preview rows (default 10).
	 * @return array Preview data for the React UI.
	 */
	public static function preview( string $entity_type, string $filepath, int $limit = 10 ): array {
		$validator = new CSV_Validator( $entity_type );

		$csv = self::open_csv( $filepath, $validator, $entity_type );
		if ( is_wp_error( $csv ) ) {
			return [ 'error' => $csv->get_error_message() ];
		}

		$handle  = $csv['handle'];
		$headers = $csv['headers'];

		$rows        = [];
		$valid_count = 0;
		$row_num     = 0;

		// Every row is validated; the first few are shown. Blank lines are
		// not rows, as the import skips them, and a row with more values
		// than the file has columns is shown as one that won't import (#84).
		while ( ( $data = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
			if ( self::is_blank( $data ) ) {
				continue;
			}
			++$row_num;

			$row = self::combine( $headers, $data );
			if ( is_wp_error( $row ) ) {
				$errors = [ $row->get_error_message() ];
				$row    = array_combine( $headers, array_map( 'strval', array_slice( $data, 0, count( $headers ) ) ) );
			} else {
				$errors = $validator->validate_row( $row );
			}
			$is_valid = empty( $errors );

			if ( $is_valid ) {
				++$valid_count;
			}

			if ( count( $rows ) < $limit ) {
				$rows[] = [
					'data'  => $row,
					'valid' => $is_valid,
					'error' => $is_valid ? null : ( $errors[0] ?? null ),
				];
			}
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.

		return [
			'headers'   => $headers,
			'rows'      => $rows,
			'totalRows' => $row_num,
			'validRows' => $valid_count,
		];
	}

	/**
	 * Where an import's upload waits between batches:
	 * `uploads/shelterkit-donations/imports`, closed to direct requests.
	 *
	 * Each file is named with a random UUID, so it can't be guessed even
	 * where the server ignores .htaccess, and the index stops a listing.
	 * Before 3.3.0 the upload sat in the uploads root with neither.
	 *
	 * @since 3.3.0
	 *
	 * @return string The folder, or '' when it can't be created.
	 */
	public static function import_dir(): string {
		$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'shelterkit-donations/imports';
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		$guards = [
			'.htaccess' => "# ShelterKit Donations: imports in progress. Never served.\nRequire all denied\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		];
		foreach ( $guards as $name => $contents ) {
			if ( ! file_exists( "$dir/$name" ) ) {
				file_put_contents( "$dir/$name", $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- two fixed guard files in the plugin's own uploads folder; WP_Filesystem may need credentials an AJAX request can't ask for.
			}
		}
		return $dir;
	}

	/**
	 * Delete uploads left by imports that never finished: a closed tab or a
	 * failed batch leaves its file, which holds donors' details. Runs before
	 * each import and with the daily cleanup.
	 *
	 * Also clears files earlier versions left in the uploads root.
	 *
	 * @since 3.3.0
	 *
	 * @param int $max_age Seconds a file may wait. An import's session lasts an hour.
	 * @return int Files deleted.
	 */
	public static function delete_stale_uploads( int $max_age = DAY_IN_SECONDS ): int {
		$base    = trailingslashit( wp_upload_dir()['basedir'] );
		$files   = array_merge(
			glob( $base . 'shelterkit-donations/imports/skdon_import_*.csv' ) ?: [],
			glob( $base . 'skdon_import_*.csv' ) ?: []
		);
		$deleted = 0;
		foreach ( $files as $file ) {
			if ( filemtime( $file ) < time() - $max_age ) {
				wp_delete_file( $file );
				$deleted += file_exists( $file ) ? 0 : 1;
			}
		}
		return $deleted;
	}

	/**
	 * Start a batched import.
	 *
	 * Moves the uploaded file to a persistent temp location, counts rows,
	 * and returns an import session key. The JS polls process_batch()
	 * with this key until all rows are processed.
	 *
	 * @since 2.1.0
	 *
	 * @param string $entity_type Key from import-export.json entity_types.
	 * @param string $filepath    Path to the uploaded CSV file.
	 * @param array  $options     Import options.
	 * @return array{ import_key: string, total_rows: int }|\WP_Error
	 */
	public static function start_import( string $entity_type, string $filepath, array $options = [] ): array|\WP_Error {
		$config = Config::get_path( 'import-export', "entity_types.{$entity_type}.import" );
		if ( ! $config ) {
			return new \WP_Error( 'invalid_type', __( 'Invalid import type.', 'shelterkit-donations' ) );
		}

		// Keep the upload for the batches that follow, in the plugin's own
		// folder: the CSV holds donors' names, emails and addresses.
		self::delete_stale_uploads();
		$dir        = self::import_dir();
		$import_key = 'skdon_import_' . wp_generate_uuid4();
		$dest       = $dir ? $dir . '/' . $import_key . '.csv' : '';

		if ( ! $dest || ! copy( $filepath, $dest ) ) {
			return new \WP_Error( 'file_error', __( 'Could not save uploaded file.', 'shelterkit-donations' ) );
		}

		// Count total data rows.
		$handle = fopen( $dest, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an uploaded CSV for import.
		fgetcsv( $handle, null, ',', '"', '\\' ); // Skip header.
		$total_rows = 0;
		while ( fgetcsv( $handle, null, ',', '"', '\\' ) !== false ) {
			++$total_rows;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.

		// Store import session in a transient.
		$session = [
			'entity_type' => $entity_type,
			'filepath'    => $dest,
			'options'     => $options,
			'total_rows'  => $total_rows,
			'processed'   => 0,
			'results'     => [
				'created'       => 0,
				'updated'       => 0,
				'skipped'       => 0,
				'errors'        => 0,
				'duplicates'    => 0,
				'error_details' => [],
			],
		];

		// The run spans every batch request; each one rejoins it (#37).
		$session['run_id'] = Activity_Log::begin_run( 'csv_import', [
			'entity_type' => $entity_type,
			'file'        => (string) ( $options['file_name'] ?? '' ),
		] );
		Activity_Log::leave_run();

		set_transient( $import_key, $session, HOUR_IN_SECONDS );

		return [
			'import_key' => $import_key,
			'total_rows' => $total_rows,
			'batch_size' => self::BATCH_SIZE,
		];
	}

	/**
	 * Process one batch of rows from a started import.
	 *
	 * @since 2.1.0
	 *
	 * @param string $import_key The import session key.
	 * @return array{ done: bool, processed: int, total: int, results: array }|\WP_Error
	 */
	public static function process_batch( string $import_key ): array|\WP_Error {
		$session = get_transient( $import_key );
		if ( ! $session ) {
			return new \WP_Error( 'session_expired', __( 'Import session expired. Please start again.', 'shelterkit-donations' ) );
		}

		$entity_type = $session['entity_type'];
		$filepath    = $session['filepath'];
		$options     = $session['options'];
		$offset      = $session['processed'];
		$results     = $session['results'];

		$config = Config::get_path( 'import-export', "entity_types.{$entity_type}.import" );
		if ( ! $config ) {
			return new \WP_Error( 'invalid_type', __( 'Invalid import type.', 'shelterkit-donations' ) );
		}

		$ability_name = $config['ability'] ?? null;
		$is_donor     = ( 'upsert_donor' === ( $config['handler'] ?? null ) );
		$validator    = new CSV_Validator( $entity_type );

		$create_donors   = $options['create_donors'] ?? true;
		$update_existing = $options['update_existing'] ?? true;
		$skip_duplicates = $options['skip_duplicates'] ?? true;
		$hash_columns    = $config['hash_columns'] ?? [];

		// Load existing hashes.
		$existing_hashes = [];
		if ( $skip_duplicates && ! empty( $hash_columns ) && ! $is_donor ) {
			$post_type       = Config::get_path( 'import-export', "entity_types.{$entity_type}.post_type" ) ?? '';
			$existing_hashes = self::load_existing_hashes( $post_type );
		}

		// Open CSV and skip to the right offset.
		$csv = self::open_csv( $filepath, $validator, $entity_type );
		if ( is_wp_error( $csv ) ) {
			return $csv;
		}

		$handle  = $csv['handle'];
		$headers = $csv['headers'];

		// Skip already-processed rows.
		for ( $i = 0; $i < $offset; $i++ ) {
			if ( fgetcsv( $handle, null, ',', '"', '\\' ) === false ) {
				break;
			}
		}

		// Process this batch, attached to the import's log entry.
		Activity_Log::resume_run( (string) ( $session['run_id'] ?? '' ) );
		Helpers\set_internal_processing( true );

		try {
			$batch_processed = 0;

			while ( $batch_processed < self::BATCH_SIZE && ( $data = fgetcsv( $handle, null, ',', '"', '\\' ) ) !== false ) {
				$row_number = $offset + $batch_processed + 2; // +2 for header + 1-indexed.
				++$batch_processed;

				if ( self::is_blank( $data ) ) {
					continue;
				}

				$row = self::combine( $headers, $data );
				if ( is_wp_error( $row ) ) {
					self::record_error( $results, $row_number, $row->get_error_message(), $data );
					continue;
				}

				$errors = $validator->validate_row( $row );
				if ( ! empty( $errors ) ) {
					self::record_error( $results, $row_number, implode( '; ', $errors ), $data );
					continue;
				}

				$hash = ( ! $is_donor && ! empty( $hash_columns ) )
					? self::compute_row_hash( $entity_type, $row, self::hash_columns_for( $config, $row ) )
					: null;
				if ( $skip_duplicates && null !== $hash && isset( $existing_hashes[ $hash ] ) ) {
					++$results['duplicates'];
					++$results['skipped'];
					continue;
				}

				$result = $is_donor
					? self::upsert_donor( $row, $update_existing )
					: self::import_entity_row( $row, $config, $create_donors, $hash );

				self::tally_result( $results, $result, $row_number, $data );

				if ( null !== $hash && ! is_wp_error( $result ) && ( $result['created'] ?? false ) ) {
					$existing_hashes[ $hash ] = true;
				}
			}
		} finally {
			Helpers\set_internal_processing( false );
			Activity_Log::leave_run();
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.

		// Update session.
		$session['processed'] = $offset + $batch_processed;
		$session['results']   = $results;
		$done = $session['processed'] >= $session['total_rows'];

		if ( $done ) {
			Activity_Log::finish_run( (string) ( $session['run_id'] ?? '' ), self::run_summary( $results, (int) $session['processed'] ) );

			// Clean up the temp file.
			wp_delete_file( $filepath );

			// The rows that weren't imported, for the error report, with the
			// file's column names.
			if ( ! empty( $results['error_details'] ) ) {
				set_transient( $import_key . '_errors', [ 'headers' => $headers, 'rows' => $results['error_details'] ], HOUR_IN_SECONDS );
			}

			delete_transient( $import_key );
		} else {
			set_transient( $import_key, $session, HOUR_IN_SECONDS );
		}

		return [
			'done'      => $done,
			'processed' => $session['processed'],
			'total'     => $session['total_rows'],
			'results'   => $results,
			'import_key' => $import_key,
		];
	}

	/**
	 * Generate a CSV of error rows for download.
	 *
	 * @since 2.1.0
	 *
	 * @param string $import_key The import session key.
	 * @return string|null CSV content or null if no errors.
	 */
	public static function get_error_csv( string $import_key ): ?string {
		$stored = get_transient( $import_key . '_errors' );
		if ( ! $stored || ! is_array( $stored ) ) {
			return null;
		}
		// Before 4.2.0 the rows alone were stored.
		$errors  = isset( $stored['rows'] ) ? (array) $stored['rows'] : $stored;
		$columns = isset( $stored['rows'] ) ? array_map( 'strval', (array) ( $stored['headers'] ?? [] ) ) : [];
		if ( ! $errors ) {
			return null;
		}

		$output = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming CSV to php://temp; WP_Filesystem cannot stream.
		fwrite( $output, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming CSV to php://temp; WP_Filesystem cannot stream.

		// Row and Error, then the file's own columns, named as the file
		// names them. A row with more values than the file has columns gets
		// numbered columns for the rest.
		$widest = max( array_map( static fn( $error ): int => count( (array) ( $error['row_data'] ?? [] ) ), $errors ) );
		for ( $i = count( $columns ); $i < $widest; $i++ ) {
			/* translators: %d: a column's position in the file, from 1. */
			$columns[] = sprintf( __( 'Column %d', 'shelterkit-donations' ), $i + 1 );
		}
		fputcsv_safe( $output, [ __( 'Row', 'shelterkit-donations' ), __( 'Error', 'shelterkit-donations' ), ...$columns ] );

		foreach ( $errors as $error ) {
			$row_data = $error['row_data'] ?? [];
			if ( ! empty( $row_data ) ) {
				fputcsv_safe( $output, array_merge(
					[ $error['row'] ?? '', $error['message'] ?? '' ],
					$row_data
				) );
			} else {
				fputcsv_safe( $output, [ $error['row'] ?? '', $error['message'] ?? '' ] );
			}
		}

		rewind( $output );
		$csv = stream_get_contents( $output );
		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing php://temp stream; WP_Filesystem cannot stream.

		delete_transient( $import_key . '_errors' );

		return $csv;
	}

	/**
	 * Import a single entity row by calling its registered ability.
	 *
	 * The flow is:
	 * 1. Resolve donor via Donor_Lookup (once).
	 * 2. Build ability input from CSV field map.
	 * 3. Pass donor_id directly — the ability skips its own donor resolution.
	 * 4. Call wp_get_ability()->execute() — which validates input, checks permissions,
	 *    executes, validates output, and fires hooks.
	 *
	 * Because the ability handles all side effects (donor stats, display name
	 * denormalization, email notifications, taxonomy assignment), the importer
	 * does NOT duplicate any of that logic.
	 *
	 * @since 2.0.0
	 *
	 * The donor is found by email, or, for a row without one, by name: the
	 * first_name and last_name columns, or the full name in donor_name (the
	 * export's "Donor Name"). A row with neither, such as cash taken at an
	 * event, is filed under the shared Anonymous donor, and the gift is
	 * anonymous (#78). Only donations make the email optional.
	 *
	 * @param array       $row           CSV row as associative array.
	 * @param array       $config        Import config from import-export.json.
	 * @param bool        $create_donors Whether to create donors if not found.
	 * @param string|null $hash          The row's import hash, stored on the record it creates.
	 * @return array|\WP_Error Import result.
	 */
	private static function import_entity_row(
		array $row,
		array $config,
		bool $create_donors,
		?string $hash = null
	): array|\WP_Error {
		// 1. Resolve donor once here — pass donor_id to ability.
		$email = trim( (string) ( $row['email'] ?? '' ) );
		$name  = trim( ( $row['first_name'] ?? '' ) . ' ' . ( $row['last_name'] ?? '' ) );
		if ( '' === $name ) {
			$name = Donor_Lookup::sanitize_display_name( (string) ( $row['donor_name'] ?? '' ) );
		}
		$no_donor = '' === $email && '' === $name;

		$donor = Donor_Lookup::find_or_create(
			[
				'email'         => $email,
				'first_name'    => $row['first_name'] ?? '',
				'last_name'     => $row['last_name'] ?? '',
				'display_name'  => $name,
				'is_anonymous'  => $no_donor,
				'import_source' => 'csv_import',
			],
			$create_donors
		);

		if ( is_wp_error( $donor ) ) {
			return $donor;
		}

		// 2. Build ability input.
		$field_map = $config['field_map'] ?? [];
		$input     = self::build_ability_input( $row, $field_map );

		// 3. Pass donor_id directly so the ability skips its own donor lookup.
		$input['donor_id'] = $donor['id'];

		// A gift with no donor named is anonymous whatever its column says.
		if ( $no_donor ) {
			$input['is_anonymous'] = true;
		}

		// Re-link the campaign by name (find-or-create the term): post IDs and
		// term IDs change on restore, so the exported campaign *name* is the
		// stable key. The create abilities assign the term from campaign_id.
		if ( ! empty( $row['campaign'] ) ) {
			$campaign_id = self::resolve_campaign_term( (string) $row['campaign'] );
			if ( $campaign_id ) {
				$input['campaign_id'] = $campaign_id;
			}
		}

		// 4. Execute the ability.
		$ability_name = $config['ability'];
		$ability = wp_get_ability( $ability_name );
		$result  = $ability ? $ability->execute( $input ) : new \WP_Error(
			'ability_not_found',
			sprintf( /* translators: %s: ability name. */ __( 'Ability "%s" could not be loaded.', 'shelterkit-donations' ), $ability_name )
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// 5. Store the import hash on the created post for future dedup.
		$created_id = is_array( $result )
			? ( $result['memorial_id'] ?? $result['donation_id'] ?? $result['membership_id'] ?? 0 )
			: (int) $result;

		if ( $created_id && null !== $hash ) {
			update_post_meta( $created_id, self::HASH_META_KEY, $hash );
		}

		return [
			'created'       => true,
			'id'            => $created_id,
			'donor_created' => $donor['created'],
		];
	}

	/**
	 * Build ability input from CSV row using the config field map.
	 *
	 * Maps CSV column names to ability input keys, casting values to
	 * appropriate types. Skips donor-identity fields (email, first_name,
	 * last_name) since the importer resolves donors separately and
	 * passes donor_id directly.
	 *
	 * @since 2.0.0
	 *
	 * @param array $row       The CSV row data.
	 * @param array $field_map The field_map from import config.
	 * @return array The ability input.
	 */
	private static function build_ability_input( array $row, array $field_map ): array {
		$input = [];

		// Fields the importer handles — don't pass to ability.
		$skip_targets = [ 'donor_email', 'first_name', 'last_name' ];

		foreach ( $field_map as $csv_col => $mapping ) {
			$value  = $row[ $csv_col ] ?? '';
			$target = $mapping['target'] ?? $csv_col;

			if ( in_array( $target, $skip_targets, true ) ) {
				continue;
			}

			if ( '' === trim( (string) $value ) ) {
				continue;
			}

			$input[ $target ] = self::cast_value( $value, $mapping['validate'] ?? 'text' );

			// A value the import accepts in an older form, such as memorial
			// type "human", is put in the form the ability's schema takes
			// before the ability validates it.
			$normalize = 'Starter_Shelter\\Helpers\\' . ( $mapping['normalize'] ?? '' );
			if ( isset( $mapping['normalize'] ) && function_exists( $normalize ) ) {
				$input[ $target ] = $normalize( (string) $input[ $target ] );
			}
		}

		return $input;
	}

	/**
	 * Upsert a donor record (no ability — donors are infrastructure).
	 *
	 * @since 2.0.0
	 *
	 * @param array $row             The CSV row data.
	 * @param bool  $update_existing Whether to update existing donors.
	 * @return array|\WP_Error Import result.
	 */
	private static function upsert_donor( array $row, bool $update_existing ): array|\WP_Error {
		$email       = sanitize_email( $row['email'] ?? '' );
		$existing_id = Donor_Lookup::find_by_email( $email );

		if ( $existing_id ) {
			if ( $update_existing ) {
				self::update_donor_meta( $existing_id, $row );
				return [ 'updated' => true, 'id' => $existing_id ];
			}
			return [ 'skipped' => true ];
		}

		$result = Donor_Lookup::find_or_create( [
			'email'         => $email,
			'first_name'    => $row['first_name'] ?? '',
			'last_name'     => $row['last_name'] ?? '',
			'import_source' => 'csv_import',
		] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		self::update_donor_meta( $result['id'], $row );

		return [ 'created' => true, 'id' => $result['id'] ];
	}

	/**
	 * Update donor meta fields from a CSV row.
	 *
	 * @since 2.0.0
	 *
	 * @param int   $donor_id The donor post ID.
	 * @param array $row      The CSV row data.
	 */
	private static function update_donor_meta( int $donor_id, array $row ): void {
		$meta_fields = [
			'first_name'     => '_skdon_first_name',
			'last_name'      => '_skdon_last_name',
			'email'          => '_skdon_email',
			'phone'          => '_skdon_phone',
			'address_line_1' => '_skdon_address_line_1',
			'address_line_2' => '_skdon_address_line_2',
			'city'           => '_skdon_city',
			'state'          => '_skdon_state',
			'postal_code'    => '_skdon_postal_code',
			'country'        => '_skdon_country',
		];

		foreach ( $meta_fields as $csv_col => $meta_key ) {
			$value = $row[ $csv_col ] ?? '';
			if ( '' !== trim( $value ) ) {
				update_post_meta( $donor_id, $meta_key, sanitize_text_field( $value ) );
			}
		}

		$display_name = Donor_Lookup::build_display_name(
			sanitize_text_field( $row['first_name'] ?? '' ),
			sanitize_text_field( $row['last_name'] ?? '' ),
			sanitize_email( $row['email'] ?? '' )
		);

		if ( ! empty( $display_name ) ) {
			update_post_meta( $donor_id, '_skdon_display_name', $display_name );
			wp_update_post( [ 'ID' => $donor_id, 'post_title' => $display_name ] );
		}
	}

	/**
	 * Cast a CSV string value to the appropriate PHP type.
	 *
	 * @since 2.0.0
	 *
	 * @param string $value    The string value.
	 * @param string $validate The validation type from config.
	 * @return mixed The cast value.
	 */
	private static function cast_value( string $value, string $validate ): mixed {
		return match ( $validate ) {
			'positive_number' => (float) Helpers\parse_amount( $value ),
			'boolean_string'  => in_array( strtolower( trim( $value ) ), [ 'yes', '1', 'true' ], true ),
			'email'           => sanitize_email( $value ),
			'email_optional'  => ! empty( $value ) ? sanitize_email( $value ) : '',
			'url'             => esc_url_raw( $value ),
			'date'            => Helpers\local_date( (string) $value )?->format( 'Y-m-d H:i:s' ) ?? $value,
			'text'            => sanitize_text_field( $value ),
			'enum'            => sanitize_key( $value ),
			default           => sanitize_text_field( $value ),
		};
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Find (or create) an skdon_campaign term by name and return its id.
	 *
	 * Used to re-link donations/memberships/memorials to their campaign on
	 * import by the stable name rather than a post/term id that changes on
	 * restore. Returns 0 when the name is empty or the term can't be created.
	 *
	 * KNOWN GAP: this recreates the campaign term by NAME only — it does not
	 * restore the campaign's `_skdon_goal`, `_skdon_campaign_type`, or `_skdon_end_date`
	 * term meta, because the CSV backup has no campaigns entity that carries
	 * them. So on a full restore, campaign *associations* come back but a
	 * recreated campaign reads as a goal-less donation_drive until an admin
	 * re-enters its goal/type. Closing this fully means adding `campaigns` as a
	 * first-class (taxonomy-aware) export/import entity. See CHANGELOG and the
	 * backup README ("NOT restored automatically: campaign goals/end-dates").
	 *
	 * @since 1.2.0
	 *
	 * @param string $name Campaign name.
	 * @return int Term id, or 0.
	 */
	private static function resolve_campaign_term( string $name ): int {
		$name = trim( $name );
		if ( '' === $name ) {
			return 0;
		}

		$existing = get_term_by( 'name', $name, 'skdon_campaign' );
		if ( $existing instanceof \WP_Term ) {
			return (int) $existing->term_id;
		}

		$created = wp_insert_term( $name, 'skdon_campaign' );
		return is_wp_error( $created ) ? 0 : (int) $created['term_id'];
	}

	/**
	 * Resolve export-to-import column name aliases.
	 *
	 * The export CSV uses human-readable headers ("Donor Email", "Honoree Name")
	 * while the import config uses machine keys ("email", "honoree_name").
	 * After the space → underscore normalization, some headers still don't
	 * match because they use different words entirely (e.g. "donor_email" vs
	 * "email", "type" vs "memorial_type").
	 *
	 * This method applies an alias map so that re-importing an export
	 * works without manual column renaming. Aliases are only applied when the
	 * header does NOT already match a known import column — this prevents
	 * clobbering intentional column names from hand-crafted CSVs.
	 *
	 * @since 2.1.0
	 *
	 * @param array  $headers     Normalized header names (lowercase, underscored).
	 * @param string $entity_type The entity type being imported.
	 * @return array Headers with aliases resolved.
	 */
	private static function resolve_header_aliases( array $headers, string $entity_type = '' ): array {
		// Shared aliases (export name → import column key).
		static $shared = [
			'donor_email'     => 'email',
			'member_name'     => '_member_name',
			'order_id'        => '_order_id',
			'family_notified' => '_family_notified',
			'status'          => '_status',
			'display_name'    => '_display_name',
		];

		// Entity-specific aliases for the ambiguous "type" column.
		static $entity_aliases = [
			'memorials'   => [ 'type' => 'memorial_type' ],
			'memberships' => [ 'type' => 'membership_type' ],
			'donations'   => [ 'type' => '_type' ],  // Not imported.
		];

		$type_aliases = $entity_aliases[ $entity_type ] ?? [];
		$aliases      = array_merge( $shared, $type_aliases );

		return array_map( function ( string $header ) use ( $aliases ): string {
			return $aliases[ $header ] ?? $header;
		}, $headers );
	}

	/**
	 * Open a CSV file and validate its headers.
	 *
	 * @since 2.0.0
	 *
	 * @param string        $filepath  Path to CSV file.
	 * @param CSV_Validator $validator Validator instance.
	 * @return array{ handle: resource, headers: string[] }|\WP_Error
	 */
	private static function open_csv( string $filepath, CSV_Validator $validator, string $entity_type = '' ): array|\WP_Error {
		$handle = fopen( $filepath, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an uploaded CSV for import.
		if ( ! $handle ) {
			return new \WP_Error( 'file_error', __( 'Could not open file.', 'shelterkit-donations' ) );
		}

		$raw_headers = fgetcsv( $handle, null, ',', '"', '\\' );
		if ( ! $raw_headers ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.
			return new \WP_Error( 'empty_file', __( 'Empty file or invalid CSV.', 'shelterkit-donations' ) );
		}

		// Normalize: lowercase, trim, then spaces → underscores.
		// This bridges the gap between human-readable export headers
		// ("Honoree Name") and machine import column keys ("honoree_name").
		$headers = array_map( function ( string $h ): string {
			return str_replace( ' ', '_', strtolower( trim( $h ) ) );
		}, $raw_headers );

		// Resolve column aliases so re-importing an export "just works".
		// Export headers use human-friendly names that don't always match
		// the import field_map keys. This maps them without changing config.
		$headers = self::resolve_header_aliases( $headers, $entity_type );

		// Strip BOM from the first header if present.
		if ( ! empty( $headers[0] ) ) {
			$headers[0] = preg_replace( '/^\x{FEFF}/u', '', $headers[0] );
		}

		$missing = $validator->validate_headers( $headers );
		if ( ! empty( $missing ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closing a handle to a locally-read uploaded CSV.
			return new \WP_Error(
				'missing_columns',
				sprintf(
					/* translators: %s: comma-separated list of missing column names. */
					__( 'Missing required columns: %s', 'shelterkit-donations' ),
					implode( ', ', $missing )
				)
			);
		}

		return [ 'handle' => $handle, 'headers' => $headers ];
	}

	/**
	 * Build an error-only result array.
	 *
	 * @since 2.0.0
	 *
	 * @param string $message Error message.
	 * @return array Result array.
	 */
	private static function error_result( string $message ): array {
		return [
			'created'       => 0,
			'updated'       => 0,
			'skipped'       => 0,
			'errors'        => 1,
			'error_details' => [ [ 'row' => 0, 'message' => $message ] ],
		];
	}

	/**
	 * Record a row that wasn't imported.
	 *
	 * Every failed row is counted and reported, apart from duplicates and
	 * rows left as they were. Under "Skip rows with errors", ticked by
	 * default, they were counted as skipped and left out of the error
	 * report, so nothing said which rows failed or why (#84).
	 *
	 * @since 2.0.0
	 * @since 4.2.0 Always records the row, with the row as read.
	 *
	 * @param array  $results    Results array (modified by reference).
	 * @param int    $row_number The CSV row number.
	 * @param string $message    Why it wasn't imported.
	 * @param array  $row_data   The row as read from the file.
	 */
	private static function record_error( array &$results, int $row_number, string $message, array $row_data ): void {
		++$results['errors'];
		$results['error_details'][] = [
			'row'      => $row_number,
			'message'  => $message,
			'row_data' => array_map( 'strval', $row_data ),
		];
	}

	/**
	 * Whether a line of the file is empty, such as a blank line at its end.
	 *
	 * @param array $data The line as fgetcsv() read it: [ null ] for a blank line.
	 */
	private static function is_blank( array $data ): bool {
		return '' === trim( implode( '', array_map( 'strval', $data ) ) );
	}

	/**
	 * A line of the file as column => value.
	 *
	 * A short line is padded. Empty values past the last column, as a
	 * spreadsheet leaves with a trailing comma, are dropped. array_combine()
	 * throws on a long line in PHP 8, so a line with more values than the
	 * file has columns stopped the whole import.
	 *
	 * @param string[] $headers The file's columns.
	 * @param array    $data    The line.
	 * @return array<string, string>|\WP_Error
	 */
	private static function combine( array $headers, array $data ): array|\WP_Error {
		$columns = count( $headers );
		if ( count( $data ) > $columns ) {
			if ( ! self::is_blank( array_slice( $data, $columns ) ) ) {
				return new \WP_Error( 'too_many_values', __( 'This row has more values than the file has columns.', 'shelterkit-donations' ) );
			}
			$data = array_slice( $data, 0, $columns );
		}
		return array_combine( $headers, array_map( 'strval', array_pad( $data, $columns, '' ) ) );
	}

	// -------------------------------------------------------------------------
	// Import Hash (deduplication)
	// -------------------------------------------------------------------------

	/**
	 * The columns a row's import hash is made of.
	 *
	 * A row that carries its reference in the system it came from, such as a
	 * point-of-sale transaction ID, is matched on that reference with its
	 * amount and fund: one payment can carry gifts to several funds. Other
	 * rows are matched on hash_columns, as they always were, so a file
	 * imported before keeps being recognised (#78).
	 *
	 * @param array $config Import config from import-export.json.
	 * @param array $row    The CSV row as associative array.
	 * @return string[] Column names.
	 */
	private static function hash_columns_for( array $config, array $row ): array {
		$reference = (string) ( $config['reference_column'] ?? '' );
		if ( '' !== $reference && ! empty( $config['reference_hash_columns'] ) && '' !== trim( (string) ( $row[ $reference ] ?? '' ) ) ) {
			return $config['reference_hash_columns'];
		}
		return $config['hash_columns'] ?? [];
	}

	/**
	 * Compute a deterministic hash from a CSV row.
	 *
	 * The hash is: md5( entity_type + sorted "col=normalized_value" pairs ).
	 * Only columns listed in hash_columns are included.
	 *
	 * Normalization ensures minor formatting differences don't create
	 * false non-matches:
	 * - Emails are lowercased and trimmed.
	 * - Amounts are cast to float and formatted to 2 decimal places.
	 * - Dates are normalized to Y-m-d.
	 * - Everything else is lowercased and trimmed.
	 *
	 * @since 2.1.0
	 *
	 * @param string $entity_type  The entity type key (e.g. 'donations').
	 * @param array  $row          The CSV row as associative array.
	 * @param array  $hash_columns Column names to include in the hash.
	 * @return string The md5 hash.
	 */
	public static function compute_row_hash( string $entity_type, array $row, array $hash_columns ): string {
		$parts = [ $entity_type ];

		// Sort columns so order doesn't matter.
		$sorted_cols = $hash_columns;
		sort( $sorted_cols );

		foreach ( $sorted_cols as $col ) {
			$value = trim( (string) ( $row[ $col ] ?? '' ) );
			$value = self::normalize_hash_value( $col, $value );
			$parts[] = $col . '=' . $value;
		}

		return md5( implode( '|', $parts ) );
	}

	/**
	 * Compute a hash from stored post meta (for retroactive backfill).
	 *
	 * Used by Data_Integrity to generate hashes for records that were
	 * created before the hash feature was added. Reads the same fields
	 * from post meta instead of CSV columns.
	 *
	 * @since 2.1.0
	 *
	 * @param string $entity_type  The entity type key (e.g. 'donations').
	 * @param int    $post_id      The post ID.
	 * @param array  $hash_columns Column names (matching CSV column names).
	 * @return string The md5 hash.
	 */
	public static function compute_post_hash( string $entity_type, int $post_id, array $hash_columns ): string {
		// Map CSV column names → meta keys / post fields.
		// The hash columns use CSV column names, so we need to resolve
		// what meta key or relation each one maps to.
		$config = Config::get_path( 'import-export', "entity_types.{$entity_type}.import" );
		$field_map = $config['field_map'] ?? [];

		// A record with a reference from another system is matched on it,
		// as the import matches the row it came from (#78).
		$reference = (string) ( $config['reference_column'] ?? '' );
		if ( '' !== $reference && ! empty( $config['reference_hash_columns'] ) ) {
			$target = $field_map[ $reference ]['target'] ?? $reference;
			if ( '' !== (string) get_post_meta( $post_id, '_skdon_' . $target, true ) ) {
				$hash_columns = $config['reference_hash_columns'];
			}
		}

		$row = [];
		foreach ( $hash_columns as $col ) {
			if ( 'email' === $col ) {
				// Email comes from the related donor, not from the post itself.
				$donor_id = (int) get_post_meta( $post_id, '_skdon_donor_id', true );
				$row[ $col ] = $donor_id ? (string) get_post_meta( $donor_id, '_skdon_email', true ) : '';
			} else {
				// Resolve the meta key from the field map.
				$mapping  = $field_map[ $col ] ?? [];
				$target   = $mapping['target'] ?? $col;
				$meta_key = '_skdon_' . $target;
				$row[ $col ] = (string) get_post_meta( $post_id, $meta_key, true );
			}
		}

		return self::compute_row_hash( $entity_type, $row, $hash_columns );
	}

	/**
	 * Load all existing import hashes for a post type into a lookup set.
	 *
	 * One query, returns hash → true map for O(1) lookups.
	 *
	 * @since 2.1.0
	 *
	 * @param string $post_type The post type slug.
	 * @return array<string, true> Hash lookup map.
	 */
	private static function load_existing_hashes( string $post_type ): array {
		global $wpdb;

		if ( ! $post_type ) {
			return [];
		}

		// Single query: join posts → postmeta to get all hashes.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT pm.meta_value
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON pm.post_id = p.ID
			 WHERE p.post_type = %s
			 AND pm.meta_key = %s
			 AND pm.meta_value != ''",
			$post_type,
			self::HASH_META_KEY
		) );

		$map = [];
		foreach ( $rows as $hash ) {
			$map[ $hash ] = true;
		}

		return $map;
	}

	/**
	 * Normalize a value for consistent hashing.
	 *
	 * @since 2.1.0
	 *
	 * @param string $column The column name (for type inference).
	 * @param string $value  The raw value.
	 * @return string Normalized value.
	 */
	private static function normalize_hash_value( string $column, string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		// Email columns: lowercase, trim.
		if ( 'email' === $column || str_contains( $column, 'email' ) ) {
			return strtolower( trim( $value ) );
		}

		// Amount columns: read as written ("$1,250.00"), to 2 decimal places.
		if ( 'amount' === $column ) {
			return number_format( (float) Helpers\parse_amount( $value ), 2, '.', '' );
		}

		// A reference from another system: its case can matter.
		if ( 'transaction_id' === $column ) {
			return trim( $value );
		}

		// Date columns: normalize to Y-m-d.
		if ( in_array( $column, [ 'date', 'start_date', 'end_date' ], true ) || str_contains( $column, 'date' ) ) {
			$timestamp = strtotime( $value );
			return $timestamp ? gmdate( 'Y-m-d', $timestamp ) : strtolower( trim( $value ) );
		}

		// Everything else: lowercase, trim.
		return strtolower( trim( $value ) );
	}

	/**
	 * Tally an import row result into the running totals.
	 *
	 * @since 2.0.0
	 *
	 * @param array           $results    Results array (modified by reference).
	 * @param array|\WP_Error $result     The single-row result.
	 * @param int             $row_number The CSV row number.
	 * @param array           $row_data   The row as read, for the error report.
	 */
	private static function tally_result( array &$results, array|\WP_Error $result, int $row_number, array $row_data ): void {
		if ( is_wp_error( $result ) ) {
			self::record_error( $results, $row_number, $result->get_error_message(), $row_data );
		} elseif ( $result['skipped'] ?? false ) {
			++$results['skipped'];
		} elseif ( $result['updated'] ?? false ) {
			++$results['updated'];
		} else {
			++$results['created'];
		}
	}
}
