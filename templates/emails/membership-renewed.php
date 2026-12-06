<?php
/**
 * Membership renewed email template: a member renewed before their
 * membership ended, and the renewal starts the day after it ends (#87).
 *
 * Override by copying to yourtheme/shelter-donations/emails/membership-renewed.php
 *
 * @package Starter_Shelter
 * @subpackage Templates
 *
 * @var Starter_Shelter\Emails\Config_Email $email      Email instance.
 * @var string                              $heading    Email heading.
 * @var array                               $data       Entity data.
 * @var array                               $args       Trigger arguments.
 * @var bool                                $plain_text Whether plain text.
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

do_action( 'woocommerce_email_header', $heading, $email );
?>

<p>
    <?php
    printf(
        /* translators: %s: recipient name */
        esc_html__( 'Dear %s,', 'shelterkit-donations' ),
        esc_html( $donor['first_name'] ?? __( 'Friend', 'shelterkit-donations' ) )
    );
    ?>
</p>

<p>
    <?php
    printf(
        /* translators: 1: membership level, such as "Patron Membership"; 2: site name. */
        esc_html__( 'Thank you for renewing your %1$s with %2$s!', 'shelterkit-donations' ),
        '<strong>' . esc_html( $level ) . '</strong>',
        esc_html( get_bloginfo( 'name' ) )
    );
    ?>
</p>

<p>
    <?php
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
    ?>
</p>

<h2><?php esc_html_e( 'Membership Details', 'shelterkit-donations' ); ?></h2>

<table class="td" cellspacing="0" cellpadding="6" border="1" style="width: 100%; border-collapse: collapse; margin-bottom: 20px;">
    <tbody>
        <tr>
            <th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8;"><?php esc_html_e( 'Membership Level', 'shelterkit-donations' ); ?></th>
            <td style="padding: 12px;"><strong><?php echo esc_html( $level ); ?></strong></td>
        </tr>
        <?php if ( 'business' === ( $membership['membership_type'] ?? '' ) && ! empty( $membership['business_name'] ) ) : ?>
        <tr>
            <th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8;"><?php esc_html_e( 'Business Name', 'shelterkit-donations' ); ?></th>
            <td style="padding: 12px;"><?php echo esc_html( $membership['business_name'] ); ?></td>
        </tr>
        <?php endif; ?>
        <tr>
            <th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8;"><?php esc_html_e( 'Start Date', 'shelterkit-donations' ); ?></th>
            <td style="padding: 12px;"><?php echo esc_html( Helpers\format_date( (string) ( $membership['start_date'] ?? '' ) ) ); ?></td>
        </tr>
        <tr>
            <th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8;"><?php esc_html_e( 'Expiration Date', 'shelterkit-donations' ); ?></th>
            <td style="padding: 12px;"><?php echo esc_html( Helpers\format_membership_end( (string) ( $membership['end_date'] ?? '' ) ) ); ?></td>
        </tr>
        <tr>
            <th scope="row" style="text-align: left; padding: 12px; background-color: #f8f8f8;"><?php esc_html_e( 'Member ID', 'shelterkit-donations' ); ?></th>
            <td style="padding: 12px;">#<?php echo esc_html( (string) ( $membership['id'] ?? '' ) ); ?></td>
        </tr>
    </tbody>
</table>

<?php if ( ! empty( $membership['benefits'] ) ) : ?>
<h2><?php esc_html_e( 'Your Member Benefits', 'shelterkit-donations' ); ?></h2>

<ul style="padding-left: 20px; margin-bottom: 20px;">
    <?php foreach ( $membership['benefits'] as $benefit ) : ?>
    <li style="margin-bottom: 8px;"><?php echo esc_html( $benefit ); ?></li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<p style="background-color: #e7f3fe; padding: 15px; border-left: 4px solid #2196F3;">
    <?php
    printf(
        /* translators: %s: My Account URL */
        esc_html__( 'Visit your %s to view your membership status, giving history, and more.', 'shelterkit-donations' ),
        '<a href="' . esc_url( wc_get_account_endpoint_url( 'donor-dashboard' ) ) . '">' . esc_html__( 'Donor Dashboard', 'shelterkit-donations' ) . '</a>'
    );
    ?>
</p>

<p>
    <?php esc_html_e( 'Thank you for supporting our mission to help animals in need!', 'shelterkit-donations' ); ?>
</p>

<p>
    <?php esc_html_e( 'With gratitude,', 'shelterkit-donations' ); ?><br>
    <?php echo esc_html( get_bloginfo( 'name' ) ); ?>
</p>

<?php
do_action( 'starter_shelter_membership_renewed_email_footer', $membership, $donor, $email );
do_action( 'woocommerce_email_footer', $email );
