<?php
/**
 * Each import card on the Import / Export screen offers what its import
 * config declares.
 *
 * The cards' columns and options are written out in the script, apart from
 * config/import-export.json. They drifted: no card offered the
 * skip_duplicates option the config declares, and the import reads a
 * missing option as off, so no import from the screen ever skipped a row
 * already imported, and importing a file twice created everything twice
 * (#78). The column lists had drifted the same way.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class ImportCardsTest extends TestCase {

	/** The import types whose cards are checked: those an ImportCard imports. */
	private const TYPES = [ 'donations', 'memberships', 'memorials', 'donors' ];

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function types(): array {
		return array_combine( self::TYPES, array_map( static fn( string $type ): array => [ $type ], self::TYPES ) );
	}

	/**
	 * @dataProvider types
	 */
	public function test_a_card_offers_its_configs_columns_and_options( string $type ): void {
		$config = $this->config( $type );
		$card   = $this->card( $type );

		$this->assertSame( $config['required'] ?? [], $this->list( $card, 'requiredColumns' ), 'Required columns.' );
		$this->assertSame( $config['optional'] ?? [], $this->list( $card, 'optionalColumns' ), 'Optional columns.' );

		$declared = [];
		foreach ( $config['options'] ?? [] as $option ) {
			$declared[ $option['key'] ] = (bool) $option['default'];
		}
		$this->assertSame( $declared, $this->options( $card ), 'Options and their defaults.' );
	}

	public function test_every_import_with_a_duplicate_check_offers_it(): void {
		foreach ( self::TYPES as $type ) {
			$config = $this->config( $type );
			if ( empty( $config['hash_columns'] ) || 'upsert_donor' === ( $config['handler'] ?? '' ) ) {
				continue;
			}
			$this->assertSame( true, $this->options( $this->card( $type ) )['skip_duplicates'] ?? null, "The {$type} card turns the duplicate check on." );
		}
	}

	private function config( string $type ): array {
		$json = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/config/import-export.json' ), true );
		$this->assertIsArray( $json['entity_types'][ $type ]['import'] ?? null, "{$type} has an import config." );
		return $json['entity_types'][ $type ]['import'];
	}

	/** The source of the ImportCard that imports $type. */
	private function card( string $type ): string {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/admin-import-export.js' );
		foreach ( array_slice( explode( 'el( ImportCard, {', $script ), 1 ) as $card ) {
			// A card ends where the next element starts.
			$card = explode( "\n                            }),", $card )[0];
			if ( str_contains( $card, "importAction: '{$type}'" ) ) {
				return $card;
			}
		}
		$this->fail( "No import card for {$type}." );
	}

	/** @return string[] */
	private function list( string $card, string $prop ): array {
		$this->assertMatchesRegularExpression( "/{$prop}:\\s*\\[([^\\]]*)\\]/", $card, "{$prop} is listed." );
		preg_match( "/{$prop}:\\s*\\[([^\\]]*)\\]/", $card, $m );
		preg_match_all( "/'([a-z0-9_]+)'/", $m[1], $names );
		return $names[1];
	}

	/** @return array<string, bool> Option keys and their defaults, in order. */
	private function options( string $card ): array {
		$this->assertMatchesRegularExpression( '/options:\s*\[(.*)\]/s', $card, 'Options are listed.' );
		preg_match( '/options:\s*\[(.*)\]/s', $card, $m );
		preg_match_all( "/\\bkey:\\s*'([a-z_]+)'/", $m[1], $keys );
		preg_match_all( '/\bdefault:\s*(true|false)\b/', $m[1], $defaults );
		$this->assertSameSize( $keys[1], $defaults[1], 'Each option has a default.' );
		return array_combine( $keys[1], array_map( static fn( string $d ): bool => 'true' === $d, $defaults[1] ) );
	}
}
