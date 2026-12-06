<?php
/**
 * Membership renewed email - plain text template (#87).
 *
 * @package Starter_Shelter
 * @subpackage Templates
 */

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Helpers;

$membership = $data['membership'] ?? [];
$donor      = $data['donor'] ?? [];
$level      = (string) ( $membership['tier_label'] ?? $membership['tier'] ?? '' );

// The level of the membership it renews, when this one changes it.
$renewed       = (int) ( $membership['renews'] ?? 0 );
$previous_tier = $renewed ? (string) get_post_meta( $renewed, '_skdon_tier', true ) : '';
$level_changes = '' !== $previous_tier && $previous_tier !== (string) ( $membership['tier'] ?? '' );

echo '= ' . esc_html( $heading ) . " =\n\n";

printf(
    /* translators: %s: recipient name */
    esc_html__( 'Dear %s,', 'shelterkit-donations' ),
    esc_html( $donor['first_name'] ?? __( 'Friend', 'shelterkit-donations' ) )
);
echo "\n\n";

printf(
    /* translators: 1: membership level, such as "Patron Membership"; 2: site name. */
    esc_html__( 'Thank you for renewing your %1$s with %2$s!', 'shelterkit-donations' ),
    esc_html( $level ),
    esc_html( get_bloginfo( 'name' ) )
);
echo "\n\n";

printf(
    /* translators: 1: the day the renewal starts; 2: the day it ends. */
    esc_html__( 'Your renewal starts on %1$s, the day after your current membership ends, and runs until %2$s. You keep every day you had left.', 'shelterkit-donations' ),
    esc_html( Helpers\format_date( (string) ( $membership['start_date'] ?? '' ) ) ),
    esc_html( Helpers\format_membership_end( (string) ( $membership['end_date'] ?? '' ) ) )
);
if ( $level_changes ) {
    echo ' ';
    printf(
        /* translators: %s: the new membership level. */
        esc_html__( 'Your membership becomes %s on that day.', 'shelterkit-donations' ),
        esc_html( $level )
    );
}
echo "\n\n";

echo '= ' . esc_html__( 'Membership Details', 'shelterkit-donations' ) . " =\n\n";

echo esc_html__( 'Membership Level:', 'shelterkit-donations' ) . ' ' . esc_html( $level ) . "\n";

if ( 'business' === ( $membership['membership_type'] ?? '' ) && ! empty( $membership['business_name'] ) ) {
    echo esc_html__( 'Business Name:', 'shelterkit-donations' ) . ' ' . esc_html( $membership['business_name'] ) . "\n";
}

echo esc_html__( 'Start Date:', 'shelterkit-donations' ) . ' ' . esc_html( Helpers\format_date( (string) ( $membership['start_date'] ?? '' ) ) ) . "\n";
echo esc_html__( 'Expiration Date:', 'shelterkit-donations' ) . ' ' . esc_html( Helpers\format_membership_end( (string) ( $membership['end_date'] ?? '' ) ) ) . "\n";
echo esc_html__( 'Member ID:', 'shelterkit-donations' ) . ' #' . esc_html( (string) ( $membership['id'] ?? '' ) ) . "\n\n";

if ( ! empty( $membership['benefits'] ) ) {
    echo '= ' . esc_html__( 'Your Member Benefits', 'shelterkit-donations' ) . " =\n\n";
    foreach ( $membership['benefits'] as $benefit ) {
        echo '* ' . esc_html( $benefit ) . "\n";
    }
    echo "\n";
}

printf(
    /* translators: %s: donor dashboard URL */
    esc_html__( 'Visit your Donor Dashboard to view your membership status: %s', 'shelterkit-donations' ),
    esc_url( wc_get_account_endpoint_url( 'donor-dashboard' ) )
);
echo "\n\n";

echo esc_html__( 'Thank you for supporting our mission!', 'shelterkit-donations' );
echo "\n\n";

echo esc_html__( 'With gratitude,', 'shelterkit-donations' ) . "\n";
echo esc_html( get_bloginfo( 'name' ) ) . "\n";

echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

// As WooCommerce's own plain-text emails print it.
echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) );
