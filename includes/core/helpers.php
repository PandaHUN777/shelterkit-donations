<?php
/**
 * Helper functions for computed fields and general utilities.
 *
 * @package Starter_Shelter
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Admin\Settings;

/**
 * Format an amount as plain text in the store's currency.
 *
 * Follows WooCommerce's own settings: currency symbol, symbol position,
 * decimals and both separators (#28). The client formats the same way from
 * the shared Interactivity config (`currency.format` and the separators), so a
 * value rendered by the server and then updated in the browser reads the same.
 * Without WooCommerce it falls back to "$1,234.50".
 *
 * @since 1.0.0
 *
 * @param float       $amount   The amount to format.
 * @param string|null $currency ISO currency code; null for the store's.
 * @return string Formatted amount, e.g. "$1,234.50" or "1.234,50 €".
 */
function format_currency( float $amount, ?string $currency = null ): string {
    $sign = $amount < 0 ? '-' : '';

    if ( function_exists( 'get_woocommerce_price_format' ) ) {
        $number = number_format( abs( $amount ), wc_get_price_decimals(), wc_get_price_decimal_separator(), wc_get_price_thousand_separator() );
        $symbol = html_entity_decode( get_woocommerce_currency_symbol( $currency ?? '' ), ENT_QUOTES, 'UTF-8' );
        $format = html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' );

        return $sign . sprintf( $format, $symbol, $number );
    }

    $symbol = match ( $currency ?? 'USD' ) {
        'EUR'   => '€',
        'GBP'   => '£',
        default => '$',
    };

    return $sign . $symbol . number_format( abs( $amount ), 2 );
}

/**
 * Read an amount as people write it: "25", "25.00", "$1,250" or, in a
 * store that writes decimals with a comma, "25,00".
 *
 * Quick Add and the CSV import read amounts this way, so a figure copied
 * from a spreadsheet or a point-of-sale export needs no cleaning. A minus
 * sign is kept: callers that need a positive amount check for it.
 *
 * @param string $raw As written.
 * @return float|null The amount to two decimals, or null if there is none.
 */
function parse_amount( string $raw ): ?float {
    $clean = preg_replace( '/[^\d.,\-]/u', '', $raw );
    if ( null === $clean || '' === $clean ) {
        return null;
    }
    $clean = function_exists( 'wc_format_decimal' )
        ? (string) wc_format_decimal( $clean )
        : str_replace( ',', '', $clean );
    return is_numeric( $clean ) ? round( (float) $clean, 2 ) : null;
}

/**
 * IDs of the WooCommerce orders that have a meta key, under either order
 * storage.
 *
 * WooCommerce's wc_get_orders() honours `meta_query` only under HPOS; with orders stored as
 * posts it ignores it (and flags incorrect usage), which would return every
 * order.
 *
 * @param string $meta_key Order meta key.
 * @param int    $limit    Maximum number of IDs; -1 for all.
 * @return int[]
 */
function order_ids_with_meta( string $meta_key, int $limit = -1 ): array {
    if ( ! function_exists( 'wc_get_orders' ) ) {
        return [];
    }

    $meta_query = [ [ 'key' => $meta_key, 'compare' => 'EXISTS' ] ];

    if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
        && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
        $ids = wc_get_orders( [ 'limit' => $limit, 'return' => 'ids', 'status' => 'any', 'meta_query' => $meta_query ] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin query on a rarely-set key.
    } else {
        $ids = get_posts( [
            'post_type'   => 'shop_order',
            'post_status' => 'any',
            'numberposts' => $limit,
            'fields'      => 'ids',
            'meta_query'  => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin query on a rarely-set key.
        ] );
    }

    return array_map( 'intval', (array) $ids );
}

/**
 * A date the plugin stored, read in the site's time zone (#62).
 *
 * Dates are stored as the site's local time: "2026-03-01 14:05:00", or a
 * day, "2026-03-01". strtotime() reads them as UTC, and wp_date() then shows
 * that moment in the site's zone. So on a site west of UTC every date showed
 * hours early, and a day-only date showed as the day before; the editor saved
 * the shifted value back. This reads the value as the local time it is.
 *
 * Anything DateTimeImmutable accepts works, including relative words
 * ("monday this week") and an explicit offset, which is then converted to
 * the site's zone.
 *
 * @param string $value A stored date.
 * @return \DateTimeImmutable|null Null when empty or unreadable.
 */
function local_date( string $value ): ?\DateTimeImmutable {
    $value = trim( $value );
    if ( '' === $value ) {
        return null;
    }
    try {
        return ( new \DateTimeImmutable( $value, wp_timezone() ) )->setTimezone( wp_timezone() );
    } catch ( \Exception $e ) {
        return null;
    }
}

/**
 * The moment a stored local date stands for, as a Unix timestamp (#62).
 *
 * @param string $value A stored date.
 * @return int|null Null when empty or unreadable.
 */
function local_timestamp( string $value ): ?int {
    $date = local_date( $value );
    return $date ? $date->getTimestamp() : null;
}

/**
 * Format a date for display.
 *
 * @since 1.0.0
 *
 * @param string $date   The date string.
 * @param string $format PHP date format (default site format).
 * @return string Formatted date string.
 */
function format_date( string $date, string $format = '' ): string {
    if ( empty( $date ) ) {
        return '';
    }

    if ( empty( $format ) ) {
        $format = get_option( 'date_format', 'F j, Y' );
    }

    $timestamp = local_timestamp( $date );
    if ( null === $timestamp ) {
        return $date;
    }

    return wp_date( $format, $timestamp );
}

/**
 * Format a date with time.
 *
 * @since 1.0.0
 *
 * @param string $datetime The datetime string.
 * @return string Formatted datetime string.
 */
function format_datetime( string $datetime ): string {
    if ( empty( $datetime ) ) {
        return '';
    }

    $date_format = get_option( 'date_format', 'F j, Y' );
    $time_format = get_option( 'time_format', 'g:i a' );

    $timestamp = local_timestamp( $datetime );
    if ( null === $timestamp ) {
        return $datetime;
    }

    return wp_date( "$date_format $time_format", $timestamp );
}



/**
 * Get donor display name from entity.
 *
 * @since 1.0.0
 *
 * @param int       $donor_id     The donor post ID.
 * @param bool|null $is_anonymous Optional override for anonymous flag.
 * @return string The donor display name.
 */
function get_donor_display_name( int $donor_id, ?bool $is_anonymous = null ): string {
    // If anonymous flag is explicitly true, return anonymous.
    if ( true === $is_anonymous ) {
        return 'Anonymous Donor';
    }

    if ( ! $donor_id ) {
        return 'Anonymous';
    }

    // Check donor's own anonymous preference if not overridden.
    if ( null === $is_anonymous ) {
        $is_anon = get_post_meta( $donor_id, '_skdon_is_anonymous', true );
        if ( $is_anon ) {
            return 'Anonymous Donor';
        }
    }

    // Priority 1: Check first/last name (standard donors from WooCommerce orders).
    $first_name = get_post_meta( $donor_id, '_skdon_first_name', true );
    $last_name  = get_post_meta( $donor_id, '_skdon_last_name', true );
    $name       = trim( "$first_name $last_name" );

    if ( ! empty( $name ) ) {
        return $name;
    }

    // Priority 2: Check display_name meta (legacy imports, name-only donors).
    $display_name = get_post_meta( $donor_id, '_skdon_display_name', true );

    if ( ! empty( $display_name ) ) {
        return $display_name;
    }

    // Priority 3: Fall back to post title.
    $post = get_post( $donor_id );
    if ( $post && ! empty( $post->post_title ) ) {
        return $post->post_title;
    }

    return 'Anonymous';
}

/**
 * Get donor display name for a memorial.
 *
 * Resolution order:
 * 1. If anonymous flag is set → "Anonymous Donor"
 * 2. If the memorial's denormalized _skdon_donor_display_name has a value → use it
 * 3. Fall back to the donor post lookup via get_donor_display_name()
 * 4. Ultimate fallback → "A Friend"
 *
 * Called by Entity_Hydrator via the entities.json computed field config.
 *
 * @since 2.1.1
 *
 * @param bool   $is_anonymous       Whether the donation is anonymous.
 * @param string $donor_display_name Denormalized donor name from the memorial post.
 * @param int    $donor_id           The donor post ID (fallback lookup).
 * @return string The resolved display name — never empty.
 */
