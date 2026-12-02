<?php
/**
 * Translator comments make-pot can attach.
 *
 * WP-CLI 3.0.1 (i18n-command 3.1.0) gives every gettext call in a statement
 * the statement's first translators comment, and drops one written before a
 * `?` or `:` branch. 27 strings lost theirs that way, each one of a pair of
 * messages a ternary chose between. Each message now has its own statement
 * (if/else, or a variable per branch). This keeps the pattern out.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class TranslatorCommentsTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	public function test_no_translators_comment_sits_before_a_ternary_branch(): void {
		$hits = [];
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::ROOT, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = substr( $file->getPathname(), strlen( self::ROOT ) + 1 );
			if ( ! str_ends_with( $path, '.php' ) || preg_match( '#^(vendor|node_modules|build|tests)/#', $path ) ) {
				continue;
			}
			$lines = file( $file->getPathname(), FILE_IGNORE_NEW_LINES ) ?: [];
			foreach ( $lines as $i => $line ) {
				if ( ! preg_match( '#^\s*(/\*|//)\s*translators:#i', $line ) ) {
					continue;
				}
				for ( $j = $i + 1; $j < count( $lines ) && '' === trim( $lines[ $j ] ); $j++ );
				if ( isset( $lines[ $j ] ) && preg_match( '/^\s*[?:]\s/', $lines[ $j ] ) ) {
					$hits[] = $path . ':' . ( $i + 1 );
				}
			}
		}
		$this->assertSame( [], $hits, 'Give each message its own statement: make-pot 3.x drops a comment before a ?/: branch, or gives it to every string in the statement.' );
	}
}
