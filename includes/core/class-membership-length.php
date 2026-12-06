<?php
/**
 * How long a membership lasts: a year, or until it is cancelled (#99).
 *
 * @package Starter_Shelter
 * @subpackage Core
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

use Starter_Shelter\Admin\Activity_Log;
use Starter_Shelter\Admin\Settings;
use Starter_Shelter\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Memberships that don't expire.
 *
 * A membership is a dated record either way. One that doesn't expire has the
 * end date 9999-12-31, so every check for a current membership, which tests
 * end_date >= today, counts it as current, and the renewal reminders never
 * reach it. Anything that adds time to an end date has to leave this one
 * alone: 9999-12-31 plus a day is year 10000, which MySQL reads as NULL.
 *
 * With no expiry, buying another membership isn't a renewal. The newer one
 * replaces the member's earlier one of the same type: the earlier one ends the
 * day before the newer one starts and becomes a past membership, so the
 * member is listed once. If the newer one is refunded or removed, the earlier
 * one comes back. An individual and a business membership don't replace each
 * other.
 *
 * Changing the setting doesn't change memberships already recorded. Under
 * Settings → General, an administrator can make the current ones not expire.
 */
final class Membership_Length {

    /** The end date of a membership that doesn't expire. */
    public const NEVER = '9999-12-31';

    /** The settings key, under Settings → General, and its values. */
    public const SETTING   = 'membership_length';
    public const ONE_YEAR  = 'year';
    public const NO_EXPIRY = 'none';

    /** On a membership another replaced: the one that replaced it. */
    public const REPLACED_BY_META = '_skdon_replaced_by';

    /** The admin-post action that makes the current memberships not expire. */
    public const MAKE_LASTING = 'skdon_memberships_no_expiry';

    /** The Settings screen's message after it, and the count. */
    public const DONE_ARG  = 'skdon_no_expiry';
    public const COUNT_ARG = 'skdon_count';

    /**
     * Register hooks.
     */
    public static function init(): void {
        // A membership refunded, or its refund undone (#34). The refund
        // handler changes the status directly, so no status hook fires.
        add_action( 'starter_shelter_gift_refunded', [ self::class, 'sync' ] );
        // A membership moved to the trash, or restored from it.
        add_action( 'transition_post_status', [ self::class, 'status_changed' ], 10, 3 );
        add_action( 'before_delete_post', [ self::class, 'deleting' ] );
        add_action( 'admin_post_' . self::MAKE_LASTING, [ self::class, 'handle_make_lasting' ] );
    }

    /**
     * The lengths the setting offers.
     *
     * @return array<string, string>
     */
    public static function lengths(): array {
        return [
            self::ONE_YEAR  => __( '1 year', 'shelterkit-donations' ),
            self::NO_EXPIRY => __( 'Doesn\'t expire', 'shelterkit-donations' ),
        ];
    }

    /**
     * Whether new memberships end: true unless set not to.
     */
    public static function memberships_expire(): bool {
        return self::NO_EXPIRY !== Settings::get( 'membership_length', self::ONE_YEAR );
    }

    /**
     * The end date of a membership that starts on a day, as set.
     *
     * @param \DateTimeImmutable $start The day it starts.
     * @return string Y-m-d.
     */
    public static function end_date( \DateTimeImmutable $start ): string {
        return self::memberships_expire() ? $start->modify( '+1 year' )->format( 'Y-m-d' ) : self::NEVER;
    }

    /**
     * Whether an end date is the one a membership that doesn't expire has.
     *
     * @param string $end_date A stored end date.
     */
    public static function never_ends( string $end_date ): bool {
        return self::NEVER === trim( $end_date );
    }

    // ─── One membership replaces another ───────────────────────────

