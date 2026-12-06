<?php
/**
 * Plugin Activation - Creates default WooCommerce products.
 *
 * @package Starter_Shelter
 * @subpackage Core
 * @since 2.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

/**
 * Handles plugin activation tasks including product creation.
 *
 * @since 2.0.0
 */
class Activator {

    /**
     * Product definitions for shelter donations.
     *
     * @var array
     */
    private static array $products = [
        'shelter-donations' => [
            // FROZEN — not renamed with the plugin. WooCommerce copies a
            // product's title into every order line item, and the legacy-sync
            // matcher in config/sync.json keys off it with
            // "^Shelter Donations - (.+)". Renaming the product would leave
            // future orders unmatched by that pattern while historical ones
            // still carry the old name. The customer-facing name is a donor's
            // words anyway, not the plugin's brand.
            //
            // The SKUs are frozen for a stronger reason: Product_Mapper
            // recognises this plugin's order items by SKU prefix, and every
            // existing product keeps the SKU it was created with. 3.0.0
            // renamed two of them with the plugin and every donation and
            // memorial order on an upgraded site was silently skipped (#16).
            'name'        => 'Shelter Donations',
            'sku'         => 'shelter-donations',
            'description' => 'Support us with a donation to help care for animals in need.',
            'short_desc'  => 'Support us with a donation.',
            'category'    => 'Support Us',
            'option_key'  => 'skdon_donation_product_id',
            'virtual'     => true,
            'image_file'  => 'product-donation.svg',
            'attribute'   => [
                'name'    => 'Preferred Allocation',
                'slug'    => 'preferred-allocation',
                // Filled from Allocations::active() when the product is
                // created. A list of its own here offered five funds while
                // the form offered seven (#21).
                'options' => [],
            ],
        ],
        'shelter-memberships' => [
            'name'        => 'Shelter Memberships',
            'sku'         => 'shelter-memberships',
            'description' => 'Our shelter is sustained through your membership. Become a member today!',
            'short_desc'  => 'Become a member and support our pets in need!',
            'category'    => 'Support Us',
            'option_key'  => 'skdon_membership_product_id',
            'virtual'     => true,
            'image_file'  => 'product-membership.svg',
            'attribute'   => [
                'name'    => 'Membership Level',
                'slug'    => 'membership-level',
                // Filled from Membership_Levels when the product is created,
                // one variation per level, linked to it by slug (#86).
                'options' => [],
            ],
        ],
        'shelter-memberships-business' => [
            'name'        => 'Shelter Business Memberships',
            'sku'         => 'shelter-memberships-business',
            'description' => 'Our shelter is sustained through your business membership. Support us today!',
            'short_desc'  => 'Become a business member and support our pets in need!',
            'category'    => 'Support Us',
            'option_key'  => 'skdon_business_membership_product_id',
            'virtual'     => true,
            'image_file'  => 'product-membership-business.svg',
            'attribute'   => [
                'name'    => 'Membership Level',
                'slug'    => 'membership-level',
                // Filled from Membership_Levels, as above.
                'options' => [],
            ],
        ],
        'shelter-donations-in-memoriam' => [
            'name'        => 'In Memoriam Donations',
            'sku'         => 'shelter-donations-in-memoriam',
            'description' => 'Honor the memory of a person or pet with a meaningful donation.',
            'short_desc'  => 'Make a donation in memory of a person or pet.',
            'category'    => 'Support Us',
            'option_key'  => 'skdon_memorial_product_id',
            'virtual'     => true,
            'image_file'  => 'product-memorial.svg',
            'attribute'   => [
                'name'    => 'In Memoriam Type',
                'slug'    => 'in-memoriam-type',
                'options' => [
                    'Person' => 10,
                    'Pet'    => 10,
                ],
            ],
        ],
    ];

    /**
     * Run activation tasks.
     *
     * @since 2.0.0
     */
    public static function activate(): void {
        // The activity log needs its table before the first event is logged.
        \Starter_Shelter\Admin\Activity_Log::create_table();

        // The products need WooCommerce initialised. Activated together
        // with WooCommerce from WP-CLI, WooCommerce is loaded but never
        // initialised in that request, and each wc_get_product() logged a
        // "called incorrectly" notice (#89). Then the products are made on
        // woocommerce_init, or by admin_init on the next admin page.
        if ( did_action( 'woocommerce_init' ) ) {
            self::maybe_create_products();
        } else {
            add_action( 'woocommerce_init', [ __CLASS__, 'maybe_create_products' ] );
        }

        // Flush rewrite rules.
        flush_rewrite_rules();
    }