function get_memorial_donor_name( bool $is_anonymous, string $donor_display_name, int $donor_id ): string {
    if ( $is_anonymous ) {
        return __( 'Anonymous Donor', 'shelterkit-donations' );
    }

    if ( ! empty( $donor_display_name ) ) {
        return $donor_display_name;
    }

    $name = get_donor_display_name( $donor_id );

    // Never return empty — use a friendly fallback.
    return ! empty( $name ) && 'Anonymous' !== $name
        ? $name
        : __( 'A Friend', 'shelterkit-donations' );
}

/**
 * What a membership level is called, as set under Settings → Data.
 *
 * Individual and business levels share slugs, so the type picks which:
 * "Contributing Membership" or "Contributing Business Membership". It read
 * a `name` the levels don't have, and so gave the slug in words (#77).
 *
 * @since 1.0.0
 *
 * @param string $tier_slug       The tier slug.
 * @param string $membership_type individual or business.
 * @return string The tier label.
 */
function get_tier_label( string $tier_slug, string $membership_type = 'individual' ): string {
    return \Starter_Shelter\Core\Membership_Levels::label( $tier_slug, $membership_type );
}

/**
 * Today's date in the site's time zone, as Y-m-d.
 *
 * Stored dates are the site's local days, so this is what they compare
 * against. strtotime( 'today' ) and time() are UTC: on a site in New York,
 * the UTC day starts at 7 or 8 pm (#93).
 *
 * @return string
 */
function site_today(): string {
    return wp_date( 'Y-m-d' );
}

/**
 * Whether an end date has passed (#93).
 *
 * An end date is the last day a membership or campaign is active, in the
 * site's time zone: a membership "valid until 5 December" is active all of
 * 5 December and has ended from 6 December. The plugin's queries already
 * read end dates this way (end_date >= today).
 *
 * @param string $end_date A stored end date.
 * @return bool False when empty or unreadable.
 */
function end_date_has_passed( string $end_date ): bool {
    $end = local_date( $end_date );
    return $end && $end->format( 'Y-m-d' ) < site_today();
}

/**
 * Check if a membership is currently active: through its end date (#93).
 *
 * @since 1.0.0
 *
 * @param string $expiration_date The expiration date (Y-m-d).
 * @return bool Whether the membership is active. False with no end date.
 */
function is_membership_active( string $expiration_date ): bool {
    return null !== local_date( $expiration_date ) && ! end_date_has_passed( $expiration_date );
}

/**
 * Of memberships that haven't ended, those in effect today, one per member
 * and type: not a renewal that starts later (#87), and of two that overlap,
 * such as an early renewal recorded before 4.2.0 started a new membership
 * the day it was paid, the one that started last.
 *
 * @param array<int, array> $memberships Hydrated memberships.
 * @return array<int, array> In the order given.
 */
function memberships_in_effect( array $memberships ): array {
    $today  = site_today();
    $latest = [];
    foreach ( $memberships as $index => $m ) {
        $start = local_date( (string) ( $m['start_date'] ?? '' ) )?->format( 'Y-m-d' ) ?? '';
        if ( $start > $today ) {
            continue;
        }
        $donor_id = (int) ( $m['donor_id'] ?? 0 );
        $key      = $donor_id > 0
            ? $donor_id . ':' . ( (string) ( $m['membership_type'] ?? '' ) ?: 'individual' )
            : 'membership:' . (int) ( $m['id'] ?? 0 );
        $rank     = [ $start, (int) ( $m['id'] ?? 0 ) ];
        if ( ! isset( $latest[ $key ] ) || $rank > $latest[ $key ]['rank'] ) {
            $latest[ $key ] = [ 'rank' => $rank, 'index' => $index ];
        }
    }

    $keep = array_flip( array_column( $latest, 'index' ) );
    return array_values( array_filter( $memberships, static fn ( $index ) => isset( $keep[ $index ] ), ARRAY_FILTER_USE_KEY ) );
}

/**
 * The membership a member has today, for the dashboards: of those in effect,
 * the one that ends last, with `renewed_until`, the end date of a renewal of
 * the same type that starts later, or '' (#87).
 *
 * @param int $donor_id The member.
 * @return array|null The hydrated membership, or null without one.
 */
function current_membership( int $donor_id ): ?array {
    if ( $donor_id <= 0 ) {
        return null;
    }
    $not_ended = \Starter_Shelter\Core\Query::for( 'skdon_membership' )
        ->where( 'donor_id', $donor_id )
        ->whereCompare( 'end_date', site_today(), '>=', 'DATE' )
        ->orderBy( 'end_date', 'DESC' )
        ->get();

    $membership = memberships_in_effect( $not_ended )[0] ?? null;
    if ( null === $membership ) {
        return null;
    }

    $type    = (string) ( $membership['membership_type'] ?? '' ) ?: 'individual';
    $renewed = '';
    foreach ( $not_ended as $m ) {
        $start = local_date( (string) ( $m['start_date'] ?? '' ) )?->format( 'Y-m-d' ) ?? '';
        if ( $start > site_today() && ( (string) ( $m['membership_type'] ?? '' ) ?: 'individual' ) === $type
            && (string) ( $m['end_date'] ?? '' ) > $renewed ) {
            $renewed = (string) $m['end_date'];
        }
    }
    $membership['renewed_until'] = $renewed;
    return $membership;
}

/**
 * The day a membership counts as given, in giving statements and reports:
 * the day a renewal was paid, since it starts later (#87), or else the day
 * it began.
 *
 * @param string $paid_date  A renewal's paid date, or ''.
 * @param string $start_date The day it began.
 * @return string Y-m-d.
 */
function membership_gift_date( string $paid_date, string $start_date ): string {
    return '' !== trim( $paid_date ) ? $paid_date : $start_date;
}

/**
 * Whether a membership's end date says it doesn't expire (#99).
 *
 * @param string $end_date A stored end date.
 * @return bool
 */
function membership_never_ends( string $end_date ): bool {
    return \Starter_Shelter\Core\Membership_Length::never_ends( $end_date );
}

/**
 * A membership's end date for display: the date, or "Doesn't expire" for
 * one that doesn't, rather than December 31, 9999 (#99).
 *
 * @param string $end_date A stored end date.
 * @return string
 */
function format_membership_end( string $end_date ): string {
    return membership_never_ends( $end_date ) ? __( 'Doesn\'t expire', 'shelterkit-donations' ) : format_date( $end_date );
}

/**
 * Whether a campaign is running: through its end date, or always with none.
 *
 * @param string $end_date The campaign's end date (Y-m-d), or ''.
 * @return bool
 */
function is_campaign_active( string $end_date ): bool {
    return '' === trim( $end_date ) || ! end_date_has_passed( $end_date );
}

/**
 * Check if a membership is expiring soon (within 30 days).
 *
 * @since 1.0.0
 *
 * @param string $expiration_date The expiration date (Y-m-d).
 * @param int    $days_threshold  Days to consider "soon" (default 30).
 * @return bool Whether the membership is expiring soon.
 */
function is_membership_expiring_soon( string $expiration_date, int $days_threshold = 30 ): bool {
    return is_membership_active( $expiration_date ) && get_days_until( $expiration_date ) <= $days_threshold;
}

/**
 * Days from today to a date, in the site's time zone (#93).
 *
 * 0 on the date itself, 1 the day before, negative once it has passed.
 *
 * @since 1.0.0
 *
 * @param string $target_date The target date (Y-m-d).
 * @return int Days until the date (negative if past).
 */
function get_days_until( string $target_date ): int {
    $target = local_date( $target_date );
    if ( ! $target ) {
        return 0;
    }

    $today = new \DateTimeImmutable( site_today(), wp_timezone() );
    return (int) $today->diff( $target->setTime( 0, 0 ) )->format( '%r%a' );
}

