<?php
/**
 * Product Sync Checker - Validates WooCommerce products against plugin config.
 *
 * Compares product attributes, variations, prices, and meta against
 * tiers.json, settings.json, and products.json to detect drift.
 *
 * @package Starter_Shelter
 * @subpackage Admin
 * @since 2.1.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Core\Allocations;
use Starter_Shelter\Core\Config;
use Starter_Shelter\Core\Membership_Levels;
use Starter_Shelter\WooCommerce\Product_Mapper;

/**
 * Validates product-config alignment and surfaces issues.
 *
 * @since 2.1.0
 */
class Product_Sync_Checker {

	/**
	 * Expected product definitions keyed by SKU.
	 *
	 * @var array
	 */
	private static array $product_map = [
		'shelter-donations' => [
			'option_key'     => 'skdon_donation_product_id',
			'attribute_name' => 'Preferred Allocation',
			'attribute_slug' => 'preferred-allocation',
			'config_source'  => 'allocations',
		],
		'shelter-memberships' => [
			'option_key'     => 'skdon_membership_product_id',
			'attribute_name' => 'Membership Level',
			'attribute_slug' => 'membership-level',
			'config_source'  => 'tiers_individual',
		],
		'shelter-memberships-business' => [
			'option_key'     => 'skdon_business_membership_product_id',
			'attribute_name' => 'Membership Level',
			'attribute_slug' => 'membership-level',
			'config_source'  => 'tiers_business',
		],
		'shelter-donations-in-memoriam' => [
			'option_key'     => 'skdon_memorial_product_id',
			'attribute_name' => 'In Memoriam Type',
			'attribute_slug' => 'in-memoriam-type',
			'config_source'  => 'memorial_types',
		],
	];

	/**
	 * Run all sync checks.
	 *
	 * @since 2.1.0
	 *
	 * @return array{
	 *     status: string,
	 *     products: array,
	 *     issues: array,
	 *     summary: string
	 * }
	 */
	public static function check(): array {
		$results = [
			'status'   => 'ok',
			'products' => [],
			'issues'   => [],
			'summary'  => '',
		];

		foreach ( self::$product_map as $sku => $definition ) {
			$product_result = self::check_product( $sku, $definition );
			$results['products'][ $sku ] = $product_result;

			if ( ! empty( $product_result['issues'] ) ) {
				$results['issues'] = array_merge( $results['issues'], $product_result['issues'] );
			}
		}

		// Check taxonomy registration.
		$taxonomy_issues = self::check_taxonomies();
		$results['issues'] = array_merge( $results['issues'], $taxonomy_issues );

		// Set overall status.
		$error_count   = count( array_filter( $results['issues'], fn( $i ) => $i['severity'] === 'error' ) );
		$warning_count = count( array_filter( $results['issues'], fn( $i ) => $i['severity'] === 'warning' ) );
		$info_count    = count( array_filter( $results['issues'], fn( $i ) => $i['severity'] === 'info' ) );

		if ( $error_count > 0 ) {
			$results['status'] = 'error';
		} elseif ( $warning_count > 0 ) {
			$results['status'] = 'warning';
		}

		$results['summary'] = sprintf(
			/* translators: 1: error count, 2: warning count, 3: info count */
			__( '%1$d errors, %2$d warnings, %3$d info', 'shelterkit-donations' ),
			$error_count,
			$warning_count,
			$info_count
		);

		return $results;
	}

