<?php
/**
 * Automatic emails go from the live site, not from a copy of it (#98).
 *
 * @package Starter_Shelter
 * @subpackage Emails
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Emails;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Menu;
use Starter_Shelter\Cron\Statement_Run;
use Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Pauses the emails the plugin sends on its own when the site looks like a
 * copy.
 *
 * Renewal reminders go out every day, and a year-end statement send carries
 * on batch after batch, with no one pressing a button. A staging copy or a
 * restored backup has the same members, the same daily job and any send
 * under way. Its WP-Cron would email real members a second time, with links
 * to the copy, where opting out changes nothing on the live site.
 *
 * So the live site's address is recorded the first time a site WordPress
 * calls production is seen, and automatic emails go only from that address.
 * At another address, or on a site WordPress calls local, development or
 * staging, they wait until an administrator confirms this is the live site.
 * Receipts, and emails an administrator sends, are not affected.
 */
final class Live_Site {

    /**
     * Option: the address automatic emails go from, and what WordPress
     * called the site when it was recorded.
     */
    public const OPTION = 'skdon_live_site';

    /** The admin-post action that confirms this is the live site. */
    public const CONFIRM = 'skdon_confirm_live_site';

    /** Query argument the confirmation comes back with. */
    private const DONE_ARG = 'skdon_live_site';

    /**
     * Stored in the middle of the recorded address. Staging tools and
     * migration plugins replace the old address with the new one across the
     * whole database, options included; without the mark, they would
     * rewrite the record to the copy's address and the copy would never
     * pause. WooCommerce Subscriptions stores its record of the site's URL
     * the same way, and for the same reason.
     */
    private const MARK = '_[skdon_live_site]_';

    /**
     * Register hooks.
     */
    public static function init(): void {
        add_action( 'admin_init', [ self::class, 'remember' ] );
        add_action( 'admin_notices', [ self::class, 'render_notice' ] );
        add_action( 'admin_post_' . self::CONFIRM, [ self::class, 'handle_confirm' ] );
    }