/**
 * Concatenate first and last names.
 *
 * @since 1.0.0
 *
 * @param string $first_name First name.
 * @param string $last_name  Last name.
 * @return string Full name.
 */
function concat_names( string $first_name, string $last_name ): string {
    return trim( "$first_name $last_name" );
}

/**
 * Calculate donor level based on lifetime giving.
 *
 * @since 1.0.0
 *
 * @param float $lifetime_giving Total lifetime giving amount.
 * @return string The donor level.
 */
function calculate_donor_level( float $lifetime_giving ): string {
    return match ( true ) {
        $lifetime_giving >= 10000 => 'champion',
        $lifetime_giving >= 5000  => 'guardian',
        $lifetime_giving >= 1000  => 'supporter',
        $lifetime_giving >= 500   => 'friend',
        $lifetime_giving > 0      => 'donor',
        default                   => 'new',
    };
}

/**
 * Get donor level label.
 *
 * @since 1.0.0
 *
 * @param string $level The donor level slug.
 * @return string The human-readable label.
 */
function get_donor_level_label( string $level ): string {
    return match ( $level ) {
        'champion'  => 'Champion ($10,000+)',
        'guardian'  => 'Guardian ($5,000+)',
        'supporter' => 'Supporter ($1,000+)',
        'friend'    => 'Friend ($500+)',
        'donor'     => 'Donor',
        default     => 'New Donor',
    };
}

/**
 * Format an address array for display.
 *
 * @since 1.0.0
 *
 * @param array|object $address The address array or object.
 * @param string       $format  Format: 'single_line', 'multi_line', or 'html'.
 * @return string The formatted address.
 */
function format_address( $address, string $format = 'single_line' ): string {
    // Convert object to array if needed.
    if ( is_object( $address ) ) {
        $address = (array) $address;
    }

    if ( empty( $address ) || ! is_array( $address ) ) {
        return '';
    }

    $parts = array_filter( [
        $address['line_1'] ?? $address['address_1'] ?? '',
        $address['line_2'] ?? $address['address_2'] ?? '',
        $address['city'] ?? '',
        $address['state'] ?? '',
        $address['postal_code'] ?? $address['postcode'] ?? '',
        $address['country'] ?? '',
    ] );

    if ( empty( $parts ) ) {
        return '';
    }

    // Build city/state/zip line.
    $city_state_zip = array_filter( [
        $address['city'] ?? '',
        ( $address['state'] ?? '' ) . ( ! empty( $address['postal_code'] ?? $address['postcode'] ?? '' ) ? ' ' . ( $address['postal_code'] ?? $address['postcode'] ?? '' ) : '' ),
    ] );

    $lines = array_filter( [
        $address['line_1'] ?? $address['address_1'] ?? '',
        $address['line_2'] ?? $address['address_2'] ?? '',
        implode( ', ', $city_state_zip ),
        $address['country'] ?? '',
    ] );

    return match ( $format ) {
        'multi_line' => implode( "\n", $lines ),
        'html'       => implode( '<br>', array_map( 'esc_html', $lines ) ),
        default      => implode( ', ', $lines ),
    };
}

/**
 * Get attachment URL by ID.
 *
 * @since 1.0.0
 *
 * @param int    $attachment_id The attachment ID.
 * @param string $size          Image size (default 'full').
 * @return string The attachment URL or empty string.
 */
function get_attachment_url( int $attachment_id, string $size = 'full' ): string {
    if ( ! $attachment_id ) {
        return '';
    }

    $url = wp_get_attachment_image_url( $attachment_id, $size );
    return $url ?: '';
}

/**
 * Get memorial type label.
 *
 * @since 1.0.0
 *
 * @param string $type The memorial type (memory or honor).
 * @return string The human-readable label.
 */
function get_memorial_type_label( string $type ): string {
    return match ( normalize_memorial_type( $type ) ) {
        'pet'   => __( 'Pet', 'shelterkit-donations' ),
        default => __( 'Person', 'shelterkit-donations' ),
    };
}

/**
 * Normalize a memorial_type value to the canonical enum.
 *
 * The canonical memorial_type values are `person` and `pet`. Legacy data
 * may contain `human` (treated as person), `honor` (the "in honor of"
 * sentiment, stored separately as dedication_type but historically
 * written to memorial_type), or `memory` (same conflation). All legacy
 * values normalize to `person` except `pet`.
 *
 * Apply this on read so existing rows render correctly while writers
 * are updated to emit canonical values only.
 *
 * @since 1.1.2
 *
 * @param string $raw The raw memorial_type value.
 * @return string Canonical value: `person` or `pet`.
 */
function normalize_memorial_type( string $raw ): string {
    return 'pet' === strtolower( trim( $raw ) ) ? 'pet' : 'person';
}

/**
 * Normalize a dedication_type value to the canonical enum.
 *
 * The canonical dedication_type values are `memory` (In Memory Of, a
 * deceased honoree) and `honor` (In Honor Of, a living honoree).
 * Anything that isn't `honor` normalizes to `memory` — matching the
 * field default and how `shelter-memorials/create` writes the value, so
 * legacy rows with an empty `_skdon_dedication_type` read as `memory`.
 *
 * Orthogonal to memorial_type (the subject — person vs pet).
 *
 * @since 1.1.5
 *
 * @param string $raw The raw dedication_type value.
 * @return string Canonical value: `memory` or `honor`.
 */
function normalize_dedication_type( string $raw ): string {
    return 'honor' === strtolower( trim( $raw ) ) ? 'honor' : 'memory';
}

/**
 * Get the human-readable label for a dedication_type value.
 *
 * @since 1.1.5
 *
 * @param string $type The dedication type (memory or honor).
 * @return string The human-readable label.
 */
function get_dedication_type_label( string $type ): string {
    return match ( normalize_dedication_type( $type ) ) {
        'honor' => __( 'In Honor Of', 'shelterkit-donations' ),
        default => __( 'In Memory Of', 'shelterkit-donations' ),
    };
}

/**
 * What a gift was for, in a few words: a donation's fund, a membership's
 * level, or "In memory of Bella" for a memorial gift (#92).
 *
 * @since 4.2.0
 *
 * @param array $gift A gift as the recent-activity report gives it:
 *                    `type` (the post type), and `allocation`, `tier` and
 *                    `membership_type`, or `honoree_name` and
 *                    `dedication_type`.
 * @return string The description.
 */
function gift_label( array $gift ): string {
    switch ( (string) ( $gift['type'] ?? '' ) ) {
        case 'skdon_membership':
            return get_tier_label( (string) ( $gift['tier'] ?? '' ), (string) ( $gift['membership_type'] ?? 'individual' ) );

        case 'skdon_memorial':
            $name = trim( (string) ( $gift['honoree_name'] ?? '' ) );
            if ( '' === $name ) {
                return __( 'Memorial gift', 'shelterkit-donations' );
            }
            if ( 'honor' === normalize_dedication_type( (string) ( $gift['dedication_type'] ?? '' ) ) ) {
                /* translators: %s: the name of the person or pet the gift honors. */
                return sprintf( __( 'In honor of %s', 'shelterkit-donations' ), $name );
            }
            /* translators: %s: the name of the person or pet the gift remembers. */
            return sprintf( __( 'In memory of %s', 'shelterkit-donations' ), $name );

        default:
            $allocation = (string) ( $gift['allocation'] ?? '' );
            if ( '' === $allocation ) {
                return __( 'Donation', 'shelterkit-donations' );
            }
            // A renamed or retired fund keeps its label.
            return \Starter_Shelter\Core\Allocations::label( \Starter_Shelter\Core\Allocations::canonical( $allocation ) ?: $allocation );
    }
}

