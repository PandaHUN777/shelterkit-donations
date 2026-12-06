<?php
/**
 * Send every donor's giving statement for a year, in the background (#94).
 *
 * @package Starter_Shelter
 * @subpackage Cron
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Cron;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Emails\Live_Site;
use Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Sends a year's giving statements to everyone who gave that year.
 *
 * Statements go out in January, to every donor at once, and a shelter can
 * have hundreds. One request can't send that many, so the list is fixed
 * when the send starts and worked through a batch at a time by Action
 * Scheduler, which WooCommerce ships. Each batch queues the next, so they
 * run one after another.
 *
 * A donor who already has their statement for the year, sent this way or
 * with Send Statement on the Donors list, is not sent another. That also
 * makes a send that stopped part-way safe to start again.
 *
 * The whole send is one entry in the Activity Log, with each email under it.
 *
 * On a copy of the site the send waits (#98): it can't start, and one under
 * way stops before its next batch until the site is confirmed as the live
 * one, then carries on.
 */
final class Statement_Run {

    /**
     * The Action Scheduler hook one batch runs on. Pending batches are
     * stored under it, so it must not be renamed.
     */
    public const HOOK = 'skdon_send_statements';

    /** The Action Scheduler group the batches are filed under. */
    public const GROUP = 'shelterkit-donations';

    /** Option: the current or last send, its list and its progress. */
    public const OPTION = 'skdon_statement_run';

    /** Statements sent per batch, unless filtered. */
    private const BATCH_SIZE = 20;

    /**
     * Listen for batches. Registered on every request, not only in the
     * admin: Action Scheduler runs them from WP-Cron and WP-CLI too.
     */
    public static function init(): void {
        add_action( self::HOOK, [ self::class, 'process_batch' ] );
    }

    /**
     * Whether Action Scheduler is here to run the batches.
     *
     * @return bool
     */
    public static function available(): bool {
        return function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' );
    }

    /**
     * Who a year's send would reach, and who it leaves out.
     *
     * @param int $year A calendar year.
     * @return array{year: int, to_send: int[], already: int[], no_email: int[]}
     */
    public static function plan( int $year ): array {
        $plan = [
            'year'     => $year,
            'to_send'  => [],
            'already'  => [],
            'no_email' => [],
        ];
        foreach ( Helpers\statement_donor_ids( $year ) as $donor_id ) {
            if ( '' !== Helpers\statement_sent_on( $donor_id, $year ) ) {
                $plan['already'][] = $donor_id;
            } elseif ( ! Helpers\donor_can_be_emailed( $donor_id ) ) {
                $plan['no_email'][] = $donor_id;
            } else {
                $plan['to_send'][] = $donor_id;
            }
        }
        return $plan;
    }

    /**
     * The current or last send.
     *
     * @return array{run?: string, year?: int, donors?: int[], next?: int, sent?: int, skipped?: int, failed?: int, started?: string, finished?: string, paused?: string}
     */
    public static function state(): array {
        $state = get_option( self::OPTION, [] );
        return is_array( $state ) ? $state : [];
    }

    /**
     * Whether a send is under way: unfinished, with a batch still queued.
     *
     * Unfinished with nothing queued means it stopped, for example when a
     * batch failed. Starting again then finishes it.
     *
     * @return bool
     */
    public static function in_progress(): bool {
        $state = self::state();
        return $state && '' === (string) ( $state['finished'] ?? '' ) && self::available()
            && as_has_scheduled_action( self::HOOK );
    }

    /**
     * Start sending a year's statements to everyone who gave and doesn't
     * have theirs yet.
     *
     * @param int $year A calendar year.
     * @return int|\WP_Error How many statements will be sent, or why none.
     */
    public static function start( int $year ): int|\WP_Error {
        if ( ! self::available() ) {
            return new \WP_Error( 'no_queue', __( 'Sending everyone\'s statements needs WooCommerce, which sends them in the background.', 'shelterkit-donations' ) );
        }
        if ( self::in_progress() ) {
            return new \WP_Error( 'in_progress', __( 'Statements are already being sent. Wait for them to finish.', 'shelterkit-donations' ) );
        }
        if ( Live_Site::paused() ) {
            return new \WP_Error( 'paused', __( 'Statements to everyone go out in the background, and automatic emails are paused on this site.', 'shelterkit-donations' ) );
        }

        $plan = self::plan( $year );
        if ( ! $plan['to_send'] ) {
            /* translators: %d: a year. */
            return new \WP_Error( 'nothing_to_send', sprintf( __( 'No one is waiting for a %d statement.', 'shelterkit-donations' ), $year ) );
        }

        $run = Activity_Log::begin_run( 'annual_statements', [ 'year' => $year, 'donors' => count( $plan['to_send'] ) ], 'tool' );
        Activity_Log::leave_run();

        update_option( self::OPTION, [
            'run'      => $run,
            'year'     => $year,
            'donors'   => $plan['to_send'],
            'next'     => 0,
            'sent'     => 0,
            'skipped'  => 0,
            'failed'   => 0,
            'started'  => current_time( 'mysql' ),
            'finished' => '',
        ], false );

        as_enqueue_async_action( self::HOOK, [ $run ], self::GROUP );

        return count( $plan['to_send'] );
    }