    /**
     * Create products if they don't exist.
     *
     * @since 2.0.0
     */
    public static function maybe_create_products(): void {
        if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_product' ) ) {
            return;
        }

        // Check if we've already run setup.
        if ( get_option( 'skdon_products_created' ) ) {
            return;
        }

        foreach ( self::$products as $key => $product_data ) {
            if ( 'shelter-donations' === $key ) {
                $product_data['attribute']['options'] = array_fill_keys( array_values( Allocations::active() ), 10 );
            }
            if ( 'shelter-memberships' === $key || 'shelter-memberships-business' === $key ) {
                $levels = Membership_Levels::all( 'shelter-memberships' === $key ? 'individual' : 'business' );
                $product_data['attribute']['options'] = array_combine( array_column( $levels, 'label' ), array_column( $levels, 'amount' ) );
            }
            self::create_product_if_needed( $key, $product_data );
        }

        // Link each donation variation to its fund by slug, and each
        // membership variation to its level.
        Allocations::sync_variations();
        Membership_Levels::sync_variations();

        // Mark as complete.
        update_option( 'skdon_products_created', true );
    }

    /**
     * Create a single product if it doesn't exist.
     *
     * @since 2.0.0
     *
     * @param string $key          Product key.
     * @param array  $product_data Product configuration.
     */
    private static function create_product_if_needed( string $key, array $product_data ): void {
        // Check if product already exists by option.
        $existing_id = get_option( $product_data['option_key'], 0 );
        if ( $existing_id && wc_get_product( $existing_id ) ) {
            return;
        }

        // Check if product exists by SKU.
        $existing_id = wc_get_product_id_by_sku( $product_data['sku'] );
        if ( $existing_id ) {
            update_option( $product_data['option_key'], $existing_id );
            return;
        }

        // Create the variable product.
        $product_id = self::create_variable_product( $product_data );

        if ( $product_id ) {
            update_option( $product_data['option_key'], $product_id );
        }
    }

    /**
     * Create a variable product with variations.
     *
     * @since 2.0.0
     *
     * @param array $data Product data.
     * @return int|false Product ID or false on failure.
     */
    private static function create_variable_product( array $data ) {
        // Create the parent variable product.
        $product = new \WC_Product_Variable();

        $product->set_name( $data['name'] );
        $product->set_sku( $data['sku'] );
        $product->set_description( $data['description'] );
        $product->set_short_description( $data['short_desc'] );
        $product->set_status( 'publish' );
        $product->set_catalog_visibility( 'hidden' );
        $product->set_sold_individually( true );
        $product->set_virtual( $data['virtual'] ?? true );
        $product->set_tax_status( 'none' );

        // Set up the attribute.
        $attribute = new \WC_Product_Attribute();
        $attribute->set_name( $data['attribute']['name'] );
        $attribute->set_options( array_keys( $data['attribute']['options'] ) );
        $attribute->set_visible( true );
        $attribute->set_variation( true );

        $product->set_attributes( [ $attribute ] );

        // Assign category.
        $category_id = self::get_or_create_category( $data['category'] );
        if ( $category_id ) {
            $product->set_category_ids( [ $category_id ] );
        }

        $product_id = $product->save();

        if ( ! $product_id ) {
            return false;
        }

        // Create variations.
        foreach ( $data['attribute']['options'] as $option_name => $price ) {
            self::create_variation( $product_id, $data['attribute']['name'], $option_name, $price, $data['virtual'] ?? true );
        }

        // Set default product image from plugin SVG.
        if ( ! empty( $data['image_file'] ) ) {
            self::set_product_image( $product_id, $data['image_file'], $data['name'] );
        }

        // Sync the variable product.
        \WC_Product_Variable::sync( $product_id );

        return $product_id;
    }

    /**
     * Create a product variation.
     *
     * @since 2.0.0
     *
     * @param int    $parent_id      Parent product ID.
     * @param string $attribute_name Attribute name.
     * @param string $option_name    Option/term name.
     * @param float  $price          Variation price.
     * @param bool   $virtual        Whether virtual.
     */
    private static function create_variation( int $parent_id, string $attribute_name, string $option_name, float $price, bool $virtual = true ): void {
        $variation = new \WC_Product_Variation();

        $variation->set_parent_id( $parent_id );
        $variation->set_status( 'publish' );
        $variation->set_regular_price( (string) $price );
        $variation->set_virtual( $virtual );
        $variation->set_manage_stock( false );
        $variation->set_stock_status( 'instock' );

        // Set the attribute for this variation.
        $attribute_slug = sanitize_title( $attribute_name );
        $variation->set_attributes( [
            $attribute_slug => $option_name,
        ] );

        $variation->save();
    }

    /**
     * Set a product's featured image from a plugin SVG file.
     *
     * Copies the SVG from the plugin's assets/images/ directory into
     * the WordPress uploads folder and creates a media attachment.
     *
     * @since 2.1.0
     *
     * @param int    $product_id Product ID.
     * @param string $filename   SVG filename (e.g. 'product-donation.svg').
     * @param string $title      Attachment title.
     */
    private static function set_product_image( int $product_id, string $filename, string $title ): void {
        self::attach_default_image( $product_id, $filename, $title );
    }

    /**
     * Copy one of the plugin's default product images into the uploads
     * folder as an attachment and make it the product's image.
     *
     * The copy gets a unique name: a fixed one overwrote any upload of the
     * same name, including an earlier copy another product still uses.
     *
     * @since 3.3.0
     *
     * @param int    $product_id Product ID.
     * @param string $filename   File under assets/images (e.g. 'product-donation.svg').
     * @param string $title      Attachment title.
     * @return int The attachment ID, or 0.
     */
    public static function attach_default_image( int $product_id, string $filename, string $title ): int {
        $source = STARTER_SHELTER_PATH . 'assets/images/' . basename( $filename );
        if ( ! file_exists( $source ) ) {
            return 0;
        }

        $upload_dir = wp_upload_dir();
        if ( ! empty( $upload_dir['error'] ) || ! wp_mkdir_p( $upload_dir['path'] ) ) {
            return 0;
        }
        $dest_file = trailingslashit( $upload_dir['path'] ) . wp_unique_filename( $upload_dir['path'], basename( $filename ) );

        if ( ! copy( $source, $dest_file ) ) {
            return 0;
        }

        $attachment_id = wp_insert_attachment( [
            'post_title'     => $title,
            'post_mime_type' => 'image/svg+xml',
            'post_status'    => 'inherit',
        ], $dest_file, $product_id );

        if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
            wp_delete_file( $dest_file );
            return 0;
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $dest_file ) );
        set_post_thumbnail( $product_id, $attachment_id );

        return (int) $attachment_id;
    }

    /**
     * Get or create a product category.
     *
     * @since 2.0.0
     *
     * @param string $name Category name.
     * @return int|false Category ID or false.
     */
    private static function get_or_create_category( string $name ) {
        $term = get_term_by( 'name', $name, 'product_cat' );

        if ( $term ) {
            return $term->term_id;
        }

        $result = wp_insert_term( $name, 'product_cat' );

        if ( is_wp_error( $result ) ) {
            return false;
        }

        return $result['term_id'];
    }

    /**
     * Check if products need to be created (for admin notice).
     *
     * @since 2.0.0
     *
     * @return bool True if products are missing.
     */
    public static function products_need_setup(): bool {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return false;
        }

        foreach ( self::$products as $product_data ) {
            $product_id = get_option( $product_data['option_key'], 0 );
            if ( ! $product_id || ! wc_get_product( $product_id ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get product setup status for admin.
     *
     * @since 2.0.0
     *
     * @return array Array of product statuses.
     */
    public static function get_product_status(): array {
        $status = [];

        foreach ( self::$products as $key => $product_data ) {
            $product_id = get_option( $product_data['option_key'], 0 );
            $product = $product_id ? wc_get_product( $product_id ) : null;

            $status[ $key ] = [
                'name'       => $product_data['name'],
                'option_key' => $product_data['option_key'],
                'product_id' => $product_id,
                'exists'     => (bool) $product,
                'edit_url'   => $product ? get_edit_post_link( $product_id ) : null,
            ];
        }

        return $status;
    }

    /**
     * Reset products (for re-creation).
     *
     * @since 2.0.0
     */
    public static function reset_product_flags(): void {
        delete_option( 'skdon_products_created' );

        foreach ( self::$products as $product_data ) {
            delete_option( $product_data['option_key'] );
        }
    }
}
