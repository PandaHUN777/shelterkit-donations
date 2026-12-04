<?php
/**
 * Donation ability callbacks.
 *
 * @package Starter_Shelter
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Abilities\Donations;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\{ Query, Entity_Hydrator };
use Starter_Shelter\Helpers;
use WP_Error;

/**
 * Create a new donation.
 *
 * @since 1.0.0
 *
 * @param array $input Donation input data.
 * @return array|WP_Error Created donation data or error.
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
    $donation_date = $input['donation_date'] ?? $input['date'] ?? wp_date( 'Y-m-d H:i:s' );
    $display_date = Helpers\local_date( (string) $donation_date )?->format( 'Y-m-d' ) ?? wp_date( 'Y-m-d' );

    // Create donation post. The pre-resolved donor_id path (importers,
    // sync) may supply neither donor_name nor donor_email, so fall back
    // to the donor record's title for the label.
    $donor_label = $input['donor_name'] ?? $input['donor_email'] ?? get_the_title( $donor_id );
    $meta        = [
        '_skdon_donor_id'      => $donor_id,
        '_skdon_amount'        => (float) $input['amount'],
        '_skdon_wc_order_id'   => $input['order_id'] ?? 0,
        '_skdon_allocation'    => $input['allocation'] ?? 'general-fund',
        '_skdon_is_anonymous'  => $input['is_anonymous'] ?? false,
        '_skdon_dedication'    => $input['dedication'] ?? '',
        '_skdon_donation_date' => $donation_date,
    ];
    // The gift's reference in the system it came from (CSV import, #78).
    if ( '' !== (string) ( $input['transaction_id'] ?? '' ) ) {
        $meta['_skdon_transaction_id'] = (string) $input['transaction_id'];
    }
    $donation_id = wp_insert_post( [
        'post_type'   => 'skdon_donation',
        'post_title'  => sprintf( '%s - %s', $donor_label, $display_date ),
        'post_status' => 'publish',
        'post_date'   => $donation_date,
        'meta_input'  => $meta,
    ], true );

    if ( is_wp_error( $donation_id ) ) {
        return $donation_id;
    }

    // Assign campaign if specified.
    if ( ! empty( $input['campaign_id'] ) ) {
        wp_set_object_terms( $donation_id, [ (int) $input['campaign_id'] ], 'skdon_campaign' );
    }

    // Update donor lifetime giving.
    Helpers\update_donor_lifetime_giving( $donor_id, (float) $input['amount'] );

    do_action( 'starter_shelter_donation_created', $donation_id, $donor_id, $input );

    return [
        'donation_id' => $donation_id,
        'donor_id'    => $donor_id,
        'status'      => 'created',
    ];
}

/**
 * Get a donation by ID.
 *
 * @since 1.0.0
 *
 * @param array $input Input with donation_id.
 * @return array|WP_Error Donation data or error.
 */
function get( array $input ): array|WP_Error {
    $result = Entity_Hydrator::get( 'skdon_donation', $input['donation_id'] );

    if ( ! $result ) {
        return new WP_Error(
            'donation_not_found',
            __( 'Donation not found.', 'shelterkit-donations' ),
            [ 'status' => 404 ]
        );
    }

    return $result;
}

/**
 * List donations with filtering.
 *
 * @since 1.0.0
 *
 * @param array $input Filter and pagination options.
 * @return array Paginated donation list.
 */
function list_donations( array $input = [] ): array {
    return Query::for( 'skdon_donation' )
        ->where( 'donor_id', $input['donor_id'] ?? null )
        ->where( 'allocation', $input['allocation'] ?? null )
        ->whereDateBetween(
            'donation_date',
            $input['date_from'] ?? null,
            $input['date_to'] ?? null
        )
        ->whereInTaxonomy( 'skdon_campaign', $input['campaign_id'] ?? null )
        ->orderBy( 'donation_date', 'DESC' )
        ->paginate( $input['page'] ?? 1, $input['per_page'] ?? 10 );
}

/**
 * Get donation statistics.
 *
 * @since 1.0.0
 *
 * @param array $input Period and filter options.
 * @return array Statistics data.
 */
