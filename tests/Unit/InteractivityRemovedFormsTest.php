<?php
/**
 * Directive forms WordPress 7.2 removed.
 *
 * 7.2 dropped two deprecated behaviours of the Interactivity API, and each
 * fails silently on a live page:
 *
 * - A negated function value, `!callbacks.x` or `!actions.x`, is no longer
 *   called: it is undefined. On 7.2-RC4 every section the forms hide (the
 *   business fields, the family-tier note, the logo preview, the anonymous
 *   explainer) showed, and no submit button ever disabled. Negate derived
 *   state instead: `!state.x`, with `get x()` in the store's state.
 * - A unique ID takes three hyphens. `data-wp-watch--x` is skipped, so the
 *   Memorial Wall's search highlight and the business slideshow's autoplay
 *   never ran. Use `data-wp-watch---x`.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class InteractivityRemovedFormsTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * Every file a directive can live in, by path.
	 *
	 * @return array<string, string>
	 */
	private static function markup(): array {
		$files = [];
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT . '/blocks', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( preg_match( '/\.(php|html)$/', $file->getFilename() ) ) {
				$files[ substr( $file->getPathname(), strlen( self::ROOT ) + 1 ) ] = (string) file_get_contents( $file->getPathname() );
			}
		}
		foreach ( glob( self::ROOT . '/{includes,templates}/**/*.{php,html}', GLOB_BRACE ) ?: [] as $path ) {
			$files[ substr( $path, strlen( self::ROOT ) + 1 ) ] = (string) file_get_contents( $path );
		}
		return $files;
	}

	/**
	 * @return array<int, string> "file:line  text" for each match.
	 */
	private static function find( string $pattern ): array {
		$hits = [];
		foreach ( self::markup() as $file => $source ) {
			foreach ( explode( "\n", $source ) as $i => $line ) {
				if ( preg_match( $pattern, $line ) ) {
					$hits[] = $file . ':' . ( $i + 1 ) . '  ' . trim( $line );
				}
			}
		}
		return $hits;
	}

	public function test_no_directive_negates_a_function(): void {
		// Any quoted value, not just a literal attribute: the membership form
		// builds `'!callbacks.isBusinessMembership'` in PHP, and an attribute-
		// only check missed it.
		$this->assertSame( [], self::find( '/[\'"]!\s*(callbacks|actions)\.[a-zA-Z]/' ), 'Negate derived state, `!state.x`.' );
	}

	public function test_every_unique_id_has_three_hyphens(): void {
		$this->assertSame( [], self::find( '/data-wp-(watch|init|run)--[^-]/' ) );
		$this->assertSame( [], self::find( '/data-wp-on(-window|-document)?--[^ "=]*[^- "=]--[^-]/' ) );
	}

	public function test_no_element_uses_the_removed_ignore_directive(): void {
		$this->assertSame( [], self::find( '/data-wp-ignore\b/' ) );
	}

	public function test_every_negated_state_value_has_a_getter_in_a_store(): void {
		$stores = '';
		foreach ( glob( self::ROOT . '/{assets/js/stores,blocks/*}/*.js', GLOB_BRACE ) ?: [] as $path ) {
			$stores .= (string) file_get_contents( $path );
		}
		$names = [];
		foreach ( self::markup() as $source ) {
			preg_match_all( '/[\'"]!\s*state\.([a-zA-Z0-9_]+)[\'"]/', $source, $m );
			$names = array_merge( $names, $m[1] );
		}
		$this->assertNotEmpty( $names, 'The forms negate derived state.' );
		foreach ( array_unique( $names ) as $name ) {
			$this->assertMatchesRegularExpression( '/\bget\s+' . $name . '\s*\(\s*\)/', $stores, "state.$name needs `get $name()` in a store's state." );
		}
	}
}
