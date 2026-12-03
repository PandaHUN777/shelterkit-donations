<?php
/**
 * The Accent color of the form and wall blocks, and the colors a block writes
 * into a style attribute.
 *
 * The Donation, Membership and Memorial forms and the Memorial Wall take an
 * accent under Styles → Accent. A palette color is stored as its slug and a
 * custom one as a hex color. Either becomes --sd-accent on the block's
 * wrapper, which its stylesheet reads. With none chosen, nothing is set.
 *
 * Every color reaches the style attribute through Helpers\block_color(),
 * the Campaign blocks' progress-bar color included. Before 4.1 that one was
 * printed with esc_attr() alone, which lets a `;` add declarations of its own.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use WP_HTML_Tag_Processor;
use WP_UnitTestCase;
use function Starter_Shelter\Helpers\block_color;

final class AccentColorTest extends WP_UnitTestCase {

	private const BLOCKS = [
		'donation-form'   => 'sd-donation-form',
		'membership-form' => 'sd-membership-form',
		'memorial-form'   => 'sd-memorial-form',
		'memorial-wall'   => 'sd-memorial-wall',
	];

	/** The style attribute of the block's wrapper. */
	private function wrapper_style( string $block, array $attributes = [] ): string {
		$markup = '<!-- wp:shelter-donations/' . $block . ( $attributes ? ' ' . wp_json_encode( $attributes ) : '' ) . ' /-->';
		$tags   = new WP_HTML_Tag_Processor( do_blocks( $markup ) );
		$this->assertTrue( $tags->next_tag( [ 'class_name' => self::BLOCKS[ $block ] ] ), "{$block} rendered no wrapper." );
		return (string) $tags->get_attribute( 'style' );
	}

	public function test_a_palette_color_is_written_as_the_palettes_custom_property(): void {
		$this->assertSame( 'var(--wp--preset--color--accent-3)', block_color( 'accent-3', null ) );
		$this->assertSame( 'var(--wp--preset--color--vivid-red)', block_color( 'vividRed', null ), 'Slugs become kebab case, as core writes the property.' );
		$this->assertSame( 'var(--wp--preset--color--accent-3)', block_color( 'accent-3', '#123456' ), 'The slug wins, as in withColors().' );
	}

	public function test_a_custom_color_must_be_a_hex_color(): void {
		foreach ( [ '#abc', '#ABCD', '#b4235a', '#b4235a80' ] as $hex ) {
			$this->assertSame( $hex, block_color( null, $hex ) );
		}
		foreach ( [ 'red', 'rgb(1, 2, 3)', '#b4235a;position:fixed', '#12345', '', null, [ '#b4235a' ] ] as $not ) {
			$this->assertSame( '', block_color( null, $not ), wp_json_encode( $not ) . ' is not a hex color.' );
		}
	}

	public function test_a_slug_cannot_add_declarations(): void {
		$color = block_color( 'x);position:fixed;top:0', null );
		$this->assertStringNotContainsString( ';', $color );
		$this->assertSame( 1, substr_count( $color, '(' ), 'Only the var( it opens itself.' );
	}

	public function test_with_no_accent_chosen_a_block_sets_none(): void {
		foreach ( array_keys( self::BLOCKS ) as $block ) {
			$this->assertStringNotContainsString( '--sd-accent', $this->wrapper_style( $block ), $block );
		}
	}

	public function test_a_chosen_accent_reaches_each_blocks_wrapper(): void {
		foreach ( array_keys( self::BLOCKS ) as $block ) {
			$this->assertContains( '--sd-accent:var(--wp--preset--color--accent-3)', $this->declarations( $this->wrapper_style( $block, [ 'accentColor' => 'accent-3' ] ) ), $block );
			$this->assertContains( '--sd-accent:#b4235a', $this->declarations( $this->wrapper_style( $block, [ 'customAccentColor' => '#b4235a' ] ) ), $block );
			$this->assertStringNotContainsString( '--sd-accent', $this->wrapper_style( $block, [ 'customAccentColor' => '#b4235a;position:fixed' ] ), $block );
		}
	}

	public function test_the_accent_and_the_blocks_own_styles_stay_separate_declarations(): void {
		// WordPress 6.9 joins the accent to the block's own styles with a bare
		// space, 7.0 and later with a `;`: either way each stays a declaration.
		$declarations = $this->declarations(
			$this->wrapper_style( 'donation-form', [ 'customAccentColor' => '#b4235a', 'style' => [ 'typography' => [ 'fontSize' => '24px' ] ] ] )
		);
		$this->assertContains( '--sd-accent:#b4235a', $declarations );
		$this->assertNotEmpty( array_filter( $declarations, static fn( string $d ): bool => str_starts_with( $d, 'font-size:' ) ) );
	}

	/** @return string[] The declarations of a style attribute, trimmed. */
	private function declarations( string $style ): array {
		return array_values( array_filter( array_map( 'trim', explode( ';', $style ) ) ) );
	}

	public function test_a_progress_bar_color_cannot_add_declarations(): void {
		$term = wp_insert_term( 'Winter Warmth', 'skdon_campaign' );
		$id   = (int) $term['term_id'];
		update_term_meta( $id, '_skdon_campaign_type', 'donation_drive' );
		update_term_meta( $id, '_skdon_goal', 1000 );
		$evil = '#123456;position:fixed;inset:0';

		$card = do_blocks( '<!-- wp:shelter-donations/campaign-card ' . wp_json_encode( [ 'campaignId' => $id, 'progressBarColor' => $evil ] ) . ' /-->' );
		$bar  = do_blocks( '<!-- wp:shelter-donations/campaign-progress ' . wp_json_encode( [ 'campaignId' => $id, 'progressBarColor' => $evil ] ) . ' /-->' );
		foreach ( [ $card, $bar ] as $html ) {
			$this->assertStringNotContainsString( 'position:fixed', $html );
			$this->assertStringContainsString( '#059669', $html, 'An invalid color falls back to the default.' );
		}

		$card = do_blocks( '<!-- wp:shelter-donations/campaign-card ' . wp_json_encode( [ 'campaignId' => $id, 'progressBarColor' => '#7c3aed' ] ) . ' /-->' );
		$this->assertStringContainsString( '--sd-progress-color: #7c3aed', $card );
	}
}
