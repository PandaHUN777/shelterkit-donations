<?php
/**
 * Membership Form Block - Tier selection and signup.
 *
 * @package Starter_Shelter
 * @since 2.0.0
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\Config;
use Starter_Shelter\Helpers;

$form_id          = $attributes['formId'] ?: wp_unique_id( 'sd-membership-' );
$membership_type  = $attributes['membershipType'] ?? 'individual';
$show_type_toggle = $attributes['showTypeToggle'] ?? false;
$default_tier     = $attributes['defaultTier'] ?? '';
$layout           = $attributes['layout'] ?? 'cards';
$columns          = $attributes['columns'] ?? 3;
$show_benefits    = $attributes['showBenefits'] ?? true;
// The site-wide switch beats each form's own (#49).
$show_anonymous   = ( $attributes['showAnonymous'] ?? false ) && \Starter_Shelter\Admin\Settings::is_feature_enabled( 'anonymous_donations' );
$title            = $attributes['title'] ?? __( 'Become a Member', 'shelterkit-donations' );
$subtitle         = $attributes['subtitle'] ?? __( 'Join our community of animal advocates.', 'shelterkit-donations' );
$submit_text      = $attributes['submitButtonText'] ?? __( 'Join Now', 'shelterkit-donations' );
// Prices are "/year" only while memberships last a year (#99).
$per_year         = \Starter_Shelter\Core\Membership_Length::memberships_expire();

// Campaign source of truth: explicit block attribute wins; otherwise
// auto-tag from `?campaign={id}` so a click through campaign-card
// (membership_drive type) lands here and the new membership is
// attached to the originating campaign.
$campaign_id = (int) ( $attributes['campaignId'] ?? 0 ) ?: Helpers\resolve_campaign_id_from_request();
$campaign_id = $campaign_id ?: null;
$campaign    = $campaign_id ? get_term( $campaign_id, 'skdon_campaign' ) : null;

// Get tiers from config (nested under 'tiers' key in tiers.json).
$all_tiers        = Config::get_item( 'tiers', 'tiers', [] );
$individual_tiers = $all_tiers['individual'] ?? [];
$business_tiers   = $all_tiers['business'] ?? [];

$checkout_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '/checkout/';

// Check product configuration.
$individual_product_id = (int) get_option( 'skdon_membership_product_id', 0 );
$business_product_id   = (int) get_option( 'skdon_business_membership_product_id', 0 );
$product_ok = ( $membership_type === 'business' )
    ? ( $business_product_id && function_exists( 'wc_get_product' ) && wc_get_product( $business_product_id ) )
    : ( $individual_product_id && function_exists( 'wc_get_product' ) && wc_get_product( $individual_product_id ) );

wp_interactivity_state( 'shelter-donations/membership-form', [
    'forms' => [
        $form_id => [
            'membershipType' => $membership_type,
            'selectedTier'   => $default_tier,
            'isAnonymous'    => false,
            'donorName'      => '',
            'logoPreview'    => '',
            'campaignId'     => $campaign_id,
            'isProcessing'   => false,
            'error'          => null,
            'success'        => null,
        ],
    ],
] );

$context = wp_json_encode( [
    'formId'            => $form_id,
    'membershipType'    => $membership_type,
    'defaultTier'       => $default_tier,
    'campaignId'        => $campaign_id,
    'checkoutUrl'       => $checkout_url,
    'productConfigured' => $product_ok,
    'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
    'cartNonce'         => wp_create_nonce( 'sd_add_to_cart' ),
    'tiers'             => [
        'individual' => $individual_tiers,
        'business'   => $business_tiers,
    ],
] );

$wrapper = get_block_wrapper_attributes( [
    'class' => 'sd-membership-form sd-layout-' . esc_attr( $layout ),
    'id'    => $form_id,
    'style' => Helpers\accent_style( $attributes ),
    'data-wp-interactive' => '{"namespace":"shelter-donations/membership-form"}',
    'data-wp-context'     => $context,
    'data-wp-init'        => 'actions.initForm',
] );

// Get the tiers for current type.
$current_tiers = ( $membership_type === 'business' ) ? $business_tiers : $individual_tiers;
?>
<div <?php echo $wrapper; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped markup from get_block_wrapper_attributes(). ?>>
    <div class="sd-form-header">
        <?php
        if ( $title ) :
			?>
            <h2 class="sd-form-title"><?php echo esc_html( $title ); ?></h2><?php endif; ?>
        <?php
        if ( $subtitle ) :
			?>
            <p class="sd-form-subtitle"><?php echo esc_html( $subtitle ); ?></p><?php endif; ?>
        <?php if ( $campaign && ! is_wp_error( $campaign ) ) : ?>
            <div class="sd-campaign-badge">
            <?php
                /* translators: %s: campaign name. */
                printf( esc_html__( 'Supporting: %s', 'shelterkit-donations' ), '<strong>' . esc_html( $campaign->name ) . '</strong>' );
            ?>
            </div>
        <?php endif; ?>
        <?php if ( ! $product_ok ) : ?>
            <div class="sd-config-warning" role="alert"><p><?php esc_html_e( 'Membership form not configured.', 'shelterkit-donations' ); ?></p></div>
        <?php endif; ?>
    </div>

    <div class="sd-membership-form-inner">
        <?php if ( $show_type_toggle && ! empty( $individual_tiers ) && ! empty( $business_tiers ) ) : ?>
        <!-- Type Toggle -->
        <div class="sd-form-section sd-type-toggle-section">
            <div class="sd-type-toggle">
                <label class="sd-type-option">
                    <input type="radio" name="<?php echo esc_attr( $form_id ); ?>_type" value="individual"
                        data-wp-on--change="actions.setMembershipType"
                        data-wp-bind--checked="state.isIndividualType">
                    <span class="sd-type-label"><?php esc_html_e( 'Individual', 'shelterkit-donations' ); ?></span>
                </label>
                <label class="sd-type-option">
                    <input type="radio" name="<?php echo esc_attr( $form_id ); ?>_type" value="business"
                        data-wp-on--change="actions.setMembershipType"
                        data-wp-bind--checked="state.isBusinessType">
                    <span class="sd-type-label"><?php esc_html_e( 'Business', 'shelterkit-donations' ); ?></span>
                </label>
            </div>
        </div>
        <?php endif; ?>

        <!-- Tier Selection -->
        <div class="sd-form-section sd-tiers-section">
            <span class="sd-section-label"><?php esc_html_e( 'Select Your Level', 'shelterkit-donations' ); ?></span>

            <?php
            $tier_sets = [
                'individual' => $individual_tiers,
                'business'   => $business_tiers,
            ];

            foreach ( $tier_sets as $type => $tiers ) :
                if ( empty( $tiers ) ) {
					continue;
                }
                $is_default = ( $type === $membership_type );
                $container_class = $is_default ? '' : 'sd-collapsed';

                if ( 'list' === $layout || ! $show_benefits ) :
                    // ── Compact list layout (no benefits) ──
					?>
                <div class="sd-tiers-list <?php echo esc_attr( $container_class ); ?>"
                    data-wp-class--sd-collapsed="<?php echo $type === 'individual' ? 'state.isBusinessMembership' : '!state.isBusinessMembership'; ?>">
                    <?php
                    foreach ( $tiers as $slug => $tier ) :
                        $price = $tier['price'] ?? $tier['amount'] ?? 0;
                        $name = $tier['name'] ?? $tier['label'] ?? ucfirst( $slug );
						?>
                    <label class="sd-tier-option"
                        data-wp-class--selected="callbacks.isTierSelected"
                        data-wp-context='{"tierSlug":"<?php echo esc_attr( $slug ); ?>"}'>
                        <input type="radio" name="<?php echo esc_attr( $form_id ); ?>_tier_<?php echo esc_attr( $type ); ?>"
                            value="<?php echo esc_attr( $slug ); ?>" class="sd-radio"
                            data-wp-on--change="actions.selectTier"
                            data-wp-bind--checked="callbacks.isTierSelected">
                        <span class="sd-tier-option-content">
                            <span class="sd-tier-option-name"><?php echo esc_html( $name ); ?></span>
                            <span class="sd-tier-option-price">$<?php echo esc_html( number_format( $price ) ); ?><span class="sd-tier-option-period">/<?php esc_html_e( 'yr', 'shelterkit-donations' ); ?></span></span>
                        </span>
                    </label>
                    <?php endforeach; ?>
                </div>
					<?php
                else :
                    // ── Cards layout (with benefits) ──
					?>
                <div class="sd-tiers-grid sd-columns-<?php echo esc_attr( $columns ); ?> <?php echo esc_attr( $container_class ); ?>"
                    data-wp-class--sd-collapsed="<?php echo $type === 'individual' ? 'state.isBusinessMembership' : '!state.isBusinessMembership'; ?>">
                    <?php
                    $prev_benefits = [];
                    foreach ( $tiers as $slug => $tier ) :
                        $price = $tier['price'] ?? $tier['amount'] ?? 0;
                        $name = $tier['name'] ?? $tier['label'] ?? ucfirst( $slug );
                        $benefits = $tier['benefits'] ?? [];
                        $new_benefits = array_diff( $benefits, $prev_benefits );
                        $featured = $tier['featured'] ?? false;
                        $prev_benefits = $benefits;
						?>
                        <div class="sd-tier-card <?php echo $featured ? 'sd-tier-featured' : ''; ?>"
                             data-wp-class--selected="callbacks.isTierSelected"
                             data-wp-context='{"tierSlug":"<?php echo esc_attr( $slug ); ?>"}'>
                            <?php if ( $featured ) : ?>
                                <div class="sd-tier-badge"><?php esc_html_e( 'Most Popular', 'shelterkit-donations' ); ?></div>
                            <?php endif; ?>

                            <button type="button" class="sd-tier-select-btn" data-wp-on--click="actions.selectTier">
                                <div class="sd-tier-header">
                                    <h3 class="sd-tier-name"><?php echo esc_html( $name ); ?></h3>
                                    <div class="sd-tier-price">
                                        <span class="sd-price-amount">$<?php echo esc_html( number_format( $price ) ); ?></span>
                                        <?php if ( $per_year ) : ?>
                                        <span class="sd-price-period">/<?php esc_html_e( 'year', 'shelterkit-donations' ); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <ul class="sd-tier-benefits">
                                    <?php
                                    foreach ( $benefits as $benefit ) :
                                        $is_new = in_array( $benefit, $new_benefits, true );
										?>
                                        <li class="<?php echo $is_new ? 'sd-benefit-new' : 'sd-benefit-inherited'; ?>">
                                            <svg viewBox="0 0 20 20" width="16" height="16" aria-hidden="true"><path d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" fill="currentColor"/></svg>
                                            <?php echo esc_html( $benefit ); ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>

        <!-- Donor / Business Name (unified field) -->
        <div class="sd-form-section sd-donor-name-section">
            <label for="<?php echo esc_attr( $form_id ); ?>-donor-name" class="sd-section-label">
                <span data-wp-text="callbacks.getDonorNameLabel"><?php esc_html_e( 'Your Name', 'shelterkit-donations' ); ?></span>
                <span class="sd-required" data-wp-class--sd-collapsed="!state.isBusinessMembership">*</span>
            </label>
            <input type="text" id="<?php echo esc_attr( $form_id ); ?>-donor-name" class="sd-text-input" maxlength="200"
                data-wp-bind--placeholder="callbacks.getDonorNamePlaceholder"
                placeholder="<?php esc_attr_e( 'Enter your name...', 'shelterkit-donations' ); ?>"
                data-wp-on--input="actions.setDonorName"
                data-wp-bind--value="state.form.donorName">
            <p class="description sd-field-help" data-wp-text="callbacks.getDonorNameHelp"><?php esc_html_e( 'How your name will appear on our membership records.', 'shelterkit-donations' ); ?></p>
            <p class="sd-family-tier-note sd-collapsed" data-wp-class--sd-collapsed="!state.isFamilyTier" aria-live="polite">
                <?php esc_html_e( 'Please list all family members to be included in your membership (e.g. "John & Mary Smith").', 'shelterkit-donations' ); ?>
            </p>
        </div>

        <!-- Business Logo (business memberships only) -->
        <div class="sd-form-section sd-business-section sd-collapsed"
            data-wp-class--sd-collapsed="!state.isBusinessMembership"
            data-wp-bind--aria-hidden="!state.isBusinessMembership">
            <div class="sd-field-wrapper sd-logo-upload">
                <label class="sd-section-label"><?php esc_html_e( 'Business Logo', 'shelterkit-donations' ); ?> <span class="sd-optional">(<?php esc_html_e( 'Optional', 'shelterkit-donations' ); ?>)</span></label>
                <div class="sd-logo-dropzone" data-wp-on--click="actions.triggerLogoInput"
                    data-wp-class--sd-has-logo="callbacks.hasLogo">
                    <input type="file" id="<?php echo esc_attr( $form_id ); ?>-logo" class="sd-logo-input"
                        accept="image/png,image/jpeg"
                        data-wp-on--change="actions.setLogo">
                    <div class="sd-logo-preview sd-collapsed" data-wp-class--sd-collapsed="!state.hasLogo">
                        <img data-wp-bind--src="callbacks.getLogoSrc" alt="" class="sd-logo-img">
                        <div class="sd-logo-info">
                            <span class="sd-logo-status"><?php esc_html_e( 'Logo selected', 'shelterkit-donations' ); ?></span>
                            <span class="sd-logo-note"><?php esc_html_e( 'Will be reviewed by our team before publishing.', 'shelterkit-donations' ); ?></span>
                        </div>
                        <button type="button" class="sd-logo-remove" data-wp-on--click="actions.removeLogo" aria-label="<?php esc_attr_e( 'Remove logo', 'shelterkit-donations' ); ?>">&times;</button>
                    </div>
                    <div class="sd-logo-placeholder" data-wp-class--sd-collapsed="callbacks.hasLogo">
                        <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"><path d="M21 19V5c0-1.1-.9-2-2-2H5c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h14c1.1 0 2-.9 2-2zM8.5 13.5l2.5 3.01L14.5 12l4.5 6H5l3.5-4.5z" fill="currentColor"/></svg>
                        <span><?php esc_html_e( 'Click to upload logo', 'shelterkit-donations' ); ?></span>
                        <span class="sd-logo-formats"><?php esc_html_e( 'PNG or JPG', 'shelterkit-donations' ); ?></span>
                    </div>
                </div>
            </div>
        </div>

        <?php
        // Anonymous toggle (shared partial).
        $namespace = 'shelter-donations/membership-form';
        if ( $show_anonymous ) :
            $label = __( 'Keep my membership anonymous', 'shelterkit-donations' );
            require dirname( __DIR__ ) . '/shared/partials/anonymous-toggle.php';
        endif;
        ?>

        <!-- Summary & Submit -->
        <div class="sd-form-section sd-summary-section">
            <div class="sd-membership-summary sd-collapsed"
                data-wp-class--sd-collapsed="!state.hasTierSelected">
                <span class="sd-summary-tier" data-wp-text="callbacks.getSelectedTierName"></span>
                <span class="sd-summary-value" data-wp-text="callbacks.getDisplayPrice">$0</span>
                <?php if ( $per_year ) : ?>
                <span class="sd-summary-period">/<?php esc_html_e( 'year', 'shelterkit-donations' ); ?></span>
                <?php endif; ?>
            </div>

            <button type="button" class="sd-submit-button wp-element-button" data-wp-on--click="actions.submitToCart"
                data-wp-bind--disabled="!state.canProceed"
                data-wp-class--is-processing="state.form.isProcessing">
                <span data-wp-bind--hidden="state.form.isProcessing"><?php echo esc_html( $submit_text ); ?></span>
                <span class="sd-button-loading" data-wp-bind--hidden="!state.form.isProcessing">
                    <span class="sd-spinner-small"></span> <?php esc_html_e( 'Processing...', 'shelterkit-donations' ); ?>
                </span>
            </button>

            <?php
            $namespace = 'shelter-donations/membership-form';
            require dirname( __DIR__ ) . '/shared/partials/form-messages.php';
            ?>
        </div>
    </div>

    <?php
    $label = __( 'Secure payment powered by WooCommerce', 'shelterkit-donations' );
    require dirname( __DIR__ ) . '/shared/partials/trust-badge.php';
    ?>
</div>