    /**
     * The site's address as it is compared: host, port and path, without
     * the scheme, so moving to https doesn't count as a new site.
     *
     * @param string|null $url A URL, or null for the site's own.
     * @return string
     */
    public static function address( ?string $url = null ): string {
        $url   = $url ?? (string) get_option( 'home' );
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
            return strtolower( untrailingslashit( (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url ) ) );
        }
        $address = strtolower( $parts['host'] );
        if ( ! empty( $parts['port'] ) ) {
            $address .= ':' . $parts['port'];
        }
        return $address . untrailingslashit( (string) ( $parts['path'] ?? '' ) );
    }

    /**
     * The live site as recorded.
     *
     * @return array{address?: string, environment?: string}
     */
    public static function recorded(): array {
        $recorded = get_option( self::OPTION, [] );
        if ( ! is_array( $recorded ) ) {
            return [];
        }
        if ( isset( $recorded['address'] ) ) {
            $recorded['address'] = str_replace( self::MARK, '', (string) $recorded['address'] );
        }
        return $recorded;
    }

    /**
     * Whether automatic emails would be paused, from the facts alone.
     *
     * @param string $environment What WordPress calls the site: production, staging, development or local.
     * @param string $address     The site's address, as address() gives it.
     * @param array  $recorded    The live site, as recorded() gives it.
     * @return string|null 'address' at an address other than the live
     *                     site's; 'environment' on a site WordPress doesn't
     *                     call production that hasn't been confirmed as the
     *                     live one; null when automatic emails may go.
     */
    public static function decide( string $environment, string $address, array $recorded ): ?string {
        $live = (string) ( $recorded['address'] ?? '' );
        if ( '' !== $live && $live !== $address ) {
            return 'address';
        }
        if ( 'production' !== $environment && (string) ( $recorded['environment'] ?? '' ) !== $environment ) {
            return 'environment';
        }
        return null;
    }

    /**
     * Whether automatic emails are paused on this site, and why.
     *
     * A production site with nothing recorded yet is recorded as the live
     * site first.
     *
     * @return array{reason: string, address: string, live: string, environment: string}|null Null when they may go.
     */
    public static function paused(): ?array {
        self::remember();
        $recorded    = self::recorded();
        $environment = wp_get_environment_type();
        $address     = self::address();
        $reason      = self::decide( $environment, $address, $recorded );
        if ( null === $reason ) {
            return null;
        }
        return [
            'reason'      => $reason,
            'address'     => $address,
            'live'        => (string) ( $recorded['address'] ?? '' ),
            'environment' => $environment,
        ];
    }

    /**
     * Record this site as the live one, if nothing is recorded yet and
     * WordPress calls it production.
     *
     * Runs on every admin page, so the address is recorded soon after the
     * update, before a copy of the site is likely to be made.
     */
    public static function remember(): void {
        if ( ! self::recorded() && 'production' === wp_get_environment_type() ) {
            self::record();
        }
    }

    /**
     * Why automatic emails are paused, in a sentence.
     *
     * @param array $paused As paused() gave it, then or now.
     * @return string
     */
    public static function explain( array $paused ): string {
        if ( 'address' === ( $paused['reason'] ?? '' ) ) {
            return sprintf(
                /* translators: 1: this site's address; 2: the address automatic emails were set up to go from. */
                __( 'This site\'s address is %1$s, but automatic emails were set up to go from %2$s.', 'shelterkit-donations' ),
                (string) ( $paused['address'] ?? '' ),
                (string) ( $paused['live'] ?? '' )
            );
        }
        return sprintf(
            /* translators: %s: what WordPress calls this site, such as staging, development or local. */
            __( 'WordPress says this is a %s site, not the live one.', 'shelterkit-donations' ),
            (string) ( $paused['environment'] ?? '' )
        );
    }

    /**
     * Confirm this is the live site: automatic emails go from here, and a
     * statement send that paused carries on.
     */
    public static function confirm(): void {
        $was = self::paused();
        self::record();
        Activity_Log::record( 'live_site_confirmed', 'admin', [
            'address'     => self::address(),
            'environment' => wp_get_environment_type(),
            'was'         => (string) ( $was['live'] ?? '' ),
        ] );
        Statement_Run::resume();
    }

    /**
     * Handle the notice's button.
     */
    public static function handle_confirm(): void {
        check_admin_referer( self::CONFIRM );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'shelterkit-donations' ), '', [ 'response' => 403 ] );
        }

        self::confirm();

        wp_safe_redirect( add_query_arg( self::DONE_ARG, 'confirmed', wp_get_referer() ?: admin_url() ) );
        exit;
    }

    /**
     * Say that automatic emails are paused, and why, with a button to send
     * them from here. Or that they will, after the button.
     */
    public static function render_notice(): void {
        if ( ! current_user_can( 'manage_options' ) || ! Menu::is_notice_screen() ) {
            return;
        }

        if ( 'confirmed' === Helpers\query_param( self::DONE_ARG ) && ! self::paused() ) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html( sprintf(
                    /* translators: %s: the site's address. */
                    __( 'Automatic emails now go from this site, %s.', 'shelterkit-donations' ),
                    self::address()
                ) )
            );
            return;
        }

        $paused = self::paused();
        if ( ! $paused ) {
            return;
        }
        ?>
        <div class="notice notice-warning sd-live-site-notice">
            <p>
                <strong><?php esc_html_e( 'ShelterKit Donations: automatic emails are paused.', 'shelterkit-donations' ); ?></strong>
                <?php echo esc_html( self::explain( $paused ) ); ?>
            </p>
            <p>
                <?php esc_html_e( 'Renewal reminders, and year-end statements sent to everyone, wait until this is confirmed as the live site. Receipts, and emails you send yourself, still go out. If this is a copy, such as a staging site or a restored backup, leave them paused.', 'shelterkit-donations' ); ?>
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::CONFIRM ); ?>">
                <?php wp_nonce_field( self::CONFIRM ); ?>
                <p>
                    <button type="submit" class="button"><?php esc_html_e( 'This is the live site: send automatic emails from here', 'shelterkit-donations' ); ?></button>
                </p>
            </form>
        </div>
        <?php
    }

    /**
     * Record this site, as it is now, as the live one.
     */
    private static function record(): void {
        $address = self::address();
        // Autoloaded: it is read on every admin page.
        update_option( self::OPTION, [
            'address'     => substr_replace( $address, self::MARK, intdiv( strlen( $address ), 2 ), 0 ),
            'environment' => wp_get_environment_type(),
        ] );
    }
}
