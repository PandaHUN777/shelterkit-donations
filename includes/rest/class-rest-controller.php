<?php
/**
 * REST API Controller for ShelterKit Donations.
 *
 * Provides additional REST endpoints beyond auto-generated ability endpoints.
 *
 * @package Starter_Shelter
 * @subpackage REST
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\REST;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\{ Config, Entity_Hydrator, Query, Record_Privacy };
use Starter_Shelter\Helpers;
use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Register REST API routes.
 *
 * @since 1.0.0
 */
function register_routes(): void {
    $namespace = 'shelter-donations/v1';

    // Campaign endpoints.
    register_rest_route( $namespace, '/campaigns', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_campaigns',
            'permission_callback' => '__return_true',
        ],
    ] );

    register_rest_route( $namespace, '/campaign/(?P<id>\d+)', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_campaign',
            'permission_callback' => '__return_true',
            'args'                => [
                'id' => [
                    'required'          => true,
                    'validate_callback' => fn( $param ) => is_numeric( $param ),
                ],
            ],
        ],
    ] );

    // Donor portal endpoints.
    register_rest_route( $namespace, '/donor/me', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_current_donor',
            'permission_callback' => 'is_user_logged_in',
        ],
    ] );

    register_rest_route( $namespace, '/donor/me/summary', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_donor_summary',
            'permission_callback' => 'is_user_logged_in',
        ],
    ] );

    register_rest_route( $namespace, '/donor/me/donations', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_donor_donations',
            'permission_callback' => 'is_user_logged_in',
            'args'                => get_pagination_args(),
        ],
    ] );

    register_rest_route( $namespace, '/donor/me/memberships', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_donor_memberships',
            'permission_callback' => 'is_user_logged_in',
        ],
    ] );

    register_rest_route( $namespace, '/donor/me/memorials', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_donor_memorials',
            'permission_callback' => 'is_user_logged_in',
            'args'                => get_pagination_args(),
        ],
    ] );

    register_rest_route( $namespace, '/donor/me/statement/(?P<year>\d{4})', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_annual_statement',
            'permission_callback' => 'is_user_logged_in',
            'args'                => [
                'year' => [
                    'required'          => true,
                    'validate_callback' => fn( $param ) => is_numeric( $param ) && $param >= 2000 && $param <= (int) wp_date( 'Y' ),
                ],
            ],
        ],
    ] );

    // Public stats endpoint.
    // INTENTIONALLY PUBLIC: Returns aggregate donation totals and donor
    // counts for use in public-facing blocks (campaign progress, donor
    // stats widget). No individual donor/donation data is exposed —
    // only aggregate sums and counts. This supports nonprofit
    // transparency and fundraising campaign displays.
    register_rest_route( $namespace, '/stats', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_public_stats',
            'permission_callback' => '__return_true',
            'args'                => [
                'period' => [
                    'default'           => 'all_time',
                    'enum'              => [ 'all_time', 'this_year', 'this_month', 'fiscal_year' ],
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ],
    ] );

    // Allocation options endpoint.
    register_rest_route( $namespace, '/allocations', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_allocations',
            'permission_callback' => '__return_true',
        ],
    ] );

    // Membership tiers endpoint.
    register_rest_route( $namespace, '/tiers', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_tiers',
            'permission_callback' => '__return_true',
            'args'                => [
                'type' => [
                    'default'           => 'individual',
                    'enum'              => [ 'individual', 'business' ],
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ],
    ] );

    // Donor find-or-create (admin only, for memorial panel quick-create).
    register_rest_route( $namespace, '/donors/find-or-create', [
        [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => __NAMESPACE__ . '\\find_or_create_donor',
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
            'args'                => [
                'display_name' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'email' => [
                    'default'           => '',
                    'sanitize_callback' => 'sanitize_email',
                ],
            ],
        ],
    ] );

    // Public memorials endpoint (for memorial wall).
    register_rest_route( $namespace, '/memorials', [
        [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => __NAMESPACE__ . '\\get_public_memorials',
            'permission_callback' => '__return_true',
            'args'                => array_merge(
                get_pagination_args(),
                [
                    'type' => [
                        'default'           => 'all',
                        'enum'              => [ 'all', 'human', 'pet' ],
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'year' => [
                        'default'           => '',
                        'sanitize_callback' => 'absint',
                    ],
                    'search' => [
                        'default'           => '',
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ]
            ),
        ],
    ] );
}

/**
 * Get common pagination args.
 *
 * @since 1.0.0
 *
 * @return array Pagination argument definitions.
 */
function get_pagination_args(): array {
    return [
        'page'     => [
            'default'           => 1,
            'sanitize_callback' => 'absint',
        ],
        'per_page' => [
            'default'           => 10,
            'sanitize_callback' => fn( $value ) => min( 100, max( 1, absint( $value ) ) ),
        ],
    ];
}

/**
 * Get all active campaigns.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function get_campaigns( WP_REST_Request $request ): WP_REST_Response {
    $terms = get_terms( [
        'taxonomy'   => 'skdon_campaign',
        'hide_empty' => false,
    ] );

    if ( is_wp_error( $terms ) ) {
        return new WP_REST_Response( [], 200 );
    }

    $campaigns = array_map( __NAMESPACE__ . '\\format_campaign', $terms );

    // Filter to active only.
    $campaigns = array_filter( $campaigns, fn( $c ) => $c['is_active'] );

    return new WP_REST_Response( array_values( $campaigns ), 200 );
}

/**
 * Get single campaign.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_campaign( WP_REST_Request $request ) {
    $campaign_id = (int) $request->get_param( 'id' );
    $term = get_term( $campaign_id, 'skdon_campaign' );

    if ( ! $term || is_wp_error( $term ) ) {
        return new WP_Error( 'not_found', __( 'Campaign not found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    return new WP_REST_Response( format_campaign( $term ), 200 );
}

/**
 * Format campaign data.
 *
 * @since 1.0.0
 *
 * @param \WP_Term $term Campaign term.
 * @return array Formatted campaign data.
 */
function format_campaign( \WP_Term $term ): array {
    global $wpdb;

    $goal = (float) get_term_meta( $term->term_id, '_skdon_goal', true );
    $end_date = get_term_meta( $term->term_id, '_skdon_end_date', true );

    // Calculate raised.
    $raised = (float) $wpdb->get_var( $wpdb->prepare( "
        SELECT COALESCE(SUM(pm.meta_value), 0)
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_skdon_amount'
        JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
        AND tr.term_taxonomy_id = %d
    ", $term->term_id ) );

    // Calculate donors.
    $donors = (int) $wpdb->get_var( $wpdb->prepare( "
        SELECT COUNT(DISTINCT pm.meta_value)
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_skdon_donor_id'
        JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
        AND tr.term_taxonomy_id = %d
    ", $term->term_id ) );

    $progress = $goal > 0 ? min( 100, ( $raised / $goal ) * 100 ) : 0;
    $is_active = ! $end_date || strtotime( $end_date ) >= time();

    return [
        'id'                  => $term->term_id,
        'name'                => $term->name,
        'slug'                => $term->slug,
        'description'         => $term->description,
        'goal'                => $goal,
        'goal_formatted'      => Helpers\format_currency( $goal ),
        'raised'              => $raised,
        'raised_formatted'    => Helpers\format_currency( $raised ),
        'remaining'           => max( 0, $goal - $raised ),
        'remaining_formatted' => Helpers\format_currency( max( 0, $goal - $raised ) ),
        'progress'            => round( $progress, 1 ),
        'progress_formatted'  => round( $progress, 1 ) . '%',
        'donor_count'         => $donors,
        'end_date'            => $end_date ?: null,
        'end_date_formatted'  => $end_date ? Helpers\format_date( $end_date ) : null,
        'days_remaining'      => $end_date && $is_active ? max( 0, (int) ( ( strtotime( $end_date ) - time() ) / DAY_IN_SECONDS ) ) : null,
        'is_active'           => $is_active,
    ];
}

/**
 * Get current user's donor profile.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_current_donor( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $donor = Entity_Hydrator::get( 'skdon_donor', $donor_id );

    if ( ! $donor ) {
        return new WP_Error( 'not_found', __( 'Donor not found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    return new WP_REST_Response( $donor, 200 );
}

/**
 * Get current donor's summary statistics.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_donor_summary( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $ability = wp_get_ability( 'shelter-reports/donor-summary' );
    if ( ! $ability ) {
        return new WP_Error( 'ability_unavailable', __( 'Donor summary unavailable.', 'shelterkit-donations' ), [ 'status' => 500 ] );
    }

    $result = $ability->execute( [ 'donor_id' => $donor_id ] );
    if ( is_wp_error( $result ) ) {
        return $result;
    }

    return new WP_REST_Response( $result, 200 );
}

/**
 * Get current donor's donations.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_donor_donations( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $result = Query::for( 'skdon_donation' )
        ->where( 'donor_id', $donor_id )
        ->orderBy( 'donation_date', 'DESC' )
        ->paginate(
            (int) $request->get_param( 'page' ),
            (int) $request->get_param( 'per_page' )
        );

    return new WP_REST_Response( $result, 200 );
}

/**
 * Get current donor's memberships.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_donor_memberships( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $memberships = Query::for( 'skdon_membership' )
        ->where( 'donor_id', $donor_id )
        ->orderBy( 'start_date', 'DESC' )
        ->get();

    // Add tier details.
    $tiers_individual = Config::get_item( 'tiers', 'individual', [] );
    $tiers_business = Config::get_item( 'tiers', 'business', [] );

    foreach ( $memberships as &$membership ) {
        $tier_slug = $membership['tier'] ?? '';
        $type = $membership['membership_type'] ?? 'individual';
        $tiers = 'business' === $type ? $tiers_business : $tiers_individual;

        $membership['tier_details'] = $tiers[ $tier_slug ] ?? null;
    }

    return new WP_REST_Response( [
        'items' => $memberships,
        'total' => count( $memberships ),
    ], 200 );
}

/**
 * Get current donor's memorials.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_donor_memorials( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $result = Query::for( 'skdon_memorial' )
        ->where( 'donor_id', $donor_id )
        ->orderBy( 'donation_date', 'DESC' )
        ->paginate(
            (int) $request->get_param( 'page' ),
            (int) $request->get_param( 'per_page' )
        );

    // Add permalinks.
    foreach ( $result['items'] as &$item ) {
        $item['permalink'] = get_permalink( $item['id'] );
    }

    return new WP_REST_Response( $result, 200 );
}

/**
 * Get annual statement for current donor.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function get_annual_statement( WP_REST_Request $request ) {
    $donor_id = get_donor_id_for_current_user();

    if ( ! $donor_id ) {
        return new WP_Error( 'no_donor', __( 'No donor profile found.', 'shelterkit-donations' ), [ 'status' => 404 ] );
    }

    $year = (int) $request->get_param( 'year' );

    // Use ability.
    $ability = wp_get_ability( 'shelter-reports/annual-summary' );

    if ( $ability ) {
        $result = $ability->execute( [
            'donor_id' => $donor_id,
            'year'     => $year,
        ] );

        if ( ! is_wp_error( $result ) ) {
            return new WP_REST_Response( $result, 200 );
        }
    }

    return new WP_Error( 'generation_failed', __( 'Failed to generate statement.', 'shelterkit-donations' ), [ 'status' => 500 ] );
}

/**
 * Get public statistics.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function get_public_stats( WP_REST_Request $request ): WP_REST_Response {
    $period = $request->get_param( 'period' );

    // Use ability.
    $ability = wp_get_ability( 'shelter-donations/get-stats' );

    if ( $ability ) {
        $result = $ability->execute( [ 'period' => $period ] );

        if ( ! is_wp_error( $result ) ) {
            return new WP_REST_Response( $result, 200 );
        }
    }

    // Fallback basic stats.
    global $wpdb;

    $total = (float) $wpdb->get_var( "
        SELECT COALESCE(SUM(pm.meta_value), 0)
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_skdon_amount'
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
    " );

    $donors = (int) $wpdb->get_var( "
        SELECT COUNT(DISTINCT pm.meta_value)
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_skdon_donor_id'
        WHERE p.post_type = 'skdon_donation'
        AND p.post_status = 'publish'
    " );

    return new WP_REST_Response( [
        'total_donations'          => $total,
        'total_donations_formatted' => Helpers\format_currency( $total ),
        'donor_count'              => $donors,
    ], 200 );
}

/**
 * Get allocation options.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function get_allocations( WP_REST_Request $request ): WP_REST_Response {
    $allocations = \Starter_Shelter\Core\Allocations::active();

    if ( empty( $allocations ) ) {
        $allocations = [
            'general-fund'       => __( 'General Fund', 'shelterkit-donations' ),
            'medical-care'       => __( 'Medical Care', 'shelterkit-donations' ),
            'food-supplies'      => __( 'Food & Supplies', 'shelterkit-donations' ),
            'facility'           => __( 'Facility Improvements', 'shelterkit-donations' ),
            'rescue-operations'  => __( 'Rescue Operations', 'shelterkit-donations' ),
        ];
    }

    $result = [];
    foreach ( $allocations as $value => $label ) {
        $result[] = [
            'value' => $value,
            'label' => $label,
        ];
    }

    return new WP_REST_Response( $result, 200 );
}

/**
 * Get membership tiers.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function get_tiers( WP_REST_Request $request ): WP_REST_Response {
    $type = $request->get_param( 'type' );
    $tiers = Config::get_item( 'tiers', $type, [] );

    $result = [];
    foreach ( $tiers as $slug => $tier ) {
        $result[] = array_merge(
            [ 'slug' => $slug ],
            $tier,
            [ 'price_formatted' => Helpers\format_currency( $tier['price'] ?? 0 ) ]
        );
    }

    return new WP_REST_Response( $result, 200 );
}

/**
 * Get public memorials.
 *
 * @since 1.0.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response Response object.
 */
function get_public_memorials( WP_REST_Request $request ): WP_REST_Response {
    $query = Query::for( 'skdon_memorial' )
        ->orderBy( 'donation_date', 'DESC' );

    $type = $request->get_param( 'type' );
    if ( $type && 'all' !== $type ) {
        $query->where( 'memorial_type', $type );
    }

    $year = $request->get_param( 'year' );
    if ( $year ) {
        $query->whereYear( 'donation_date', (int) $year );
    }

    $search = $request->get_param( 'search' );
    if ( $search ) {
        $query->search( 'honoree_name', $search );
    }

    $result = $query->paginate(
        (int) $request->get_param( 'page' ),
        (int) $request->get_param( 'per_page' )
    );

    // Add formatted fields and permalinks.
    foreach ( $result['items'] as &$item ) {
        $item['permalink'] = get_permalink( $item['id'] );
        $item['memorial_type_label'] = Helpers\get_memorial_type_label( $item['memorial_type'] ?? '' );
        $item['date_formatted'] = Helpers\format_date( $item['donation_date'] ?? '' );
        $item['tribute_excerpt'] = ! empty( $item['tribute_message'] )
            ? wp_trim_words( $item['tribute_message'], 20 )
            : '';
    }
    unset( $item );

    // A public route: each memorial's public fields only, whoever asks. The
    // record also holds the family's email and address, the donor and the
    // amount.
    $result['items'] = array_map(
        static fn ( array $item ): array => Record_Privacy::public_memorial( $item, [ 'tribute_excerpt' ] ),
        $result['items']
    );

    return new WP_REST_Response( $result, 200 );
}

/**
 * Find or create a donor by name or email.
 *
 * Used by the memorial editor panel for inline donor quick-create.
 *
 * @since 2.1.0
 *
 * @param WP_REST_Request $request Request object.
 * @return WP_REST_Response|WP_Error Response or error.
 */
function find_or_create_donor( WP_REST_Request $request ) {
    $result = \Starter_Shelter\Admin\Shared\Donor_Lookup::find_or_create( [
        'display_name'  => $request->get_param( 'display_name' ),
        'email'         => $request->get_param( 'email' ),
        'import_source' => 'admin_quick_create',
    ] );

    if ( is_wp_error( $result ) ) {
        return $result;
    }

    $donor = get_post( $result['id'] );

    return new WP_REST_Response( [
        'id'           => $result['id'],
        'created'      => $result['created'],
        'display_name' => $donor ? $donor->post_title : '',
    ], $result['created'] ? 201 : 200 );
}

/**
 * Get donor ID for current user.
 *
 * @since 1.0.0
 *
 * @return int|null Donor ID or null.
 */
function get_donor_id_for_current_user(): ?int {
    $user_id = get_current_user_id();

    if ( ! $user_id ) {
        return null;
    }

    $donors = get_posts( [
        'post_type'      => 'skdon_donor',
        'posts_per_page' => 1,
        'meta_query'     => [
            [
                'key'   => '_skdon_user_id',
                'value' => $user_id,
            ],
        ],
        'fields'         => 'ids',
    ] );

    return $donors[0] ?? null;
}

// Register routes.
add_action( 'rest_api_init', __NAMESPACE__ . '\\register_routes' );

/**
 * Whether this request is the editor saving this post.
 *
 * The edit screen's form and Quick Edit each send a nonce, which WordPress
 * verifies before it saves anything. Verifying it again here keeps the check
 * next to the code that relies on it, and tells this post apart from any
 * other post saved during the same request.
 *
 * @since 4.0.1
 *
 * @param int $post_id Post ID.
 */
function is_editor_save( int $post_id ): bool {
    // The edit screen, including the block editor's meta box form: its nonce names the post.
    $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
    if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, 'update-post_' . $post_id ) ) {
        return true;
    }

    // Quick Edit: its nonce doesn't name the post, so the posted ID must.
    $nonce = isset( $_POST['_inline_edit'] ) ? sanitize_text_field( wp_unslash( $_POST['_inline_edit'] ) ) : '';
    return '' !== $nonce
        && false !== wp_verify_nonce( $nonce, 'inlineeditnonce' )
        && isset( $_POST['post_ID'] )
        && absint( wp_unslash( $_POST['post_ID'] ) ) === $post_id;
}

/**
 * Post-save processing for a memorial saved in the editor.
 *
 * Delegates to the shared Helpers\process_memorial_save(): title sync, donor
 * resolution, year taxonomy, and for a new memorial lifetime giving and the
 * "created" hook that sends its emails.
 *
 * Only saves made in the editor. Code that creates memorials (the ability,
 * the legacy import) runs the post-processing itself after inserting; when
 * this ran too, every memorial was "created" twice: two confirmation emails,
 * and its amount added twice to the donor's lifetime giving (#53).
 *
 * In the editor a memorial is new when it is first published, not when Add
 * New inserts its empty auto-draft: that fired "created" with no data, and
 * publishing it never fired it at all.
 *
 * @since 2.1.0
 *
 * @param int $post_id Post ID.
 */
function process_memorial_save( int $post_id ): void {
    // Skip autosaves and revisions.
    if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
        return;
    }

    if ( ! is_editor_save( $post_id ) ) {
        return;
    }

    // Prevent recursion from wp_update_post in the helper.
    static $processing = [];
    if ( isset( $processing[ $post_id ] ) ) {
        return;
    }
    $processing[ $post_id ] = true;

    // A memorial an admin enters by hand counts toward lifetime giving and
    // gets its "created" entry, but sends no email by itself, as before:
    // the memorial screen has its own Notify Family action, and an admin
    // keying in past gifts shouldn't email anyone.
    $is_new = memorial_first_published( $post_id );
    $was    = Helpers\is_internal_processing();
    Helpers\set_internal_processing( $was || $is_new );
    try {
        Helpers\process_memorial_save( $post_id, [
            'is_new'        => $is_new,
            'import_source' => 'admin_editor',
        ] );
    } finally {
        Helpers\set_internal_processing( $was );
    }

    unset( $processing[ $post_id ] );
}

/**
 * Note a memorial being published for the first time in this request, or
 * ask whether it was. Runs on transition_post_status, which fires before
 * save_post.
 *
 * @param string|int    $new_status New status, or (when asking) the post ID.
 * @param string|null   $old_status Old status.
 * @param \WP_Post|null $post       The post.
 * @return bool When asking: whether the memorial was first published now.
 */
function memorial_first_published( $new_status, $old_status = null, $post = null ): bool {
    static $first = [];
    if ( null === $post ) {
        return isset( $first[ (int) $new_status ] );
    }
    if ( $post instanceof \WP_Post && 'skdon_memorial' === $post->post_type && 'publish' === $new_status && 'publish' !== $old_status ) {
        $first[ $post->ID ] = true;
    }
    return false;
}
add_action( 'transition_post_status', __NAMESPACE__ . '\\memorial_first_published', 10, 3 );
// skdon_memorial uses the classic editor; meta-box save handlers write
// meta before this priority-20 hook, so reading _skdon_* here is safe.
// (If the block editor is ever re-enabled via memorial-panel.js, a
// rest_after_insert_skdon_memorial companion is needed because REST saves
// commit meta after save_post — see that file's header note.)
add_action( 'save_post_skdon_memorial', __NAMESPACE__ . '\\process_memorial_save', 20 );