function get_stats( array $input = [] ): array {
    $range = Helpers\get_date_range_for_period(
        $input['period'] ?? 'fiscal_year',
        null,
        $input['fiscal_year'] ?? null
    );
    $campaign_id = (int) ( $input['campaign_id'] ?? 0 );

    global $wpdb;

    // Optional skdon_campaign tax_query join. Built once and spliced into
    // both queries below. We can't express this with Query::for because
    // get_stats relies on raw SUM/COUNT aggregates the builder doesn't
    // emit.
    $campaign_join  = '';
    $campaign_where = '';
    $campaign_args  = [];
    if ( $campaign_id > 0 ) {
        $campaign_join  = " INNER JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id"
                        . " INNER JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = 'skdon_campaign'";
        $campaign_where = ' AND tt.term_id = %d';
        $campaign_args  = [ $campaign_id ];
    }

    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $campaign_join is built only from $wpdb->term_relationships/$wpdb->term_taxonomy table names and a hardcoded taxonomy; all user values are prepared with %d/%s.
    $stats = $wpdb->get_row( $wpdb->prepare(
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the only interpolated parts are $wpdb table properties and a generated %d placeholder list; every user value is bound through $wpdb->prepare().
        "SELECT
            COUNT(*) as donation_count,
            COALESCE(SUM(pm_amount.meta_value + 0), 0) as total_amount,
            COUNT(DISTINCT pm_donor.meta_value) as donor_count
        FROM {$wpdb->posts} p
        INNER JOIN {$wpdb->postmeta} pm_amount ON p.ID = pm_amount.post_id AND pm_amount.meta_key = '_skdon_amount'
        INNER JOIN {$wpdb->postmeta} pm_donor ON p.ID = pm_donor.post_id AND pm_donor.meta_key = '_skdon_donor_id'
        INNER JOIN {$wpdb->postmeta} pm_date ON p.ID = pm_date.post_id AND pm_date.meta_key = '_skdon_donation_date'
        {$campaign_join}
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
        AND pm_date.meta_value BETWEEN %s AND %s
        {$campaign_where}",
        $range['start'],
        $range['end'],
        ...$campaign_args
    ) );

    // Per-allocation breakdown for the "By Allocation" report table.
    // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $campaign_join is built only from $wpdb->term_relationships/$wpdb->term_taxonomy table names and a hardcoded taxonomy; all user values are prepared with %d/%s.
    $allocation_rows = $wpdb->get_results( $wpdb->prepare(
        "SELECT
            COALESCE(pm_alloc.meta_value, 'general-fund') as allocation,
            COUNT(*) as count,
            COALESCE(SUM(pm_amount.meta_value + 0), 0) as total
        FROM {$wpdb->posts} p
        INNER JOIN {$wpdb->postmeta} pm_amount ON p.ID = pm_amount.post_id AND pm_amount.meta_key = '_skdon_amount'
        INNER JOIN {$wpdb->postmeta} pm_date ON p.ID = pm_date.post_id AND pm_date.meta_key = '_skdon_donation_date'
        LEFT JOIN {$wpdb->postmeta} pm_alloc ON p.ID = pm_alloc.post_id AND pm_alloc.meta_key = '_skdon_allocation'
        {$campaign_join}
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
        AND pm_date.meta_value BETWEEN %s AND %s
        {$campaign_where}
        GROUP BY allocation",
        $range['start'],
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $range['end'],
        ...$campaign_args
    ) );

    $by_allocation = [];
    foreach ( $allocation_rows as $row ) {
        $by_allocation[ (string) $row->allocation ] = [
            'count' => (int) $row->count,
            'total' => (float) $row->total,
        ];
    }

    $total  = (float) $stats->total_amount;
    $count  = (int) $stats->donation_count;
    $donors = (int) $stats->donor_count;

    return [
        'total_amount'    => $total,
        'total_formatted' => Helpers\format_currency( $total ),
        'donation_count'  => $count,
        'donor_count'     => $donors,
        'average_amount'  => $count > 0 ? round( $total / $count, 2 ) : 0,
        'by_allocation'   => $by_allocation,
        'period'          => $input['period'] ?? 'fiscal_year',
        'date_range'      => $range,
    ];
}