	/**
	 * Check a single product against its config.
	 *
	 * @since 2.1.0
	 *
	 * @param string $sku        Product SKU.
	 * @param array  $definition Expected product definition.
	 * @return array Check results for this product.
	 */
	private static function check_product( string $sku, array $definition ): array {
		$result = [
			'sku'        => $sku,
			'product_id' => 0,
			'status'     => 'ok',
			'issues'     => [],
		];

		// 1. Check option key stores a valid product ID.
		$product_id = (int) get_option( $definition['option_key'], 0 );

		if ( ! $product_id ) {
			$result['issues'][] = self::issue(
				'error',
				$sku,
				sprintf( 'Option %s is not set. Product may not have been created.', $definition['option_key'] )
			);
			$result['status'] = 'error';
			return $result;
		}

		$result['product_id'] = $product_id;

		// 2. Check product exists and is the right type.
		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			$result['issues'][] = self::issue(
				'error',
				$sku,
				sprintf( 'Product ID %d does not exist.', $product_id )
			);
			$result['status'] = 'error';
			return $result;
		}

		if ( ! $product->is_type( 'variable' ) ) {
			$result['issues'][] = self::issue(
				'error',
				$sku,
				sprintf( 'Product is type "%s", expected "variable".', $product->get_type() )
			);
		}

		// Check the SKU still identifies this product. Orders are recognised by
		// SKU prefix, so a SKU that resolves to no product definition, or to a
		// different one, means every order for it is skipped without a word
		// (#16). That is an error, whatever else looks fine. A SKU that merely
		// extends the prefix ("shelter-donations-2024") still resolves.
		if ( ! self::sku_resolves( $product, $sku ) ) {
			$result['issues'][] = self::issue(
				'error',
				$sku,
				sprintf(
					'Product SKU is "%s", so orders for this product are not being recorded. It should be "%s"; Repair Issues sets it.',
					$product->get_sku(),
					$sku
				)
			);
		}

		// 3. Check product settings.
		// Virtual is a property of the variations: WooCommerce never treats a
		// variable product itself as virtual, so testing the parent warned on
		// every site forever and Repair could not clear it (#23).
		$not_virtual = self::non_virtual_ids( $product );
		if ( $not_virtual ) {
			$result['issues'][] = self::issue(
				'warning',
				$sku,
				sprintf(
					'%d of %d variations are not virtual, so checkout may ask donors for a shipping address.',
					count( $not_virtual ),
					max( 1, count( $product->get_children() ) )
				)
			);
		}
		if ( $product->get_tax_status() !== 'none' ) {
			$result['issues'][] = self::issue( 'warning', $sku, 'Product tax status is not "none".' );
		}

		// 4. Check catalog visibility — products should be hidden to prevent
		// direct add-to-cart without the form block's required fields.
		if ( $product->get_catalog_visibility() !== 'hidden' ) {
			$result['issues'][] = self::issue(
				'warning',
				$sku,
				sprintf( 'Catalog visibility is "%s", should be "hidden".', $product->get_catalog_visibility() )
			);
		}

		// 5. Check attribute.
		$attributes = $product->get_attributes();
		$expected_slug = $definition['attribute_slug'];
		$found_attribute = null;

		foreach ( $attributes as $attr_key => $attribute ) {
			$slug = sanitize_title( $attr_key );
			if ( $slug === $expected_slug || $attr_key === $expected_slug ) {
				$found_attribute = $attribute;
				break;
			}
		}

		if ( ! $found_attribute ) {
			$result['issues'][] = self::issue(
				'error',
				$sku,
				sprintf( 'Missing attribute "%s".', $definition['attribute_name'] )
			);
			$result['status'] = 'error';
			return $result;
		}

		// 5. Check variations against config.
		$expected_terms = self::get_expected_terms( $definition['config_source'] );
		$variations = $product->get_available_variations();

		// A retired fund keeps its variation, because past orders point at it.
		// It is not expected and not an orphan, so leave it out of both
		// checks (#21).
		if ( 'allocations' === $definition['config_source'] ) {
			$retired    = Allocations::retired();
			$variations = array_values(
				array_filter(
					$variations,
					static fn( $v ) => ! isset( $retired[ (string) get_post_meta( $v['variation_id'], Allocations::VARIATION_META, true ) ] )
				)
			);
		}

