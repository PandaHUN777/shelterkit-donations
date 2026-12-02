<?php
/**
 * Every option and transient the code writes is one uninstall deletes.
 *
 * Until 4.0 uninstall read the lists of the move from the 2.x names, which
 * held only names that existed before the move: skdon_settings_version,
 * skdon_settings_turned_on, skdon_dates_normalised and the two family
 * notification options, all added since, survived a purge. Uninstall now
 * reads Stored_Names, and this test fails when the code writes a name that
 * class doesn't list.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Starter_Shelter\Core\Stored_Names;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
require_once dirname( __DIR__, 2 ) . '/includes/core/class-stored-names.php';

final class StoredNamesTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * Writes whose name is held in a variable, by file and expression, with
	 * what the variable holds. A new one fails the test until it is checked
	 * and listed here.
	 */
	private const VARIABLE_WRITES = [
		'includes/blocks/register-bindings.php $cache_key'                       => 'skdon_donor_id_{user}',
		'includes/woocommerce/class-cart-handler.php $rate_key'                  => 'skdon_cart_rate_{sender}',
		'includes/core/class-activator.php $product_data[\'option_key\']'        => 'skdon_*_product_id',
		'includes/admin/class-dashboard-widget.php $cache_key'                   => 'skdon_dashboard_stats_v2_{period}',
		'includes/admin/class-settings.php $option'                              => 'skdon_*_product_id',
		'includes/admin/import-export/class-csv-importer.php $import_key'        => 'skdon_import_{uuid}',
		'includes/admin/import-export/class-csv-importer.php $import_key . \'_errors\'' => 'skdon_import_{uuid}_errors',
		'includes/rest/class-candles-controller.php $key'                        => 'skdon_anon_candle_{sender}',
	];

	/** Options other code owns: the settings blob uninstall names itself, and the profile every ShelterKit plugin shares. */
	private const NOT_OURS_TO_LIST = [ 'starter_shelter_options', 'shelterkit_organization' ];

	public function test_every_written_option_and_transient_is_one_uninstall_deletes(): void {
		$missing  = [];
		$unlisted = [];

		foreach ( $this->writes() as [ $where, $function, $arg, $consts ] ) {
			$is_transient = 'set_transient' === $function;
			$name         = $this->resolve( $arg, $consts );

			if ( null === $name ) {
				$key = preg_replace( '/:\d+$/', '', $where ) . ' ' . $arg;
				if ( ! isset( self::VARIABLE_WRITES[ $key ] ) ) {
					$unlisted[] = "$where $function( $arg )";
				}
				continue;
			}
			if ( in_array( $name['name'], self::NOT_OURS_TO_LIST, true ) ) {
				continue;
			}
			if ( ! $this->covered( $name['name'], $name['prefix'], $is_transient ) ) {
				$missing[] = "$where {$name['name']}" . ( $name['prefix'] ? '…' : '' );
			}
		}

		$this->assertSame( [], $missing, 'Add these to Stored_Names, so uninstall deletes them.' );
		$this->assertSame( [], $unlisted, 'A name held in a variable: check what it holds is in Stored_Names, then add it to VARIABLE_WRITES.' );
	}

	public function test_the_variable_writes_are_covered(): void {
		foreach ( self::VARIABLE_WRITES as $where => $holds ) {
			$prefix = preg_replace( '/[{*].*$/', '', $holds );
			if ( str_ends_with( $holds, '_product_id' ) ) {
				$this->assertNotEmpty( preg_grep( '/^skdon_.*_product_id$/', Stored_Names::OPTIONS ), $where );
				continue;
			}
			$this->assertTrue( $this->covered( $prefix, true, true ), "$where: $holds" );
		}
	}

	/**
	 * @return array{name: string, prefix: bool}|null The name, or null when a variable holds it.
	 */
	private function resolve( string $arg, array $consts ): ?array {
		if ( preg_match( "/^'([^']*)'$/", $arg, $m ) ) {
			return [ 'name' => $m[1], 'prefix' => false ];
		}
		if ( preg_match( "/^'([^']*)'\\s*\\./", $arg, $m ) ) {
			return [ 'name' => $m[1], 'prefix' => true ];
		}
		if ( preg_match( '/^"([^"{$]*)[{$]/', $arg, $m ) ) {
			return [ 'name' => $m[1], 'prefix' => true ];
		}
		if ( preg_match( '/^(?:self|static)::([A-Z_]+)$/', $arg, $m ) && isset( $consts[ $m[1] ] ) ) {
			return [ 'name' => $consts[ $m[1] ], 'prefix' => false ];
		}
		return null;
	}

	private function covered( string $name, bool $is_prefix, bool $is_transient ): bool {
		$exact    = $is_transient ? Stored_Names::TRANSIENTS : Stored_Names::OPTIONS;
		$prefixes = $is_transient ? Stored_Names::TRANSIENT_PREFIXES : Stored_Names::OPTION_PREFIXES;
		if ( ! $is_prefix && in_array( $name, $exact, true ) ) {
			return true;
		}
		foreach ( $prefixes as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return array<int, array{0: string, 1: string, 2: string, 3: array<string, string>}>
	 */
	private function writes(): array {
		$writes = [];
		$files  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = substr( $file->getPathname(), strlen( self::ROOT ) + 1 );
			if ( ! str_ends_with( $path, '.php' ) || ! preg_match( '#^(includes|blocks|templates)/|^shelterkit-donations\.php$#', $path ) ) {
				continue;
			}
			$source = (string) file_get_contents( $file->getPathname() );
			preg_match_all( "/const\\s+([A-Z_]+)\\s*=\\s*'([^']+)'/", $source, $c );
			$consts = array_combine( $c[1], $c[2] ) ?: [];
			preg_match_all( '/\b(update_option|add_option|set_transient)\(\s*([^,]+?)\s*,/', $source, $m, PREG_OFFSET_CAPTURE );
			foreach ( $m[0] as $i => $match ) {
				$line     = substr_count( substr( $source, 0, $match[1] ), "\n" ) + 1;
				$writes[] = [ "$path:$line", $m[1][ $i ][0], trim( $m[2][ $i ][0] ), $consts ];
			}
		}
		return $writes;
	}
}