    /**
     * Keep one current membership per member and type when they don't
     * expire: the one that started last, or of two that started the same
     * day, the one recorded last. Each of the others ends the day before it
     * starts.
     *
     * @param int    $donor_id  The member.
     * @param string $type      individual or business.
     * @param int    $leave_out A membership about to be deleted.
     * @return int[] The memberships it replaced.
     */
    public static function replace_older( int $donor_id, string $type, int $leave_out = 0 ): array {
        $lasting = array_values( array_filter(
            self::lasting_memberships( $donor_id ),
            static fn ( int $id ) => $id !== $leave_out && self::type_of( $id ) === $type
        ) );
        if ( count( $lasting ) < 2 ) {
            return [];
        }

        usort( $lasting, static function ( int $a, int $b ): int {
            return [ (string) get_post_meta( $a, '_skdon_start_date', true ), $a ]
                <=> [ (string) get_post_meta( $b, '_skdon_start_date', true ), $b ];
        } );
        $current = array_pop( $lasting );
        $ends    = self::day_before_start( $current );
        if ( null === $ends ) {
            return [];
        }

        foreach ( $lasting as $older ) {
            update_post_meta( $older, '_skdon_end_date', $ends );
            update_post_meta( $older, self::REPLACED_BY_META, $current );

            /**
             * A membership that doesn't expire was replaced by a newer one
             * of the same member and type (#99), and has ended.
             *
             * @param int $older   The membership that ended.
             * @param int $current The one that replaced it.
             */
            do_action( 'starter_shelter_membership_replaced', $older, $current );
        }
        return $lasting;
    }

    /**
     * Bring back the memberships one replaced, now that it no longer
     * counts: refunded, cancelled at checkout, trashed or deleted.
     *
     * One whose end date was changed since, by hand, is left as it is.
     *
     * @param int $membership_id The membership that replaced them.
     * @param int $leave_out     A membership about to be deleted.
     * @return int[] The memberships brought back.
     */
    public static function restore_replaced( int $membership_id, int $leave_out = 0 ): array {
        $ends = self::day_before_start( $membership_id );
        $back = [];
        foreach ( self::replaced_by( $membership_id ) as $older ) {
            delete_post_meta( $older, self::REPLACED_BY_META );
            if ( null === $ends || (string) get_post_meta( $older, '_skdon_end_date', true ) !== $ends ) {
                continue;
            }
            update_post_meta( $older, '_skdon_end_date', self::NEVER );
            $back[] = $older;

            /**
             * A membership that doesn't expire is current again: the one
             * that replaced it no longer counts (#99).
             *
             * @param int $older         The membership brought back.
             * @param int $membership_id The one that had replaced it.
             */
            do_action( 'starter_shelter_membership_restored', $older, $membership_id );
        }

        // Two brought back, or one beside another current one: still one
        // current membership per member and type.
        foreach ( array_unique( array_map( [ self::class, 'member_and_type' ], $back ), SORT_REGULAR ) as [ $donor_id, $type ] ) {
            self::replace_older( $donor_id, $type, $leave_out );
        }
        return $back;
    }

    /**
     * After a membership's refund state, or its status, changed: replace
     * the older ones while it counts, bring them back when it doesn't.
     *
     * @param int $membership_id A record the refund handler changed, or a
     *                           membership whose status changed.
     */
    public static function sync( $membership_id ): void {
        $membership_id = (int) $membership_id;
        if ( 'skdon_membership' !== get_post_type( $membership_id ) ) {
            return;
        }
        if ( 'publish' === get_post_status( $membership_id ) ) {
            [ $donor_id, $type ] = self::member_and_type( $membership_id );
            self::replace_older( $donor_id, $type );
        } else {
            self::restore_replaced( $membership_id );
        }
    }

    /**
     * A membership moved to the trash or restored from it. A new one is
     * dealt with by the code that creates it, once its fields are saved.
     *
     * @param string   $new_status The new status.
     * @param string   $old_status The old one.
     * @param \WP_Post $post       The post.
     */
    public static function status_changed( $new_status, $old_status, $post ): void {
        if ( ! $post instanceof \WP_Post || 'skdon_membership' !== $post->post_type || $new_status === $old_status ) {
            return;
        }
        if ( in_array( $old_status, [ 'new', 'auto-draft' ], true ) ) {
            return;
        }
        if ( 'publish' === $new_status || 'publish' === $old_status ) {
            self::sync( $post->ID );
        }
    }

    /**
     * A membership is about to be deleted.
     *
     * @param int $post_id The post.
     */
    public static function deleting( $post_id ): void {
        $post_id = (int) $post_id;
        if ( 'skdon_membership' === get_post_type( $post_id ) ) {
            self::restore_replaced( $post_id, $post_id );
        }
    }

    // ─── Making current memberships not expire ─────────────────────

