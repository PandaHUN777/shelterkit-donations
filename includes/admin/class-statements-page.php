<?php
/**
 * Year-End Giving Statements: send every donor's statement at once (#94).
 *
 * @package Starter_Shelter
 * @subpackage Admin
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Cron\Statement_Run;
use Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * The screen that sends a year's giving statements to everyone who gave.
 *
 * Reached from a button beside Add New on the Donors list. It shows who a
 * send would reach before anything goes, then hands the list to
 * Statement_Run, which sends it in the background, and shows how far it
 * has got.
 */
final class Statements_Page {

    public const PAGE = 'shelterkit-donations-statements';

    private const CAP   = 'manage_options';
    private const NONCE = 'skdon_send_statements';

    /** Completed years the screen offers, most recent first. */
    private const YEARS = 5;

    public static function init(): void {
        add_action( 'admin_menu', [ self::class, 'register_page' ] );
        add_action( 'admin_head', [ self::class, 'hide_menu_entry' ] );
        add_action( 'load-edit.php', [ self::class, 'add_list_button' ] );
        add_filter( 'parent_file', [ self::class, 'parent_file' ] );
        add_filter( 'submenu_file', [ self::class, 'submenu_file' ] );
    }

    /**
     * The screen's address.
     *
     * @param array $args Query arguments to add.
     * @return string
     */
    public static function url( array $args = [] ): string {
        return add_query_arg( array_merge( [ 'page' => self::PAGE ], $args ), admin_url( 'admin.php' ) );
    }

    /**
     * The years the screen offers: the last few completed ones. A year still
     * under way isn't offered, since its statement would be incomplete.
     *
     * @return int[]
     */
    public static function years(): array {
        $latest = Helpers\statement_year();
        return range( $latest, $latest - self::YEARS + 1 );
    }

    /**
     * A page with no menu entry of its own: the Donors list links to it.
     *
     * Registered under ShelterKit Donations, with its entry taken out before
     * the menu is drawn, as Quick Add's are, so the menu shows open on it.
     */
    public static function register_page(): void {
        $hook = add_submenu_page(
            Menu::MENU_SLUG,
            __( 'Year-End Giving Statements', 'shelterkit-donations' ),
            __( 'Year-End Giving Statements', 'shelterkit-donations' ),
            self::CAP,
            self::PAGE,
            [ self::class, 'render_page' ]
        );
        if ( $hook ) {
            add_action( 'load-' . $hook, [ self::class, 'load' ] );
        }
    }

    /**
     * Take the screen's entry out of the menu before the menu is drawn. The
     * request has already found the screen through it.
     */
    public static function hide_menu_entry(): void {
        remove_submenu_page( Menu::MENU_SLUG, self::PAGE );
    }

    private static function on_page(): bool {
        return self::PAGE === Helpers\query_param( 'page' );
    }

    /**
     * Keep ShelterKit Donations open in the menu.
     *
     * @param mixed $parent_file The parent menu's slug.
     * @return mixed
     */
    public static function parent_file( $parent_file ) {
        return self::on_page() ? Menu::MENU_SLUG : $parent_file;
    }

    /**
     * Keep Donors highlighted in the submenu.
     *
     * @param mixed $submenu_file The submenu entry's slug.
     * @return mixed
     */
    public static function submenu_file( $submenu_file ) {
        return self::on_page() ? 'edit.php?post_type=skdon_donor' : $submenu_file;
    }

    /**
     * A button beside Add New on the Donors list.
     *
     * WordPress has no hook for the list's title actions, so a line of script
     * places it, as Quick Add does.
     */
    public static function add_list_button(): void {
        $screen = get_current_screen();
        if ( ! $screen || 'skdon_donor' !== $screen->post_type || 'edit' !== $screen->base || ! current_user_can( self::CAP ) ) {
            return;
        }
        $url = self::url();
        add_action( 'admin_footer', static function () use ( $url ): void {
            wp_print_inline_script_tag( sprintf(
                '(function(){var a=document.querySelector(".wrap .page-title-action")||document.querySelector(".wrap .wp-heading-inline");if(!a)return;var b=document.createElement("a");b.href=%s;b.className="page-title-action sd-statements-button";b.textContent=%s;a.insertAdjacentElement("afterend",b);})();',
                wp_json_encode( $url ),
                wp_json_encode( __( 'Send Year-End Statements', 'shelterkit-donations' ) )
            ) );
        } );
    }