		// Check variation count.
		if ( count( $variations ) !== count( $expected_terms ) ) {
			$result['issues'][] = self::issue(
				'warning',
				$sku,
				sprintf(
					'Has %d variations, config expects %d.',
					count( $variations ),
					count( $expected_terms )
				)
			);
		}

		// Check each expected term has a variation with correct price.
		// Match flexibly: variations may have price suffixes ("Single Membership - $10")
		// or different labels ("Person" vs "In Memory of a Person") from config.
		$level_type = self::level_type( $definition['config_source'] );
		$link_meta  = $level_type ? Membership_Levels::VARIATION_META : Allocations::VARIATION_META;

		$variation_list = [];
		foreach ( $variations as $variation ) {
			foreach ( $variation['attributes'] as $attr_name => $attr_val ) {
				$variation_list[] = [
					'id'     => $variation['variation_id'],
					'value'  => trim( $attr_val ),
					'slug'   => sanitize_title( $attr_val ),
					'price'  => (float) ( $variation['display_price'] ?? 0 ),
					'linked' => (string) get_post_meta( $variation['variation_id'], $link_meta, true ),
				];
			}
		}

		$matched_variation_ids = [];

		foreach ( $expected_terms as $term ) {
			// A level's variation is the one checkout sells it as. The looser
			// matching below found "Patron - $750" for Patron while checkout
			// put every membership on the first variation (#86).
			$match = $level_type
				? self::variation_entry( Membership_Levels::find_variation_id( $product, $term['slug'], $level_type ), $variation_list )
				: self::find_matching_variation( $term, $variation_list );

			if ( ! $match ) {
				$result['issues'][] = self::issue(
					'warning',
					$sku,
					sprintf( 'No variation closely matches config entry "%s" (slug: %s).', $term['label'], $term['slug'] )
				);
			} else {
				$matched_variation_ids[] = $match['id'];

				if ( isset( $term['price'] ) && abs( $match['price'] - $term['price'] ) > 0.01 ) {
					$result['issues'][] = self::issue(
						'warning',
						$sku,
						sprintf(
							'Variation "%s" price is $%s, config expects $%s.',
							$match['value'],
							number_format( $match['price'], 2 ),
							number_format( $term['price'], 2 )
						)
					);
				}
			}
		}

		// Check for orphan variations (in product but not matched to any config entry).
		foreach ( $variation_list as $v ) {
			if ( ! in_array( $v['id'], $matched_variation_ids, true ) ) {
				$result['issues'][] = self::issue(
					'info',
					$sku,
					sprintf( 'Variation "%s" was not matched to a config entry.', $v['value'] )
				);
			}
		}

		// 6. Check product image.
		if ( ! $product->get_image_id() ) {
			$result['issues'][] = self::issue( 'warning', $sku, 'Product has no image set.' );
		}

		if ( ! empty( $result['issues'] ) ) {
			$has_errors = ! empty( array_filter( $result['issues'], fn( $i ) => $i['severity'] === 'error' ) );
			$result['status'] = $has_errors ? 'error' : 'warning';
		}

