<?php
/**
 * Memorial ability callbacks.
 *
 * @package Starter_Shelter
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Abilities\Memorials;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\{ Query, Entity_Hydrator, Record_Privacy };
use Starter_Shelter\Helpers;
use WP_Error;

/**
 * Create a new memorial tribute.
 *
 * @since 1.0.0
 *
 * @param array $input Memorial input data.
 * @return array|WP_Error Created memorial data or error.
 */
function create( array $input ): array|WP_Error {
    // Get or create donor.
    // Accept pre-resolved donor_id (from importers, sync) or resolve from email.
    if ( ! empty( $input['donor_id'] ) ) {
        $donor_id = (int) $input['donor_id'];
    } else {
        $donor_id = Helpers\get_or_create_donor(
            $input['donor_email'] ?? '',
            $input['donor_name'] ?? ''
        );
        if ( is_wp_error( $donor_id ) ) {
            return $donor_id;
        }
    }

    // Use provided date or current time. Canonical input key is
    // `donation_date`; `date` accepted as legacy input for callers that
    // haven't migrated yet (CC-2 read-both, write-canonical).
    $memorial_date = $input['donation_date'] ?? $input['date'] ?? wp_date( 'Y-m-d H:i:s' );

    // Denormalized donor name for the wall + search. This is a
    // per-tribute copy, so prefer the name supplied for THIS memorial
    // (the form's "Your Name" field). get_or_create_donor intentionally
    // does NOT overwrite an existing donor's canonical _skdon_display_name,
    // so a returning email would otherwise show the stored donor name
    // instead of what the giver typed here. Fall back to the donor
    // record only when no name was supplied.
    $donor_display_name = '';
    if ( ! ( $input['is_anonymous'] ?? false ) ) {
        $supplied = trim( (string) ( $input['donor_name'] ?? '' ) );
        $donor_display_name = '' !== $supplied
            ? \Starter_Shelter\Admin\Shared\Donor_Lookup::sanitize_display_name( $supplied )
            : ( get_post_meta( $donor_id, '_skdon_display_name', true ) ?: get_the_title( $donor_id ) );
    }

    // Create memorial post.
    $memorial_id = wp_insert_post( [
        'post_type'   => 'skdon_memorial',
        'post_title'  => $input['honoree_name'],
        'post_status' => 'publish',
        'post_date'   => $memorial_date,
        'meta_input'  => [
            '_skdon_donor_id'           => $donor_id,
            '_skdon_donor_display_name' => $donor_display_name,
            '_skdon_honoree_name'       => $input['honoree_name'],
            '_skdon_memorial_type'      => Helpers\normalize_memorial_type( (string) ( $input['memorial_type'] ?? '' ) ),
            '_skdon_dedication_type'    => 'honor' === ( $input['dedication_type'] ?? 'memory' ) ? 'honor' : 'memory',
            '_skdon_pet_species'        => $input['pet_species'] ?? '',
            '_skdon_tribute_message'    => $input['tribute_message'] ?? '',
            '_skdon_amount'             => (float) ( $input['amount'] ?? 0 ),
            '_skdon_wc_order_id'        => $input['order_id'] ?? 0,
            '_skdon_is_anonymous'       => $input['is_anonymous'] ?? false,
            '_skdon_donation_date'      => $memorial_date,
            // notify_family persisted as 5 flat keys (canonical, CC-2).
            // Input arrives nested from products.json composite mapping.
            '_skdon_notify_family_enabled'   => (bool) ( $input['notify_family']['enabled'] ?? false ),
            '_skdon_notify_family_name'      => (string) ( $input['notify_family']['name'] ?? '' ),
            '_skdon_notify_family_email'     => (string) ( $input['notify_family']['email'] ?? '' ),
            '_skdon_notify_family_address'   => (string) ( $input['notify_family']['address'] ?? '' ),
            '_skdon_notify_family_send_card' => (bool) ( $input['notify_family']['send_card'] ?? false ),
        ],
    ], true );

    if ( is_wp_error( $memorial_id ) ) {
        return $memorial_id;
    }

    // Handle photo attachment.
    if ( ! empty( $input['photo_id'] ) ) {
        update_post_meta( $memorial_id, '_skdon_photo_id', (int) $input['photo_id'] );
    }

    // Assign the campaign term (if any) so the memorial counts toward a
    // campaign and the association survives an export/import round trip.
    // Mirrors the donation and membership create abilities.
    if ( ! empty( $input['campaign_id'] ) ) {
        wp_set_object_terms( $memorial_id, [ (int) $input['campaign_id'] ], 'skdon_campaign' );
    }

    // Run shared post-processing (year taxonomy, lifetime giving, emails).
    Helpers\process_memorial_save( $memorial_id, [
        'is_new'        => true,
        'import_source' => 'ability_create',
    ] );

    return [
        'memorial_id'  => $memorial_id,
        'donor_id'     => $donor_id,
        'honoree_name' => $input['honoree_name'],
        'permalink'    => get_permalink( $memorial_id ),
        'status'       => 'created',
    ];
}