/**
 * Resolve a memorial's family-notification settings as a nested array.
 *
 * Storage is five flat `_skdon_notify_family_*` meta keys. Rows written
 * before 1.1.2 kept a single nested family-notification array instead; the
 * move to the skdon_ names (3.1 to 3.2.1) expanded those into the flat keys
 * (#30), so there is nothing left to fall back to.
 *
 * Always returns the same five-key shape so consumers can dot-access
 * `enabled`, `name`, `email`, `address`, `send_card` uniformly.
 *
 * @since 1.1.2
 *
 * @param int $memorial_id The skdon_memorial post ID.
 * @return array{enabled: bool, name: string, email: string, address: string, send_card: bool}
 */
function get_memorial_notify_family( int $memorial_id ): array {
    $enabled_raw   = get_post_meta( $memorial_id, '_skdon_notify_family_enabled', true );
    $name_raw      = get_post_meta( $memorial_id, '_skdon_notify_family_name', true );
    $email_raw     = get_post_meta( $memorial_id, '_skdon_notify_family_email', true );
    $address_raw   = get_post_meta( $memorial_id, '_skdon_notify_family_address', true );
    $send_card_raw = get_post_meta( $memorial_id, '_skdon_notify_family_send_card', true );

    return [
        'enabled'   => (bool) $enabled_raw,
        'name'      => (string) $name_raw,
        'email'     => (string) $email_raw,
        'address'   => (string) $address_raw,
        'send_card' => (bool) $send_card_raw,
    ];
}

/**
 * Email the donor the confirmation for a memorial, now.
 *
 * The confirmation goes out by itself when a memorial is bought at checkout.
 * This sends it on request, for a memorial staff entered (Quick Add).
 *
 * @param int $memorial_id Memorial post ID.
 * @return bool|\WP_Error True when sent, or why it wasn't.
 */
function send_memorial_confirmation( int $memorial_id ): bool|\WP_Error {
    $donor_id = (int) get_post_meta( $memorial_id, '_skdon_donor_id', true );
    if ( ! is_email( (string) get_post_meta( $donor_id, '_skdon_email', true ) ) ) {
        return new \WP_Error( 'no_donor_email', __( 'The donor has no email address.', 'shelterkit-donations' ) );
    }
    return send_memorial_email( 'memorial-confirmation', $memorial_id, $donor_id );
}

/**
 * Send one of the memorial emails through its WooCommerce email.
 *
 * @param string $email_id    The email's id, e.g. memorial-confirmation.
 * @param int    $memorial_id Memorial post ID.
 * @param int    $donor_id    Donor post ID.
 * @return bool|\WP_Error
 */
function send_memorial_email( string $email_id, int $memorial_id, int $donor_id ): bool|\WP_Error {
    return send_record_email( $email_id, [
        'memorial_id' => $memorial_id,
        'donor_id'    => $donor_id,
    ] );
}

/**
 * Email the donor the receipt for a donation, now.
 *
 * The receipt goes out by itself when a donation is made at checkout. This
 * sends it on request, for a donation staff entered (Quick Add).
 *
 * @param int $donation_id Donation post ID.
 * @return bool|\WP_Error True when sent, or why it wasn't.
 */
function send_donation_receipt( int $donation_id ): bool|\WP_Error {
    $donor_id = (int) get_post_meta( $donation_id, '_skdon_donor_id', true );
    if ( ! donor_can_be_emailed( $donor_id ) ) {
        return new \WP_Error( 'no_donor_email', __( 'The donor has no email address.', 'shelterkit-donations' ) );
    }
    return send_record_email( 'donation-receipt', [
        'donation_id' => $donation_id,
        'donor_id'    => $donor_id,
    ] );
}

/**
 * Email a member the welcome, or for a renewal the renewal thanks (#87), now.
 *
 * Either goes out by itself when a membership is bought at checkout. This
 * sends it on request, for a membership staff entered (Quick Add).
 *
 * @param int $membership_id Membership post ID.
 * @return bool|\WP_Error True when sent, or why it wasn't.
 */
function send_membership_email( int $membership_id ): bool|\WP_Error {
    $donor_id = (int) get_post_meta( $membership_id, '_skdon_donor_id', true );
    if ( ! donor_can_be_emailed( $donor_id ) ) {
        return new \WP_Error( 'no_donor_email', __( 'The member has no email address.', 'shelterkit-donations' ) );
    }
    $email = get_post_meta( $membership_id, '_skdon_renews', true ) ? 'membership-renewed' : 'membership-welcome';
    return send_record_email( $email, [
        'membership_id' => $membership_id,
        'donor_id'      => $donor_id,
    ] );
}

/**
 * The year a giving statement covers unless someone picks another: the last
 * completed calendar year, in the site's time zone.
 *
 * Statements go out in January, for the year that has just ended. Until #94
 * the Donors list's Send Statement used the current year, so a statement
 * sent in January covered a year that had barely begun.
 *
 * @param int|null $now The moment to read the date at, as a Unix timestamp.
 *                      Defaults to now.
 * @return int
 */
function statement_year( ?int $now = null ): int {
    return (int) wp_date( 'Y', $now ) - 1;
}

/**
 * Email a donor their giving statement for one year, now.
 *
 * The caller checks that the current user may send it. Sends nothing for a
 * year with no gifts, so no donor is emailed a statement of $0.00.
 *
 * @param int $donor_id Donor post ID.
 * @param int $year     The calendar year the statement covers.
 * @return bool|\WP_Error True when sent, or why it wasn't.
 */
function send_annual_statement( int $donor_id, int $year ): bool|\WP_Error {
    if ( ! donor_can_be_emailed( $donor_id ) ) {
        return new \WP_Error( 'no_donor_email', __( 'The donor has no email address.', 'shelterkit-donations' ) );
    }

    // The abilities' handler files load with the abilities registry, and
    // asking for an ability starts it.
    if ( ! function_exists( '\Starter_Shelter\Abilities\Reports\annual_summary' ) && function_exists( 'wp_get_ability' ) ) {
        wp_get_ability( 'shelter-reports/annual-summary' );
    }
    if ( ! function_exists( '\Starter_Shelter\Abilities\Reports\annual_summary' ) ) {
        return new \WP_Error( 'no_summary', __( 'The giving summary isn\'t available.', 'shelterkit-donations' ) );
    }

    $summary = \Starter_Shelter\Abilities\Reports\annual_summary( [ 'donor_id' => $donor_id, 'year' => $year ] );
    if ( is_wp_error( $summary ) ) {
        return $summary;
    }

    $gifts = 0;
    foreach ( [ 'donations', 'memorials', 'memberships' ] as $kind ) {
        $gifts += (int) ( $summary[ $kind ]['count'] ?? 0 );
    }
    if ( 0 === $gifts ) {
        return new \WP_Error(
            'no_gifts',
            /* translators: %d: a year. */
            sprintf( __( 'The donor has no gifts recorded in %d.', 'shelterkit-donations' ), $year )
        );
    }

    $sent = send_record_email( 'donor-annual-summary', [
        'donor_id' => $donor_id,
        'year'     => $year,
        'summary'  => $summary,
    ] );

    if ( true === $sent ) {
        $years          = get_post_meta( $donor_id, '_skdon_statements_sent', true );
        $years          = is_array( $years ) ? $years : [];
        $years[ $year ] = current_time( 'mysql' );
        update_post_meta( $donor_id, '_skdon_statements_sent', $years );
    }

    return $sent;
}

/**
 * When a donor's giving statement for a year was sent, by any path.
 *
 * Sending everyone's statements skips a donor who already has theirs.
 *
 * @param int $donor_id Donor post ID.
 * @param int $year     The year the statement covers.
 * @return string The local date and time it was sent, or '' if it hasn't been.
 */
function statement_sent_on( int $donor_id, int $year ): string {
    $years = get_post_meta( $donor_id, '_skdon_statements_sent', true );
    return is_array( $years ) ? (string) ( $years[ $year ] ?? '' ) : '';
}

/**
 * The gifts a giving statement counts for one year, by kind: donations and
 * memorials by the day they were given, memberships by the day they began,
 * or a renewal, which starts later, by the day it was paid (#87).
 *
 * The statement itself (shelter-reports/annual-summary) and sending
 * everyone's statements both read these, so they agree on who gave.
 *
 * @param int $year     A calendar year.
 * @param int $donor_id One donor's gifts, or 0 for everyone's.
 * @return array{donations: \Starter_Shelter\Core\Query, memorials: \Starter_Shelter\Core\Query, memberships: \Starter_Shelter\Core\Query}
 */
