<?php
/**
 * Interactivity API - Modular store registration for WordPress 6.9.
 *
 * Each block declares its own viewScriptModule in block.json, which imports
 * only the store module it needs. This file:
 *
 * 1. Registers shared configuration via wp_interactivity_config()
 * 2. Seeds initial server-side state for each store namespace
 * 3. Registers the utility script module that all stores depend on
 *
 * @package Starter_Shelter
 * @subpackage Blocks
 * @since 2.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Blocks;

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Core\Config;

/*
 =========================================================================
   1. SHARED CONFIGURATION
   =========================================================================
   */

/**
 * Register Interactivity API configuration.
 *
 * Shared across every store namespace via getConfig( 'shelterkit-donations' ).
 *
 * @since 2.0.0
 */
function register_interactivity_config(): void {
    // Always register config — the guard is too fragile ($post may not be
    // set yet, or blocks may be rendered outside the main query). The config
    // is lightweight and only outputs when a block actually renders.
    // Decoded: WooCommerce returns HTML entities ("&euro;"), and the client
    // writes these values as text, where an entity shows literally.
    $has_wc            = function_exists( 'get_woocommerce_price_format' );
    $currency_symbol   = $has_wc ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '$';
    $currency_pos      = get_option( 'woocommerce_currency_pos', 'left' );
    $currency_decimals = $has_wc ? wc_get_price_decimals() : 2;

    wp_interactivity_config( 'shelterkit-donations', [
        // API.
        'restUrl'   => rest_url( 'shelter-donations/v1/' ),
        // Only for a logged-in visitor, whose requests it authenticates.
        // WordPress refuses a request carrying a dead nonce even from a
        // visitor who isn't logged in, and a page served from a cache keeps
        // its nonce after it dies, a day later (#88).
        'nonce'     => is_user_logged_in() ? wp_create_nonce( 'wp_rest' ) : '',
        'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
        // The forms ask for a fresh one when this has died (#88).
        'cartNonce' => wp_create_nonce( 'sd_add_to_cart' ),

        // User context.
        'donorId'  => get_current_user_donor_id(),
        'isAdmin'  => current_user_can( 'manage_options' ),
        'userId'   => get_current_user_id(),

        // Currency.
        // The same settings Helpers\format_currency() uses, so the client and
        // the server format an amount identically (#28). `format` is
        // WooCommerce's price format: %1$s is the symbol, %2$s the number.
        'currency' => [
            'symbol'      => $currency_symbol,
            'position'    => in_array( $currency_pos, [ 'left', 'left_space' ], true ) ? 'before' : 'after',
            'decimals'    => $currency_decimals,
            'format'      => $has_wc ? html_entity_decode( get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8' ) : '%1$s%2$s',
            'decimalSep'  => $has_wc ? wc_get_price_decimal_separator() : '.',
            'thousandSep' => $has_wc ? wc_get_price_thousand_separator() : ',',
        ],

        // WooCommerce URLs.
        'checkoutUrl' => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '/checkout/',
        'cartUrl'     => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '/cart/',

        // Behaviour.
        'autoRedirectToCheckout' => (bool) apply_filters( 'starter_shelter_auto_redirect_checkout', false ),

        // Product IDs.
        'products' => [
            'donation'           => (int) get_option( 'skdon_donation_product_id', 0 ),
            'memorial'           => (int) get_option( 'skdon_memorial_product_id', 0 ),
            'membership'         => (int) get_option( 'skdon_membership_product_id', 0 ),
            'businessMembership' => (int) get_option( 'skdon_business_membership_product_id', 0 ),
        ],

        // i18n strings shared by all stores.
        'i18n' => [
            'loading'          => __( 'Loading...', 'shelterkit-donations' ),
            'noResults'        => __( 'No results found', 'shelterkit-donations' ),
            'showingOne'       => __( 'Showing 1 item', 'shelterkit-donations' ),
            /* translators: %d: number of items shown. */
            'showingMany'      => __( 'Showing %d items', 'shelterkit-donations' ),
            /* translators: %1$d: number of items shown; %2$d: total number of items. */
            'paginationInfo'   => __( 'Showing %1$d of %2$d items', 'shelterkit-donations' ),
            'error'            => __( 'Something went wrong. Please try again.', 'shelterkit-donations' ),
            'addedToCart'      => __( 'Added to cart successfully!', 'shelterkit-donations' ),
            'errorMinAmount'   => __( 'Please enter a valid donation amount.', 'shelterkit-donations' ),
            'errorMaxAmount'   => __( 'Amount exceeds the maximum allowed.', 'shelterkit-donations' ),
            'errorHonoreeName' => __( 'Please enter the honoree name.', 'shelterkit-donations' ),
            'errorFamilyName'  => __( 'Please enter the family contact name.', 'shelterkit-donations' ),
            'errorInvalidEmail' => __( 'Please enter a valid email address.', 'shelterkit-donations' ),
            'errorSelectTier'  => __( 'Please select a membership level.', 'shelterkit-donations' ),
            'errorBusinessName' => __( 'Please enter your business name.', 'shelterkit-donations' ),
            'errorGeneric'     => __( 'Could not add to cart. Please try again.', 'shelterkit-donations' ),
            'errorNetwork'     => __( 'Network error. Please check your connection.', 'shelterkit-donations' ),
            'errorStalePage'   => __( 'This page is out of date. Please reload it and try again.', 'shelterkit-donations' ),
            'inHonorOf'        => __( 'In Honor Of', 'shelterkit-donations' ),
            'inMemoryOf'       => __( 'In Memory Of', 'shelterkit-donations' ),
            'personName'       => __( "Person's Name", 'shelterkit-donations' ),
            'petName'          => __( "Pet's Name", 'shelterkit-donations' ),
            'pet'              => __( 'Pet', 'shelterkit-donations' ),
            'typeHuman'        => __( 'Person', 'shelterkit-donations' ),
            'typePet'          => __( 'Pet', 'shelterkit-donations' ),
            'processing'       => __( 'Processing...', 'shelterkit-donations' ),
            'individualMembership' => __( 'Individual Membership', 'shelterkit-donations' ),
            'businessMembership'   => __( 'Business Membership', 'shelterkit-donations' ),
            'donor'            => __( 'Donor', 'shelterkit-donations' ),
            'donorLevelNew'    => __( 'New Donor', 'shelterkit-donations' ),
            'donorLevelBronze' => __( 'Bronze', 'shelterkit-donations' ),
            'donorLevelSilver' => __( 'Silver', 'shelterkit-donations' ),
            'donorLevelGold'   => __( 'Gold', 'shelterkit-donations' ),
            'donorLevelPlatinum' => __( 'Platinum', 'shelterkit-donations' ),
        ],

        // Feature flags.
        'features' => [
            'enableRouterNavigation' => true,
            'enableAutoRefresh'      => false,
            'debugMode'              => defined( 'WP_DEBUG' ) && WP_DEBUG,
        ],
    ] );
}

/*
 =========================================================================
   2. INITIAL SERVER-SIDE STATE
   =========================================================================
   */

/**
 * Seed initial state for every store namespace.
 *
 * Block-specific render.php files may merge additional instance state
 * into these namespaces (e.g. per-form state keyed by formId).
 *
 * @since 2.0.0
 */
function register_interactivity_stores(): void {
    // --- Shared root namespace -----------------------------------------------
    wp_interactivity_state( 'shelterkit-donations', [
        'isInitialized' => true,
    ] );

    // --- Donation form -------------------------------------------------------
    wp_interactivity_state( 'shelter-donations/donation-form', [
        'forms' => [],
    ] );

    // --- Memorial form -------------------------------------------------------
    wp_interactivity_state( 'shelter-donations/memorial-form', [
        'forms' => [],
    ] );

    // --- Membership form -----------------------------------------------------
    wp_interactivity_state( 'shelter-donations/membership-form', [
        'forms' => [],
    ] );

    // --- Memorial wall archive -----------------------------------------------
    // All instance state lives in data-wp-context set by render.php.
    // We seed an empty namespace so wp_interactivity_state() is initialized.
    wp_interactivity_state( 'shelter-donations/memorials', [] );

    // --- Candles (light a candle for a memorial) ----------------------------
    // Seed the user's candle list so the UI knows which are already lit.
    wp_interactivity_state( 'shelter-donations/candles', [
        'candles' => \Starter_Shelter\REST\get_user_candles(),
    ] );

    // --- Donation listings ---------------------------------------------------
    wp_interactivity_state( 'shelter-donations/donations', [
        'isLoading'  => false,
        'donations'  => [],
        'total'      => 0,
        'totalPages' => 0,
        'page'       => 1,
        'error'      => null,
        'filters'    => [
            'allocation' => '',
            'campaign'   => '',
            'dateFrom'   => '',
            'dateTo'     => '',
        ],
    ] );
}

/*
 =========================================================================
   3. SCRIPT MODULE REGISTRATION
   =========================================================================
   */

/**
 * Register the shared utilities module that all stores depend on.
 *
 * Individual stores are registered automatically via each block's
 * block.json viewScriptModule — WordPress resolves the relative path
 * and registers the module for us. We only need to register the
 * shared dependency that isn't declared by any block.json.
 *
 * @since 2.0.0
 */
function register_script_modules(): void {
    // Shared utility module — imported by every store via relative path,
    // but we register it explicitly so WordPress can resolve it.
    wp_register_script_module(
        'shelter-donations/utils',
        STARTER_SHELTER_URL . 'assets/js/stores/utils.js',
        [ '@wordpress/interactivity' ],
        STARTER_SHELTER_VERSION
    );

    // Shared form base — provides composable submit handler, amount actions,
    // and callbacks used by donation, memorial, and membership form stores.
    wp_register_script_module(
        'shelter-donations/form-base',
        STARTER_SHELTER_URL . 'assets/js/stores/form-base.js',
        [ '@wordpress/interactivity' ],
        STARTER_SHELTER_VERSION
    );

    // Contribution tabs — lightweight tab switcher for giving forms.
    wp_register_script_module(
        'shelter-donations/contribution-tabs',
        STARTER_SHELTER_URL . 'blocks/contribution-tabs/view.js',
        [ '@wordpress/interactivity' ],
        STARTER_SHELTER_VERSION
    );

    // Candles — light a candle for a memorial.
    wp_register_script_module(
        'shelter-donations/candles',
        STARTER_SHELTER_URL . 'assets/js/stores/candles.js',
        [ '@wordpress/interactivity' ],
        STARTER_SHELTER_VERSION
    );

    // Memorials store — registered for dependency tracking and import map generation.
    // WordPress 6.9 performance optimizations applied:
    // - fetchpriority: 'low' — deprioritizes loading vs LCP image
    // - in_footer: true — prints after critical rendering path
    // - @wordpress/interactivity-router is 'dynamic' — avoids modulepreload since
    // it's only imported when user triggers navigation, not on initial load.
    //
    // The actual import happens via relative URL from blocks/memorial-wall/view.js
    // because bare specifiers require import map entries which aren't available
    // in the block editor's iframe context.
    //
    // NOTE: The router must be enqueued where the block is rendered (render.php)
    // to ensure it appears in the import map for dynamic imports to work.
    wp_register_script_module(
        'shelter-donations/memorials',
        STARTER_SHELTER_URL . 'assets/js/stores/memorials.js',
        [
            '@wordpress/interactivity',
            [
                'id'     => '@wordpress/interactivity-router',
                'import' => 'dynamic',
            ],
        ],
        STARTER_SHELTER_VERSION,
        [
            'fetchpriority' => 'low',
            'in_footer'     => true,
        ]
    );

    // Legacy shim — only loaded when a page needs every store at once.
    wp_register_script_module(
        'shelter-donations/stores',
        STARTER_SHELTER_URL . 'assets/js/stores.js',
        [ '@wordpress/interactivity' ],
        STARTER_SHELTER_VERSION
    );
}

/*
 =========================================================================
   4. HELPER FUNCTIONS
   =========================================================================
   */

// get_current_user_donor_id() lives in register-bindings.php (single source
// of truth with transient caching). Both files share the same namespace so
// the function is available here without a separate import.

/**
 * Check if interactivity scripts should be enqueued.
 *
 * @since 2.0.0
 *
 * @return bool True if should enqueue.
 */
function should_enqueue_interactivity(): bool {
    // Always enqueue on donation-related pages.
    if ( is_singular( [ 'skdon_donation', 'skdon_memorial', 'skdon_membership', 'skdon_donor' ] ) ) {
        return true;
    }

    // Enqueue on archive pages.
    if ( is_post_type_archive( [ 'skdon_memorial' ] ) ) {
        return true;
    }

    // Enqueue on My Account pages.
    if ( function_exists( 'is_account_page' ) && is_account_page() ) {
        return true;
    }

    // Check for any shelter block in content.
    global $post;
    if ( $post && has_block( 'shelter-donations/', $post ) ) {
        return true;
    }

    return false;
}

/*
 =========================================================================
   5. HOOKS
   =========================================================================
   */

// Seed server state.
//
// `wp_interactivity_init` is not an action WordPress (or WooCommerce, or
// Gutenberg) fires, so this has never run; each block's render.php seeds the
// state it needs. Left as found: switching the seeds on changes several
// stores' starting state and adds a candle query to every page, which needs
// its own review.
add_action( 'wp_interactivity_init', __NAMESPACE__ . '\\register_interactivity_stores' );

// Shared configuration: REST URL and nonce for apiRequest(), the donor id,
// and the store's currency format (#28). It was hooked to
// `wp_interactivity_init` too, so it was never printed: every store read an
// empty config, formatted money as "$", and sent REST requests to
// "undefined…". Front-end page loads are where blocks render and the
// script-module data is printed.
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\register_interactivity_config', 15 );

// Script modules.
add_action( 'init', __NAMESPACE__ . '\\register_script_modules' );