    /**
     * Current memberships that end on a date: not ended, not cancelled.
     *
     * @return int[]
     */
    public static function dated_current(): array {
        return array_map( 'intval', get_posts( [
            'post_type'   => 'skdon_membership',
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields'      => 'ids',
            'orderby'     => 'ID',
            'order'       => 'ASC',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- an admin screen, once.
            'meta_query'  => [
                [
                    'key'     => '_skdon_end_date',
                    'value'   => Helpers\site_today(),
                    'compare' => '>=',
                    'type'    => 'DATE',
                ],
                [
                    'key'     => '_skdon_end_date',
                    'value'   => self::NEVER,
                    'compare' => '!=',
                ],
            ],
        ] ) );
    }

    /**
     * Make every current membership that ends on a date not expire, as one
     * Activity Log entry with each membership under it. A member with two of
     * the same type keeps the one that started last.
     *
     * @return int How many changed.
     */
    public static function make_current_lasting(): int {
        $ids = self::dated_current();
        $run = Activity_Log::begin_run( 'memberships_no_expiry', [], 'tool' );

        $members = [];
        foreach ( $ids as $id ) {
            update_post_meta( $id, '_skdon_end_date', self::NEVER );
            /** This action is documented in includes/admin/class-quick-actions.php */
            do_action( 'starter_shelter_membership_extended', $id, self::NEVER );
            $members[] = self::member_and_type( $id );
        }
        foreach ( array_unique( $members, SORT_REGULAR ) as [ $donor_id, $type ] ) {
            self::replace_older( $donor_id, $type );
        }

        Activity_Log::finish_run( $run, [ 'changed' => count( $ids ) ] );
        return count( $ids );
    }

    /**
     * The Settings screen's button.
     */
    public static function handle_make_lasting(): void {
        check_admin_referer( self::MAKE_LASTING );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'shelterkit-donations' ), '', [ 'response' => 403 ] );
        }

        $changed = self::memberships_expire() ? 0 : self::make_current_lasting();

        wp_safe_redirect( add_query_arg(
            [ self::DONE_ARG => 'done', self::COUNT_ARG => $changed ],
            admin_url( 'admin.php?page=shelterkit-donations-settings&tab=general' )
        ) );
        exit;
    }

    // ─── Lookups ────────────────────────────────────────────────────

    /**
     * A member's current memberships that don't expire.
     *
     * @param int $donor_id The member.
     * @return int[]
     */
    private static function lasting_memberships( int $donor_id ): array {
        if ( $donor_id <= 0 ) {
            return [];
        }
        return array_map( 'intval', get_posts( [
            'post_type'   => 'skdon_membership',
            'post_status' => 'publish',
            'numberposts' => -1,
            'fields'      => 'ids',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one member's memberships.
            'meta_query'  => [
                [ 'key' => '_skdon_donor_id', 'value' => $donor_id ],
                [ 'key' => '_skdon_end_date', 'value' => self::NEVER ],
            ],
        ] ) );
    }

    /**
     * The memberships one replaced.
     *
     * @param int $membership_id The membership.
     * @return int[]
     */
    private static function replaced_by( int $membership_id ): array {
        return array_map( 'intval', get_posts( [
            'post_type'   => 'skdon_membership',
            'post_status' => 'any',
            'numberposts' => -1,
            'fields'      => 'ids',
            'meta_key'    => self::REPLACED_BY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- a rarely-set key.
            'meta_value'  => $membership_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a rarely-set key.
        ] ) );
    }

    /**
     * A membership's type: individual or business.
     *
     * @param int $membership_id The membership.
     */
    private static function type_of( int $membership_id ): string {
        return (string) get_post_meta( $membership_id, '_skdon_membership_type', true ) ?: 'individual';
    }

    /**
     * A membership's member and type.
     *
     * @param int $membership_id The membership.
     * @return array{0: int, 1: string} Its member and type.
     */
    private static function member_and_type( int $membership_id ): array {
        return [ (int) get_post_meta( $membership_id, '_skdon_donor_id', true ), self::type_of( $membership_id ) ];
    }

    /**
     * The day before a membership starts: when one it replaces ends.
     *
     * @param int $membership_id The membership.
     * @return string|null Y-m-d, or null without a readable start date.
     */
    private static function day_before_start( int $membership_id ): ?string {
        $start = Helpers\local_date( (string) get_post_meta( $membership_id, '_skdon_start_date', true ) );
        return $start ? $start->modify( '-1 day' )->format( 'Y-m-d' ) : null;
    }
}