function statement_gift_queries( int $year, int $donor_id = 0 ): array {
    $from    = sprintf( '%04d-01-01', $year );
    $to      = sprintf( '%04d-12-31', $year );
    $queries = [
        'donations'   => \Starter_Shelter\Core\Query::for( 'skdon_donation' )->whereDateBetween( 'donation_date', $from, $to ),
        'memorials'   => \Starter_Shelter\Core\Query::for( 'skdon_memorial' )->whereDateBetween( 'donation_date', $from, $to ),
        'memberships' => \Starter_Shelter\Core\Query::for( 'skdon_membership' )->whereDateBetweenEither( 'paid_date', 'start_date', $from, $to ),
    ];
    if ( $donor_id > 0 ) {
        foreach ( $queries as $query ) {
            $query->where( 'donor_id', $donor_id );
        }
    }
    return $queries;
}

/**
 * Every donor who gave in a year: each one a giving statement for that year
 * would list gifts for.
 *
 * @param int $year A calendar year.
 * @return int[] Published donor post IDs, ascending.
 */
function statement_donor_ids( int $year ): array {
    $gift_ids = [];
    foreach ( statement_gift_queries( $year ) as $query ) {
        $gift_ids = array_merge( $gift_ids, array_map( 'intval', $query->pluckIds() ) );
    }
    if ( ! $gift_ids ) {
        return [];
    }

    update_meta_cache( 'post', $gift_ids );
    $donor_ids = [];
    foreach ( $gift_ids as $gift_id ) {
        $donor_id = (int) get_post_meta( $gift_id, '_skdon_donor_id', true );
        if ( $donor_id > 0 ) {
            $donor_ids[ $donor_id ] = true;
        }
    }

    $donor_ids = array_keys( $donor_ids );
    _prime_post_caches( $donor_ids, false, true );
    $donor_ids = array_values( array_filter(
        $donor_ids,
        static fn ( int $id ): bool => 'skdon_donor' === get_post_type( $id ) && 'publish' === get_post_status( $id )
    ) );
    sort( $donor_ids );
    return $donor_ids;
}

/**
 * Whether a donor has an address an email can go to.
 *
 * The shared Anonymous donor carries a placeholder address, which is not one.
 *
 * @param int $donor_id Donor post ID.
 * @return bool
 */
function donor_can_be_emailed( int $donor_id ): bool {
    if ( $donor_id <= 0 || get_post_meta( $donor_id, '_skdon_is_anonymous', true ) ) {
        return false;
    }
    return (bool) is_email( (string) get_post_meta( $donor_id, '_skdon_email', true ) );
}

/**
 * Whether a donor wants renewal reminders. They do until they turn them off.
 *
 * The canonical key is `_skdon_communication_preferences`;
 * `_skdon_email_preferences` is read for older rows.
 *
 * @param int $donor_id Donor post ID.
 * @return bool
 */
function donor_wants_renewal_reminders( int $donor_id ): bool {
    $prefs = get_post_meta( $donor_id, '_skdon_communication_preferences', true );
    if ( ! is_array( $prefs ) ) {
        $prefs = get_post_meta( $donor_id, '_skdon_email_preferences', true );
    }
    return ! ( is_array( $prefs ) && isset( $prefs['renewal_reminders'] ) && ! $prefs['renewal_reminders'] );
}

/**
 * Turn a donor's renewal reminders on or off (#93), keeping their other
 * communication preferences.
 *
 * @param int  $donor_id Donor post ID.
 * @param bool $on       Whether to send them.
 */
function set_donor_renewal_reminders( int $donor_id, bool $on ): void {
    $prefs = get_post_meta( $donor_id, '_skdon_communication_preferences', true );
    if ( ! is_array( $prefs ) ) {
        $legacy = get_post_meta( $donor_id, '_skdon_email_preferences', true );
        $prefs  = is_array( $legacy ) ? $legacy : [];
    }
    $prefs['renewal_reminders'] = $on;
    update_post_meta( $donor_id, '_skdon_communication_preferences', $prefs );
}

/**
 * Send one of the plugin's emails for a record, through its WooCommerce email.
 *
 * @param string $email_id The email's id, e.g. donation-receipt.
 * @param array  $args     What the email is about, as its trigger receives it,
 *                         e.g. donation_id and donor_id.
 * @return bool|\WP_Error
 */
function send_record_email( string $email_id, array $args ): bool|\WP_Error {
    if ( ! class_exists( \Starter_Shelter\Emails\Email_Factory::class ) || ! function_exists( 'WC' ) ) {
        return new \WP_Error( 'no_mailer', __( 'WooCommerce\'s emails aren\'t available.', 'shelterkit-donations' ) );
    }
    if ( ! \Starter_Shelter\Emails\Email_Factory::is_email_enabled( $email_id ) ) {
        return new \WP_Error( 'email_disabled', __( 'This email is turned off under WooCommerce → Settings → Emails.', 'shelterkit-donations' ) );
    }
    $sent = \Starter_Shelter\Emails\Email_Factory::trigger_email( $email_id, $args );
    return $sent ? true : new \WP_Error( 'not_sent', __( 'The email could not be sent.', 'shelterkit-donations' ) );
}

/**
 * Get date range for a reporting period.
 *
 * For `'custom'` periods, callers must pass `$date_from` / `$date_to` as
 * `Y-m-d` strings (the helper validates the format and falls back to the
 * year start / today when invalid). Earlier revisions of this helper read
 * `$_GET['date_from']` / `$_POST['date_to']` directly, which made
 * behavior depend on request globals invisible at the call site and
 * skipped strict format validation. Callers (admin pages, AJAX handlers)
 * are now responsible for extracting and forwarding those values.
 *
 * @since 1.0.0
 * @since 1.1.3 Replaced superglobal reads with explicit $date_from /
 *               $date_to parameters; format-validates them as Y-m-d.
 *
 * @param string      $period      Period: 'today', 'week', 'month', 'quarter',
 *                                 'year', 'ytd', 'fiscal_year', 'calendar_year',
 *                                 'all_time', or 'custom'.
 * @param int|null    $year        Optional specific year.
 * @param int|null    $fiscal_year Optional fiscal year (period='fiscal_year').
 * @param string|null $date_from   Custom range start (Y-m-d, period='custom').
 * @param string|null $date_to     Custom range end (Y-m-d, period='custom').
 * @return array{start: string, end: string} Date range.
 */
function get_date_range_for_period(
    string $period,
    ?int $year = null,
    ?int $fiscal_year = null,
    ?string $date_from = null,
    ?string $date_to = null
): array {
    // With no year given, the fiscal year is the one today falls in, which
    // until the start month is the one that began last calendar year.
    $fiscal_year = $fiscal_year ?? $year ?? current_fiscal_year();
    $year        = $year ?? (int) wp_date( 'Y' );

    return match ( $period ) {
        'today' => [
            'start' => wp_date( 'Y-m-d' ),
            'end'   => wp_date( 'Y-m-d' ),
        ],
        'week' => [
            'start' => local_date( 'monday this week' )->format( 'Y-m-d' ),
            'end'   => wp_date( 'Y-m-d' ),
        ],
        'month' => [
            'start' => wp_date( 'Y-m-01' ),
            'end'   => wp_date( 'Y-m-t' ),
        ],
        'quarter' => get_current_quarter_range( $year ),
        'year' => [
            'start' => "$year-01-01",
            'end'   => "$year-12-31",
        ],
        'fiscal_year' => get_fiscal_year_range( $fiscal_year ),
        'calendar_year' => [
            'start' => "$year-01-01",
            'end'   => "$year-12-31",
        ],
        'ytd' => [
            'start' => "$year-01-01",
            'end'   => wp_date( 'Y-m-d' ),
        ],
        'custom' => [
            'start' => validate_ymd_or_null( $date_from ) ?? "$year-01-01",
            'end'   => validate_ymd_or_null( $date_to ) ?? wp_date( 'Y-m-d' ),
        ],
        'all_time' => [
            'start' => '2000-01-01',
            'end'   => wp_date( 'Y-m-d' ),
        ],
        default => [
            'start' => "$year-01-01",
            'end'   => "$year-12-31",
        ],
    };
}

