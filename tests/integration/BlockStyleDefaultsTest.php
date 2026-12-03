<?php
/**
 * A form block with no style settings prints no border or padding of its own.
 *
 * The Contribution Tabs and the Donation, Membership and Memorial Forms once
 * declared a `style` attribute with a default 1px border, 8px radius and
 * padding. Up to WordPress 7.1, shadow support replaced the declared
 * attribute and dropped the default, so it never printed. WordPress 7.2
 * keeps it, which would have framed every instance without settings of its
 * own. The blocks now declare no `style` attribute.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use WP_HTML_Tag_Processor;
use WP_UnitTestCase;

final class BlockStyleDefaultsTest extends WP_UnitTestCase {

	private const BLOCKS = [
		'contribution-tabs' => 'sd-contribution-tabs',
		'donation-form'     => 'sd-donation-form',
		'membership-form'   => 'sd-membership-form',
		'memorial-form'     => 'sd-memorial-form',
	];

	public function test_a_block_with_no_settings_prints_no_border_or_padding(): void {
		foreach ( self::BLOCKS as $block => $class ) {
			$tags = new WP_HTML_Tag_Processor( do_blocks( '<!-- wp:shelter-donations/' . $block . ' /-->' ) );
			$this->assertTrue( $tags->next_tag( [ 'class_name' => $class ] ), "{$block} rendered no wrapper." );
			$style = (string) $tags->get_attribute( 'style' );
			$this->assertDoesNotMatchRegularExpression( '/(^|;)\s*(border|padding)/', $style, "{$block}: {$style}" );
		}
	}

	public function test_a_border_and_padding_chosen_in_the_editor_still_print(): void {
		$attributes = [
			'style' => [
				'border'  => [ 'width' => '2px', 'style' => 'dashed', 'radius' => '12px' ],
				'spacing' => [ 'padding' => [ 'top' => '1rem', 'right' => '1rem', 'bottom' => '1rem', 'left' => '1rem' ] ],
			],
		];
		foreach ( self::BLOCKS as $block => $class ) {
			$tags = new WP_HTML_Tag_Processor( do_blocks( '<!-- wp:shelter-donations/' . $block . ' ' . wp_json_encode( $attributes ) . ' /-->' ) );
			$this->assertTrue( $tags->next_tag( [ 'class_name' => $class ] ), "{$block} rendered no wrapper." );
			$style = (string) $tags->get_attribute( 'style' );
			foreach ( [ 'border-width:2px', 'border-style:dashed', 'border-radius:12px', 'padding-top:1rem' ] as $declaration ) {
				$this->assertStringContainsString( $declaration, str_replace( ' ', '', $style ), $block );
			}
		}
	}
}
