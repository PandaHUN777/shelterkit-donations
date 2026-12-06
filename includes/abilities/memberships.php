<?php
/**
 * Membership ability callbacks.
 *
 * @package Starter_Shelter
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Abilities\Memberships;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\{ Query, Entity_Hydrator, Membership_Length };
use Starter_Shelter\Helpers;
use WP_Error;

/**
 * Create a new membership.
 *
 * @since 1.0.0
 *
 * @param array $input Membership input data.
 * @return array|WP_Error Created membership data or error.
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

    // Determine membership amount from tier if not provided. The schema
    // marks `tier` as required, so this fallback is normally dead code;
    // use a real tier slug here ('friend' was previously a donor-
    // recognition label from Helpers, not a valid membership tier).
    $tier   = $input['tier'] ?? 'single';
    $type   = $input['membership_type'] ?? 'individual';
    $amount = $input['amount'] ?? Helpers\get_tier_amount( $tier, $type );

    // The day it starts: the start date given (an import), the day it was
    // paid, or today. Read in the site's time zone: a local day (#62).
    // The import's start_date and end_date used to be dropped, so every
    // imported membership started on the day of the import (#99).
    $given_start = isset( $input['start_date'] ) ? Helpers\local_date( (string) $input['start_date'] ) : null;
    $paid        = isset( $input['date'] ) ? Helpers\local_date( (string) $input['date'] ) : null;
    $start       = $given_start ?? $paid ?? Helpers\local_date( 'now' );
    $start_date  = $start->format( 'Y-m-d' );

    // The end date given, such as 9999-12-31 in an export of memberships
    // that don't expire, or as long as Settings → General says (#99).
    $given_end = isset( $input['end_date'] ) ? Helpers\local_date( (string) $input['end_date'] ) : null;
    $end_date  = $given_end ? $given_end->format( 'Y-m-d' ) : Membership_Length::end_date( $start );

    // For display in title, use the year from start date.
    $start_year = $start->format( 'Y' );

    // Create membership post. The pre-resolved donor_id path (importers,
    // sync) may supply neither donor_name nor donor_email, so fall back
    // to the donor record's title for the label.
    $donor_label = $input['donor_name'] ?? $input['donor_email'] ?? get_the_title( $donor_id );
    $membership_id = wp_insert_post( [
        'post_type'   => 'skdon_membership',
        'post_title'  => sprintf(
            '%s - %s (%s)',
            $donor_label,
            Helpers\get_tier_label( $tier, $type ),
            $start_year
        ),
        'post_status' => 'publish',
        'post_date'   => $input['date'] ?? ( $given_start ? $start_date . ' 00:00:00' : current_time( 'mysql' ) ),
        'meta_input'  => [
            '_skdon_donor_id'        => $donor_id,
            '_skdon_tier'            => $tier,
            '_skdon_membership_type' => $type,
            '_skdon_amount'          => (float) $amount,
            '_skdon_start_date'      => $start_date,
            '_skdon_end_date'        => $end_date,
            '_skdon_wc_order_id'     => $input['order_id'] ?? 0,
            '_skdon_auto_renew'      => $input['auto_renew'] ?? false,
            '_skdon_is_anonymous'    => (bool) ( $input['is_anonymous'] ?? false ),
        ],
    ], true );

    if ( is_wp_error( $membership_id ) ) {
        return $membership_id;
    }

    // Handle business-specific fields.
    if ( 'business' === $type ) {
        if ( ! empty( $input['business_name'] ) ) {
            update_post_meta( $membership_id, '_skdon_business_name', $input['business_name'] );
        }
        if ( ! empty( $input['logo_attachment_id'] ) ) {
            update_post_meta( $membership_id, '_skdon_logo_attachment_id', $input['logo_attachment_id'] );
        }
    }

    // Attach the campaign term (if any) so this membership counts toward
    // a `membership_drive`-type campaign's progress. Mirrors the
    // corresponding line in includes/abilities/donations.php.
    if ( ! empty( $input['campaign_id'] ) ) {
        wp_set_object_terms( $membership_id, [ (int) $input['campaign_id'] ], 'skdon_campaign' );
    }

    // Update donor lifetime giving.
    Helpers\update_donor_lifetime_giving( $donor_id, (float) $amount );

    do_action( 'starter_shelter_membership_created', $membership_id, $donor_id, $input );

    // A membership that doesn't expire replaces the member's earlier one of
    // the same type (#99).
    if ( Membership_Length::never_ends( $end_date ) ) {
        Membership_Length::replace_older( $donor_id, $type );
    }

    return [
        'membership_id'   => $membership_id,
        'donor_id'        => $donor_id,
        'tier'            => $tier,
        'tier_label'      => Helpers\get_tier_label( $tier, $type ),
        'start_date'      => $start_date,
        'end_date'        => $end_date,
        'benefits'        => Helpers\get_tier_benefits( $tier, $type ),
        'status'          => 'active',
    ];
}

/**
 * Renew an existing membership.
 *
 * @since 1.0.0
 *
 * @param array $input Renewal input data.
 * @return array|WP_Error Renewal result or error.
 */
