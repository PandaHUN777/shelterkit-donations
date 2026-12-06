<?php
/**
 * Renewal Reminder - Cron job for membership renewal emails.
 *
 * @package Starter_Shelter
 * @subpackage Cron
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Cron;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Settings;
use Starter_Shelter\Core\Entity_Hydrator;
use Starter_Shelter\Core\Membership_Length;
use Starter_Shelter\Core\Query;
use Starter_Shelter\Emails\Live_Site;
use Starter_Shelter\Helpers;

/**
 * Handles scheduled membership renewal reminder emails.
 *
 * Every day, each member whose membership ends within the reminder period
 * (30 days unless changed) and who hasn't had a reminder for it is sent
 * one. The period is a window, not a single day, so a day WP-Cron doesn't
 * run loses no one (#90).
 *
 * The window starts where the first run after 4.2.0 started: until then no
 * reminder had ever been sent, and that run would otherwise have emailed
 * every member ending within the period at once.
 *
 * Every reminder, whether the daily job's or one an admin sends from the
 * Memberships list, goes through send(), which decides whether the member
 * should get one and records that they did.
 *
 * @since 1.0.0
 */
class Renewal_Reminder {

    /**
     * Cron hook name.
     *
     * @since 1.0.0
     * @var string
     */
    private const CRON_HOOK = 'starter_shelter_renewal_reminders';

    /**
     * Meta key to track sent reminders.
     *
     * @since 1.0.0
     * @var string
     */
    private const REMINDER_SENT_META = '_skdon_renewal_reminder_sent';

    /**
     * Where admin-sent reminders were recorded before 4.2.0. Read, not written.
     */
    private const LEGACY_SENT_META = '_skdon_reminder_sent_date';

    /**
     * Option: the earliest end date the daily reminders cover, set by their
     * first run.
     */
    public const START_OPTION = 'skdon_reminders_start';

    /**
     * Initialize the cron handler.
     *
     * @since 1.0.0
     */
    public static function init(): void {
        // Register the cron action.
        add_action( self::CRON_HOOK, [ self::class, 'process_reminders' ] );

        // Schedule the cron if not already scheduled.
        add_action( 'init', [ self::class, 'schedule_cron' ] );

        // Clean up on deactivation.
        register_deactivation_hook( STARTER_SHELTER_FILE, [ self::class, 'unschedule_cron' ] );
    }