    /**
     * Before the screen renders: its title, and a submission.
     */
    public static function load(): void {
        global $title;
        $title = __( 'Year-End Giving Statements', 'shelterkit-donations' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a page with no menu entry has no title otherwise.

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked next, before anything else is read.
        if ( ! isset( $_POST['skdon_send_statements'] ) ) {
            return;
        }
        check_admin_referer( self::NONCE );
        if ( ! current_user_can( self::CAP ) ) {
            wp_die( esc_html__( 'You are not allowed to send giving statements.', 'shelterkit-donations' ), 403 );
        }

        $year = isset( $_POST['year'] ) ? (int) $_POST['year'] : 0;
        if ( ! in_array( $year, self::years(), true ) ) {
            wp_die( esc_html__( 'Choose a year from the list.', 'shelterkit-donations' ), 400 );
        }

        $started = Statement_Run::start( $year );
        $args    = is_wp_error( $started )
            ? [ 'year' => $year, 'skdon_reason' => $started->get_error_code() ]
            : [ 'year' => $year, 'skdon_started' => $started ];

        wp_safe_redirect( self::url( $args ) );
        exit;
    }

    /**
     * The year the screen shows: one it offers, or the latest.
     *
     * @return int
     */
    private static function shown_year(): int {
        $year = (int) Helpers\query_param( 'year' );
        return in_array( $year, self::years(), true ) ? $year : Helpers\statement_year();
    }

    /**
     * The screen.
     */
    public static function render_page(): void {
        if ( ! current_user_can( self::CAP ) ) {
            return;
        }

        $year    = self::shown_year();
        $plan    = Statement_Run::plan( $year );
        $running = Statement_Run::in_progress();
        $to_send = count( $plan['to_send'] );
        $gave    = $to_send + count( $plan['already'] ) + count( $plan['no_email'] );
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Year-End Giving Statements', 'shelterkit-donations' ); ?></h1>

            <?php self::render_result_notice(); ?>
            <?php self::render_progress( $running ); ?>

            <p>
                <?php esc_html_e( 'Email each donor their giving statement for a year: what they gave, by fund, for their tax records.', 'shelterkit-donations' ); ?>
            </p>

            <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
                <label for="sd-statement-year"><?php esc_html_e( 'Year', 'shelterkit-donations' ); ?></label>
                <select id="sd-statement-year" name="year">
                    <?php foreach ( self::years() as $option ) : ?>
                        <option value="<?php echo esc_attr( (string) $option ); ?>" <?php selected( $option, $year ); ?>><?php echo esc_html( (string) $option ); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php submit_button( __( 'Show', 'shelterkit-donations' ), 'secondary', '', false ); ?>
            </form>

            <h2><?php echo esc_html( (string) $year ); ?></h2>
            <?php if ( 0 === $gave ) : ?>
                <p>
                    <?php
                    /* translators: %d: a year. */
                    echo esc_html( sprintf( __( 'No gifts are recorded for %d.', 'shelterkit-donations' ), $year ) );
                    ?>
                </p>
            <?php else : ?>
                <ul class="ul-disc">
                    <li>
                        <?php
                        /* translators: 1: number of donors; 2: a year. */
                        echo esc_html( sprintf( _n( '%1$d donor gave in %2$d.', '%1$d donors gave in %2$d.', $gave, 'shelterkit-donations' ), $gave, $year ) );
                        ?>
                    </li>
                    <?php if ( $plan['already'] ) : ?>
                        <li>
                            <?php
                            /* translators: %d: number of donors. */
                            echo esc_html( sprintf( _n( '%d already has their statement, and won\'t be sent another.', '%d already have their statement, and won\'t be sent another.', count( $plan['already'] ), 'shelterkit-donations' ), count( $plan['already'] ) ) );
                            ?>
                        </li>
                    <?php endif; ?>
                    <?php if ( $plan['no_email'] ) : ?>
                        <li>
                            <?php
                            /* translators: %d: number of donors. */
                            echo esc_html( sprintf( _n( '%d has no email address, so can\'t be sent one.', '%d have no email address, so can\'t be sent one.', count( $plan['no_email'] ), 'shelterkit-donations' ), count( $plan['no_email'] ) ) );
                            ?>
                        </li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>

            <?php if ( ! Statement_Run::available() ) : ?>
                <p><?php esc_html_e( 'Sending everyone\'s statements needs WooCommerce, which sends them in the background.', 'shelterkit-donations' ); ?></p>
            <?php elseif ( $to_send ) : ?>
                <form method="post" action="<?php echo esc_url( self::url( [ 'year' => $year ] ) ); ?>">
                    <?php wp_nonce_field( self::NONCE ); ?>
                    <input type="hidden" name="year" value="<?php echo esc_attr( (string) $year ); ?>">
                    <?php
                    submit_button(
                        /* translators: %d: number of statements. */
                        sprintf( _n( 'Send %d statement', 'Send %d statements', $to_send, 'shelterkit-donations' ), $to_send ),
                        'primary',
                        'skdon_send_statements',
                        false,
                        $running ? [ 'disabled' => 'disabled' ] : []
                    );
                    ?>
                </form>
                <p class="description">
                    <?php esc_html_e( 'They go out in the background, a few at a time, so you can leave this page. Each donor is sent one statement for the year; to send one again, use Send Statement on the Donors list.', 'shelterkit-donations' ); ?>
                </p>
            <?php elseif ( $gave ) : ?>
                <p>
                    <?php
                    /* translators: %d: a year. */
                    echo esc_html( sprintf( __( 'No one is waiting for a %d statement.', 'shelterkit-donations' ), $year ) );
                    ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * After the form: the send started, or why it didn't.
     */
    private static function render_result_notice(): void {
        $started = (int) Helpers\query_param( 'skdon_started' );
        if ( $started > 0 ) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html( sprintf(
                    /* translators: %d: number of statements. */
                    _n( 'Sending %d statement. It goes out in the background.', 'Sending %d statements. They go out in the background.', $started, 'shelterkit-donations' ),
                    $started
                ) )
            );
            return;
        }

        $reasons = [
            'in_progress'     => __( 'Statements are already being sent. Wait for them to finish.', 'shelterkit-donations' ),
            'nothing_to_send' => __( 'No one was waiting for a statement, so none were sent.', 'shelterkit-donations' ),
            'no_queue'        => __( 'Sending everyone\'s statements needs WooCommerce, which sends them in the background.', 'shelterkit-donations' ),
            'paused'          => __( 'Nothing was sent: statements to everyone go out in the background, and automatic emails are paused on this site.', 'shelterkit-donations' ),
        ];
        $reason  = sanitize_key( Helpers\query_param( 'skdon_reason' ) );
        if ( isset( $reasons[ $reason ] ) ) {
            printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( $reasons[ $reason ] ) );
        }
    }

    /**
     * How far the current or last send has got.
     *
     * @param bool $running Whether a send is under way.
     */
    private static function render_progress( bool $running ): void {
        $state = Statement_Run::state();
        if ( empty( $state['run'] ) ) {
            return;
        }

        $year  = (int) ( $state['year'] ?? 0 );
        $total = count( (array) ( $state['donors'] ?? [] ) );
        $done  = min( $total, (int) ( $state['next'] ?? 0 ) );
        $sent  = (int) ( $state['sent'] ?? 0 );
        $skip  = (int) ( $state['skipped'] ?? 0 );
        $fail  = (int) ( $state['failed'] ?? 0 );
        $log   = add_query_arg( [ 'page' => Activity_Log::PAGE_SLUG, 'run' => (string) $state['run'] ], admin_url( 'admin.php' ) );

        if ( '' !== (string) ( $state['finished'] ?? '' ) ) {
            $class   = $fail ? 'notice-warning' : 'notice-info';
            $message = sprintf(
                /* translators: 1: a year; 2: when it finished; 3: statements sent; 4: donors skipped; 5: statements that failed. */
                __( 'The %1$d statements finished sending on %2$s: %3$d sent, %4$d skipped, %5$d failed.', 'shelterkit-donations' ),
                $year,
                Helpers\format_date( (string) $state['finished'] ),
                $sent,
                $skip,
                $fail
            );
        } elseif ( $running ) {
            $class   = 'notice-info';
            $message = sprintf(
                /* translators: 1: a year; 2: donors done; 3: donors in all. */
                __( 'Sending the %1$d statements: %2$d of %3$d done. Reload this page to see how far they have got.', 'shelterkit-donations' ),
                $year,
                $done,
                $total
            );
        } elseif ( ! empty( $state['paused'] ) ) {
            $class   = 'notice-warning';
            $message = sprintf(
                /* translators: 1: a year; 2: donors done; 3: donors in all. */
                __( 'Sending the %1$d statements paused after %2$d of %3$d, because automatic emails are paused on this site. It carries on once this is confirmed as the live site.', 'shelterkit-donations' ),
                $year,
                $done,
                $total
            );
        } else {
            $class   = 'notice-warning';
            $message = sprintf(
                /* translators: 1: a year; 2: donors done; 3: donors in all. */
                __( 'Sending the %1$d statements stopped after %2$d of %3$d. Send them again to finish: donors who already have theirs are skipped.', 'shelterkit-donations' ),
                $year,
                $done,
                $total
            );
        }

        printf(
            '<div class="notice %1$s"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
            esc_attr( $class ),
            esc_html( $message ),
            esc_url( $log ),
            esc_html__( 'See each email in the Activity Log', 'shelterkit-donations' )
        );
    }
}
