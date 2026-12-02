<?php
/**
 * Integration tests for uninstall data handling.
 *
 * Data is preserved by default; only an explicit opt-in purges plugin-owned
 * records, and even then WooCommerce products and the media library survive.
 *
 * (The activity-log table DROP is guarded by an existence check and not
 * created here, so these tests stay within the suite's per-test transaction —
 * DDL would implicitly commit it.)
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Integration;

use WP_UnitTestCase;

final class UninstallTest extends WP_UnitTestCase {

    public function set_up(): void {
        parent::set_up();
        require_once dirname( __DIR__, 2 ) . '/includes/uninstall-cleanup.php';
    }

    public function tear_down(): void {
        delete_option( 'starter_shelter_options' );
        parent::tear_down();
    }

    /** @return array{memorial:int,donor:int,term:int,user:int,attachment:int,post:int} */
    private function seed(): array {
        $memorial = self::factory()->post->create( [ 'post_type' => 'skdon_memorial' ] );
        $donor    = self::factory()->post->create( [ 'post_type' => 'skdon_donor' ] );

        $term = wp_insert_term( 'Spring Drive', 'skdon_campaign' );
        $term_id = is_array( $term ) ? (int) $term['term_id'] : 0;

        $user = self::factory()->user->create();
        update_user_meta( $user, '_skdon_candles', [ $memorial ] );

        update_option( 'skdon_products_created', 1 );
        set_transient( 'skdon_candle_rate_test', time(), 60 );

        // Controls that must survive a purge.
        $attachment = self::factory()->attachment->create( [ 'post_mime_type' => 'image/jpeg' ] );
        $post       = self::factory()->post->create(); // ordinary post

        return compact( 'memorial', 'donor', 'term_id', 'user', 'attachment', 'post' );
    }

    public function test_opt_in_purges_plugin_data_but_keeps_wc_and_media(): void {
        $s = $this->seed();
        update_option( 'starter_shelter_options', [ 'delete_data_on_uninstall' => true ] );

        starter_shelter_run_uninstall();
        wp_cache_flush(); // Raw $wpdb deletes bypass the object cache.

        // Plugin-owned data is gone.
        $this->assertNull( get_post( $s['memorial'] ) );
        $this->assertNull( get_post( $s['donor'] ) );
        $this->assertSame( 0, (int) ( new \WP_Term_Query() )->query( [ 'taxonomy' => 'skdon_campaign', 'hide_empty' => false, 'count' => true ] ) );
        $this->assertSame( '', get_user_meta( $s['user'], '_skdon_candles', true ) );
        $this->assertFalse( get_option( 'skdon_products_created' ) );
        $this->assertFalse( get_transient( 'skdon_candle_rate_test' ) );

        // Shared / WooCommerce-owned data is preserved.
        $this->assertInstanceOf( \WP_Post::class, get_post( $s['attachment'] ), 'Media library kept.' );
        $this->assertInstanceOf( \WP_Post::class, get_post( $s['post'] ), 'Non-plugin posts kept.' );
    }

    public function test_preserves_everything_without_opt_in(): void {
        $s = $this->seed();
        // No opt-in (option absent / flag off).
        update_option( 'starter_shelter_options', [ 'delete_data_on_uninstall' => false ] );

        starter_shelter_run_uninstall();
        wp_cache_flush();

        $this->assertInstanceOf( \WP_Post::class, get_post( $s['memorial'] ), 'Records preserved by default.' );
        $this->assertSame( [ $s['memorial'] ], array_map( 'intval', get_user_meta( $s['user'], '_skdon_candles', true ) ) );
        $this->assertSame( 1, (int) get_option( 'skdon_products_created' ) );
    }

    /**
     * Purging deletes by name (#30). It used to delete every option and
     * transient matching `sd\_%`, which included other plugins'.
     */
    public function test_purge_leaves_other_plugins_sd_options_alone(): void {
        update_option( 'sd_neighbour_setting', 'keep' );
        set_transient( 'sd_neighbour_cache', 'keep' );
        update_option( 'starter_shelter_options', [ 'delete_data_on_uninstall' => true ] );

        starter_shelter_run_uninstall();
        wp_cache_flush();

        $this->assertSame( 'keep', get_option( 'sd_neighbour_setting' ) );
        $this->assertSame( 'keep', get_transient( 'sd_neighbour_cache' ) );
    }

    /**
     * Every option, transient and per-user option the plugin stores, by
     * name. Until 4.0 the options added since 3.1 (the settings version, the
     * family-notification repair, the date repair) survived a purge.
     */
    public function test_purge_removes_every_stored_name(): void {
        $names = \Starter_Shelter\Core\Stored_Names::class;
        $user  = self::factory()->user->create();
        foreach ( $names::OPTIONS as $option ) {
            update_option( $option, 1 );
        }
        update_option( 'skdon_config_settings_pet_species', [ 'dog' => 'Dog' ] );
        foreach ( $names::TRANSIENTS as $transient ) {
            set_transient( $transient, 1 );
        }
        foreach ( $names::TRANSIENT_PREFIXES as $prefix ) {
            set_transient( $prefix . '42', 1 );
        }
        foreach ( $names::USER_OPTIONS as $option ) {
            update_user_option( $user, $option, 'year' );
        }
        update_option( 'starter_shelter_options', [ 'delete_data_on_uninstall' => true ] );

        starter_shelter_run_uninstall();
        wp_cache_flush();

        foreach ( $names::OPTIONS as $option ) {
            $this->assertFalse( get_option( $option ), $option );
        }
        $this->assertFalse( get_option( 'skdon_config_settings_pet_species' ) );
        foreach ( $names::TRANSIENTS as $transient ) {
            $this->assertFalse( get_transient( $transient ), $transient );
        }
        foreach ( $names::TRANSIENT_PREFIXES as $prefix ) {
            $this->assertFalse( get_transient( $prefix . '42' ), $prefix );
        }
        foreach ( $names::USER_OPTIONS as $option ) {
            $this->assertFalse( get_user_option( $option, $user ), $option );
        }
    }
}