/**
 * Strict Y-m-d format validation.
 *
 * Returns the string if it parses cleanly as Y-m-d (and round-trips,
 * so '2026-13-01' is rejected), or null otherwise. Useful as a guard
 * for date strings arriving from user input.
 *
 * @since 1.1.3
 *
 * @param string|null $value Candidate date string.
 * @return string|null Validated Y-m-d, or null.
 */
function validate_ymd_or_null( ?string $value ): ?string {
    if ( ! is_string( $value ) || '' === $value ) {
        return null;
    }
    $value = sanitize_text_field( $value );
    $d     = \DateTime::createFromFormat( 'Y-m-d', $value );
    return ( $d && $d->format( 'Y-m-d' ) === $value ) ? $value : null;
}

/**
 * The month the fiscal year starts in, from Settings → General.
 *
 * @return int 1–12. July unless set.
 */
function fiscal_year_start_month(): int {
    $month = (int) \Starter_Shelter\Admin\Settings::get( 'fiscal_year_start_month', 7 );
    return $month >= 1 && $month <= 12 ? $month : 7;
}

/**
 * The fiscal year a moment falls in, named after the calendar year it
 * starts in.
 *
 * Callers used to pass the calendar year, so from January until the start
 * month "this fiscal year" was the next one, still in the future (#49).
 *
 * @param int|null $timestamp Unix time. Now if null.
 * @return int The fiscal year.
 */
function current_fiscal_year( ?int $timestamp = null ): int {
    $timestamp = $timestamp ?? time();
    $year      = (int) wp_date( 'Y', $timestamp );
    return (int) wp_date( 'n', $timestamp ) >= fiscal_year_start_month() ? $year : $year - 1;
}

/**
 * Get fiscal year date range.
 *
 * Starts on the 1st of the month set in Settings → General (#49; it used to
 * be July whatever the setting said) and ends the day before the next one.
 *
 * @since 1.0.0
 *
 * @param int $fiscal_year The fiscal year, named after the calendar year it
 *                         starts in (with July: 2024 = July 2024 – June 2025).
 * @return array{start: string, end: string} Date range.
 */
function get_fiscal_year_range( int $fiscal_year ): array {
    $start = new \DateTimeImmutable( sprintf( '%04d-%02d-01', $fiscal_year, fiscal_year_start_month() ) );
    return [
        'start' => $start->format( 'Y-m-d' ),
        'end'   => $start->modify( '+1 year -1 day' )->format( 'Y-m-d' ),
    ];
}

/**
 * Get current quarter date range.
 *
 * @since 1.0.0
 *
 * @param int|null $year Optional year.
 * @return array{start: string, end: string} Date range.
 */
function get_current_quarter_range( ?int $year = null ): array {
    $year    = $year ?? (int) wp_date( 'Y' );
    $month   = (int) wp_date( 'n' );
    $quarter = (int) ceil( $month / 3 );

    $start_month = ( ( $quarter - 1 ) * 3 ) + 1;
    $end_month   = $quarter * 3;

    return [
        'start' => sprintf( '%d-%02d-01', $year, $start_month ),
        'end'   => local_date( sprintf( '%d-%02d-01', $year, $end_month ) )->format( 'Y-m-t' ),
    ];
}

/**
 * Normalize a membership tier slug from various formats.
 *
 * @since 1.0.0
 *
 * @param string $tier The raw tier string.
 * @return string Normalized tier slug.
 */
function normalize_tier( string $tier ): string {
    // Remove price suffix (e.g., "Guardian - $100" -> "Guardian").
    $tier = preg_replace( '/\s*-\s*\$[\d,]+/', '', $tier );

    // Remove "Membership" suffix.
    $tier = preg_replace( '/\s+membership$/i', '', $tier );

    // Convert to slug format.
    return sanitize_title( trim( $tier ) );
}

/**
 * Get or create a donor by email.
 *
 * @since 1.0.0
 *
 * @param string $email      The donor email.
 * @param string $name       Optional donor name.
 * @param array  $extra_meta Optional additional meta to set.
 * @return int|\WP_Error The donor post ID or error.
 */
function get_or_create_donor( string $email, string $name = '', array $extra_meta = [] ) {
    if ( empty( $email ) || ! is_email( $email ) ) {
        return new \WP_Error( 'invalid_email', __( 'A valid email address is required.', 'shelterkit-donations' ) );
    }

    $email = sanitize_email( $email );

    // Check for existing donor.
    $existing = get_posts( [
        'post_type'      => 'skdon_donor',
        'post_status'    => 'publish',
        'posts_per_page' => 1,
        'meta_query'     => [
            [
                'key'   => '_skdon_email',
                'value' => $email,
            ],
        ],
        'fields'         => 'ids',
    ] );

    if ( ! empty( $existing ) ) {
        $donor_id = $existing[0];

        // Ensure display_name is set (might be missing on older records).
        $current_display_name = get_post_meta( $donor_id, '_skdon_display_name', true );
        if ( empty( $current_display_name ) && ! empty( $name ) ) {
            update_post_meta(
                $donor_id,
                '_skdon_display_name',
                \Starter_Shelter\Admin\Shared\Donor_Lookup::sanitize_display_name( $name )
            );
        }

        return $donor_id;
    }

    // Parse name into first/last.
    $name_parts = explode( ' ', trim( $name ), 2 );
    $first_name = $name_parts[0] ?? '';
    $last_name  = $name_parts[1] ?? '';

    // Create new donor.
    $donor_id = wp_insert_post( [
        'post_type'   => 'skdon_donor',
        'post_title'  => $name ?: $email,
        'post_status' => 'publish',
        'meta_input'  => array_merge( [
            '_skdon_email'           => $email,
            '_skdon_display_name'    => ! empty( $name )
                ? \Starter_Shelter\Admin\Shared\Donor_Lookup::sanitize_display_name( $name )
                : $email,
            '_skdon_first_name'      => $first_name,
            '_skdon_last_name'       => $last_name,
            '_skdon_lifetime_giving' => 0,
            '_skdon_created_date'    => wp_date( 'Y-m-d H:i:s' ),
        ], $extra_meta ),
    ], true );

    return $donor_id;
}

/**
 * Update a donor's lifetime giving total.
 *
 * @since 1.0.0
 *
 * @param int   $donor_id The donor post ID.
 * @param float $amount   The amount to add.
 * @return float The new total.
 */
function update_donor_lifetime_giving( int $donor_id, float $amount ): float {
    $current = (float) get_post_meta( $donor_id, '_skdon_lifetime_giving', true );
    $new_total = $current + $amount;

    update_post_meta( $donor_id, '_skdon_lifetime_giving', $new_total );

    return $new_total;
}

/**
 * Recompute a donor's lifetime giving from their counted records.
 *
 * Only published records count, so a refunded gift (status skdon_refunded)
 * drops out, and a partly refunded one counts at its net amount (#34).
 *
 * @param int $donor_id The donor post ID.
 * @return float The new total.
 */
function recalculate_donor_lifetime_giving( int $donor_id ): float {
    global $wpdb;

    $total = (float) $wpdb->get_var( $wpdb->prepare(
        "SELECT COALESCE(SUM(CAST(pm_amount.meta_value AS DECIMAL(15,2))), 0)
         FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} pm_donor ON p.ID = pm_donor.post_id
             AND pm_donor.meta_key = '_skdon_donor_id' AND pm_donor.meta_value = %s
         INNER JOIN {$wpdb->postmeta} pm_amount ON p.ID = pm_amount.post_id
             AND pm_amount.meta_key = '_skdon_amount'
         WHERE p.post_type IN ('skdon_donation', 'skdon_memorial', 'skdon_membership')
         AND p.post_status = 'publish'",
        (string) $donor_id
    ) );

    update_post_meta( $donor_id, '_skdon_lifetime_giving', $total );

    return $total;
}

