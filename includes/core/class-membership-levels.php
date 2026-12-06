<?php
/**
 * Membership levels: what each is called, and the product variation each is
 * sold as (#77, #86).
 *
 * @package Starter_Shelter
 * @subpackage Core
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The individual and business membership levels.
 *
 * Levels live in config/tiers.json under "tiers", by type, and Settings →
 * Data saves the shelter's own over them. Individual and business levels
 * share slugs (Contributing, Supporting, …), so a level is always looked up
 * with its type.
 *
 * Each level is sold as a variation of its type's membership product. A
 * variation is linked to its level by slug (VARIATION_META), as donation
 * variations are linked to their fund (#21): the variations' own names
 * ("Patron - $750", "Patron Membership - $750") never matched the slug the
 * form sends, so every membership went on the first variation and was
 * recorded at the first level (#86).
 */
final class Membership_Levels {

    /** The membership types. */
    public const TYPES = [ 'individual', 'business' ];

    /** Meta key linking a membership-product variation to its level's slug. */
    public const VARIATION_META = '_skdon_membership_level';

    /** The option holding each type's membership product. */
    public const PRODUCT_OPTIONS = [
        'individual' => 'skdon_membership_product_id',
        'business'   => 'skdon_business_membership_product_id',
    ];

    /** Slug of the membership products' variation attribute. */
    private const ATTRIBUTE = 'membership-level';

    /** Option recording that existing variations have been linked. */
    private const VERSION_OPTION = 'skdon_membership_levels_version';

    /** Current migration version. */
    private const VERSION = '1';

    /**
     * A type's levels, in the order Settings lists them.
     *
     * @param string $type individual or business.
     * @return array<string, array{slug: string, label: string, amount: float, benefits: string[]}> By slug.
     */
    public static function all( string $type ): array {
        $tiers  = (array) Config::get_item( 'tiers', 'tiers', [] );
        $levels = [];
        foreach ( (array) ( $tiers[ self::type( $type ) ] ?? [] ) as $key => $level ) {
            if ( ! is_array( $level ) ) {
                continue;
            }
            $slug = (string) ( $level['slug'] ?? $key );
            if ( '' === $slug ) {
                continue;
            }
            $levels[ $slug ] = array_merge( $level, [
                'slug'     => $slug,
                'label'    => self::label_of( $slug, $level ),
                // A level written by hand in an older shape has `price`.
                'amount'   => (float) ( $level['amount'] ?? $level['price'] ?? 0 ),
                'benefits' => array_values( array_map( 'strval', (array) ( $level['benefits'] ?? [] ) ) ),
            ] );
        }
        return $levels;
    }

    /**
     * One level.
     *
     * @param string $slug The level's slug.
     * @param string $type individual or business.
     * @return array{slug: string, label: string, amount: float, benefits: string[]}|null
     */
    public static function get( string $slug, string $type = 'individual' ): ?array {
        return self::all( $type )[ $slug ] ?? null;
    }

    /**
     * What a level is called, as set under Settings → Data: "Patron
     * Membership", or "Contributing Business Membership" for the business
     * level with the slug an individual level also has.
     *
     * @param string $slug The level's slug.
     * @param string $type individual or business.
     */
    public static function label( string $slug, string $type = 'individual' ): string {
        $level = self::get( $slug, $type );
        if ( ! $level ) {
            // A record whose type and level disagree, or a level since removed.
            $other = 'business' === self::type( $type ) ? 'individual' : 'business';
            $level = self::get( $slug, $other );
        }
        return $level ? $level['label'] : self::label_of( $slug, [] );
    }

    /**
     * The type, individual or business, for any stored value.
     *
     * @param string $type A stored membership type, or a cart product type.
     */
    public static function type( string $type ): string {
        return in_array( $type, [ 'business', 'business_membership' ], true ) ? 'business' : 'individual';
    }

    // ─── Product variations ────────────────────────────────────────

