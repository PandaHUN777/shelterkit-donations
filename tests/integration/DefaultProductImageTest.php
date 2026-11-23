<?php
/**
 * The default product images the plugin copies into uploads.
 *
 * Activation and the product repair each copied them under a fixed name,
 * overwriting any upload called product-donation.svg, including an
 * earlier copy another product still used.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use Starter_Shelter\Core\Activator;
use WP_UnitTestCase;

final class DefaultProductImageTest extends WP_UnitTestCase {

	/** @var string[] */
	private array $files = [];

	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		parent::tear_down();
	}

	public function test_a_copy_never_overwrites_an_upload_of_the_same_name(): void {
		$dir      = wp_upload_dir()['path'];
		wp_mkdir_p( $dir );
		$existing = trailingslashit( $dir ) . 'product-donation.svg';
		file_put_contents( $existing, '<svg>someone else\'s</svg>' );
		$this->files[] = $existing;

		$first  = Activator::attach_default_image( self::factory()->post->create(), 'product-donation.svg', 'Donation' );
		$second = Activator::attach_default_image( self::factory()->post->create(), 'product-donation.svg', 'Donation' );
		$this->files[] = (string) get_attached_file( $first );
		$this->files[] = (string) get_attached_file( $second );

		$this->assertGreaterThan( 0, $first );
		$this->assertGreaterThan( 0, $second );
		$this->assertSame( '<svg>someone else\'s</svg>', file_get_contents( $existing ), 'The existing upload is untouched.' );
		$this->assertNotSame( get_attached_file( $first ), get_attached_file( $second ), 'Each product gets its own file.' );
		$this->assertFileExists( (string) get_attached_file( $first ) );
	}

	public function test_it_becomes_the_products_image(): void {
		$product  = self::factory()->post->create();
		$image    = Activator::attach_default_image( $product, 'product-memorial.svg', 'Memorial' );
		$this->files[] = (string) get_attached_file( $image );

		$this->assertSame( $image, (int) get_post_thumbnail_id( $product ) );
		$this->assertSame( 0, Activator::attach_default_image( $product, 'no-such-image.svg', 'Nothing' ) );
	}
}
