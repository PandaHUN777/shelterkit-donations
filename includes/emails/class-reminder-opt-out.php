<?php
/**
 * The page a renewal reminder's "stop these reminders" link opens (#93).
 *
 * @package Starter_Shelter
 * @subpackage Emails
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Emails;

use Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a member turn renewal reminders off, or back on, from the link in a
 * reminder, without signing in. Members who checked out as guests have no
 * My Account.
 *
 * The link carries the donor's ID and a key made from it with the site's
 * secret salt, so it works only for the donor it was sent to. Opening it
 * changes nothing: the page has a button. Mail filters open the links in a
 * message to check them, and would otherwise turn reminders off for
 * everyone they scan.
 */
final class Reminder_Opt_Out {

    /** Query argument: the donor's ID. Sent in emails, so it must not change. */
    private const DONOR_ARG = 'skdon_reminders';

    /** Query argument: the key. Sent in emails, so it must not change. */
    private const KEY_ARG = 'skdon_key';

    /** The button's field, and its nonce action. */
    private const CHOICE = 'skdon_reminders_choice';

    /** What the page's markup may contain. */
    private const ALLOWED_HTML = [
        'h1'     => [],
        'p'      => [],
        'strong' => [],
        'form'   => [ 'method' => true, 'action' => true ],
        'input'  => [ 'type' => true, 'name' => true, 'value' => true, 'id' => true ],
        'button' => [ 'type' => true, 'class' => true, 'name' => true, 'value' => true ],
    ];

    public static function init(): void {
        add_action( 'template_redirect', [ self::class, 'maybe_render' ] );
    }

    /**
     * The link for one donor.
     *
     * @param int $donor_id Donor post ID.
     * @return string
     */
    public static function url( int $donor_id ): string {
        return add_query_arg(
            [
                self::DONOR_ARG => $donor_id,
                self::KEY_ARG   => self::key( $donor_id ),
            ],
            home_url( '/' )
        );
    }

    /**
     * The key that proves a link was sent to this donor.
     *
     * @param int $donor_id Donor post ID.
     * @return string
     */
    public static function key( int $donor_id ): string {
        return substr( hash_hmac( 'sha256', 'skdon-renewal-reminders|' . $donor_id, wp_salt( 'auth' ) ), 0, 32 );
    }

    /**
     * Show the page when the request is for it, and save the member's choice.
     */
    public static function maybe_render(): void {
        $donor_id = (int) Helpers\query_param( self::DONOR_ARG );
        if ( $donor_id <= 0 ) {
            return;
        }

        // A member's own choice, on a page for one member: never cached.
        // Page caches, LiteSpeed's included, skip a page that defines this,
        // as WooCommerce defines it for the cart and checkout.
        if ( function_exists( 'wc_maybe_define_constant' ) ) {
            wc_maybe_define_constant( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();

        $title = __( 'Renewal reminders', 'shelterkit-donations' );
        $site  = get_bloginfo( 'name' );

        if ( 'skdon_donor' !== get_post_type( $donor_id ) || ! hash_equals( self::key( $donor_id ), Helpers\query_param( self::KEY_ARG ) ) ) {
            wp_die(
                '<p>' . esc_html( sprintf(
                    /* translators: %s: the site's name. */
                    __( 'This link isn\'t valid. To change which emails you get, contact %s.', 'shelterkit-donations' ),
                    $site
                ) ) . '</p>',
                esc_html( $title ),
                [ 'response' => 403 ]
            );
        }

        $saved = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked on the next line, with the link's key above.
        if ( isset( $_POST[ self::CHOICE ] ) ) {
            check_admin_referer( self::CHOICE . '_' . $donor_id );
            $turn_on = 'on' === sanitize_key( wp_unslash( $_POST[ self::CHOICE ] ) );
            Helpers\set_donor_renewal_reminders( $donor_id, $turn_on );
            if ( $turn_on ) {
                /* translators: %s: the site's name. */
                $saved = sprintf( __( 'Done. %s will remind you before your membership ends.', 'shelterkit-donations' ), $site );
            } else {
                /* translators: %s: the site's name. */
                $saved = sprintf( __( 'Done. %s won\'t send you renewal reminders.', 'shelterkit-donations' ), $site );
            }
        }

        if ( Helpers\donor_wants_renewal_reminders( $donor_id ) ) {
            /* translators: %s: the site's name. */
            $state  = sprintf( __( '%s emails you before your membership ends, so you can renew in time.', 'shelterkit-donations' ), $site );
            $choice = 'off';
            $button = __( 'Stop renewal reminders', 'shelterkit-donations' );
        } else {
            /* translators: %s: the site's name. */
            $state  = sprintf( __( 'You won\'t get renewal reminders from %s. Your membership itself is unchanged.', 'shelterkit-donations' ), $site );
            $choice = 'on';
            $button = __( 'Send me renewal reminders', 'shelterkit-donations' );
        }

        $html = '<h1>' . esc_html( $title ) . '</h1>'
            . ( $saved ? '<p><strong>' . esc_html( $saved ) . '</strong></p>' : '' )
            . '<p>' . esc_html( $state ) . '</p>'
            . '<form method="post" action="' . esc_url( self::url( $donor_id ) ) . '">'
            . wp_nonce_field( self::CHOICE . '_' . $donor_id, '_wpnonce', false, false )
            . '<button type="submit" class="button" name="' . esc_attr( self::CHOICE ) . '" value="' . esc_attr( $choice ) . '">' . esc_html( $button ) . '</button>'
            . '</form>';

        wp_die( wp_kses( $html, self::ALLOWED_HTML ), esc_html( $title ), [ 'response' => 200 ] );
    }
}