    /**
     * A type's membership product, when it is a variable product.
     *
     * @param string $type individual or business.
     */
    public static function product( string $type ): ?\WC_Product {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return null;
        }
        $product = wc_get_product( (int) get_option( self::PRODUCT_OPTIONS[ self::type( $type ) ], 0 ) );
        return $product && $product->is_type( 'variable' ) ? $product : null;
    }

    /**
     * Give every level a variation of its type's product, linked by slug,
     * at the level's price.
     *
     * An existing variation is linked once, by its name: "Patron",
     * "Patron - $750" and "Patron Membership - $750" are all the Patron
     * level, as is one named after the level's label. A level with no
     * variation gets one. A variation for a level since removed is left
     * alone: past orders point at it.
     *
     * @return string[] What changed, for the sync checker's repair report.
     */
    public static function sync_variations(): array {
        $details = [];
        foreach ( self::TYPES as $type ) {
            foreach ( self::sync_type( $type ) as $detail ) {
                $details[] = $detail;
            }
        }
        return $details;
    }

    /**
     * The same, for one type's product.
     *
     * @param string $type individual or business.
     * @return string[] What changed.
     */
    public static function sync_type( string $type ): array {
        $product = self::product( $type );
        return $product ? self::sync_product( $product, self::type( $type ) ) : [];
    }

    /**
     * The variation the level is sold as, or 0.
     *
     * @param \WC_Product $product A membership product (variable).
     * @param string      $slug    The level's slug.
     * @param string      $type    individual or business.
     * @return int Variation ID.
     */
    public static function find_variation_id( \WC_Product $product, string $slug, string $type ): int {
        $level = self::get( $slug, $type );
        if ( '' === $slug || ! $level ) {
            return 0;
        }

        $by_name = 0;
        foreach ( $product->get_children() as $variation_id ) {
            $variation = wc_get_product( $variation_id );
            if ( ! $variation || ! $variation->is_purchasable() ) {
                continue;
            }
            $linked = (string) $variation->get_meta( self::VARIATION_META );
            if ( $slug === $linked ) {
                return (int) $variation_id;
            }
            // Before the variations are linked: on an update, until the
            // first admin page runs the migration.
            if ( '' === $linked && ! $by_name && self::names_level( self::attribute_value( $variation ), $level ) ) {
                $by_name = (int) $variation_id;
            }
        }
        return $by_name;
    }

    /**
     * Link the variations of sites updated from before #86, once.
     *
     * Runs on admin_init, and waits for WooCommerce.
     */
    public static function maybe_migrate(): void {
        if ( self::VERSION === get_option( self::VERSION_OPTION ) || ! function_exists( 'wc_get_product' ) ) {
            return;
        }
        self::sync_variations();
        update_option( self::VERSION_OPTION, self::VERSION, false );
    }

    // ─── Memberships recorded at the wrong level ────────────────────

    /**
     * Memberships bought through the form and recorded at another level than
     * the one chosen (#86). The form's choice is on the order line, as
     * `_skdon_membership_tier`; the record took the level of the line's
     * variation, which was the first level's.
     *
     * A record is matched to its line by the line ID it carries, or, for
     * one recorded before 3.1.0, by its order when that order has one line
     * with a chosen level. Records already at the chosen level, and choices
     * that aren't a level of the record's type, are left out.
     *
     * @return array<int, array{record: int, tier: string, chosen: string, type: string, order_id: int}>
     */
    public static function misrecorded(): array {
        global $wpdb;
        $items    = $wpdb->prefix . 'woocommerce_order_items';
        $itemmeta = $wpdb->prefix . 'woocommerce_order_itemmeta';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- an admin tool's scan, run when its tab is opened; WooCommerce's own order item tables.
        $by_line = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID AS record, pt.meta_value AS tier, pty.meta_value AS type, oim.meta_value AS chosen, oi.order_id AS order_id
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pi ON pi.post_id = p.ID AND pi.meta_key = %s
            INNER JOIN {$itemmeta} oim ON oim.order_item_id = pi.meta_value AND oim.meta_key = %s
            INNER JOIN {$items} oi ON oi.order_item_id = oim.order_item_id
            LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_skdon_tier'
            LEFT JOIN {$wpdb->postmeta} pty ON pty.post_id = p.ID AND pty.meta_key = '_skdon_membership_type'
            WHERE p.post_type = 'skdon_membership' AND p.post_status <> 'trash'",
            '_skdon_wc_order_item_id',
            '_skdon_membership_tier'
        ) );
        $by_order = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT p.ID AS record, pt.meta_value AS tier, pty.meta_value AS type, MIN(oim.meta_value) AS chosen, oi.order_id AS order_id, COUNT(*) AS line_count
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} po ON po.post_id = p.ID AND po.meta_key = '_skdon_wc_order_id'
            LEFT JOIN {$wpdb->postmeta} pi ON pi.post_id = p.ID AND pi.meta_key = %s
            INNER JOIN {$items} oi ON oi.order_id = po.meta_value
            INNER JOIN {$itemmeta} oim ON oim.order_item_id = oi.order_item_id AND oim.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} pt ON pt.post_id = p.ID AND pt.meta_key = '_skdon_tier'
            LEFT JOIN {$wpdb->postmeta} pty ON pty.post_id = p.ID AND pty.meta_key = '_skdon_membership_type'
            WHERE p.post_type = 'skdon_membership' AND p.post_status <> 'trash' AND pi.meta_id IS NULL
            GROUP BY p.ID, pt.meta_value, pty.meta_value, oi.order_id
            HAVING line_count = 1",
            '_skdon_wc_order_item_id',
            '_skdon_membership_tier'
        ) );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $found = [];
        foreach ( array_merge( $by_line, $by_order ) as $row ) {
            $type   = self::type( (string) $row->type );
            $chosen = sanitize_key( (string) $row->chosen );
            if ( $chosen === (string) $row->tier || ! self::get( $chosen, $type ) ) {
                continue;
            }
            $found[ (int) $row->record ] = [
                'record'   => (int) $row->record,
                'tier'     => (string) $row->tier,
                'chosen'   => $chosen,
                'type'     => $type,
                'order_id' => (int) $row->order_id,
            ];
        }
        ksort( $found );
        return array_values( $found );
    }

    /**
     * Record each of those at the level chosen, renaming its title to match.
     *
     * @return int How many changed.
     */
    public static function correct_misrecorded(): int {
        $changed = 0;
        foreach ( self::misrecorded() as $row ) {
            update_post_meta( $row['record'], '_skdon_tier', $row['chosen'] );

            // "Pat Alpha - Single (2026)", from before #77, or "Pat Alpha -
            // Single Membership (2026)". The stored title: get_the_title()
            // turns " - " into a dash entity.
            $title = (string) get_post_field( 'post_title', $row['record'], 'raw' );
            $new   = ' - ' . self::label( $row['chosen'], $row['type'] ) . ' (';
            foreach ( array_unique( [ self::label( $row['tier'], $row['type'] ), self::label_of( $row['tier'], [] ) ] ) as $old ) {
                if ( '' !== $row['tier'] && 1 === substr_count( $title, ' - ' . $old . ' (' ) ) {
                    wp_update_post( [
                        'ID'         => $row['record'],
                        'post_title' => str_replace( ' - ' . $old . ' (', $new, $title ),
                    ] );
                    break;
                }
            }

            /**
             * A membership was recorded at the level chosen on the form,
             * after being recorded at another (#86).
             *
             * @param int    $membership_id The membership.
             * @param string $old           The level it had.
             * @param string $new           The level chosen.
             */
            do_action( 'starter_shelter_membership_level_corrected', $row['record'], $row['tier'], $row['chosen'] );
            ++$changed;
        }
        return $changed;
    }

    /**
     * Link, create and price one product's variations.
     *
     * @param \WC_Product $product The product.
     * @param string      $type    individual or business.
     * @return string[] What changed.
     */
    private static function sync_product( \WC_Product $product, string $type ): array {
        $levels  = self::all( $type );
        $details = [];
        $linked  = [];

        foreach ( $product->get_children() as $variation_id ) {
            $variation = wc_get_product( $variation_id );
            if ( ! $variation ) {
                continue;
            }

            $slug = (string) $variation->get_meta( self::VARIATION_META );
            if ( '' === $slug ) {
                $name = self::attribute_value( $variation );
                foreach ( $levels as $level ) {
                    if ( ! isset( $linked[ $level['slug'] ] ) && self::names_level( $name, $level ) ) {
                        $slug = $level['slug'];
                        break;
                    }
                }
                if ( '' === $slug ) {
                    continue;
                }
                $variation->update_meta_data( self::VARIATION_META, $slug );
                $variation->save();
                $details[] = sprintf( 'linked variation "%s" to the %s level %s.', $name, $type, $slug );
            }
            if ( isset( $linked[ $slug ] ) ) {
                continue;
            }
            $linked[ $slug ] = $variation_id;

            // The cart charges the level's price whatever the variation's,
            // so this is what WooCommerce shows on the product.
            if ( isset( $levels[ $slug ] ) && abs( (float) $variation->get_regular_price() - $levels[ $slug ]['amount'] ) > 0.001 ) {
                $variation->set_regular_price( self::price( $levels[ $slug ]['amount'] ) );
                $variation->save();
                $details[] = sprintf( 'set the price of the %s level %s to %s.', $type, $slug, self::price( $levels[ $slug ]['amount'] ) );
            }
        }

        $added = [];
        foreach ( $levels as $slug => $level ) {
            if ( isset( $linked[ $slug ] ) ) {
                continue;
            }
            $variation = new \WC_Product_Variation();
            $variation->set_parent_id( $product->get_id() );
            $variation->set_status( 'publish' );
            $variation->set_regular_price( self::price( $level['amount'] ) );
            $variation->set_virtual( true );
            $variation->set_manage_stock( false );
            $variation->set_stock_status( 'instock' );
            $variation->set_attributes( [ self::ATTRIBUTE => $level['label'] ] );
            $variation->update_meta_data( self::VARIATION_META, $slug );
            $variation->save();

            $added[]   = $level['label'];
            $details[] = sprintf( 'created variation "%s" for the %s level %s.', $level['label'], $type, $slug );
        }

        if ( $added ) {
            // A variation's value must be one of the parent attribute's
            // options for WooCommerce to sell it. A copy: given back the
            // objects it holds, changed in place, set_attributes() sees no
            // change and saves nothing.
            $attributes = [];
            foreach ( $product->get_attributes() as $key => $attribute ) {
                if ( $attribute instanceof \WC_Product_Attribute && self::ATTRIBUTE === sanitize_title( $attribute->get_name() ) ) {
                    $attribute = clone $attribute;
                    $attribute->set_options( array_values( array_unique( array_merge( $attribute->get_options(), $added ) ) ) );
                }
                $attributes[ $key ] = $attribute;
            }
            $product->set_attributes( $attributes );
            $product->save();
        }
        if ( $details ) {
            \WC_Product_Variable::sync( $product->get_id() );
        }

        return $details;
    }

    /**
     * Whether a variation's name is a level's: its slug or label, with or
     * without a price after it or "Membership" ("Business Membership") on
     * the end.
     *
     * @param string $name  The variation's attribute value.
     * @param array  $level The level.
     */
    private static function names_level( string $name, array $level ): bool {
        $plain = sanitize_title( (string) preg_replace( '/\s+[-–—]\s+[^-–—]*\d[^-–—]*$/u', '', trim( $name ) ) );
        if ( '' === $plain ) {
            return false;
        }
        $bare = (string) preg_replace( '/(-business)?(-membership)?$/', '', $plain );
        return in_array( $level['slug'], [ $plain, $bare ], true ) || sanitize_title( $level['label'] ) === $plain;
    }

    /**
     * The level name a variation carries in its attribute.
     *
     * @param \WC_Product $variation Variation.
     */
    private static function attribute_value( \WC_Product $variation ): string {
        $attributes = $variation->get_variation_attributes();
        $value      = $attributes[ 'attribute_' . self::ATTRIBUTE ] ?? reset( $attributes );
        return is_string( $value ) ? $value : '';
    }

    /**
     * A level's label from its stored fields: `label`, or `name` for a level
     * written by hand in an older shape, or its slug in words.
     *
     * @param string $slug  The slug.
     * @param array  $level The stored level.
     */
    private static function label_of( string $slug, array $level ): string {
        $label = trim( (string) ( $level['label'] ?? $level['name'] ?? '' ) );
        return '' !== $label ? $label : ucwords( str_replace( [ '-', '_' ], ' ', $slug ) );
    }

    /**
     * A price as WooCommerce stores one.
     *
     * @param float $amount The amount.
     */
    private static function price( float $amount ): string {
        return wc_format_decimal( $amount );
    }
}