function renew( array $input ): array|WP_Error {
    $membership_id = $input['membership_id'] ?? 0;
    $membership    = Entity_Hydrator::get( 'skdon_membership', $membership_id );

    if ( ! $membership ) {
        return new WP_Error(
            'membership_not_found',
            __( 'Membership not found.', 'shelterkit-donations' ),
            [ 'status' => 404 ]
        );
    }

    // Calculate new end date.
    $current_end = $membership['end_date'] ?? wp_date( 'Y-m-d' );

    // Nothing to renew, and a year on from 9999-12-31 is a year MySQL reads
    // as no date at all (#99).
    if ( Membership_Length::never_ends( (string) $current_end ) ) {
        return new WP_Error(
            'membership_does_not_expire',
            __( 'This membership doesn\'t expire, so it can\'t be renewed.', 'shelterkit-donations' ),
            [ 'status' => 400 ]
        );
    }

    // If membership is still active, extend from current end date.
    // If expired, extend from today.
    if ( Helpers\is_membership_active( $current_end ) ) {
        $new_end = Helpers\local_date( (string) $current_end )?->modify( '+1 year' )->format( 'Y-m-d' ) ?? wp_date( 'Y-m-d', strtotime( '+1 year' ) );
    } else {
        $new_end = wp_date( 'Y-m-d', strtotime( '+1 year' ) );
    }

    // Get renewal tier (may be different from original).
    $tier = $input['tier'] ?? $membership['tier'];
    $type = $membership['membership_type'];

    // Determine amount.
    $amount = $input['amount'] ?? Helpers\get_tier_amount( $tier, $type );

    // Update membership.
    update_post_meta( $membership_id, '_skdon_end_date', $new_end );
    update_post_meta( $membership_id, '_skdon_tier', $tier );

    // Record the renewal order.
    if ( ! empty( $input['order_id'] ) ) {
        $renewals = get_post_meta( $membership_id, '_skdon_renewal_orders', true ) ?: [];
        $renewals[] = [
            'order_id' => $input['order_id'],
            'date'     => wp_date( 'Y-m-d H:i:s' ),
            'amount'   => $amount,
        ];
        update_post_meta( $membership_id, '_skdon_renewal_orders', $renewals );
    }

    // Update donor lifetime giving.
    $donor_id = $membership['donor_id'];
    Helpers\update_donor_lifetime_giving( $donor_id, (float) $amount );

    do_action( 'starter_shelter_membership_renewed', $membership_id, $donor_id, $input );

    return [
        'membership_id' => $membership_id,
        'donor_id'      => $donor_id,
        'tier'          => $tier,
        'tier_label'    => Helpers\get_tier_label( $tier, (string) $type ),
        'new_end_date'  => $new_end,
        'status'        => 'active',
    ];
}

/**
 * Get membership status.
 *
 * @since 1.0.0
 *
 * @param array $input Input with membership_id or donor_id.
 * @return array|WP_Error Membership status or error.
 */
function get_status( array $input ): array|WP_Error {
    // Get by membership ID.
    if ( ! empty( $input['membership_id'] ) ) {
        $membership = Entity_Hydrator::get( 'skdon_membership', $input['membership_id'] );

        if ( ! $membership ) {
            return new WP_Error(
                'membership_not_found',
                __( 'Membership not found.', 'shelterkit-donations' ),
                [ 'status' => 404 ]
            );
        }

        return $membership;
    }

    // Get by donor ID (most recent active membership).
    if ( ! empty( $input['donor_id'] ) ) {
        $membership = Query::for( 'skdon_membership' )
            ->where( 'donor_id', $input['donor_id'] )
            ->orderBy( 'end_date', 'DESC' )
            ->first();

        if ( ! $membership ) {
            return [
                'has_membership' => false,
                'status'         => 'none',
                'donor_id'       => $input['donor_id'],
            ];
        }

        return array_merge( $membership, [
            'has_membership' => true,
            'status'         => $membership['is_active'] ? 'active' : 'expired',
        ] );
    }

    return new WP_Error(
        'invalid_input',
        __( 'Either membership_id or donor_id is required.', 'shelterkit-donations' ),
        [ 'status' => 400 ]
    );
}