		return $result;
	}

	/**
	 * Get expected variation terms from config.
	 *
	 * @since 2.1.0
	 *
	 * @param string $source Config source key.
	 * @return array Array of [ 'label' => '', 'slug' => '', 'price' => 0 ].
	 */
	private static function get_expected_terms( string $source ): array {
		switch ( $source ) {
			case 'allocations':
				$allocations = Allocations::active();
				return array_map(
					fn( $key, $label ) => [ 'label' => $label, 'slug' => $key, 'price' => 10 ],
					array_keys( $allocations ),
					array_values( $allocations )
				);

			case 'tiers_individual':
			case 'tiers_business':
				return array_values( array_map(
					static fn( array $level ) => [
						'label' => $level['label'],
						'slug'  => $level['slug'],
						'price' => $level['amount'],
					],
					Membership_Levels::all( (string) self::level_type( $source ) )
				) );

			case 'memorial_types':
				$types = Config::get_item( 'settings', 'memorial_types', [] );
				return array_map(
					fn( $key, $label ) => [ 'label' => $label, 'slug' => $key, 'price' => 10 ],
					array_keys( $types ),
					array_values( $types )
				);

			default:
				return [];
		}
	}

	/**
	 * Check custom taxonomy registration.
	 *
	 * @since 2.1.0
	 *
	 * @return array Issues found.
	 */
	private static function check_taxonomies(): array {
		$issues = [];

		$expected = [
			'skdon_campaign'       => [ 'skdon_donation' ],
			'skdon_memorial_year'  => [ 'skdon_memorial' ],
		];

		foreach ( $expected as $taxonomy => $post_types ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				$issues[] = self::issue( 'error', 'taxonomy', sprintf( 'Taxonomy "%s" is not registered.', $taxonomy ) );
				continue;
			}

			$tax_object = get_taxonomy( $taxonomy );
			foreach ( $post_types as $pt ) {
				if ( ! in_array( $pt, (array) $tax_object->object_type, true ) ) {
					$issues[] = self::issue(
						'warning',
						'taxonomy',
						sprintf( 'Taxonomy "%s" not attached to post type "%s".', $taxonomy, $pt )
					);
				}
			}
		}

		// Check CPTs exist.
		$expected_cpts = [ 'skdon_donation', 'skdon_membership', 'skdon_memorial', 'skdon_donor' ];
		foreach ( $expected_cpts as $cpt ) {
			if ( ! post_type_exists( $cpt ) ) {
				$issues[] = self::issue( 'error', 'cpt', sprintf( 'Post type "%s" is not registered.', $cpt ) );
			}
		}

		return $issues;
	}

	/**
	 * Whether the product's SKU still resolves to this product definition.
	 *
	 * Order_Handler identifies the plugin's line items with the same lookup,
	 * so false means this product's orders are not being recorded.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $sku     The definition's SKU prefix.
	 * @return bool
	 */
	private static function sku_resolves( \WC_Product $product, string $sku ): bool {
		$config = Product_Mapper::find_by_sku( (string) $product->get_sku() );

		return null !== $config && ( $config['sku_prefix'] ?? '' ) === $sku;
	}

	/**
	 * IDs of the variations that are not virtual (the product itself, if it
	 * is not variable).
	 *
	 * @param \WC_Product $product Product.
	 * @return int[]
	 */
	private static function non_virtual_ids( \WC_Product $product ): array {
		if ( ! $product->is_type( 'variable' ) ) {
			return $product->is_virtual() ? [] : [ $product->get_id() ];
		}

		$ids = [];
		foreach ( $product->get_children() as $id ) {
			$variation = wc_get_product( $id );
			if ( $variation && ! $variation->is_virtual() ) {
				$ids[] = (int) $id;
			}
		}

		return $ids;
	}

	/**
	 * Find a variation that matches an expected config term.
	 *
	 * Uses progressively looser matching:
	 * 1. Exact label match (case-insensitive)
	 * 2. Exact slug match
	 * 3. Variation slug starts with config slug (handles price suffixes)
	 * 4. Config slug found within variation slug (handles "person" in "in-memoriam-person")
	 * 5. Variation value contains config label as substring
	 *
	 * @since 2.1.0
	 *
	 * @param array $term           Expected term with 'label' and 'slug'.
	 * @param array $variation_list All variation data.
	 * @return array|null Matched variation or null.
	 */
	private static function find_matching_variation( array $term, array $variation_list ): ?array {
		$term_label_lower = strtolower( $term['label'] );
		$term_slug        = $term['slug'];

		// A donation variation linked to its fund by slug is that fund's
		// variation, and no other's, however its label is worded (#21).
		foreach ( $variation_list as $v ) {
			if ( ( $v['linked'] ?? '' ) === $term_slug ) {
				return $v;
			}
		}
		$variation_list = array_filter( $variation_list, static fn( $v ) => '' === ( $v['linked'] ?? '' ) );

		foreach ( $variation_list as $v ) {
			$v_lower = strtolower( $v['value'] );
			$v_slug  = $v['slug'];

			// Exact label match.
			if ( $v_lower === $term_label_lower ) {
				return $v;
			}

			// Exact slug match.
			if ( $v_slug === $term_slug ) {
				return $v;
			}
		}

		// Looser matching passes.
		foreach ( $variation_list as $v ) {
			$v_lower = strtolower( $v['value'] );
			$v_slug  = $v['slug'];

			// Variation slug starts with config slug (e.g. "single-membership-10" starts with "single").
			if ( str_starts_with( $v_slug, $term_slug ) ) {
				return $v;
			}

			// Config slug found within variation slug.
			if ( str_contains( $v_slug, $term_slug ) ) {
				return $v;
			}

			// Variation value contains config label.
			if ( str_contains( $v_lower, $term_label_lower ) ) {
				return $v;
			}

			// Config label contains variation value (e.g. config "In Memory of a Person" contains variation "Person").
			if ( str_contains( $term_label_lower, $v_lower ) ) {
				return $v;
			}
		}

		return null;
	}

	/**
	 * The membership type a config source lists the levels of, or null.
	 *
	 * @param string $source Config source key.
	 */
	private static function level_type( string $source ): ?string {
		return [ 'tiers_individual' => 'individual', 'tiers_business' => 'business' ][ $source ] ?? null;
	}

	/**
	 * A variation's entry in the list, by ID.
	 *
	 * @param int   $variation_id   Variation ID, or 0.
	 * @param array $variation_list All variation data.
	 * @return array|null
	 */
	private static function variation_entry( int $variation_id, array $variation_list ): ?array {
		foreach ( $variation_list as $v ) {
			if ( (int) $v['id'] === $variation_id ) {
				return $v;
			}
		}
		return null;
	}

	/**
	 * Create an issue array.
	 *
	 * @since 2.1.0
	 *
	 * @param string $severity error|warning|info.
	 * @param string $context  Product SKU or component.
	 * @param string $message  Human-readable message.
	 * @return array Issue data.
	 */
	private static function issue( string $severity, string $context, string $message ): array {
		return [
			'severity' => $severity,
			'context'  => $context,
			'message'  => $message,
		];
	}

	/**
	 * Repair detected sync issues.
	 *
	 * Creates missing variations, sets virtual flag, updates attribute
	 * options, and assigns default images. Only touches products that
	 * have issues — leaves correctly configured products alone.
	 *
	 * @since 2.1.0
	 *
	 * @return array{ repaired: int, skipped: int, details: string[] }
	 */
	public static function repair(): array {
		$result = [
			'repaired' => 0,
			'skipped'  => 0,
			'details'  => [],
		];

		foreach ( self::$product_map as $sku => $definition ) {
			$product_id = (int) get_option( $definition['option_key'], 0 );
			if ( ! $product_id ) {
				$result['details'][] = sprintf( '%s: skipped — product not created yet.', $sku );
				++$result['skipped'];
				continue;
			}

			$product = wc_get_product( $product_id );
			if ( ! $product || ! $product->is_type( 'variable' ) ) {
				$result['details'][] = sprintf( '%s: skipped — not a valid variable product.', $sku );
				++$result['skipped'];
				continue;
			}

			$changed = false;

			// Fix 0: Hide from catalog.
			if ( $product->get_catalog_visibility() !== 'hidden' ) {
				$product->set_catalog_visibility( 'hidden' );
				$result['details'][] = sprintf( '%s: set catalog visibility to hidden.', $sku );
				$changed = true;
			}

			// Fix 1: Make the variations virtual (the parent never can be).
			foreach ( self::non_virtual_ids( $product ) as $id ) {
				$item = $id === $product->get_id() ? $product : wc_get_product( $id );
				if ( ! $item ) {
					continue;
				}
				$item->set_virtual( true );
				if ( $item !== $product ) {
					$item->save();
				}
				$result['details'][] = sprintf( '%s: set "%s" to virtual.', $sku, $item->get_name() );
				$changed = true;
			}

			// Fix 1b: Restore a SKU that no longer identifies the product, so
			// its orders are recorded again. WooCommerce refuses a SKU another
			// product already uses; report that rather than guess.
			if ( ! self::sku_resolves( $product, $sku ) ) {
				try {
					$old_sku = $product->get_sku();
					$product->set_sku( $sku );
					$result['details'][] = sprintf( '%s: SKU was "%s"; set it back so orders are recorded.', $sku, $old_sku );
					$changed = true;
				} catch ( \WC_Data_Exception $e ) {
					$result['details'][] = sprintf( '%s: could not set the SKU: %s', $sku, $e->getMessage() );
				}
			}

			// Fix 2: Set tax status to none.
			if ( $product->get_tax_status() !== 'none' ) {
				$product->set_tax_status( 'none' );
				$result['details'][] = sprintf( '%s: set tax status to none.', $sku );
				$changed = true;
			}

			$level_type = self::level_type( $definition['config_source'] );
			if ( 'allocations' === $definition['config_source'] || $level_type ) {
				// Donation variations are linked to their fund by slug, and
				// membership variations to their level (#86); the same routine
				// runs on activation and when the list is saved (#21).
				// It loads and saves the parent itself, so save the fixes made
				// above first and reload afterwards. Otherwise one copy overwrites
				// the other, and the reload threw away the visibility and tax
				// fixes while the report said they were made.
				if ( $changed ) {
					$product->save();
				}
				$synced = $level_type ? Membership_Levels::sync_type( $level_type ) : Allocations::sync_variations();
				foreach ( $synced as $detail ) {
					$result['details'][] = $sku . ': ' . $detail;
					$changed            = true;
				}
				$product = wc_get_product( $product_id );
			} else {
				// Fix 3: Create missing variations.
				$expected_terms = self::get_expected_terms( $definition['config_source'] );
				$existing_variations = $product->get_available_variations();

				$variation_list = [];
				foreach ( $existing_variations as $v ) {
					foreach ( $v['attributes'] as $attr_val ) {
						$variation_list[] = [
							'id'    => $v['variation_id'],
							'value' => trim( $attr_val ),
							'slug'  => sanitize_title( $attr_val ),
							'price' => (float) ( $v['display_price'] ?? 0 ),
						];
					}
				}

				$attribute_slug = $definition['attribute_slug'];
				$all_option_names = [];

				// Collect existing attribute option names.
				foreach ( $existing_variations as $v ) {
					foreach ( $v['attributes'] as $attr_val ) {
						$all_option_names[] = trim( $attr_val );
					}
				}

				foreach ( $expected_terms as $term ) {
					$match = self::find_matching_variation( $term, $variation_list );

					if ( ! $match ) {
						// Create the missing variation.
						$variation = new \WC_Product_Variation();
						$variation->set_parent_id( $product_id );
						$variation->set_status( 'publish' );
						$variation->set_regular_price( (string) ( $term['price'] ?? 10 ) );
						$variation->set_virtual( true );
						$variation->set_manage_stock( false );
						$variation->set_stock_status( 'instock' );
						$variation->set_attributes( [
							sanitize_title( $attribute_slug ) => $term['label'],
						] );
						$variation->save();

						$all_option_names[] = $term['label'];
						$result['details'][] = sprintf( '%s: created variation "%s" ($%s).', $sku, $term['label'], number_format( $term['price'] ?? 10, 2 ) );
						$changed = true;
					}
				}

				// Fix 4: Update attribute options to include all terms.
				$attributes = $product->get_attributes();
				foreach ( $attributes as $attr_key => $attribute ) {
					if ( sanitize_title( $attr_key ) === sanitize_title( $attribute_slug ) ) {
						$current_options = $attribute->get_options();
						$merged = array_unique( array_merge( $current_options, $all_option_names ) );

						if ( count( $merged ) > count( $current_options ) ) {
							$attribute->set_options( $merged );
							$product->set_attributes( [ $attribute ] );
							$result['details'][] = sprintf( '%s: updated attribute options (%d → %d).', $sku, count( $current_options ), count( $merged ) );
							$changed = true;
						}
						break;
					}
				}
			}

			// Fix 5: Set default image if missing.
			if ( ! $product->get_image_id() ) {
				$image_file = self::$product_map[ $sku ]['image_file'] ?? null;
				// Look up image_file from the activator's product data.
				if ( ! $image_file ) {
					$image_map = [
						'shelter-donations'             => 'product-donation.svg',
						'shelter-memberships'           => 'product-membership.svg',
						'shelter-memberships-business'  => 'product-membership-business.svg',
						'shelter-donations-in-memoriam' => 'product-memorial.svg',
					];
					$image_file = $image_map[ $sku ] ?? null;
				}

				$attachment_id = $image_file ? \Starter_Shelter\Core\Activator::attach_default_image( $product_id, $image_file, $product->get_name() ) : 0;
				if ( $attachment_id ) {
					$product->set_image_id( $attachment_id );
					$result['details'][] = sprintf( '%s: set default product image.', $sku );
					$changed = true;
				}
			}

			if ( $changed ) {
				$product->save();
				\WC_Product_Variable::sync( $product_id );
				++$result['repaired'];
			} else {
				++$result['skipped'];
			}
		}

		// Clear the sync check cache so the notice updates.
		self::invalidate_cache();

		return $result;
	}

	/**
	 * Display sync check results as an admin notice.
	 *
	 * @since 2.1.0
	 */
	public static function maybe_show_admin_notice(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		// Only run on shelter admin pages.
		$screen = get_current_screen();
		if ( ! $screen || strpos( $screen->id, 'shelterkit-donations' ) === false ) {
			return;
		}

		// Cache results for 1 hour.
		$results = get_transient( 'skdon_product_sync_check' );
		if ( false === $results ) {
			if ( ! function_exists( 'wc_get_product' ) ) {
				return;
			}
			$results = self::check();
			set_transient( 'skdon_product_sync_check', $results, HOUR_IN_SECONDS );
		}

		if ( 'ok' === $results['status'] ) {
			return;
		}

		$class = 'error' === $results['status'] ? 'notice-error' : 'notice-warning';
		$count = count( $results['issues'] );
		?>
		<div class="notice <?php echo esc_attr( $class ); ?> is-dismissible">
			<p>
				<strong><?php esc_html_e( 'ShelterKit Donations — Product Sync:', 'shelterkit-donations' ); ?></strong>
				<?php echo esc_html( $results['summary'] ); ?>
			</p>
			<details>
				<summary><?php printf( /* translators: %d: number of issues. */ esc_html__( 'View %d issue(s)', 'shelterkit-donations' ), (int) $count ); ?></summary>
				<ul style="margin-left: 1.5em;">
					<?php foreach ( $results['issues'] as $issue ) : ?>
						<li>
							<strong>[<?php echo esc_html( $issue['severity'] ); ?>]</strong>
							<code><?php echo esc_html( $issue['context'] ); ?></code>:
							<?php echo esc_html( $issue['message'] ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</details>
			<p>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=shelterkit-donations-settings&action=recheck-sync' ), 'sd_recheck_sync' ) ); ?>" class="button button-small">
					<?php esc_html_e( 'Re-check Now', 'shelterkit-donations' ); ?>
				</a>
				<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=shelterkit-donations-settings&action=repair-sync' ), 'sd_repair_sync' ) ); ?>" class="button button-small button-primary" onclick="return confirm('<?php echo esc_js( __( 'This will create missing variations, make variations virtual, fix tax status, restore any product SKU that stopped orders being recorded, and assign default images. Continue?', 'shelterkit-donations' ) ); ?>');">
					<?php esc_html_e( 'Repair Issues', 'shelterkit-donations' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Handle admin actions (re-check and repair).
	 *
	 * @since 2.1.0
	 */
	public static function handle_admin_actions(): void {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- capability and nonce are checked before any action is taken; the flagged reads are the action name and the nonce value itself.
		$action = $_GET['action'] ?? '';

		if ( 'recheck-sync' === $action ) {
			if ( ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'sd_recheck_sync' ) ) {
				return;
			}
			delete_transient( 'skdon_product_sync_check' );
			wp_safe_redirect( remove_query_arg( [ 'action', '_wpnonce' ] ) );
			exit;
		}

		if ( 'repair-sync' === $action ) {
			if ( ! wp_verify_nonce( $_GET['_wpnonce'] ?? '', 'sd_repair_sync' ) ) {
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
				return;
			}
			if ( ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}

			$run           = Activity_Log::begin_run( 'product_repair', [], 'tool' );
			$repair_result = self::repair();
			Activity_Log::finish_run(
				$run,
				[ 'repaired' => $repair_result['repaired'], 'skipped' => $repair_result['skipped'] ],
				[ 'details' => array_slice( (array) $repair_result['details'], 0, 50 ) ]
			);
			set_transient( 'skdon_repair_result', $repair_result, 60 );
			wp_safe_redirect( add_query_arg( 'sd-repaired', '1', remove_query_arg( [ 'action', '_wpnonce' ] ) ) );
			exit;
		}
	}

	/**
	 * Show repair results notice.
	 *
	 * @since 2.1.0
	 */
	public static function show_repair_result(): void {
		if ( ! isset( $_GET['sd-repaired'] ) ) {
			return;
		}

		$result = get_transient( 'skdon_repair_result' );
		delete_transient( 'skdon_repair_result' );

		if ( ! $result ) {
			return;
		}
		?>
		<div class="notice notice-success is-dismissible">
			<p>
				<strong><?php esc_html_e( 'ShelterKit Donations — Repair Complete:', 'shelterkit-donations' ); ?></strong>
				<?php
                printf(
					/* translators: 1: number of products repaired; 2: number of products skipped. */
					esc_html__( '%1$d product(s) repaired, %2$d skipped.', 'shelterkit-donations' ),
					(int) $result['repaired'],
					(int) $result['skipped']
				);
                ?>
			</p>
			<?php if ( ! empty( $result['details'] ) ) : ?>
			<details>
				<summary><?php esc_html_e( 'View details', 'shelterkit-donations' ); ?></summary>
				<ul style="margin-left: 1.5em;">
					<?php foreach ( $result['details'] as $detail ) : ?>
						<li><?php echo esc_html( $detail ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Clear the cached sync check (e.g. after product changes).
	 *
	 * @since 2.1.0
	 */
	public static function invalidate_cache(): void {
		delete_transient( 'skdon_product_sync_check' );
	}

	/**
	 * Initialize hooks.
	 *
	 * @since 2.1.0
	 */
	public static function init(): void {
		add_action( 'admin_notices', [ self::class, 'maybe_show_admin_notice' ] );
		add_action( 'admin_notices', [ self::class, 'show_repair_result' ] );
		add_action( 'admin_init', [ self::class, 'handle_admin_actions' ] );

		// Invalidate cache when products or config might change.
		add_action( 'woocommerce_update_product', [ self::class, 'invalidate_cache' ] );
		add_action( 'woocommerce_save_product_variation', [ self::class, 'invalidate_cache' ] );
	}
}
