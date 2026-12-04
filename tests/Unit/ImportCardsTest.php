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
 * The Square card imports donations from Square's own export (#80): it
 * lists Square's column names, from the config's sources.square, and offers
 * the donations import's options.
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

	public function test_the_square_card_offers_squares_columns_and_the_donations_options(): void {
		$json   = $this->json();
		$square = $json['sources']['square'] ?? null;
		$this->assertIsArray( $square, 'Square has a source config.' );
		$this->assertSame( 'donations', $square['entity_type'] );

		$card = $this->card( 'donations', 'square' );
		$this->assertSame( $square['required'], $this->list( $card, 'requiredColumns', true ), 'Required columns.' );
		$this->assertSame( $square['optional'], $this->list( $card, 'optionalColumns', true ), 'Optional columns.' );
		$this->assertSame( $this->options( $this->card( 'donations' ) ), $this->options( $card ), 'The donations card\'s options and defaults.' );
		$this->assertStringNotContainsString( 'templateUrl', $card, 'There is no template: the file is Square\'s own.' );
	}

	public function test_the_square_cards_settings_are_the_ones_the_server_reads(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/import-export/class-square-export.php' );
		preg_match( "/const DEFAULTS = \\[(.*?)\\];/s", $source, $m );
		preg_match_all( "/'(square_[a-z_]+)'\\s*=>/", $m[1] ?? '', $server );

		preg_match_all( "/\\bkey:\\s*'(square_[a-z_]+)'/", $this->card( 'donations', 'square' ), $card );
		$this->assertNotEmpty( $server[1] );
		$this->assertSame( $server[1], $card[1] );
	}

	private function json(): array {
		$json = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/config/import-export.json' ), true );
		$this->assertIsArray( $json );
		return $json;
	}

	private function config( string $type ): array {
		$json = $this->json();
		$this->assertIsArray( $json['entity_types'][ $type ]['import'] ?? null, "{$type} has an import config." );
		return $json['entity_types'][ $type ]['import'];
	}

	/** The source of the ImportCard that imports $type, from $source's export or from a file in the import's own columns. */
	private function card( string $type, string $source = '' ): string {
		$script = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/js/admin-import-export.js' );
		foreach ( array_slice( explode( 'el( ImportCard, {', $script ), 1 ) as $card ) {
			// A card ends where the next element starts.
			$card = explode( "\n                            }),", $card )[0];
			$from = preg_match( "/\\bsource:\\s*'([a-z_]+)'/", $card, $m ) ? $m[1] : '';
			if ( str_contains( $card, "importAction: '{$type}'" ) && $from === $source ) {
				return $card;
			}
		}
		$this->fail( "No import card for {$type}" . ( $source ? " from {$source}" : '' ) . '.' );
	}

	/**
	 * @param bool $names Whether the columns are another system's names ("Net Sales"), not import keys.
	 * @return string[]
	 */
	private function list( string $card, string $prop, bool $names = false ): array {
		$this->assertMatchesRegularExpression( "/{$prop}:\\s*\\[([^\\]]*)\\]/", $card, "{$prop} is listed." );
		preg_match( "/{$prop}:\\s*\\[([^\\]]*)\\]/", $card, $m );
		preg_match_all( $names ? "/'([^']+)'/" : "/'([a-z0-9_]+)'/", $m[1], $found );
		return $found[1];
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
