<?php
/**
 * Campaign Progress Block - Server-side render.
 *
 * @package Starter_Shelter
 * @subpackage Blocks
 * @since 2.0.0
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Helpers;
use Starter_Shelter\Blocks;

// Get campaign ID.
$campaign_id = $attributes['campaignId'] ?? null;

if ( ! $campaign_id ) {
    return;
}

// Get campaign term.
$campaign = get_term( $campaign_id, 'skdon_campaign' );

if ( ! $campaign || is_wp_error( $campaign ) ) {
    return;
}

// Block attributes.
$show_title       = $attributes['showTitle'] ?? true;
$show_description = $attributes['showDescription'] ?? false;
$show_donors      = $attributes['showDonorCount'] ?? true;
$show_end_date    = $attributes['showEndDate'] ?? true;
$show_percentage  = $attributes['showPercentage'] ?? true;
$bar_height       = $attributes['progressBarHeight'] ?? 24;
$bar_color        = Helpers\block_color( null, $attributes['progressBarColor'] ?? null ) ?: '#059669';
$layout           = $attributes['layout'] ?? 'horizontal';
$refresh_interval = $attributes['refreshInterval'] ?? 0;

// Get campaign data.
$goal = (float) get_term_meta( $campaign->term_id, '_skdon_goal', true );
$end_date = get_term_meta( $campaign->term_id, '_skdon_end_date', true );

// Calculate raised amount.
$raised = Blocks\calculate_campaign_raised( $campaign->term_id );
$donor_count = Blocks\calculate_campaign_donors( $campaign->term_id );

// Calculate progress.
$progress = $goal > 0 ? min( 100, ( $raised / $goal ) * 100 ) : 0;

// Is campaign active? Through its end date, in the site's time zone (#93).
$is_active = Helpers\is_campaign_active( (string) $end_date );

// Days remaining: 0 on the last day.
$days_remaining = null;
if ( $end_date && $is_active ) {
    $days_remaining = max( 0, Helpers\get_days_until( (string) $end_date ) );
}

// Context. The figures a refresh can change live here, ready to display,
// so each directive is a plain path (the runtime can't follow
// `state.campaigns[context.campaignId]`) and each block on a page keeps its
// own campaign (#42). The refresh replaces `campaign` with the same shape.
$context = [
    'campaignId'      => $campaign_id,
    'refreshInterval' => $refresh_interval,
    'campaign'        => [
        'raisedFormatted' => Helpers\format_currency( $raised ),
        'progress'        => (int) round( $progress ),
        'progressLabel'   => round( $progress ) . '%',
        'progressWidth'   => round( $progress, 1 ) . '%',
        'donorCount'      => number_format_i18n( $donor_count ),
    ],
];

// Wrapper attributes.
$classes = [
    'sd-campaign-progress',
    "sd-layout--{$layout}",
    $is_active ? 'is-active' : 'is-ended',
    $progress >= 100 ? 'is-complete' : '',
];

$wrapper_attrs = [
    'class'               => implode( ' ', array_filter( $classes ) ),
    'data-wp-interactive' => wp_json_encode( [ 'namespace' => 'shelter-donations/campaign' ] ),
    'data-wp-context'     => wp_json_encode( $context ),
];

if ( $refresh_interval > 0 ) {
    $wrapper_attrs['data-wp-init'] = 'callbacks.startAutoRefresh';
}

$wrapper_attributes = get_block_wrapper_attributes( $wrapper_attrs );
?>

<div <?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped markup from get_block_wrapper_attributes(); JSON attrs are escaped by that function. ?>>
    
    <?php if ( $show_title ) : ?>
    <h3 class="sd-campaign-title"><?php echo esc_html( $campaign->name ); ?></h3>
    <?php endif; ?>

    <?php if ( $show_description && $campaign->description ) : ?>
    <p class="sd-campaign-description"><?php echo esc_html( $campaign->description ); ?></p>
    <?php endif; ?>

    <!-- Progress Bar -->
    <div class="sd-progress-container">
        <div 
            class="sd-progress-bar"
            role="progressbar"
            aria-valuenow="<?php echo esc_attr( round( $progress ) ); ?>"
            aria-valuemin="0"
            aria-valuemax="100"
            aria-label="<?php esc_attr_e( 'Campaign progress', 'shelterkit-donations' ); ?>"
            style="height: <?php echo (int) $bar_height; ?>px;"
            data-wp-bind--aria-valuenow="context.campaign.progress"
        >
            <div 
                class="sd-progress-fill"
                style="width: <?php echo esc_attr( (string) round( $progress, 1 ) ); ?>%; background-color: <?php echo esc_attr( $bar_color ); ?>;"
                data-wp-style--width="context.campaign.progressWidth"
            >
                <?php if ( $show_percentage ) : ?>
                <span 
                    class="sd-progress-label"
                    data-wp-text="context.campaign.progressLabel"
                >
                    <?php echo esc_html( round( $progress ) . '%' ); ?>
                </span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Stats -->
    <div class="sd-campaign-stats">
        <div class="sd-stat sd-stat-raised">
            <span class="sd-stat-value" data-wp-text="context.campaign.raisedFormatted">
                <?php echo esc_html( Helpers\format_currency( $raised ) ); ?>
            </span>
            <span class="sd-stat-label"><?php esc_html_e( 'raised', 'shelterkit-donations' ); ?></span>
        </div>

        <div class="sd-stat sd-stat-goal">
            <span class="sd-stat-label"><?php esc_html_e( 'of', 'shelterkit-donations' ); ?></span>
            <span class="sd-stat-value">
                <?php echo esc_html( Helpers\format_currency( $goal ) ); ?>
            </span>
            <span class="sd-stat-label"><?php esc_html_e( 'goal', 'shelterkit-donations' ); ?></span>
        </div>

        <?php if ( $show_donors ) : ?>
        <div class="sd-stat sd-stat-donors">
            <span class="sd-stat-value" data-wp-text="context.campaign.donorCount">
                <?php echo esc_html( number_format_i18n( $donor_count ) ); ?>
            </span>
            <span class="sd-stat-label"><?php esc_html_e( 'donors', 'shelterkit-donations' ); ?></span>
        </div>
        <?php endif; ?>

        <?php if ( $show_end_date && 0 === $days_remaining ) : ?>
        <div class="sd-stat sd-stat-time">
            <span class="sd-stat-label"><?php esc_html_e( 'Last day', 'shelterkit-donations' ); ?></span>
        </div>
        <?php elseif ( $show_end_date && $days_remaining !== null ) : ?>
        <div class="sd-stat sd-stat-time">
            <span class="sd-stat-value">
                <?php echo esc_html( number_format_i18n( $days_remaining ) ); ?>
            </span>
            <span class="sd-stat-label"><?php echo esc_html( _n( 'day left', 'days left', $days_remaining, 'shelterkit-donations' ) ); ?></span>
        </div>
        <?php elseif ( $show_end_date && ! $is_active ) : ?>
        <div class="sd-stat sd-stat-ended">
            <span class="sd-stat-label"><?php esc_html_e( 'Campaign ended', 'shelterkit-donations' ); ?></span>
        </div>
        <?php endif; ?>
    </div>

    <?php if ( $progress >= 100 ) : ?>
    <div class="sd-campaign-complete" role="status">
        <svg class="sd-complete-icon" viewBox="0 0 20 20" width="20" height="20" aria-hidden="true">
            <path d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" fill="currentColor"/>
        </svg>
        <?php esc_html_e( 'Goal reached! Thank you!', 'shelterkit-donations' ); ?>
    </div>
    <?php endif; ?>
</div>