/**
 * List memberships with filtering.
 *
 * @since 1.0.0
 *
 * @param array $input Filter and pagination options.
 * @return array Paginated membership list.
 */
function list_memberships( array $input = [] ): array {
    $query = Query::for( 'skdon_membership' )
        ->where( 'donor_id', $input['donor_id'] ?? null )
        ->where( 'tier', $input['tier'] ?? null )
        ->where( 'membership_type', $input['membership_type'] ?? null )
        ->whereInTaxonomy( 'skdon_campaign', $input['campaign_id'] ?? null )
        ->orderBy( 'end_date', 'DESC' );

    // Filter by status (active/expired/expiring).
    $status = $input['status'] ?? null;
    if ( 'active' === $status ) {
        $query->whereCompare( 'end_date', wp_date( 'Y-m-d' ), '>=', 'DATE' );
    } elseif ( 'expired' === $status ) {
        $query->whereCompare( 'end_date', wp_date( 'Y-m-d' ), '<', 'DATE' );
    } elseif ( 'expiring' === $status ) {
        $today     = wp_date( 'Y-m-d' );
        $in30days  = wp_date( 'Y-m-d', strtotime( '+30 days' ) );
        $query->whereDateBetween( 'end_date', $today, $in30days );
    }

    return $query->paginate( $input['page'] ?? 1, $input['per_page'] ?? 10 );
}

/**
 * List active business members with an approved logo.
 *
 * Powers the public business-member slideshow block. Eligibility:
 * membership_type=business AND logo_status=approved AND still active
 * (end_date >= today). Only entries with a resolvable logo URL are
 * returned, sorted alphabetically by business name (in PHP, to avoid a
 * meta-orderby that would drop rows missing the sort key).
 *
 * @since 2.2.0
 *
 * @param array $input Optional. `limit` (default 50).
 * @return array{items: array<int, array>, total: int}
 */
function business_directory( array $input = [] ): array {
    $limit = max( 1, min( 200, (int) ( $input['limit'] ?? 50 ) ) );

    $result = Query::for( 'skdon_membership' )
        ->where( 'membership_type', 'business' )
        ->where( 'logo_status', 'approved' )
        ->whereCompare( 'end_date', wp_date( 'Y-m-d' ), '>=', 'DATE' )
        ->orderBy( 'start_date', 'DESC' )
        ->paginate( 1, $limit );

    $items = array_values( array_filter(
        $result['items'] ?? [],
        // Need a resolvable logo, and honor the member's public-recognition
        // opt-out (is_anonymous) — same as recognition_wall(), so an opted-out
        // business isn't exposed in the public directory.
        static fn ( array $m ): bool => ! empty( $m['logo_url'] ) && empty( $m['is_anonymous'] )
    ) );

    usort(
        $items,
        static fn ( array $a, array $b ): int => strcasecmp(
            (string) ( $a['business_name'] ?? '' ),
            (string) ( $b['business_name'] ?? '' )
        )
    );

    return [
        'items' => $items,
        'total' => count( $items ),
    ];
}

/**
 * Active members for the public tiered recognition wall.
 *
 * Eligibility: active (end_date >= today) AND not opted out
 * (is_anonymous falsy). Each item carries a resolved display name
 * (business name for business members, otherwise the donor's display
 * name) and tier_rank (the tier's dollar amount) so the block can group
 * by tier and order tiers highest-first. Sorted by tier_rank DESC then
 * display name; grouping into tier sections is left to the renderer.
 *
 * @since 2.2.0
 *
 * @param array $input Optional. `limit` (default 200).
 * @return array{items: array<int, array>, total: int}
 */
