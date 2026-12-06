<?php
/**
 * Every name the plugin stores data under.
 *
 * @package Starter_Shelter
 * @since 4.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's post types, taxonomies, table, options, transients, user meta
 * and cron hooks, by name, for uninstall.
 *
 * Uninstall runs without the plugin loaded, so it cannot ask the classes
 * that own these names. Until 4.0 it read the lists of the move from the
 * 2.x names (`sd_` to `skdon_`), which only held names that existed before
 * the move: options added since were never deleted. StoredNamesTest fails
 * when the code writes an option or transient this class doesn't list.
 *
 * Nothing here is matched by a bare `LIKE 'skdon\_%'` over every option: only
 * the prefixes below, each of which carries an ID after it.
 *
 * @since 4.0.0
 */
final class Stored_Names {

	public const POST_TYPES = [
		'skdon_donation',
		'skdon_donor',
		'skdon_membership',
		'skdon_memorial',
	];

	public const TAXONOMIES = [
		'skdon_campaign',
		'skdon_memorial_year',
		'skdon_donation_allocation',
	];

	/** The activity log, under the site's table prefix. */
	public const TABLE = 'skdon_activity_log';

	/**
	 * Options, by name. Includes the WooCommerce settings of the plugin's
	 * emails, the taxonomies' cached hierarchies and default terms, and the
	 * bookkeeping the 3.x move from the 2.x names left (`skdon_prefix_*`).
	 */
	public const OPTIONS = [
		'default_term_skdon_campaign',
		'default_term_skdon_donation_allocation',
		'default_term_skdon_memorial_year',
		'skdon_activity_log_db_version',
		'skdon_allocations_version',
		'skdon_business_membership_product_id',
		'skdon_campaign_children',
		'skdon_dates_normalised',
		'skdon_donation_allocation_children',
		'skdon_donation_product_id',
		'skdon_family_notified_reoffered',
		'skdon_family_notified_repaired',
		'skdon_legacy_sync_last_scan',
		'skdon_live_site',
		'skdon_membership_levels_version',
		'skdon_membership_product_id',
		'skdon_memorial_product_id',
		'skdon_memorial_year_children',
		'skdon_org_profile_migrated',
		'skdon_prefix_hold',
		'skdon_prefix_migration_report',
		'skdon_prefix_version',
		'skdon_products_created',
		'skdon_reminders_start',
		'skdon_settings_turned_on',
		'skdon_settings_version',
		'skdon_statement_run',
		'woocommerce_skdon_donation_receipt_settings',
		'woocommerce_skdon_donor_annual_summary_settings',
		'woocommerce_skdon_logo_approved_settings',
		'woocommerce_skdon_logo_rejected_settings',
		'woocommerce_skdon_membership_renewal_settings',
		'woocommerce_skdon_membership_renewed_settings',
		'woocommerce_skdon_membership_welcome_settings',
		'woocommerce_skdon_memorial_confirmation_settings',
		'woocommerce_skdon_memorial_family_notification_settings',
	];

	/** Options named by a prefix and an ID: Config overrides. */
	public const OPTION_PREFIXES = [
		'skdon_config_',
	];

	public const TRANSIENTS = [
		'skdon_dashboard_action_items',
		'skdon_menu_pending_count',
		'skdon_product_sync_check',
		'skdon_repair_result',
	];

	/** Transients named by a prefix and an ID. */
	public const TRANSIENT_PREFIXES = [
		'skdon_anon_candle_',
		'skdon_candle_rate_',
		'skdon_cart_rate_',
		'skdon_dashboard_stats_v2_',
		'skdon_donor_id_',
		'skdon_export_membership_ids_',
		'skdon_import_',
		'skdon_quick_add_',
	];

	public const USER_META = [
		'_skdon_candles',
	];

	/** Per-user options, stored as user meta behind the blog prefix. */
	public const USER_OPTIONS = [
		'skdon_dashboard_period',
	];

	public const CRON_HOOKS = [
		'skdon_cleanup_activity_log',
		'starter_shelter_renewal_reminders',
	];

	/** Action Scheduler hooks the plugin queues work under. */
	public const QUEUED_HOOKS = [
		'skdon_send_statements',
	];
}