    /**
     * Send one batch, then queue the next.
     *
     * @param mixed $run The send's run ID, as Action Scheduler passes it.
     */
    public static function process_batch( $run ): void {
        $run   = (string) $run;
        $state = self::state();
        if ( ( $state['run'] ?? '' ) !== $run || '' !== (string) ( $state['finished'] ?? '' ) ) {
            return; // Replaced by a newer send, or already done.
        }

        // On a copy of the site, stop before sending. Nothing is queued, so
        // the send waits until resume() carries it on.
        $paused = Live_Site::paused();
        if ( $paused ) {
            if ( empty( $state['paused'] ) ) {
                $state['paused'] = current_time( 'mysql' );
                update_option( self::OPTION, $state, false );
                Activity_Log::record_in_run( $run, 'automatic_emails_paused', 'email', $paused + [
                    'emails' => 'statements',
                    'year'   => (int) $state['year'],
                    'done'   => (int) $state['next'],
                    'total'  => count( (array) $state['donors'] ),
                ] );
            }
            return;
        }

        /**
         * How many statements one background batch sends.
         *
         * Lower it for a mail service that limits how fast a site can send.
         *
         * @since 4.2.0
         *
         * @param int $size Statements per batch. Default 20.
         */
        $size   = max( 1, (int) apply_filters( 'starter_shelter_statement_batch_size', self::BATCH_SIZE ) );
        $year   = (int) $state['year'];
        $donors = array_map( 'intval', (array) $state['donors'] );
        $batch  = array_slice( $donors, (int) $state['next'], $size );
        $counts = [ 'sent' => 0, 'skipped' => 0, 'failed' => 0 ];

        Activity_Log::resume_run( $run );
        foreach ( $batch as $donor_id ) {
            // Sent since the send started, from the Donors list.
            if ( '' !== Helpers\statement_sent_on( $donor_id, $year ) ) {
                ++$counts['skipped'];
                continue;
            }
            $result = Helpers\send_annual_statement( $donor_id, $year );
            if ( true === $result ) {
                ++$counts['sent'];
            } elseif ( is_wp_error( $result ) && in_array( $result->get_error_code(), [ 'no_donor_email', 'no_gifts' ], true ) ) {
                // The donor's email or gifts changed since the send started.
                ++$counts['skipped'];
            } else {
                ++$counts['failed'];
            }
        }

        $state['next'] = (int) $state['next'] + count( $batch );
        foreach ( $counts as $key => $count ) {
            $state[ $key ] = (int) ( $state[ $key ] ?? 0 ) + $count;
        }
        $finished = $state['next'] >= count( $donors );
        if ( $finished ) {
            $state['finished'] = current_time( 'mysql' );
        }
        update_option( self::OPTION, $state, false );

        Activity_Log::end_batch( $run, $counts, $finished );

        if ( ! $finished ) {
            as_enqueue_async_action( self::HOOK, [ $run ], self::GROUP );
        }
    }

    /**
     * Carry on a send that paused on a copy of the site, once the site is
     * confirmed as the live one.
     */
    public static function resume(): void {
        $state = self::state();
        if ( empty( $state['paused'] ) || '' !== (string) ( $state['finished'] ?? '' ) || ! self::available() ) {
            return;
        }
        unset( $state['paused'] );
        update_option( self::OPTION, $state, false );
        if ( ! as_has_scheduled_action( self::HOOK ) ) {
            as_enqueue_async_action( self::HOOK, [ (string) $state['run'] ], self::GROUP );
        }
    }

    /**
     * Drop any queued batch. On deactivation, when nothing would run it.
     */
    public static function unschedule(): void {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK );
        }
    }
}