/**
 * Get membership benefits by tier.
 *
 * @since 1.0.0
 *
 * @param string $tier_slug       The tier slug.
 * @param string $membership_type Type: 'individual' or 'business'.
 * @return array Array of benefits.
 */
function get_tier_benefits( string $tier_slug, string $membership_type = 'individual' ): array {
    return \Starter_Shelter\Core\Membership_Levels::get( $tier_slug, $membership_type )['benefits'] ?? [];
}

/**
 * Get tier amount by slug.
 *
 * @since 1.0.0
 *
 * @param string $tier_slug       The tier slug.
 * @param string $membership_type Type: 'individual' or 'business'.
 * @return float The tier amount or 0.
 */
function get_tier_amount( string $tier_slug, string $membership_type = 'individual' ): float {
    return \Starter_Shelter\Core\Membership_Levels::get( $tier_slug, $membership_type )['amount'] ?? 0.0;
}

/**
 * Check if value equals expected.
 *
 * @since 1.0.0
 *
 * @param mixed $value    The value to check.
 * @param mixed $expected The expected value.
 * @return bool Whether they are equal.
 */
function equals( $value, $expected ): bool {
    return $value === $expected;
}

/**
 * Generate a unique reference number.
 *
 * @since 1.0.0
 *
 * @param string $prefix Optional prefix.
 * @return string The reference number.
 */
function generate_reference( string $prefix = '' ): string {
    $ref = strtoupper( substr( md5( uniqid( (string) wp_rand(), true ) ), 0, 8 ) );
    return $prefix ? "$prefix-$ref" : $ref;
}

/**
 * Sanitize and validate a phone number.
 *
 * @since 1.0.0
 *
 * @param string $phone The phone number.
 * @return string Sanitized phone or empty string.
 */
function sanitize_phone( string $phone ): string {
    // Remove all non-numeric characters except + for international.
    $phone = preg_replace( '/[^0-9+]/', '', $phone );

    // Basic validation: at least 10 digits.
    if ( strlen( preg_replace( '/[^0-9]/', '', $phone ) ) < 10 ) {
        return '';
    }

    return $phone;
}

/**
 * Get pet species label.
 *
 * @since 1.0.0
 *
 * @param string $species The species slug.
 * @return string The human-readable label.
 */
function get_species_label( string $species ): string {
    return match ( strtolower( $species ) ) {
        'dog'   => 'Dog',
        'cat'   => 'Cat',
        'bird'  => 'Bird',
        'horse' => 'Horse',
        'other' => 'Other Pet',
        default => ucfirst( $species ),
    };
}




/**
 * Process post-save side effects for a memorial.
 *
 * Centralizes the business logic that must run after a memorial is created
 * or updated, regardless of the entry point (ability create, REST save,
 * legacy import). This ensures consistent behavior for:
 * - Title sync from honoree name
 * - Donor resolution from display name
 * - Year taxonomy assignment from donation date
 * - Donor lifetime giving update
 * - Email/notification hook
 *
 * @since 2.1.0
 *
 * @param int   $memorial_id The memorial post ID.
 * @param array $context {
 *     Optional context about how this save originated.
 *
 *     @type bool   $is_new        Whether this is a new memorial (default true).
 *     @type string $import_source Source identifier for donor auto-creation.
 * }
 */
function process_memorial_save( int $memorial_id, array $context = [] ): void {
    $is_new        = $context['is_new'] ?? true;
    $import_source = $context['import_source'] ?? 'admin';

    // A memorial is created once per request, however many paths reach here:
    // twice meant two confirmation emails and its amount counted twice (#53).
    static $created = [];
    if ( $is_new && isset( $created[ $memorial_id ] ) ) {
        $is_new = false;
    }
    if ( $is_new ) {
        $created[ $memorial_id ] = true;
    }

    $honoree_name  = get_post_meta( $memorial_id, '_skdon_honoree_name', true );
    $donor_id      = (int) get_post_meta( $memorial_id, '_skdon_donor_id', true );
    $display_name  = get_post_meta( $memorial_id, '_skdon_donor_display_name', true );
    $donation_date = get_post_meta( $memorial_id, '_skdon_donation_date', true );
    $amount        = (float) get_post_meta( $memorial_id, '_skdon_amount', true );

    // 1. Sync post_title from honoree_name.
    $post = get_post( $memorial_id );
    if ( ! empty( $honoree_name ) && $post && $post->post_title !== $honoree_name ) {
        wp_update_post( [
            'ID'         => $memorial_id,
            'post_title' => $honoree_name,
        ] );
    }

    // 2. Auto-resolve donor from display_name if donor_id is empty.
    if ( ! $donor_id && ! empty( $display_name ) ) {
        $result = \Starter_Shelter\Admin\Shared\Donor_Lookup::find_or_create( [
            'display_name'  => $display_name,
            'import_source' => $import_source,
        ] );

        if ( ! is_wp_error( $result ) ) {
            $donor_id = $result['id'];
            update_post_meta( $memorial_id, '_skdon_donor_id', $donor_id );
        }
    }

    // 3. Assign skdon_memorial_year taxonomy from donation date.
    if ( ! empty( $donation_date ) ) {
        $year = gmdate( 'Y', strtotime( $donation_date ) );
        wp_set_object_terms( $memorial_id, [ $year ], 'skdon_memorial_year' );
    }

    // 4. Update donor lifetime giving.
    if ( $donor_id && $amount > 0 && $is_new ) {
        update_donor_lifetime_giving( $donor_id, $amount );
    }

    // 5. Fire memorial created hook (triggers emails).
    if ( $is_new ) {
        $input = [
            'honoree_name'  => $honoree_name,
            'memorial_type' => (string) get_post_meta( $memorial_id, '_skdon_memorial_type', true ),
            'amount'        => $amount,
            'notify_family' => get_memorial_notify_family( $memorial_id ),
        ];

        do_action( 'starter_shelter_memorial_created', $memorial_id, $donor_id, $input );
    }
}

/**
 * Get allocation label.
 *
 * @since 1.0.0
 *
 * @param string $allocation The allocation slug.
 * @return string The human-readable label.
 */
function get_allocation_label( string $allocation ): string {
    // Retired funds too: a past gift keeps its fund's name after the fund
    // leaves the donation form (#21).
    $allocations = \Starter_Shelter\Core\Allocations::known();

    if ( isset( $allocations[ $allocation ] ) ) {
        return $allocations[ $allocation ];
    }

    // Default labels.
    return match ( $allocation ) {
        'general-fund'      => __( 'General Fund', 'shelterkit-donations' ),
        'medical-care'      => __( 'Medical Care', 'shelterkit-donations' ),
        'food-supplies'     => __( 'Food & Supplies', 'shelterkit-donations' ),
        'facility'          => __( 'Facility Improvements', 'shelterkit-donations' ),
        'rescue-operations' => __( 'Rescue Operations', 'shelterkit-donations' ),
        default             => ucwords( str_replace( [ '-', '_' ], ' ', $allocation ) ),
    };
}

/**
 * Read a public query parameter.
 *
 * For the parameters a visitor's link carries: the Memorial Wall's search,
 * filters and page, the My Account pages' page numbers and year, and the
 * donation form's campaign. Each one chooses what a page shows and none
 * changes stored data, so there is no action for a nonce to protect. They
 * are also links visitors bookmark and share, and pages a page cache serves
 * to everyone, where a nonce would expire and break the link.
 *
 * The caller still validates the value for its purpose: an ID is cast and
 * looked up, a filter is matched against known values, and nothing read
 * here is printed back unescaped.
 *
 * @since 4.0.1
 *
 * @param string $key     Parameter name.
 * @param string $default What to return when the parameter is absent, or not a string.
 * @return string The value, unslashed and sanitised as text.
 */
