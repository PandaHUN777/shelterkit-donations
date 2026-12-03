<?php
/**
 * The style controls a block offers do something.
 *
 * - Typography → Size sets the block's font size, but text with a fixed size
 *   of its own ignores it. In a block that offers the control, text sizes are
 *   multiples of --sd-base-size, which becomes the block's own size once one
 *   is chosen. A text field keeps a 16px floor, written as max(1rem, …).
 * - Core outputs Block spacing (spacing.blockGap) only through layout
 *   support, so a block without layout support offered a control that
 *   changed nothing.
 * - Core reads a block's selectors under "root" and the names of style
 *   features. Any other key is read by nothing.
 * - A block declares no `style` attribute: its supports register it. Up to
 *   WordPress 7.1 shadow support replaced a declared one and dropped its
 *   default, and 7.2 keeps it, so a default printed nothing for years and
 *   then would have added a border and padding to every instance on 7.2.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class BlockStyleControlsTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/** The keys core reads in a block's selectors. */
	private const SELECTOR_KEYS = [ 'root', 'background', 'border', 'color', 'dimensions', 'filter', 'shadow', 'spacing', 'typography' ];

	public function test_text_in_a_block_offering_size_follows_it(): void {
		$found = [];
		foreach ( $this->blocks() as $name => $block ) {
			if ( empty( $block['supports']['typography']['fontSize'] ) ) {
				continue;
			}
			$files = [ "blocks/{$name}/style.css" ];
			if ( in_array( $name, [ 'donation-form', 'membership-form', 'memorial-form' ], true ) ) {
				$files[] = 'blocks/shared/form-feedback.css';
			}
			foreach ( $files as $file ) {
				$css = (string) file_get_contents( self::ROOT . '/' . $file );
				if ( ! str_contains( $css, '@property --sd-base-size' ) ) {
					$found[] = "{$file}: no --sd-base-size";
				}
				foreach ( explode( "\n", $css ) as $i => $line ) {
					if ( ! preg_match( '/^\s*font-size:\s*([^;]+);/', $line, $m ) ) {
						continue;
					}
					$value = (string) preg_replace( '/^max\(1rem,\s*/', '', trim( $m[1] ) );
					if ( preg_match( '/\d(rem|px)\b/', $value ) ) {
						$found[] = $file . ':' . ( $i + 1 ) . ' ' . trim( $line );
					}
				}
			}
		}
		$this->assertSame( [], array_values( array_unique( $found ) ), 'Size text as a multiple of var(--sd-base-size).' );
	}

	public function test_no_block_declares_a_style_attribute(): void {
		$found = [];
		foreach ( $this->blocks() as $name => $block ) {
			if ( isset( $block['attributes']['style'] ) ) {
				$found[] = $name;
			}
		}
		$this->assertSame( [], $found, 'Let block supports register style; a declared default renders differently across WordPress versions.' );
	}

	public function test_block_spacing_is_offered_only_with_layout(): void {
		$found = [];
		foreach ( $this->blocks() as $name => $block ) {
			$supports = $block['supports'] ?? [];
			if ( ! empty( $supports['spacing']['blockGap'] ) && empty( $supports['layout'] ) && empty( $supports['__experimentalLayout'] ) ) {
				$found[] = $name;
			}
		}
		$this->assertSame( [], $found, 'Core outputs Block spacing only through layout support.' );
	}

	public function test_selectors_use_only_keys_core_reads(): void {
		$found = [];
		foreach ( $this->blocks() as $name => $block ) {
			foreach ( array_keys( $block['selectors'] ?? [] ) as $key ) {
				if ( ! in_array( $key, self::SELECTOR_KEYS, true ) ) {
					$found[] = "{$name}: {$key}";
				}
			}
		}
		$this->assertSame( [], $found, 'Core reads selectors only under root and style feature names.' );
	}

	/** @return array<string, array<string, mixed>> Each block's block.json, by directory name. */
	private function blocks(): array {
		$blocks = [];
		foreach ( glob( self::ROOT . '/blocks/*/block.json' ) ?: [] as $file ) {
			$blocks[ basename( dirname( $file ) ) ] = json_decode( (string) file_get_contents( $file ), true );
		}
		return $blocks;
	}
}
