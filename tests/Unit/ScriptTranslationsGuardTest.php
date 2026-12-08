<?php
/**
 * Plugin scripts that depend on wp-i18n must load their text domain.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ScriptTranslationsGuardTest extends TestCase {

	public function test_plugin_scripts_with_i18n_load_their_text_domain(): void {
		$root  = dirname( __DIR__, 2 );
		$paths = [ $root . '/shelterkit-donations.php' ];
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$paths[] = $file->getPathname();
			}
		}

		$missing = [];
		$checked = [];
		foreach ( $paths as $path ) {
			$source = '';
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], [ T_COMMENT, T_DOC_COMMENT ], true ) ) {
					$source .= is_array( $token ) ? $token[1] : $token;
				}
			}

			// Check direct registrations with literal handles and dependency arrays.
			// Block editor scripts registered from block metadata are handled by core.
			preg_match_all( "/\\bwp_(?:register|enqueue)_script\\(\\s*'([^']+)'\\s*,[^,;]+,\\s*\\[([^\\]]*)\\]/", $source, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
			foreach ( $calls as [ $call, [ $handle ], [ $dependencies ] ] ) {
				if ( ! str_contains( $dependencies, "'wp-i18n'" ) ) {
					continue;
				}
				$checked[] = $handle;
				$registration = "/\\bwp_set_script_translations\\(\\s*'" . preg_quote( $handle, '/' ) . "'\\s*,\\s*'shelterkit-donations'\\s*[,)]/";
				if ( ! preg_match( $registration, substr( $source, $call[1] + strlen( $call[0] ) ) ) ) {
					$missing[] = $handle;
				}
			}
		}

		$this->assertContains( 'skdon-import-export', $checked );
		$this->assertContains( 'skdon-legacy-sync', $checked );
		$this->assertSame( [], $missing, 'Set script translations after registering or enqueuing each handle.' );
	}
}