/**
 * List memorials with filtering.
 *
 * @since 1.0.0
 *
 * @param array $input Filter and pagination options.
 * @return array Paginated memorial list.
 */
function list_memorials( array $input = [] ): array {
    // The ability is public, for the Memorial Wall. Filtering by donor would
    // link a donor's anonymous memorials to their named ones (an anonymity
    // bypass, like searching donor names), so it is for administrators only.
    $private = Record_Privacy::can_see_private();

    $query = Query::for( 'skdon_memorial' )
        ->withPermalinks()
        ->where( 'donor_id', $private ? ( $input['donor_id'] ?? null ) : null )
        ->whereInTaxonomy( 'skdon_campaign', $input['campaign_id'] ?? null )
        // Public wall search targets the honoree only. Searching donor_display_name
        // would match the real name even on memorials shown as "Anonymous Donor",
        // letting a visitor confirm an anonymous gift — an anonymity bypass. Donors
        // find their own (incl. anonymous) memorials privately via My Account.
        ->searchMultiple( [ 'honoree_name' ], $input['search'] ?? null )
        ->orderBy( 'donation_date', 'DESC' );

    $type = $input['type'] ?? null;
    if ( $type && 'all' !== $type ) {
        $query->where( 'memorial_type', $type );
    }

    // Dedication occasion (memory / honor) — orthogonal to memorial_type.
    // Use whereDefaulted so the 'memory' filter also matches legacy rows
    // with an empty/missing _skdon_dedication_type, which display as
    // "In Memory Of" via normalize_dedication_type's default.
    $dedication = $input['dedication'] ?? null;
    if ( $dedication && 'all' !== $dedication ) {
        $query->whereDefaulted( 'dedication_type', $dedication, 'memory' );
    }

    if ( ! empty( $input['year'] ) ) {
        $query->whereInTaxonomy( 'skdon_memorial_year', (string) $input['year'], 'slug' );
    }

    $result = $query->paginate(
        max( 1, (int) ( $input['page'] ?? 1 ) ),
        max( 1, (int) ( $input['per_page'] ?? 12 ) )
    );

    // Anyone else sees each memorial's public fields only: the record also
    // holds the family's email and address, the donor and the amount.
    if ( ! $private ) {
        $result['items'] = array_map( [ Record_Privacy::class, 'public_memorial' ], $result['items'] ?? [] );
    }

    return $result;
}

/**
 * Get a memorial by ID.
 *
 * @since 1.0.0
 *
 * @param array $input Input with memorial_id.
 * @return array|WP_Error Memorial data or error.
 */
function get( array $input ): array|WP_Error {
    $memorial_id = (int) $input['memorial_id'];
    $private     = Record_Privacy::can_see_private();

    // The ability is public: anyone else may read a published memorial only.
    // A draft, private, trashed or refunded one answers as if it didn't
    // exist, so the answer can't confirm an ID either.
    $result = $private || Record_Privacy::is_public_memorial( $memorial_id )
        ? Entity_Hydrator::get( 'skdon_memorial', $memorial_id )
        : null;

    if ( ! $result ) {
        return new WP_Error(
            'memorial_not_found',
            __( 'Memorial not found.', 'shelterkit-donations' ),
            [ 'status' => 404 ]
        );
    }

    // Add permalink.
    $result['permalink'] = get_permalink( $memorial_id );

    return $private ? $result : Record_Privacy::public_memorial( $result );
}
