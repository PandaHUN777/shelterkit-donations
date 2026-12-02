<?php
/**
 * Guards for the sd_ → skdon_ storage move (#30), which 3.1 to 3.2.1 ran.
 *
 * The rename left `sd_` names in the code on purpose: markup, nonce actions,
 * URL parameters and the candle cookie (see KEEP). Anything else spelled
 * `sd_` or `_sd_` is a stored name that escaped the rename, or a new one
 * written with the old prefix. Either way it would read or write data the
 * migration has moved, and fail silently: a missing meta key reads as ''.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Starter_Shelter\Core\Stored_Names;

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
require_once dirname( __DIR__, 2 ) . '/includes/core/class-stored-names.php';

final class PrefixGuardTest extends TestCase {

	/**
	 * `sd_` names that are deliberately not storage, and why.
	 */
	private const KEEP = [
		// Nonce actions and nonce field names. Unchanged, so a nonce on a
		// cached page or an open tab still verifies after the upgrade.
		'sd_add_to_cart', 'sd_create_products', 'sd_dashboard_refresh', 'sd_data_config', 'sd_data_integrity',
		'sd_download_error_csv', 'sd_download_template', 'sd_export_counts', 'sd_export_memberships',
		'sd_export_report', 'sd_extend_', 'sd_import_export', 'sd_legacy_sync', 'sd_logo_moderation',
		'sd_membership_action', 'sd_membership_nonce', 'sd_meta_box_', 'sd_notify_family_', 'sd_preview_import',
		'sd_process_import', 'sd_product_mappings', 'sd_profile_action', 'sd_profile_nonce', 'sd_recheck_sync',
		'sd_recognition', 'sd_recognition_nonce', 'sd_repair_sync', 'sd_reprocess_nonce', 'sd_reprocess_order',
		'sd_resend_receipt_', 'sd_send_reminder_', 'sd_send_statement_', 'sd_view_receipt_',
		// Form field names, add-to-cart URL parameters and admin-notice query
		// arguments: markup and links, which can sit in a shelter's own pages.
		'sd_', 'sd_account_action', 'sd_action', 'sd_allocation', 'sd_allocations', 'sd_amount', 'sd_anonymous',
		'sd_biz_tiers', 'sd_campaign', 'sd_campaign_type', 'sd_count', 'sd_dashboard_period', 'sd_donor_levels',
		'sd_end_date', 'sd_goal', 'sd_ind_tiers', 'sd_list_publicly', 'sd_logo_attachment_id',
		'sd_membership_tier_filter', 'sd_membership_type', 'sd_restore_allocations', 'sd_save_data_config',
		'sd_save_product_mappings', 'sd_species',
		// Bulk-action values, settings-section ids, and meta box / dashboard
		// widget ids (screen preferences store these as values).
		'sd_data', 'sd_emails', 'sd_export_selected', 'sd_extend_30_days', 'sd_features', 'sd_general',
		'sd_notify_families', 'sd_pages', 'sd_processing_status', 'sd_resend_receipts', 'sd_send_reminders',
		'sd_dashboard_widget',
		// The candle cookie's name before 4.0, named in a comment.
		'sd_candles',
		// Read, never written, to recognise a site whose data still uses the
		// 2.x names: 4.0 stays inert there and says to install 3.2.1 first.
		'sd_products_created',
	];

	/** Shipped code. Docs, tests and history keep the old names on purpose. */
	private const SCAN = [ 'shelterkit-donations.php', 'includes', 'blocks', 'assets', 'config', 'templates' ];

	/** Files that may name old keys. None since 4.0 dropped the move from the 2.x names. */
	private const EXEMPT = [];

	public function test_no_stored_name_keeps_the_old_prefix(): void {
		$root  = dirname( __DIR__, 2 ) . '/';
		$found = [];

		foreach ( $this->files( $root ) as $file ) {
			$relative = substr( $file, strlen( $root ) );
			foreach ( file( $file ) ?: [] as $index => $line ) {
				if ( ! preg_match_all( '/(?<![A-Za-z0-9_$])(_?sd_[a-z0-9_]*)/', $line, $matches ) ) {
					continue;
				}
				foreach ( $matches[1] as $name ) {
					if ( str_starts_with( $name, '_sd_' ) || ! in_array( $name, self::KEEP, true ) ) {
						$found[] = sprintf( '%s:%d %s', $relative, $index + 1, $name );
					}
				}
			}
		}

		$this->assertSame(
			[],
			$found,
			"Stored names use skdon_ (#30). If one of these is markup, a nonce action or a URL parameter, add it to KEEP with the reason."
		);
	}

	public function test_every_stored_name_uses_the_prefix(): void {
		$lists = [
			Stored_Names::POST_TYPES, Stored_Names::TAXONOMIES, [ Stored_Names::TABLE ], Stored_Names::OPTIONS,
			Stored_Names::OPTION_PREFIXES, Stored_Names::TRANSIENTS, Stored_Names::TRANSIENT_PREFIXES,
			Stored_Names::USER_META, Stored_Names::USER_OPTIONS,
		];
		foreach ( $lists as $names ) {
			$this->assertSame( array_values( array_unique( $names ) ), $names, 'No duplicates.' );
			foreach ( $names as $name ) {
				$this->assertStringContainsString( 'skdon_', $name );
			}
		}
		// The renewal reminder's hook kept the plugin's older, longer prefix.
		$this->assertSame( [], array_diff( Stored_Names::CRON_HOOKS, [ 'skdon_cleanup_activity_log', 'starter_shelter_renewal_reminders' ] ) );
	}

	public function test_names_fit_core_limits(): void {
		foreach ( Stored_Names::POST_TYPES as $type ) {
			$this->assertLessThanOrEqual( 20, strlen( $type ), 'Post type names max out at 20 characters.' );
		}
		foreach ( Stored_Names::TAXONOMIES as $taxonomy ) {
			$this->assertLessThanOrEqual( 32, strlen( $taxonomy ), 'Taxonomy names max out at 32 characters.' );
		}
	}

	/** @return string[] */
	private function files( string $root ): array {
		$files = [];
		foreach ( self::SCAN as $path ) {
			if ( is_file( $root . $path ) ) {
				$files[] = $root . $path;
				continue;
			}
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $path, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				$relative = substr( $file->getPathname(), strlen( $root ) );
				if ( preg_match( '/\.(php|js|json|html)$/', $relative ) && ! in_array( $relative, self::EXEMPT, true ) && ! str_contains( $relative, '/build/' ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
		return $files;
	}
}
