<?php
/**
 * Output is escaped where it is printed, and pages read the request in one place.
 *
 * WordPress.org's review tooling ignores phpcs:ignore annotations. In
 * ShelterKit Pets it flagged each annotated echo of a value escaped earlier,
 * and a block that read $_GET without a nonce. These keep both patterns out:
 *
 * - A block's render.php and a template read a public parameter through
 *   Helpers\query_param(), which documents why a nonce doesn't apply.
 * - An echo left unescaped is one of the kinds that can't be escaped as
 *   HTML, each explained where it is printed: a block's wrapper attributes
 *   and Interactivity context (escaped by the core functions that build
 *   them), rendered blocks, and a CSV download.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class OutputAndInputGuardTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/** What an annotated echo may print: each is escaped markup a core function built, rendered blocks, or a file. */
	private const UNESCAPED_KINDS = [
		'$wrapper_attributes',
		'$wrapper',
		'$interactive_attrs',
		'wp_interactivity_data_wp_context(',
		'do_blocks(',
		'$panel_content',
		'self::build_csv(',
		'echo $csv;',
	];

	public function test_render_files_and_templates_read_no_request_globals(): void {
		$found = [];
		foreach ( $this->php_files( [ 'blocks', 'templates', 'includes/templates' ] ) as $path => $lines ) {
			if ( ! str_ends_with( $path, '/render.php' ) && ! str_starts_with( $path, 'templates/' ) && ! str_starts_with( $path, 'includes/templates/' ) ) {
				continue;
			}
			foreach ( $lines as $i => $line ) {
				if ( preg_match( '/\$_(GET|POST|REQUEST)\b/', $line ) ) {
					$found[] = $path . ':' . ( $i + 1 );
				}
			}
		}
		$this->assertSame( [], $found, 'Read a public parameter with Helpers\query_param().' );
	}

	public function test_output_left_unescaped_is_a_kind_that_cannot_be_escaped_as_html(): void {
		$found = [];
		foreach ( $this->php_files( [ 'shelterkit-donations.php', 'includes', 'blocks', 'templates' ] ) as $path => $lines ) {
			foreach ( $lines as $i => $line ) {
				if ( ! preg_match( '/phpcs:(ignore|disable)[^-]*EscapeOutput/', $line ) ) {
					continue;
				}
				// The annotation sits after the code, or alone on the line above it.
				$code = preg_match( '#^\s*(//|/\*)#', $line ) ? ( $lines[ $i + 1 ] ?? '' ) : $line;
				$code = (string) preg_replace( '#(//|/\*)\s*phpcs:.*$#', '', $code );
				$kind = array_filter(
					self::UNESCAPED_KINDS,
					// A variable whole, so $wrapper is not $wrapper_attrs.
					static fn( string $kind ): bool => str_starts_with( $kind, '$' )
						? 1 === preg_match( '/' . preg_quote( $kind, '/' ) . '\b/', $code )
						: str_contains( $code, $kind )
				);
				if ( [] === $kind ) {
					$found[] = $path . ':' . ( $i + 1 ) . ' ' . trim( $code );
				}
			}
		}
		$this->assertSame( [], $found, 'Escape it where it is printed: the WordPress.org review ignores phpcs:ignore.' );
	}

	/**
	 * @param string[] $roots Files or directories under the plugin root.
	 * @return array<string, string[]> Lines of each PHP file, by path.
	 */
	private function php_files( array $roots ): array {
		$files = [];
		foreach ( $roots as $root ) {
			$full = self::ROOT . '/' . $root;
			$list = is_file( $full ) ? [ $full ] : iterator_to_array( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $full, \FilesystemIterator::SKIP_DOTS ) ) );
			foreach ( $list as $file ) {
				$path = substr( (string) $file, strlen( self::ROOT ) + 1 );
				if ( str_ends_with( $path, '.php' ) && ! preg_match( '#(^|/)(build|vendor|node_modules)/#', $path ) ) {
					$files[ $path ] = file( (string) $file, FILE_IGNORE_NEW_LINES ) ?: [];
				}
			}
		}
		return $files;
	}
}
