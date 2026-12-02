<?php
/**
 * Memorial family notification email - plain text template.
 *
 * @package Starter_Shelter
 * @subpackage Templates
 * @since 1.0.0
 */

defined( 'ABSPATH' ) || exit;

use Starter_Shelter\Helpers;

$memorial = $data['memorial'] ?? [];
$donor = $data['donor'] ?? [];
$notify_family = isset( $memorial['id'] )
    ? Helpers\get_memorial_notify_family( (int) $memorial['id'] )
    : [ 'enabled' => false, 'name' => '', 'email' => '', 'address' => '', 'send_card' => false ];

$family_name  = '' !== $notify_family['name'] ? $notify_family['name'] : __( 'Friend', 'shelterkit-donations' );
$is_anonymous = ! empty( $memorial['is_anonymous'] );
$in_honor     = 'honor' === ( $memorial['dedication_type'] ?? 'memory' );

echo '= ' . esc_html( $heading ) . " =\n\n";

printf(
    /* translators: %s: recipient name */
    esc_html__( 'Dear %s,', 'shelterkit-donations' ),
    esc_html( $family_name )
);
echo "\n\n";

// One printf per message, so each keeps its translators comment.
if ( $is_anonymous && $in_honor ) {
    printf(
        /* translators: 1: honoree name, 2: site name */
        esc_html__( 'A generous donor has made a gift to %2$s in honor of %1$s.', 'shelterkit-donations' ),
        esc_html( $memorial['honoree_name'] ?? '' ),
        esc_html( get_bloginfo( 'name' ) )
    );
} elseif ( $is_anonymous ) {
    printf(
        /* translators: 1: honoree name, 2: site name */
        esc_html__( 'A generous donor has made a memorial donation to %2$s in loving memory of %1$s.', 'shelterkit-donations' ),
        esc_html( $memorial['honoree_name'] ?? '' ),
        esc_html( get_bloginfo( 'name' ) )
    );
} elseif ( $in_honor ) {
    printf(
        /* translators: 1: donor name, 2: site name, 3: honoree name */
        esc_html__( '%1$s has made a gift to %2$s in honor of %3$s.', 'shelterkit-donations' ),
        esc_html( $memorial['donor_name'] ?? '' ),
        esc_html( get_bloginfo( 'name' ) ),
        esc_html( $memorial['honoree_name'] ?? '' )
    );
} else {
    printf(
        /* translators: 1: donor name, 2: site name, 3: honoree name */
        esc_html__( '%1$s has made a memorial donation to %2$s in loving memory of %3$s.', 'shelterkit-donations' ),
        esc_html( $memorial['donor_name'] ?? '' ),
        esc_html( get_bloginfo( 'name' ) ),
        esc_html( $memorial['honoree_name'] ?? '' )
    );
}
echo "\n\n";

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo ( $in_honor ? esc_html__( 'In Honor Of', 'shelterkit-donations' ) : esc_html__( 'In Loving Memory Of', 'shelterkit-donations' ) ) . "\n";
echo esc_html( $memorial['honoree_name'] ?? '' ) . "\n";
if ( ! empty( $memorial['memorial_type'] ) ) {
    echo esc_html( Helpers\get_memorial_type_label( $memorial['memorial_type'] ) ) . "\n";
}
echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

if ( ! empty( $memorial['tribute_message'] ) ) {
    echo '= ' . esc_html__( 'A Message from the Donor', 'shelterkit-donations' ) . " =\n\n";
    echo '"' . esc_html( $memorial['tribute_message'] ) . '"' . "\n\n";
}

echo esc_html__( 'This thoughtful gift will help us provide care and comfort to animals in need.', 'shelterkit-donations' );
echo "\n\n";

if ( ! empty( $memorial['id'] ) ) {
    echo esc_html__( 'View the memorial tribute page:', 'shelterkit-donations' ) . "\n";
    echo esc_url( get_permalink( $memorial['id'] ) ) . "\n\n";
}

echo $in_honor
    ? esc_html__( 'We are delighted to be part of this tribute.', 'shelterkit-donations' )
    : esc_html__( 'We send our sincere condolences to you and your family.', 'shelterkit-donations' );
echo "\n\n";

echo ( $in_honor ? esc_html__( 'With warm regards,', 'shelterkit-donations' ) : esc_html__( 'With heartfelt sympathy,', 'shelterkit-donations' ) ) . "\n";
echo esc_html( get_bloginfo( 'name' ) ) . "\n";

echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- admin-set footer text emitted in a text/plain email, mirroring WooCommerce's own plain email footer; same filtered value WC core prints.
echo apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) );