function query_param( string $key, string $default = '' ): string {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only display parameter; see above.
    if ( ! isset( $_GET[ $key ] ) || ! is_string( $_GET[ $key ] ) ) {
        return $default;
    }

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a public, read-only display parameter; see above.
    return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
}

/**
 * A color chosen in a block attribute, as a CSS value.
 *
 * A palette color is stored as its slug and written as the palette's custom
 * property, so it follows the theme when the palette changes. A custom color
 * must be a hex color. The value goes into a style attribute, and neither
 * esc_attr() nor get_block_wrapper_attributes() stops a `;` from adding
 * declarations of its own.
 *
 * @since 4.1.0
 *
 * @param mixed $slug   Palette slug, as withColors() stores it.
 * @param mixed $custom Custom color.
 * @return string A CSS color, or '' when neither is a color.
 */
function block_color( $slug, $custom ): string {
    if ( is_string( $slug ) && '' !== $slug ) {
        $slug = _wp_to_kebab_case( $slug );
        if ( 1 === preg_match( '/^[a-z0-9-]+$/', $slug ) ) {
            return 'var(--wp--preset--color--' . $slug . ')';
        }
    }
    if ( is_string( $custom ) && 1 === preg_match( '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i', $custom ) ) {
        return $custom;
    }
    return '';
}

/**
 * The style that gives a block the accent chosen under Styles → Accent.
 *
 * Sets --sd-accent, which the block's stylesheet reads for its buttons,
 * selected options and highlights. With no accent chosen it sets nothing,
 * and the block keeps its own colors.
 *
 * @since 4.1.0
 *
 * @param array<string, mixed> $attributes Block attributes.
 * @return string A declaration ending in `;`, as get_block_wrapper_attributes()
 *                joins extra styles to its own with a bare space, or ''.
 */
function accent_style( array $attributes ): string {
    $color = block_color( $attributes['accentColor'] ?? null, $attributes['customAccentColor'] ?? null );
    return '' === $color ? '' : '--sd-accent:' . $color . ';';
}

/**
 * Resolve a campaign ID from `?campaign=<id>` in the current request.
 *
 * Returns 0 unless the query var is present AND resolves to a valid
 * `skdon_campaign` term — never trust the raw query string to flow into
 * input mappings unfiltered.
 *
 * Use this from form-block renderers to auto-tag conversions to the
 * originating campaign (campaign-card → /donate/?campaign={id} →
 * donation-form picks up the id without admin needing to wire the
 * block attribute per-page).
 *
 * @since 1.1.2
 *
 * @return int Validated term ID, or 0.
 */
function resolve_campaign_id_from_request(): int {
    return campaign_id( query_param( 'campaign' ) );
}

/**
 * A campaign's ID from a value a visitor sent, or 0 when it names none.
 *
 * Only a whole number naming a campaign counts. absint() made "-5"
 * campaign 5, a real and unrelated campaign (#89).
 *
 * @since 4.2.0
 *
 * @param mixed $raw The value, such as a link's `sd_campaign`.
 * @return int The campaign's term ID, or 0.
 */
function campaign_id( mixed $raw ): int {
    if ( ! is_scalar( $raw ) || ! preg_match( '/^\d+$/', trim( (string) $raw ) ) ) {
        return 0;
    }
    $term = get_term( (int) $raw, 'skdon_campaign' );
    return $term instanceof \WP_Term ? (int) $term->term_id : 0;
}

/**
 * Resolve the permalink of the admin-selected donation page.
 *
 * Empty string when no page is configured — callers should treat that
 * as "hide the CTA" rather than fall back to a guessed URL like the
 * previously-hardcoded /donate/, which 404s on sites that never created
 * such a page.
 *
 * @since 1.1.2
 *
 * @return string Permalink, or empty string when unset.
 */
function get_donation_page_url(): string {
    $page_id = (int) Settings::get( 'donation_page', 0 );
    if ( $page_id <= 0 ) {
        return '';
    }
    return (string) ( get_permalink( $page_id ) ?: '' );
}

/**
 * Resolve the permalink of the admin-selected membership page.
 *
 * With no page chosen, the membership product's own page, which shows the
 * same membership form. The renewal reminder links here (#90).
 *
 * @since 1.1.2
 * @since 4.2.0 Falls back to the membership product's page.
 *
 * @return string Permalink, or empty string when there is neither.
 */
function get_membership_page_url(): string {
    $page_id = (int) Settings::get( 'membership_page', 0 );
    $url     = $page_id > 0 ? get_permalink( $page_id ) : false;
    if ( ! $url ) {
        $product_id = (int) get_option( 'skdon_membership_product_id', 0 );
        $url        = $product_id > 0 && 'publish' === get_post_status( $product_id ) ? get_permalink( $product_id ) : false;
    }
    return (string) ( $url ?: '' );
}

/**
 * Neutralize a value for safe inclusion in a CSV cell (formula-injection
 * defense).
 *
 * Spreadsheet apps (Excel, Google Sheets, LibreOffice) execute a cell whose
 * text begins with `=`, `+`, `-`, `@`, tab, or carriage return as a formula.
 * A user-controlled value like `=HYPERLINK("//evil","x")` or `=WEBSERVICE(...)`
 * would therefore run when an admin opens an exported report. Prefixing such a
 * value with a single quote makes the spreadsheet treat the whole cell as
 * literal text. Genuine numbers (incl. signed/decimal) are left untouched so
 * numeric columns still import as numbers.
 *
 * @since 1.1.3
 *
 * @param mixed $value Cell value.
 * @return string Sanitized cell value.
 */
function esc_csv_field( $value ): string {
    $value = (string) $value;

    if ( '' === $value || is_numeric( $value ) ) {
        return $value;
    }

    if ( in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
        return "'" . $value;
    }

    return $value;
}

/**
 * Write one CSV row with every cell neutralized via {@see esc_csv_field()}.
 *
 * Drop-in replacement for fputcsv() on any export of user-influenced data.
 *
 * @since 1.1.3
 *
 * @param resource $handle Open file pointer (e.g. php://output).
 * @param array    $row    Row cells.
 * @return void
 */
function fputcsv_safe( $handle, array $row ): void {
    // Pass the field separator/enclosure/escape explicitly: PHP 8.4 deprecates
    // relying on fputcsv()'s default $escape, and routing every export through
    // this wrapper fixes that everywhere at once. "\\" preserves prior output.
    \fputcsv( $handle, array_map( __NAMESPACE__ . '\\esc_csv_field', $row ), ',', '"', '\\' );
}

/**
 * The shelter's registration number for a receipt.
 *
 * Reads the shared ShelterKit profile, falling back to this plugin's own
 * settings field for installs that filled that in before the profile existed.
 * Until 3.0.0 these templates read a `starter_shelter_ein` option that nothing
 * ever wrote, so every emailed annual statement printed the literal
 * "[EIN Number]" while the admin-printed receipt showed the real value.
 *
 * @since 3.0.0
 *
 * @return string Tax ID, or '' when the shelter has not recorded one.
 */
function starter_shelter_tax_id(): string {
    if ( class_exists( 'ShelterKit_Profile' ) ) {
        $from_profile = \ShelterKit_Profile::get( 'tax_id' );
        if ( '' !== $from_profile ) {
            return $from_profile;
        }
    }

    return (string) \Starter_Shelter\Admin\Settings::get( 'org_ein', '' );
}

/**
 * The shelter's name for a receipt or statement.
 *
 * Shared profile first, then this plugin's own legacy setting, then the site
 * title. Exists so the printed receipt and the emailed statement cannot
 * disagree about who the organisation is — before 3.0.0 they read different
 * keys and did.
 *
 * @since 3.0.0
 *
 * @return string Organisation name; never empty.
 */
function starter_shelter_org_name(): string {
    if ( class_exists( 'ShelterKit_Profile' ) ) {
        $name = \ShelterKit_Profile::get( 'name' );
        if ( '' !== $name ) {
            return $name;
        }
    }

    $legacy = (string) \Starter_Shelter\Admin\Settings::get( 'org_name', '' );

    return '' !== $legacy ? $legacy : (string) get_bloginfo( 'name' );
}
