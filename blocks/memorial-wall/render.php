<?php
/**
 * Memorial Wall Block — Server-side render.
 *
 * WordPress 6.9 Interactivity API patterns:
 * - data-wp-router-region for client-side navigation
 * - data-wp-context for instance-scoped state
 * - data-wp-each with server-rendered fallback children
 * - Ability-backed data fetching
 *
 * @package    Starter_Shelter
 * @subpackage Blocks
 * @since      2.1.0
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Block content.
 * @var WP_Block $block      Block instance.
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

// ─── Enqueue the interactivity store module ──────────────────────────
// Filtering/pagination fetch results from the Abilities REST endpoint and
// update context client-side (see memorials.js), so the Interactivity
// Router is no longer a dependency. The store still owns candle toggles
// and the data-wp-each grid.
wp_enqueue_script_module( 'shelter-donations/memorials' );
// Candle interactivity now lives inside the memorials store (see memorials.js)
// to avoid namespace-merge ordering issues. The candles state namespace is
// still seeded server-side via wp_interactivity_state() and hydrates without
// needing a dedicated JS module.

$candle_api_url = rest_url( 'shelter-donations/v1/candles/toggle' );

// ─── Block attributes ────────────────────────────────────────────────
$archive_id       = $attributes['archiveId'] ?: wp_unique_id( 'sd-wall-' );
$per_page         = (int) ( $attributes['perPage'] ?? 12 );
$columns          = (int) ( $attributes['columns'] ?? 3 );
$show_search      = $attributes['showSearch'] ?? true;
$show_filters     = $attributes['showFilters'] ?? true;
$show_pagination  = $attributes['showPagination'] ?? true;
$show_year_filter = $attributes['showYearFilter'] ?? true;
$default_type     = $attributes['defaultType'] ?? 'all';
$pagination_style = $attributes['paginationStyle'] ?? 'paged';
$layout           = $attributes['layout'] ?? 'grid';
$card_style       = $attributes['cardStyle'] ?? 'elevated';
$show_donor       = $attributes['showDonorName'] ?? true;
$show_date        = $attributes['showDate'] ?? true;
$show_image       = $attributes['showImage'] ?? true;
$truncate_length  = (int) ( $attributes['truncateTribute'] ?? 100 );
$empty_message    = $attributes['emptyMessage'] ?: __( 'No memorials found.', 'shelterkit-donations' );

// ─── URL parameters (for SSR + bookmarkable URLs) ────────────────────
$current_page      = max( 1, absint( \Starter_Shelter\Helpers\query_param( 'memorial-page' ) ) );
$search_term       = \Starter_Shelter\Helpers\query_param( 'memorial-search' );
$type_filter       = sanitize_key( \Starter_Shelter\Helpers\query_param( 'memorial-type', $default_type ) );
$dedication_filter = sanitize_key( \Starter_Shelter\Helpers\query_param( 'memorial-dedication', 'all' ) );
$year_filter       = \Starter_Shelter\Helpers\query_param( 'memorial-year' );

$has_active_filters = $search_term
    || ( $type_filter && 'all' !== $type_filter )
    || ( $dedication_filter && 'all' !== $dedication_filter )
    || $year_filter;

// ─── Fetch data via Ability ──────────────────────────────────────────
$ability = function_exists( 'wp_get_ability' )
    ? wp_get_ability( 'shelter-memorials/list' )
    : null;

if ( $ability ) {
    // Build input, omitting empty filters so they don't fail
    // schema validation (year=integer, search=string — neither
    // accepts null).
    $ability_input = [
        'type'       => $type_filter,
        'dedication' => $dedication_filter,
        'page'       => $current_page,
        'per_page'   => $per_page,
    ];
    if ( $year_filter ) {
        $ability_input['year'] = (int) $year_filter;
    }
    if ( $search_term ) {
        $ability_input['search'] = $search_term;
    }

    $result = $ability->execute( $ability_input );

    if ( is_wp_error( $result ) ) {
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log( sprintf(
                'ShelterKit Donations: shelter-memorials/list ability returned WP_Error [%s]: %s | input: %s',
                $result->get_error_code(),
                $result->get_error_message(),
                wp_json_encode( $ability_input )
            ) );
        }
        $result = [ 'items' => [], 'total' => 0, 'total_pages' => 0, 'page' => 1 ];
    }
} else {
    // Fallback: Query builder (for environments without Abilities API).
    $query = \Starter_Shelter\Core\Query::for( 'skdon_memorial' )
        ->orderBy( 'donation_date', 'DESC' );

    if ( 'all' !== $type_filter ) {
        $query->where( 'memorial_type', $type_filter );
    }
    if ( 'all' !== $dedication_filter ) {
        // Match legacy empty/missing meta too (reads as 'memory').
        $query->whereDefaulted( 'dedication_type', $dedication_filter, 'memory' );
    }
    if ( $year_filter ) {
        $query->whereInTaxonomy( 'skdon_memorial_year', $year_filter, 'slug' );
    }
    if ( $search_term ) {
        // Honoree only — searching donor_display_name would surface memorials
        // shown as "Anonymous Donor" by the giver's real name (anonymity bypass).
        $query->searchMultiple( [ 'honoree_name' ], $search_term );
    }

    $result = $query->paginate( $current_page, $per_page );
}

// Public fields only, whoever is viewing: the items go into the page's
// data-wp-context, which any visitor, crawler or page cache can read, and an
// administrator's ability call returns the whole record.
$items       = array_map( [ \Starter_Shelter\Core\Record_Privacy::class, 'public_memorial' ], $result['items'] ?? [] );
$total       = (int) ( $result['total'] ?? 0 );
$total_pages = (int) ( $result['total_pages'] ?? 0 );

// ─── Available years for filter dropdown ─────────────────────────────
$years = [];
if ( $show_year_filter ) {
    global $wpdb;
    $years = $wpdb->get_col( "
        SELECT DISTINCT YEAR( pm.meta_value ) AS y
        FROM {$wpdb->posts} p
        JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_skdon_donation_date'
        WHERE p.post_type = 'skdon_memorial'
          AND p.post_status = 'publish'
        ORDER BY y DESC
    " );
}

// ─── Base URL for filter navigation ──────────────────────────────────
$base_url = remove_query_arg(
    [ 'memorial-page', 'memorial-type', 'memorial-dedication', 'memorial-year', 'memorial-search' ]
);

// ─── Pagination URLs (server-rendered for no-JS) ─────────────────────
$prev_url = '';
$next_url = '';

if ( $current_page > 1 ) {
    $prev_params = array_filter( [
        'memorial-page'       => $current_page - 1 > 1 ? $current_page - 1 : null,
        'memorial-type'       => 'all' !== $type_filter ? $type_filter : null,
        'memorial-dedication' => 'all' !== $dedication_filter ? $dedication_filter : null,
        'memorial-year'       => $year_filter ?: null,
        'memorial-search'     => $search_term ?: null,
    ] );
    $prev_url = add_query_arg( $prev_params, $base_url );
}

if ( $current_page < $total_pages ) {
    $next_params = array_filter( [
        'memorial-page'       => $current_page + 1,
        'memorial-type'       => 'all' !== $type_filter ? $type_filter : null,
        'memorial-dedication' => 'all' !== $dedication_filter ? $dedication_filter : null,
        'memorial-year'       => $year_filter ?: null,
        'memorial-search'     => $search_term ?: null,
    ] );
    $next_url = add_query_arg( $next_params, $base_url );
}

// ─── Context (instance-scoped, replaces state.archives[id]) ──────────
// Split into config (immutable render-time values) and mutable state.
// Config values don't change after render so they're in a sub-object
// to make intent clear and keep the mutable surface small.
$context = [
    // Instance identity.
    'archiveId'       => $archive_id,

    // Mutable listing state — changes on filter/paginate/load-more.
    'items'           => $items,
    'total'           => $total,
    'totalPages'      => $total_pages,
    'page'            => $current_page,
    'isLoading'       => false,

    // Mutable filter state — changes on user interaction.
    'filters'         => [
        'type'       => $type_filter,
        'dedication' => $dedication_filter,
        'year'       => $year_filter,
        'search'     => $search_term,
    ],

    // Candle API URL for the toggle endpoint.
    'candleApiUrl'    => $candle_api_url,

    // Render config — set once at render time, read-only after that.
    'config'          => [
        'baseUrl'         => $base_url,
        // REST base + nonce for the Abilities list endpoint (filtering,
        // pagination, load-more). Server-provided so we don't depend on a
        // wpApiSettings global that isn't enqueued on the frontend. The
        // nonce is needed only for logged-in cookie auth, so only a
        // logged-in visitor gets one. It was given to everyone, and
        // WordPress refuses a dead nonce even from a visitor who isn't
        // logged in: on a page served from a cache for over a day, the
        // filters, search and Load More did nothing (#88).
        'restRoot'        => esc_url_raw( rest_url( '/' ) ),
        'restNonce'       => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
        'perPage'         => $per_page,
        'paginationStyle' => $pagination_style,
        'truncateLength'  => $truncate_length,
        'showDonor'       => $show_donor,
        'showDate'        => $show_date,
        'showImage'       => $show_image,
        'columns'         => $columns,
        'years'           => array_map( 'strval', $years ),
    ],
];

// ─── Wrapper attributes ──────────────────────────────────────────────
$classes = [
    'sd-memorial-wall',
    "sd-layout--{$layout}",
    "sd-style--{$card_style}",
];

$wrapper_attributes = get_block_wrapper_attributes( [
    'class'            => implode( ' ', $classes ),
    'id'               => $archive_id,
    'style'            => \Starter_Shelter\Helpers\accent_style( $attributes ),
    'data-sd-columns'  => (int) $columns,
] );
?>

<div
    <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped markup from get_block_wrapper_attributes(). ?>
    data-wp-interactive="shelter-donations/memorials"
    <?php echo wp_interactivity_data_wp_context( $context ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_interactivity_data_wp_context() returns an escaped data-wp-context attribute. ?>
    data-wp-router-region="<?php echo esc_attr( $archive_id ); ?>"
    data-wp-key="<?php echo esc_attr( $archive_id ); ?>"
>

    <?php // ─── Controls: Search + Filters ─────────────────────────── ?>
    <?php if ( $show_search || $show_filters ) : ?>
    <div class="sd-memorial-controls" role="search" aria-label="<?php esc_attr_e( 'Filter memorials', 'shelterkit-donations' ); ?>" data-wp-class--sd-controls--busy="context.isLoading">

        <?php if ( $show_search ) : ?>
        <div class="sd-search-box">
            <input
                type="search"
                class="sd-search-input"
                name="memorial-search"
                placeholder="<?php esc_attr_e( 'Search tributes…', 'shelterkit-donations' ); ?>"
                value="<?php echo esc_attr( $search_term ); ?>"
                data-wp-on--keydown="actions.handleSearchKeydown"
                data-wp-bind--disabled="context.isLoading"
            >
            <button
                type="button"
                class="sd-search-button"
                data-wp-on--click="actions.submitSearch"
                data-wp-bind--disabled="context.isLoading"
                aria-label="<?php esc_attr_e( 'Search', 'shelterkit-donations' ); ?>"
            >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                </svg>
            </button>
        </div>
        <?php endif; ?>

        <?php if ( $show_filters ) : ?>
        <div class="sd-filters">

            <select
                name="memorial-type"
                class="sd-filter-select"
                data-wp-bind--value="context.filters.type"
                data-wp-on--change="actions.handleFilterChange"
                data-wp-bind--disabled="context.isLoading"
            >
                <option value="all" <?php selected( $type_filter, 'all' ); ?>><?php esc_html_e( 'All Types', 'shelterkit-donations' ); ?></option>
                <option value="person" <?php selected( $type_filter, 'person' ); ?>><?php esc_html_e( 'People', 'shelterkit-donations' ); ?></option>
                <option value="pet" <?php selected( $type_filter, 'pet' ); ?>><?php esc_html_e( 'Pets', 'shelterkit-donations' ); ?></option>
            </select>

            <select
                name="memorial-dedication"
                class="sd-filter-select"
                data-wp-bind--value="context.filters.dedication"
                data-wp-on--change="actions.handleFilterChange"
                data-wp-bind--disabled="context.isLoading"
                aria-label="<?php esc_attr_e( 'Filter by dedication', 'shelterkit-donations' ); ?>"
            >
                <option value="all" <?php selected( $dedication_filter, 'all' ); ?>><?php esc_html_e( 'All Dedications', 'shelterkit-donations' ); ?></option>
                <option value="memory" <?php selected( $dedication_filter, 'memory' ); ?>><?php esc_html_e( 'In Memory Of', 'shelterkit-donations' ); ?></option>
                <option value="honor" <?php selected( $dedication_filter, 'honor' ); ?>><?php esc_html_e( 'In Honor Of', 'shelterkit-donations' ); ?></option>
            </select>

            <?php if ( $show_year_filter && ! empty( $years ) ) : ?>
            <select
                name="memorial-year"
                class="sd-filter-select"
                data-wp-bind--value="context.filters.year"
                data-wp-on--change="actions.handleFilterChange"
                data-wp-bind--disabled="context.isLoading"
            >
                <option value=""><?php esc_html_e( 'All Years', 'shelterkit-donations' ); ?></option>
                <?php foreach ( $years as $year ) : ?>
                <option value="<?php echo esc_attr( $year ); ?>" <?php selected( $year_filter, $year ); ?>>
                    <?php echo esc_html( $year ); ?>
                </option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>

            <button
                type="button"
                class="sd-clear-filters <?php echo $has_active_filters ? '' : 'sd-clear-filters--hidden'; ?>"
                data-wp-on--click="actions.clearFilters"
                data-wp-class--sd-clear-filters--hidden="!state.hasActiveFilters"
                data-wp-bind--aria-hidden="!state.hasActiveFilters"
                data-wp-bind--disabled="context.isLoading"
            >
                <?php esc_html_e( 'Clear', 'shelterkit-donations' ); ?>
            </button>
        </div>
        <?php endif; ?>

    </div>
    <?php endif; ?>

    <?php // ─── Results summary ────────────────────────────────────── ?>
    <div class="sd-memorial-count" aria-live="polite">
        <span data-wp-text="state.resultsText">
            <?php
            printf(
                /* translators: %d: number of memorials */
                esc_html( _n( '%d memorial', '%d memorials', $total, 'shelterkit-donations' ) ),
                (int) $total
            );
            ?>
        </span>
    </div>

    <?php // ─── Grid ───────────────────────────────────────────────── ?>
    <div
        class="sd-memorial-grid"
        role="list"
        aria-label="<?php esc_attr_e( 'Memorials', 'shelterkit-donations' ); ?>"
        data-wp-class--is-loading="context.isLoading"
        data-wp-bind--aria-busy="context.isLoading"
        data-wp-watch---highlight="callbacks.applyHighlights"
    >
        <?php // Loading overlay — hidden by default, shown when isLoading is true ?>
        <div
            class="sd-loading-overlay"
            hidden
            data-wp-bind--hidden="!context.isLoading"
            aria-hidden="true"
        >
            <span class="sd-spinner"></span>
            <?php esc_html_e( 'Loading…', 'shelterkit-donations' ); ?>
        </div>

        <?php // ─── Client-side template (data-wp-each) ─────────── ?>
        <template data-wp-each="context.items" data-wp-each-key="context.item.id">
            <article class="sd-memorial-card" role="listitem">
                <a class="sd-memorial-link" data-wp-bind--href="context.item.permalink">

                    <?php if ( $show_image ) : ?>
                    <div class="sd-memorial-image" data-wp-bind--hidden="!context.item.photo_url">
                        <img
                            data-wp-bind--src="context.item.photo_url"
                            data-wp-bind--alt="context.item.honoree_name"
                            loading="lazy"
                        >
                        <span
                            class="sd-type-badge"
                            data-wp-class--type-person="state.isTypePerson"
                            data-wp-class--type-pet="state.isTypePet"
                        >
                            <svg class="sd-badge-icon sd-icon-heart" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
                            </svg>
                            <svg class="sd-badge-icon sd-icon-paw" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M4.5 12.5c0-1.38 1.12-2.5 2.5-2.5s2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5zm10-2.5c1.38 0 2.5 1.12 2.5 2.5s-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5 1.12-2.5 2.5-2.5zM5 7c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm6-1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm8 1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zM12 19c-2.76 0-5-1.79-5-4s2.24-4 5-4 5 1.79 5 4-2.24 4-5 4z"/>
                            </svg>
                            <span class="sd-badge-text" data-wp-text="state.typeBadgeLabel"></span>
                        </span>
                    </div>
                    <?php endif; ?>

                    <div class="sd-memorial-content">
                        <span
                            class="sd-type-badge sd-type-badge--inline"
                            data-wp-class--type-person="state.isTypePerson"
                            data-wp-class--type-pet="state.isTypePet"
                            <?php if ( $show_image ) : ?>
                            data-wp-bind--hidden="context.item.photo_url"
                            <?php endif; ?>
                        >
                            <svg class="sd-badge-icon sd-icon-heart" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
                            </svg>
                            <svg class="sd-badge-icon sd-icon-paw" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M4.5 12.5c0-1.38 1.12-2.5 2.5-2.5s2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5zm10-2.5c1.38 0 2.5 1.12 2.5 2.5s-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5 1.12-2.5 2.5-2.5zM5 7c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm6-1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm8 1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zM12 19c-2.76 0-5-1.79-5-4s2.24-4 5-4 5 1.79 5 4-2.24 4-5 4z"/>
                            </svg>
                            <span class="sd-badge-text" data-wp-text="state.typeBadgeLabel"></span>
                        </span>
                        <p class="sd-memorial-dedication" data-wp-text="context.item.dedication_type_label"></p>
                        <h3 class="sd-memorial-name" data-wp-text="context.item.honoree_name"></h3>
                        <p class="sd-memorial-tribute" data-wp-text="state.truncatedTribute"></p>

                        <footer class="sd-memorial-meta">
                            <?php if ( $show_donor ) : ?>
                            <span class="sd-donor">
                                <svg class="sd-meta-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/>
                                </svg>
                                <span data-wp-text="context.item.donor_name"></span>
                            </span>
                            <?php endif; ?>
                            <?php if ( $show_date ) : ?>
                            <time data-wp-bind--datetime="context.item.donation_date">
                                <svg class="sd-meta-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                    <path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM9 10H7v2h2v-2zm4 0h-2v2h2v-2zm4 0h-2v2h2v-2zm-8 4H7v2h2v-2zm4 0h-2v2h2v-2zm4 0h-2v2h2v-2z"/>
                                </svg>
                                <span data-wp-text="context.item.date_formatted"></span>
                            </time>
                            <?php endif; ?>
                        </footer>
                    </div>

                </a>

                <div class="sd-candle-action">
                    <button type="button" class="sd-candle-button"
                        data-wp-on--click="actions.toggleCandle"
                        data-wp-class--sd-candle-lit="state.isLit"
                        data-wp-bind--aria-label="state.candleAriaLabel"
                        data-wp-bind--aria-pressed="state.isLit">
                        <svg class="sd-candle-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                            <path d="M12 2C12 2 9 7 9 10C9 11.66 10.34 13 12 13C13.66 13 15 11.66 15 10C15 7 12 2 12 2Z" class="sd-candle-flame"/>
                            <rect x="11" y="13" width="2" height="9" rx="1" fill="currentColor" opacity="0.6"/>
                        </svg>
                        <span class="sd-candle-count" data-wp-text="state.candleLabel"></span>
                    </button>
                </div>
            </article>
        </template>

        <?php // ─── Server-rendered fallback children ────────────── ?>
        <?php
        foreach ( $items as $item ) :
            $is_pet   = 'pet' === ( $item['memorial_type'] ?? '' );
            $has_photo = ! empty( $item['photo_url'] );
            $tribute   = ! empty( $item['tribute_message'] )
                ? wp_trim_words( $item['tribute_message'], 15, '…' )
                : '';
			?>
        <article class="sd-memorial-card" role="listitem" data-wp-each-child>
            <a href="<?php echo esc_url( get_permalink( $item['id'] ) ); ?>" class="sd-memorial-link">

                <?php if ( $show_image && $has_photo ) : ?>
                <div class="sd-memorial-image">
                    <img
                        src="<?php echo esc_url( $item['photo_url'] ); ?>"
                        alt="<?php echo esc_attr( $item['honoree_name'] ?? '' ); ?>"
                        loading="lazy"
                    >
                    <span class="sd-type-badge type-<?php echo esc_attr( $item['memorial_type'] ?? '' ); ?>">
                        <svg class="sd-badge-icon sd-icon-heart" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
                        </svg>
                        <svg class="sd-badge-icon sd-icon-paw" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M4.5 12.5c0-1.38 1.12-2.5 2.5-2.5s2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5zm10-2.5c1.38 0 2.5 1.12 2.5 2.5s-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5 1.12-2.5 2.5-2.5zM5 7c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm6-1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm8 1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zM12 19c-2.76 0-5-1.79-5-4s2.24-4 5-4 5 1.79 5 4-2.24 4-5 4z"/>
                        </svg>
                        <span class="sd-badge-text"><?php echo $is_pet ? esc_html__( 'Pet', 'shelterkit-donations' ) : esc_html__( 'Person', 'shelterkit-donations' ); ?></span>
                    </span>
                </div>
                <?php endif; ?>

                <div class="sd-memorial-content">
                    <?php if ( ! $show_image || ! $has_photo ) : ?>
                    <span class="sd-type-badge sd-type-badge--inline type-<?php echo esc_attr( $item['memorial_type'] ?? '' ); ?>">
                        <svg class="sd-badge-icon sd-icon-heart" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
                        </svg>
                        <svg class="sd-badge-icon sd-icon-paw" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                            <path d="M4.5 12.5c0-1.38 1.12-2.5 2.5-2.5s2.5 1.12 2.5 2.5-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5zm10-2.5c1.38 0 2.5 1.12 2.5 2.5s-1.12 2.5-2.5 2.5-2.5-1.12-2.5-2.5 1.12-2.5 2.5-2.5zM5 7c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm6-1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zm8 1c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2zM12 19c-2.76 0-5-1.79-5-4s2.24-4 5-4 5 1.79 5 4-2.24 4-5 4z"/>
                        </svg>
                        <span class="sd-badge-text"><?php echo $is_pet ? esc_html__( 'Pet', 'shelterkit-donations' ) : esc_html__( 'Person', 'shelterkit-donations' ); ?></span>
                    </span>
                    <?php endif; ?>
                    <p class="sd-memorial-dedication"><?php echo esc_html( $item['dedication_type_label'] ?? '' ); ?></p>
                    <h3 class="sd-memorial-name"><?php echo esc_html( $item['honoree_name'] ?? '' ); ?></h3>
                    <?php if ( $tribute ) : ?>
                    <p class="sd-memorial-tribute"><?php echo esc_html( $tribute ); ?></p>
                    <?php endif; ?>

                    <footer class="sd-memorial-meta">
                        <?php if ( $show_donor ) : ?>
                        <span class="sd-donor">
                            <svg class="sd-meta-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/>
                            </svg>
                            <?php echo esc_html( $item['donor_name'] ?? __( 'A Friend', 'shelterkit-donations' ) ); ?>
                        </span>
                        <?php endif; ?>
                        <?php if ( $show_date ) : ?>
                        <time datetime="<?php echo esc_attr( $item['donation_date'] ?? '' ); ?>">
                            <svg class="sd-meta-icon" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                                <path d="M19 3h-1V1h-2v2H8V1H6v2H5c-1.11 0-1.99.9-1.99 2L3 19c0 1.1.89 2 2 2h14c1.1 0 2-.9 2-2V5c0-1.1-.9-2-2-2zm0 16H5V8h14v11zM9 10H7v2h2v-2zm4 0h-2v2h2v-2zm4 0h-2v2h2v-2zm-8 4H7v2h2v-2zm4 0h-2v2h2v-2zm4 0h-2v2h2v-2z"/>
                            </svg>
                            <?php echo esc_html( $item['date_formatted'] ?? '' ); ?>
                        </time>
                        <?php endif; ?>
                    </footer>
                </div>

            </a>

            <?php
            $candle_count = (int) ( $item['candle_count'] ?? 0 );
            $user_candles = \Starter_Shelter\REST\get_user_candles();
            $is_lit       = in_array( (int) $item['id'], $user_candles, true );
            ?>
            <div class="sd-candle-action">
                <button type="button" class="sd-candle-button <?php echo $is_lit ? 'sd-candle-lit' : ''; ?>"
                    data-wp-on--click="actions.toggleCandle"
                    data-wp-class--sd-candle-lit="state.isLit"
                    data-wp-bind--aria-label="state.candleAriaLabel"
                    data-wp-bind--aria-pressed="state.isLit"
                    aria-label="<?php echo $is_lit ? esc_attr( 'Remove candle for ' . ( $item['honoree_name'] ?? '' ) ) : esc_attr( 'Light a candle for ' . ( $item['honoree_name'] ?? '' ) ); ?>"
                    aria-pressed="<?php echo $is_lit ? 'true' : 'false'; ?>">
                    <svg class="sd-candle-icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">
                        <path d="M12 2C12 2 9 7 9 10C9 11.66 10.34 13 12 13C13.66 13 15 11.66 15 10C15 7 12 2 12 2Z" class="sd-candle-flame"/>
                        <rect x="11" y="13" width="2" height="9" rx="1" fill="currentColor" opacity="0.6"/>
                    </svg>
                    <span class="sd-candle-count">
                    <?php
					if ( $candle_count === 0 ) {
						esc_html_e( 'Light a candle', 'shelterkit-donations' );
					} elseif ( $candle_count === 1 ) {
						esc_html_e( '1 candle', 'shelterkit-donations' );
					} else {
						printf( /* translators: %d: number of candles lit. */ esc_html__( '%d candles', 'shelterkit-donations' ), (int) $candle_count );
					}
                    ?>
                    </span>
                </button>
            </div>
        </article>
        <?php endforeach; ?>

        <?php // ─── Empty state ──────────────────────────────────── ?>
        <?php if ( empty( $items ) ) : ?>
        <div class="sd-empty-state" data-wp-bind--hidden="!state.isEmpty">
            <svg viewBox="0 0 24 24" fill="currentColor" class="sd-empty-icon" aria-hidden="true">
                <path d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/>
            </svg>
            <p><?php echo esc_html( $empty_message ); ?></p>
            <?php if ( $search_term || 'all' !== $type_filter || 'all' !== $dedication_filter || $year_filter ) : ?>
            <a href="<?php echo esc_url( $base_url ); ?>" class="sd-clear-filters wp-element-button">
                <?php esc_html_e( 'Clear Filters', 'shelterkit-donations' ); ?>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php // ─── Pagination ─────────────────────────────────────────── ?>
    <?php
    // Render whenever pagination is enabled (not only when the
          // initial result set spans >1 page) so client-side filtering can
          // reveal/hide it as the page count changes — e.g. broadening a
          // shared filtered URL. Visibility is driven by the hidden binding;
          // the SSR `hidden` attribute sets the correct pre-hydration state.
	?>
    <?php if ( $show_pagination ) : ?>

		<?php if ( 'load-more' === $pagination_style ) : ?>
			<?php // ─── Load More style ──────────────────────────────────── ?>
    <nav class="sd-pagination sd-pagination--load-more" data-wp-bind--hidden="!state.hasMore" <?php echo $current_page < $total_pages ? '' : 'hidden'; ?>>
        <button
            type="button"
            class="sd-load-more wp-element-button"
            data-wp-on--click="actions.loadMore"
            data-wp-bind--disabled="context.isLoading"
        >
            <span data-wp-bind--hidden="context.isLoading">
                <?php esc_html_e( 'Load More', 'shelterkit-donations' ); ?>
            </span>
            <span data-wp-bind--hidden="!context.isLoading">
                <span class="sd-spinner"></span>
                <?php esc_html_e( 'Loading…', 'shelterkit-donations' ); ?>
            </span>
        </button>
        <p class="sd-pagination-info" data-wp-text="state.paginationInfo"></p>
    </nav>

    <?php else : ?>
		<?php // ─── Paged style ──────────────────────────────────────── ?>
    <nav
        class="sd-pagination sd-pagination--paged"
        aria-label="<?php esc_attr_e( 'Memorial pagination', 'shelterkit-donations' ); ?>"
        data-wp-bind--hidden="!state.showPagedPagination"
        <?php echo $total_pages > 1 ? '' : 'hidden'; ?>
    >
        <a
            href="<?php echo esc_url( $prev_url ?: '#' ); ?>"
            class="sd-pagination-link sd-pagination-prev wp-element-button"
            <?php echo $current_page <= 1 ? 'aria-disabled="true"' : ''; ?>
            data-wp-bind--href="state.prevPageUrl"
            data-wp-bind--aria-disabled="!state.hasPrev"
            data-wp-on--click="actions.handlePagination"
        >
            <span aria-hidden="true">←</span>
            <?php esc_html_e( 'Previous', 'shelterkit-donations' ); ?>
        </a>

        <span class="sd-pagination-info" data-wp-text="state.pagedInfo">
            <?php
            printf(
                /* translators: 1: current page number, 2: total pages */
                esc_html__( 'Page %1$d of %2$d', 'shelterkit-donations' ),
                (int) $current_page,
                (int) $total_pages
            );
            ?>
        </span>

        <a
            href="<?php echo esc_url( $next_url ?: '#' ); ?>"
            class="sd-pagination-link sd-pagination-next wp-element-button"
            <?php echo $current_page >= $total_pages ? 'aria-disabled="true"' : ''; ?>
            data-wp-bind--href="state.nextPageUrl"
            data-wp-bind--aria-disabled="!state.hasNext"
            data-wp-on--click="actions.handlePagination"
        >
            <?php esc_html_e( 'Next', 'shelterkit-donations' ); ?>
            <span aria-hidden="true">→</span>
        </a>
    </nav>
    <?php endif; ?>

		<?php // ─── No-JS fallback ───────────────────────────────────── ?>
		<?php if ( $total_pages > 1 ) : ?>
    <noscript>
        <nav class="sd-noscript-pagination">
            <?php
            echo wp_kses_post(
                (string) paginate_links( [
                    'total'   => $total_pages,
                    'current' => $current_page,
                    'format'  => '?memorial-page=%#%',
                ] )
            );
            ?>
        </nav>
    </noscript>
    <?php endif; ?>

    <?php endif; ?>
</div>