    /**
     * Schedule the daily cron job.
     *
     * @since 1.0.0
     */
    public static function schedule_cron(): void {
        if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
            // Schedule for 9 AM in the site's time zone. current_time( 'timestamp' )
            // is shifted by the zone's offset, so this used to land at 9 AM UTC (#62).
            $timestamp = (int) Helpers\local_timestamp( 'today 9:00' );

            // If 9 AM has already passed today, schedule for tomorrow.
            if ( $timestamp < time() ) {
                $timestamp = (int) Helpers\local_timestamp( 'tomorrow 9:00' );
            }

            wp_schedule_event( $timestamp, 'daily', self::CRON_HOOK );
        }
    }

    /**
     * Unschedule the cron job.
     *
     * @since 1.0.0
     */
    public static function unschedule_cron(): void {
        $timestamp = wp_next_scheduled( self::CRON_HOOK );

        if ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::CRON_HOOK );
        }
    }

    /**
     * Process renewal reminders.
     *
     * @since 1.0.0
     */
    public static function process_reminders(): void {
        if ( ! Settings::is_feature_enabled( 'renewal_reminders' ) ) {
            return;
        }
        // Turned off under WooCommerce → Settings → Emails: nothing to try.
        if ( class_exists( \Starter_Shelter\Emails\Email_Factory::class ) && ! \Starter_Shelter\Emails\Email_Factory::is_email_enabled( 'membership-renewal' ) ) {
            return;
        }

        // On a copy of the site, the reminders wait (#98). They are counted
        // for the log but not marked sent, so the live site still sends
        // them, and so does this one once confirmed as the live site.
        $paused = Live_Site::paused();

        [ $from, $to ] = self::window( null === $paused );

        $due     = [];
        $skipped = 0;
        foreach ( self::get_expiring_memberships( $from, $to ) as $membership ) {
            if ( self::reason_not_to_send( $membership ) ) {
                ++$skipped;
            } else {
                $due[] = $membership;
            }
        }

        if ( $paused ) {
            if ( $due ) {
                Activity_Log::record( 'automatic_emails_paused', 'email', $paused + [
                    'emails' => 'renewal_reminders',
                    'due'    => count( $due ),
                ] );
            }
            return;
        }

        // One log entry for the day's reminders, only on a day that sends any (#36).
        $sent   = 0;
        $failed = 0;
        if ( $due ) {
            $run = Activity_Log::begin_run( 'renewal_reminders', [ 'from' => $from, 'to' => $to ], 'cron' );
            foreach ( $due as $membership ) {
                if ( true === self::deliver( $membership ) ) {
                    ++$sent;
                } else {
                    ++$failed;
                }
            }
            Activity_Log::finish_run( $run, [ 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed ] );
        }

        /**
         * Fires after renewal reminders have been processed.
         *
         * @since 1.0.0
         * @since 4.2.0 The date is the last end date the window covers.
         *
         * @param int    $count       Number of reminders sent.
         * @param string $target_date The last end date reminders were sent for.
         */
        do_action( 'starter_shelter_renewal_reminders_processed', $sent, $to );
    }

    /**
     * The end dates today's run covers, first and last (Y-m-d).
     *
     * The last is the reminder period from today. The first is today, or
     * the first run's last end date while that is still ahead.
     *
     * @param bool $record Whether a first run may record where reminders
     *                     start. Not on a copy of the site, whose date would
     *                     reach the live site if the copy were pushed to it.
     * @return array{0: string, 1: string}
     */
    private static function window( bool $record = true ): array {
        $days  = max( 0, (int) Settings::get( 'renewal_reminder_days', 30 ) );
        $today = Helpers\site_today();
        $to    = ( new \DateTimeImmutable( $today, wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d' );

        $start = (string) get_option( self::START_OPTION, '' );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) ) {
            $start = $to;
            if ( $record ) {
                update_option( self::START_OPTION, $start, false );
            }
        }

        return [ max( $today, $start ), $to ];
    }

    /**
     * Memberships ending between two dates that haven't had a reminder.
     *
     * @since 1.0.0
     * @since 4.2.0 Takes a range of end dates, and includes memberships with
     *              no status saved, which is every one bought at checkout.
     *
     * @param string $from First end date (Y-m-d).
     * @param string $to   Last end date (Y-m-d).
     * @return array Hydrated memberships.
     */
    private static function get_expiring_memberships( string $from, string $to ): array {
        // Query methods auto-prefix fields with _skdon_, so pass the bare
        // field name. A status is saved only on cancelling, so cancelled
        // memberships are left out after loading: a meta query for
        // "status is not cancelled" matches only rows that have a status.
        $memberships = Query::for( 'skdon_membership' )
            ->whereDateBetween( 'end_date', $from, $to )
            ->whereNotExists( 'renewal_reminder_sent' )
            ->whereNotExists( 'reminder_sent_date' )
            ->orderBy( 'end_date', 'ASC', 'DATE' )
            ->get();

        return array_values( array_filter(
            $memberships,
            static fn ( array $m ): bool => 'cancelled' !== ( $m['status'] ?? '' )
        ) );
    }

    /**
     * Email a member their renewal reminder now.
     *
     * The one way a reminder is sent, by the daily job or from the
     * Memberships list. Sends nothing to a member who shouldn't get one.
     *
     * @since 4.2.0
     *
     * @param int  $membership_id Membership post ID.
     * @param bool $again         Send even if the member already had one.
     * @return bool|\WP_Error True when sent, or why it wasn't.
     */
    public static function send( int $membership_id, bool $again = false ): bool|\WP_Error {
        $membership = $membership_id > 0 ? Entity_Hydrator::get( 'skdon_membership', $membership_id ) : null;
        if ( ! $membership ) {
            return self::error( 'not_found' );
        }

        $reason = self::reason_not_to_send( $membership, $again );
        return $reason ?? self::deliver( $membership );
    }

    /**
     * Why a reminder wasn't sent, by reason, as staff are told it.
     *
     * @return array<string, string>
     */
    public static function reasons(): array {
        return [
            'not_found'      => __( 'The membership could not be found.', 'shelterkit-donations' ),
            'cancelled'      => __( 'The membership was cancelled.', 'shelterkit-donations' ),
            'expired'        => __( 'The membership has already ended.', 'shelterkit-donations' ),
            'does_not_expire' => __( 'The membership doesn\'t expire.', 'shelterkit-donations' ),
            'already_sent'   => __( 'The member was already sent a reminder.', 'shelterkit-donations' ),
            'renewed'        => __( 'The member has already renewed.', 'shelterkit-donations' ),
            'opted_out'      => __( 'The member turned off renewal reminders.', 'shelterkit-donations' ),
            'no_donor_email' => __( 'The member has no email address.', 'shelterkit-donations' ),
            'email_disabled' => __( 'The Membership Renewal Reminder email is turned off under WooCommerce → Settings → Emails.', 'shelterkit-donations' ),
        ];
    }

    private static function error( string $code ): \WP_Error {
        return new \WP_Error( $code, self::reasons()[ $code ] ?? $code );
    }

    /**
     * Why a member shouldn't get a reminder for a membership, or null.
     *
     * @param array $membership Hydrated membership.
     * @param bool  $again      Whether an earlier reminder may be repeated.
     * @return \WP_Error|null
     */
    private static function reason_not_to_send( array $membership, bool $again = false ): ?\WP_Error {
        $membership_id = (int) ( $membership['id'] ?? 0 );
        $donor_id      = (int) ( $membership['donor_id'] ?? 0 );
        $end_date      = (string) ( $membership['end_date'] ?? '' );

        if ( 'cancelled' === ( $membership['status'] ?? '' ) ) {
            return self::error( 'cancelled' );
        }
        if ( Membership_Length::never_ends( $end_date ) ) {
            return self::error( 'does_not_expire' );
        }
        if ( ! Helpers\is_membership_active( $end_date ) ) {
            return self::error( 'expired' );
        }
        if ( ! $again && self::was_reminder_sent( $membership_id ) ) {
            return self::error( 'already_sent' );
        }
        if ( self::has_later_membership( $membership_id, $donor_id, $end_date, (string) ( $membership['membership_type'] ?? '' ) ?: 'individual' ) ) {
            return self::error( 'renewed' );
        }
        if ( ! Helpers\donor_wants_renewal_reminders( $donor_id ) ) {
            return self::error( 'opted_out' );
        }
        if ( ! Helpers\donor_can_be_emailed( $donor_id ) ) {
            return self::error( 'no_donor_email' );
        }
        return null;
    }

    /**
     * Whether the donor has another membership of the same type, not
     * cancelled, that ends after this one: they renewed early, or bought a
     * second (#87). A business membership doesn't renew an individual one.
     *
     * @param int    $membership_id This membership.
     * @param int    $donor_id      Its donor.
     * @param string $end_date      Its end date.
     * @param string $type          Its type: individual or business.
     * @return bool
     */
    private static function has_later_membership( int $membership_id, int $donor_id, string $end_date, string $type ): bool {
        if ( $donor_id <= 0 || '' === $end_date ) {
            return false;
        }
        // A membership that starts later is saved as a scheduled post.
        $later = Query::for( 'skdon_membership' )
            ->status( [ 'publish', 'future' ] )
            ->where( 'donor_id', $donor_id )
            ->whereCompare( 'end_date', $end_date, '>', 'DATE' )
            ->get();
        foreach ( $later as $other ) {
            if ( (int) $other['id'] !== $membership_id && 'cancelled' !== ( $other['status'] ?? '' )
                && ( (string) ( $other['membership_type'] ?? '' ) ?: 'individual' ) === $type ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Send the reminder email and record it.
     *
     * @param array $membership Hydrated membership.
     * @return bool|\WP_Error
     */
    private static function deliver( array $membership ): bool|\WP_Error {
        $membership_id = (int) $membership['id'];
        $donor_id      = (int) ( $membership['donor_id'] ?? 0 );

        $sent = Helpers\send_record_email( 'membership-renewal', [
            'membership_id' => $membership_id,
            'donor_id'      => $donor_id,
        ] );
        if ( true !== $sent ) {
            return $sent;
        }

        update_post_meta( $membership_id, self::REMINDER_SENT_META, current_time( 'mysql' ) );

        /**
         * Fires after a member is sent a renewal reminder.
         *
         * Until 4.2.0 this hook sent the email. It still fires, after the
         * email has gone; starter_shelter_renewal_reminder_sent says the same.
         *
         * @since 1.0.0
         *
         * @param int $membership_id The membership post ID.
         * @param int $donor_id      The donor post ID.
         */
        do_action( 'starter_shelter_membership_expiring', $membership_id, $donor_id );

        /**
         * Fires after a renewal reminder has been sent.
         *
         * @since 1.0.0
         *
         * @param int   $membership_id The membership post ID.
         * @param int   $donor_id      The donor post ID.
         * @param array $membership    The membership data.
         */
        do_action( 'starter_shelter_renewal_reminder_sent', $membership_id, $donor_id, $membership );

        return true;
    }

    /**
     * Manually trigger a reminder for a specific membership.
     *
     * @since 1.0.0
     * @deprecated 4.2.0 Use send(), which says why nothing was sent.
     *
     * @param int  $membership_id The membership post ID.
     * @param bool $force         Whether to force send even if already sent.
     * @return bool True if reminder was sent.
     */
    public static function send_manual_reminder( int $membership_id, bool $force = false ): bool {
        return true === self::send( $membership_id, $force );
    }

    /**
     * Reset the reminder sent flag for a membership.
     *
     * Useful when a membership is renewed but the user wants another reminder.
     *
     * @since 1.0.0
     *
     * @param int $membership_id The membership post ID.
     */
    public static function reset_reminder_flag( int $membership_id ): void {
        delete_post_meta( $membership_id, self::REMINDER_SENT_META );
        delete_post_meta( $membership_id, self::LEGACY_SENT_META );
    }

    /**
     * Check if a reminder has been sent for a membership.
     *
     * @since 1.0.0
     *
     * @param int $membership_id The membership post ID.
     * @return bool True if reminder was sent.
     */
    public static function was_reminder_sent( int $membership_id ): bool {
        return null !== self::get_reminder_sent_date( $membership_id );
    }

    /**
     * Get the date a reminder was sent.
     *
     * @since 1.0.0
     *
     * @param int $membership_id The membership post ID.
     * @return string|null The date/time or null if not sent.
     */
    public static function get_reminder_sent_date( int $membership_id ): ?string {
        $sent = get_post_meta( $membership_id, self::REMINDER_SENT_META, true )
            ?: get_post_meta( $membership_id, self::LEGACY_SENT_META, true );

        return $sent ? (string) $sent : null;
    }
}