function recognition_wall( array $input = [] ): array {
    $limit = max( 1, min( 500, (int) ( $input['limit'] ?? 200 ) ) );

    $result = Query::for( 'skdon_membership' )
        ->whereCompare( 'end_date', wp_date( 'Y-m-d' ), '>=', 'DATE' )
        ->orderBy( 'start_date', 'DESC' )
        ->paginate( 1, $limit );

    $items = [];
    foreach ( $result['items'] ?? [] as $m ) {
        if ( ! empty( $m['is_anonymous'] ) ) {
            continue; // Honor the member's opt-out.
        }

        $type        = (string) ( $m['membership_type'] ?? 'individual' );
        $tier        = (string) ( $m['tier'] ?? '' );
        $is_business = 'business' === $type;
        $donor_id    = (int) ( $m['donor_id'] ?? 0 );

        $display = $is_business ? (string) ( $m['business_name'] ?? '' ) : '';
        if ( '' === trim( $display ) ) {
            $display = (string) ( get_post_meta( $donor_id, '_skdon_display_name', true ) ?: get_the_title( $donor_id ) );
        }
        if ( '' === trim( $display ) ) {
            continue; // Nothing to recognize.
        }

        $items[] = [
            'id'               => (int) ( $m['id'] ?? 0 ),
            'display_name'     => $display,
            'membership_type'  => $type,
            'tier'             => $tier,
            'tier_label'       => (string) ( $m['tier_label'] ?? Helpers\get_tier_label( $tier, $type ) ),
            'tier_rank'        => Helpers\get_tier_amount( $tier, $type ),
            'logo_url'         => $is_business ? (string) ( $m['logo_url'] ?? '' ) : '',
            'business_website' => $is_business ? (string) ( $m['business_website'] ?? '' ) : '',
        ];
    }

    usort(
        $items,
        static function ( array $a, array $b ): int {
            if ( $a['tier_rank'] !== $b['tier_rank'] ) {
                return $b['tier_rank'] <=> $a['tier_rank']; // Highest tier first.
            }
            return strcasecmp( $a['display_name'], $b['display_name'] );
        }
    );

    return [
        'items' => $items,
        'total' => count( $items ),
    ];
}

/**
 * Cancel an active membership.
 *
 * @since 1.0.0
 *
 * @param array $input {
 *     Cancel membership input.
 *
 *     @type int    $membership_id Required. The membership post ID.
 *     @type string $reason        Optional. Cancellation reason.
 * }
 * @return array|WP_Error Cancellation result or error.
 */
function cancel( array $input ): array|WP_Error {
    $membership_id = $input['membership_id'] ?? 0;

    if ( ! $membership_id ) {
        return new WP_Error(
            'missing_membership_id',
            __( 'Membership ID is required.', 'shelterkit-donations' )
        );
    }

    // Verify the membership exists.
    $membership = Entity_Hydrator::get( 'skdon_membership', $membership_id );
    if ( ! $membership ) {
        return new WP_Error(
            'membership_not_found',
            __( 'Membership not found.', 'shelterkit-donations' )
        );
    }

    // Check if already cancelled or expired.
    $current_status = $membership['status'] ?? '';
    if ( 'cancelled' === $current_status ) {
        return new WP_Error(
            'already_cancelled',
            __( 'This membership is already cancelled.', 'shelterkit-donations' )
        );
    }

    $cancelled_at = wp_date( 'Y-m-d H:i:s' );

    // Update the membership status.
    update_post_meta( $membership_id, '_skdon_status', 'cancelled' );
    update_post_meta( $membership_id, '_skdon_cancelled_at', $cancelled_at );

    // Store cancellation reason if provided.
    if ( ! empty( $input['reason'] ) ) {
        update_post_meta( $membership_id, '_skdon_cancellation_reason', sanitize_textarea_field( $input['reason'] ) );
    }

    // Clear the end date to stop renewal reminders.
    update_post_meta( $membership_id, '_skdon_end_date', '' );

    // Update donor's active membership status if this was their current membership.
    $donor_id = $membership['donor_id'] ?? 0;
    if ( $donor_id ) {
        $current_membership_id = (int) get_post_meta( $donor_id, '_skdon_current_membership_id', true );
        if ( $current_membership_id === $membership_id ) {
            delete_post_meta( $donor_id, '_skdon_current_membership_id' );
            update_post_meta( $donor_id, '_skdon_is_member', false );
        }
    }

    /**
     * Fires after a membership is cancelled.
     *
     * @since 1.0.0
     *
     * @param int    $membership_id The cancelled membership ID.
     * @param array  $membership    The membership data before cancellation.
     * @param string $reason        The cancellation reason.
     */
    do_action( 'starter_shelter_membership_cancelled', $membership_id, $membership, $input['reason'] ?? '' );

    return [
        'membership_id' => $membership_id,
        'status'        => 'cancelled',
        'cancelled_at'  => $cancelled_at,
    ];
}
