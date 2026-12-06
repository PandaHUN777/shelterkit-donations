<?php
/**
 * Plugin Name: ShelterKit Donations
 * Plugin URI: https://github.com/jwincek/shelterkit-donations
 * Description: Animal shelter donations, memberships, and memorials management using WordPress 6.9+ Abilities API.
 * Version: 4.2.0
 * Requires at least: 6.9
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Author: Jerome Wincek
 * Author URI: https://github.com/jwincek
 * License: GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: shelterkit-donations
 * Domain Path: /languages
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

// Plugin constants.
define( 'STARTER_SHELTER_VERSION', '4.2.0' );
define( 'STARTER_SHELTER_FILE', __FILE__ );
define( 'STARTER_SHELTER_PATH', plugin_dir_path( __FILE__ ) );
define( 'STARTER_SHELTER_URL', plugin_dir_url( __FILE__ ) );
define( 'STARTER_SHELTER_CONFIG_PATH', STARTER_SHELTER_PATH . 'config/' );

// Autoloader for plugin classes.
spl_autoload_register( function ( string $class ): void {
    $prefix = 'Starter_Shelter\\';
    $base_dir = STARTER_SHELTER_PATH . 'includes/';

    $len = strlen( $prefix );
    if ( strncmp( $prefix, $class, $len ) !== 0 ) {
        return;
    }

    $relative_class = substr( $class, $len );
    $parts = explode( '\\', $relative_class );
    $class_name = array_pop( $parts );

    // Convert namespace parts to directory path.
    $path = strtolower( str_replace( '_', '-', implode( '/', $parts ) ) );

    // Convert class name to file name.
    $file_name = 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

    $file = $base_dir . ( $path ? $path . '/' : '' ) . $file_name;

    if ( file_exists( $file ) ) {
        require $file;
    }
} );

/**
 * Tell an administrator that this site's data predates 3.1, so 4.0 can't
 * use it until 3.2.1 has moved it.
 *
 * @since 4.0.0
 */
function starter_shelter_needs_3_2_1_notice(): void {
    if ( ! current_user_can( 'activate_plugins' ) ) {
        return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || ! in_array( $screen->id, [ 'dashboard', 'plugins', 'plugins-network' ], true ) ) {
        return;
    }
    printf(
        '<div class="notice notice-error"><p>%s</p></div>',
        wp_kses(
            sprintf(
                /* translators: %s: link to the ShelterKit Donations 3.2.1 release. */
                __( '<strong>ShelterKit Donations is paused.</strong> This site’s donations, donors, memberships and memorials are still stored the way Shelter Donations 2.x and ShelterKit Donations 3.0 stored them, which 4.0 can’t read. Install %s first: it moves the data on its first page load. Then update to 4.0.', 'shelterkit-donations' ),
                '<a href="https://github.com/jwincek/shelterkit-donations/releases/tag/v3.2.1">ShelterKit Donations 3.2.1</a>'
            ),
            [ 'strong' => [], 'a' => [ 'href' => [] ] ]
        )
    );
}

// 4.0 no longer moves data from the 2.x names (`sd_` to `skdon_`): 3.1 to
// 3.2.1 did that on their first request. A site still on 2.x or 3.0 keeps
// its data under the old names, and running against it would show an empty
// plugin and create its products again, so the plugin stays inert there and
// says to install 3.2.1 first. Every 2.x and 3.0 activation wrote this
// option, and the move renamed it; it is only read, never written.
if ( null !== get_option( 'sd_products_created', null ) ) {
    add_action( 'admin_notices', 'starter_shelter_needs_3_2_1_notice' );
    return;
}

/**
 * Initialize the plugin.
 *
 * @since 1.0.0
 */
function starter_shelter_init(): void {
    // Check WordPress version.
    if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) ) {
        add_action( 'admin_notices', function (): void {
            printf(
                '<div class="error"><p>%s</p></div>',
                esc_html__( 'ShelterKit Donations requires WordPress 6.9 or higher.', 'shelterkit-donations' )
            );
        } );
        return;
    }

    // Initialize config loader. This also initializes Field_Manifest
    // so Config::get('entities') can merge manifest sections in.
    Starter_Shelter\Core\Config::init( STARTER_SHELTER_CONFIG_PATH );

    // Initialize CPT and taxonomy registration.
    Starter_Shelter\Core\CPT_Registry::init();

    // Who may see and change records: a memorial's private fields stay out
    // of core REST for anyone who can't edit it.
    Starter_Shelter\Core\Record_Privacy::init();

    // Register skdon_campaign term meta (_skdon_goal, _skdon_end_date) for REST
    // and add matching fields to the WP term-edit form. Runs from
    // starter_shelter_init so register_term_meta hooks to `init` in
    // both admin AND frontend/REST contexts.
    Starter_Shelter\Admin\Campaign_Admin::init();

    // Initialize entity hydrator.
    Starter_Shelter\Core\Entity_Hydrator::init();

    // The Refunded status, registered with or without WooCommerce so
    // refunded records always display correctly (#34).
    Starter_Shelter\WooCommerce\Refund_Handler::register();

    // Memberships that don't expire: one replacing another, and making the
    // current ones not expire (#99).
    Starter_Shelter\Core\Membership_Length::init();

    // Initialize helpers.
    require_once STARTER_SHELTER_PATH . 'includes/core/helpers.php';
    require_once STARTER_SHELTER_PATH . 'includes/core/internal-processing.php';
}
add_action( 'plugins_loaded', 'starter_shelter_init', 10 );

/**
 * Register ability categories.
 *
 * @since 1.0.0
 */
function starter_shelter_register_ability_categories(): void {
    wp_register_ability_category( 'shelterkit-donations', [
        'label'       => __( 'ShelterKit Donations', 'shelterkit-donations' ),
        'description' => __( 'Abilities for managing animal shelter donations.', 'shelterkit-donations' ),
    ] );

    wp_register_ability_category( 'shelter-memberships', [
        'label'       => __( 'Shelter Memberships', 'shelterkit-donations' ),
        'description' => __( 'Abilities for managing shelter memberships.', 'shelterkit-donations' ),
    ] );

    wp_register_ability_category( 'shelter-memorials', [
        'label'       => __( 'Shelter Memorials', 'shelterkit-donations' ),
        'description' => __( 'Abilities for managing memorial donations.', 'shelterkit-donations' ),
    ] );

    wp_register_ability_category( 'shelter-donors', [
        'label'       => __( 'Shelter Donors', 'shelterkit-donations' ),
        'description' => __( 'Abilities for managing donor profiles.', 'shelterkit-donations' ),
    ] );

    wp_register_ability_category( 'shelter-reports', [
        'label'       => __( 'Shelter Reports', 'shelterkit-donations' ),
        'description' => __( 'Abilities for generating shelter reports.', 'shelterkit-donations' ),
    ] );
}
add_action( 'wp_abilities_api_categories_init', 'starter_shelter_register_ability_categories' );

/**
 * Register abilities.
 *
 * @since 1.0.0
 */
function starter_shelter_register_abilities(): void {
    Starter_Shelter\Abilities\Provider::register_abilities();
}
add_action( 'wp_abilities_api_init', 'starter_shelter_register_abilities' );

/**
 * Declare WooCommerce feature compatibility.
 *
 * The plugin reads and writes orders through the WC_Order API, and the one
 * place with raw order queries (the legacy-order scanner) branches on
 * OrderUtil::custom_orders_table_usage_is_enabled() to hit the wc_orders
 * tables when HPOS is active. It is therefore compatible with High-Performance
 * Order Storage (custom order tables). Declaring it stops WooCommerce flagging
 * the plugin as incompatible and unblocks admins enabling HPOS.
 *
 * Runs on before_woocommerce_init — the hook WooCommerce documents for
 * feature-compatibility declarations.
 *
 * @since 1.2.0
 */
function starter_shelter_declare_wc_compatibility(): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
    }
}
add_action( 'before_woocommerce_init', 'starter_shelter_declare_wc_compatibility' );

/**
 * Initialize WooCommerce integration.
 *
 * @since 1.0.0
 */
function starter_shelter_woocommerce_init(): void {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Initialize product mapper (loads product config).
    Starter_Shelter\WooCommerce\Product_Mapper::init();

    // Initialize order handler (processes completed orders).
    Starter_Shelter\WooCommerce\Order_Handler::init();

    // Refunds and cancellations reach the records orders produced (#34).
    Starter_Shelter\WooCommerce\Refund_Handler::init();

    // Initialize cart handler (AJAX add-to-cart for donation forms).
    Starter_Shelter\WooCommerce\Cart_Handler::init();

    // Initialize My Account (donor dashboard endpoints).
    Starter_Shelter\WooCommerce\My_Account::init();

    // Replace single-product templates for mapped products with the matching form block.
    Starter_Shelter\WooCommerce\Product_Page_Override::init();
}
add_action( 'plugins_loaded', 'starter_shelter_woocommerce_init', 20 );

/**
 * Initialize email factory.
 *
 * @since 1.0.0
 */
function starter_shelter_emails_init(): void {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Initialize email factory (registers all emails from config).
    // Note: class-config-email.php is loaded by the factory when WC_Email is available.
    Starter_Shelter\Emails\Email_Factory::init();
}
add_action( 'plugins_loaded', 'starter_shelter_emails_init', 20 );

/**
 * Register block bindings sources and interactivity stores.
 *
 * @since 1.0.0
 */
function starter_shelter_register_block_bindings(): void {
    require_once STARTER_SHELTER_PATH . 'includes/blocks/register-bindings.php';
    require_once STARTER_SHELTER_PATH . 'includes/blocks/register-stores.php';
    require_once STARTER_SHELTER_PATH . 'includes/templates/register-templates.php';
}
add_action( 'init', 'starter_shelter_register_block_bindings', 20 );

/**
 * Register block editor assets.
 *
 * @since 2.0.0
 */
function starter_shelter_register_block_editor(): void {
    require_once STARTER_SHELTER_PATH . 'includes/blocks/register-editor.php';
}
add_action( 'init', 'starter_shelter_register_block_editor', 25 );

/**
 * Initialize admin functionality.
 *
 * @since 1.0.0
 */
function starter_shelter_admin_init(): void {
    if ( ! is_admin() ) {
        return;
    }

    // Initialize main admin menu (must be first).
    Starter_Shelter\Admin\Menu::init();

    // Host the shared Shelter Details screen, but only if THIS plugin's copy of
    // the profile class is the one that won the version negotiation. Testing
    // class_exists() instead would be true in every plugin carrying a copy, so
    // each would register the screen and the shelter would see one "Shelter
    // Details" entry per installed ShelterKit plugin — all editing the same
    // option. Comparing against winner() is what makes exactly one host it.
    if ( class_exists( 'ShelterKit_Profile_Versions' )
        && ShelterKit_Profile_Versions::winner() === STARTER_SHELTER_PATH . 'includes/shelterkit/class-shelterkit-profile.php'
    ) {
        add_action( 'admin_menu', static function (): void {
            ShelterKit_Profile::add_settings_page( Starter_Shelter\Admin\Menu::MENU_SLUG );
        } );
    }

    // Initialize settings page.
    Starter_Shelter\Admin\Settings::init();

    // One-time move of the organisation fields into the shared profile. Runs
    // after the profile registry has loaded on plugins_loaded.
    add_action( 'admin_init', [ Starter_Shelter\Admin\Settings::class, 'maybe_migrate_organization_to_profile' ], 5 );

    // Initialize reports page.
    Starter_Shelter\Admin\Reports::init();

    // Initialize dashboard widget.
    Starter_Shelter\Admin\Dashboard_Widget::init();

    // Initialize custom list columns for CPTs.
    Starter_Shelter\Admin\List_Columns::init();

    // Initialize logo moderation page.
    Starter_Shelter\Admin\Logo_Moderation::init();

    // Initialize auto-generated meta boxes.
    Starter_Shelter\Admin\Meta_Boxes::init();

    // Initialize data integrity tools.
    Starter_Shelter\Admin\Data_Integrity::init();

    // Initialize quick actions and bulk operations.
    Starter_Shelter\Admin\Quick_Actions::init();

    // Quick Add: gifts received by mail, in person or at an event.
    Starter_Shelter\Admin\Donation_Quick_Add::init();
    Starter_Shelter\Admin\Membership_Quick_Add::init();
    Starter_Shelter\Admin\Memorial_Quick_Add::init();

    // Year-End Giving Statements: every donor's statement at once (#94).
    Starter_Shelter\Admin\Statements_Page::init();

    // Initialize import/export tools.
    Starter_Shelter\Admin\Import_Export_Page::init();

    // Initialize legacy order sync.
    Starter_Shelter\Admin\Legacy_Sync_Page::init();

    // Initialize product sync checker.
    Starter_Shelter\Admin\Product_Sync_Checker::init();
}
add_action( 'plugins_loaded', 'starter_shelter_admin_init', 25 );

/**
 * Initialize the activity log on every request, not only in wp-admin.
 *
 * Its listeners have to hear events wherever they happen: a block checkout
 * runs in a REST request, payment webhooks and WP-CLI are not wp-admin, and
 * the daily cleanup fires from wp-cron.php. It used to be started with the
 * admin screens, behind is_admin(), so it heard only what happened in
 * wp-admin and its cleanup callback was never registered when the event ran
 * (#22). Registered after starter_shelter_admin_init so its submenu keeps
 * its place.
 */
function starter_shelter_activity_log_init(): void {
    Starter_Shelter\Admin\Activity_Log::init();

    // The daily cleanup also deletes uploads that unfinished imports left.
    add_action( 'skdon_cleanup_activity_log', [ Starter_Shelter\Admin\Import_Export\CSV_Importer::class, 'delete_stale_uploads' ], 10, 0 );

    // Tools → Export / Erase Personal Data (#38).
    Starter_Shelter\Admin\Privacy::init();
}
add_action( 'plugins_loaded', 'starter_shelter_activity_log_init', 25 );

/**
 * Initialize cron jobs.
 *
 * @since 1.0.0
 */
function starter_shelter_cron_init(): void {
    // Initialize renewal reminder cron.
    Starter_Shelter\Cron\Renewal_Reminder::init();

    // The page a reminder's "stop these reminders" link opens (#93).
    Starter_Shelter\Emails\Reminder_Opt_Out::init();

    // Year-end giving statements, sent in the background (#94).
    Starter_Shelter\Cron\Statement_Run::init();

    // Automatic emails wait on a copy of the site (#98).
    Starter_Shelter\Emails\Live_Site::init();
}
add_action( 'plugins_loaded', 'starter_shelter_cron_init', 25 );

/**
 * Register custom blocks.
 *
 * @since 1.0.0
 */
function starter_shelter_register_blocks(): void {
    // Register block category.
    add_filter( 'block_categories_all', function ( array $categories ): array {
        return array_merge(
            [
                [
                    'slug'  => 'shelterkit-donations',
                    'title' => __( 'ShelterKit Donations', 'shelterkit-donations' ),
                    'icon'  => 'heart',
                ],
            ],
            $categories
        );
    } );

    // Register shared form feedback styles (success/error messages, field
    // validation, anonymous explainer, submit button, form header).
    wp_register_style(
        'sd-form-feedback',
        STARTER_SHELTER_URL . 'blocks/shared/form-feedback.css',
        [],
        filemtime( STARTER_SHELTER_PATH . 'blocks/shared/form-feedback.css' )
    );

    // The Accent control the form and wall blocks' editors share. Their
    // edit.asset.php lists this handle, so it must exist before the blocks
    // register their editor scripts below.
    wp_register_script(
        'skdon-accent-control',
        STARTER_SHELTER_URL . 'blocks/shared/accent-control.js',
        [ 'wp-block-editor', 'wp-element', 'wp-i18n' ],
        (string) filemtime( STARTER_SHELTER_PATH . 'blocks/shared/accent-control.js' ),
        false
    );
    wp_set_script_translations( 'skdon-accent-control', 'shelterkit-donations' );

    // Register blocks from blocks directory.
    $blocks_dir = STARTER_SHELTER_PATH . 'blocks/';

    if ( is_dir( $blocks_dir ) ) {
        $blocks = glob( $blocks_dir . '*/block.json' );

        foreach ( $blocks as $block_json ) {
            register_block_type( dirname( $block_json ) );
        }
    }

    // Add shared feedback styles as dependency for form blocks.
    //
    // Core derives the style handle from the block name, which is frozen as
    // shelter-donations/<block>, so this prefix is frozen with it. 3.0.0
    // renamed it with the plugin, the lookup matched nothing, and the
    // stylesheet that hides the success and error boxes never loaded (#19).
    $form_blocks = [ 'donation-form', 'memorial-form', 'membership-form' ];
    foreach ( $form_blocks as $block ) {
        $handle = 'shelter-donations-' . $block . '-style';
        $style = wp_styles()->query( $handle );
        if ( $style ) {
            $style->deps[] = 'sd-form-feedback';
        }
    }
}
add_action( 'init', 'starter_shelter_register_blocks' );

/**
 * Register REST API endpoints.
 *
 * @since 1.0.0
 */
function starter_shelter_register_rest_api(): void {
    require_once STARTER_SHELTER_PATH . 'includes/rest/class-rest-controller.php';
    require_once STARTER_SHELTER_PATH . 'includes/rest/class-candles-controller.php';
}
add_action( 'plugins_loaded', 'starter_shelter_register_rest_api', 15 );

/**
 * Plugin activation.
 *
 * @since 1.0.0
 */
function starter_shelter_activate(): void {
    // Run activator tasks (creates products, etc.).
    Starter_Shelter\Core\Activator::activate();
}
register_activation_hook( __FILE__, 'starter_shelter_activate' );

/**
 * Create products after WooCommerce loads (if not already done).
 *
 * @since 2.0.0
 */
function starter_shelter_maybe_setup_products(): void {
    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    Starter_Shelter\Core\Activator::maybe_create_products();
}
add_action( 'admin_init', 'starter_shelter_maybe_setup_products' );

// One-time upgrade to the canonical fund list (#21). After product setup, so
// a fresh site's variations exist to be linked.
add_action( 'admin_init', [ Starter_Shelter\Core\Allocations::class, 'maybe_migrate' ], 20 );

// One-time link of each membership variation to its level (#86). After
// product setup, for the same reason.
add_action( 'admin_init', [ Starter_Shelter\Core\Membership_Levels::class, 'maybe_migrate' ], 20 );

// One-time settings upgrade (#49). On every request, before any form or the
// checkout reads a feature switch.
add_action( 'init', [ Starter_Shelter\Admin\Settings::class, 'maybe_upgrade' ], 1 );

// One-time repair of donation dates the editor stored as "Y-m-d\TH:i" (#62).
add_action( 'init', [ Starter_Shelter\Admin\Meta_Boxes::class, 'maybe_normalise_dates' ], 1 );

// The family notification email: recording it when sent, and the one-time
// repair of the dates the old Notify Family action recorded without sending
// anything (#58).
Starter_Shelter\Core\Family_Notification::init();

/**
 * Show admin notice if products need setup.
 *
 * @since 2.0.0
 */
function starter_shelter_product_setup_notice(): void {
    if ( ! current_user_can( 'manage_woocommerce' ) ) {
        return;
    }

    if ( ! class_exists( 'WooCommerce' ) ) {
        return;
    }

    // Only where it helps: the Dashboard, the Plugins screen and the
    // plugin's own. It used to show on every admin screen until products
    // existed, and its dismiss button only hid it until the next page.
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( ! $screen || ! ( in_array( $screen->id, [ 'dashboard', 'plugins' ], true )
        || str_contains( (string) $screen->id, 'shelterkit-donations' )
        || str_starts_with( (string) $screen->post_type, 'skdon_' ) ) ) {
        return;
    }

    if ( ! Starter_Shelter\Core\Activator::products_need_setup() ) {
        return;
    }

    $setup_url = admin_url( 'admin.php?page=shelterkit-donations-settings&tab=products' );
    ?>
    <div class="notice notice-warning is-dismissible">
        <p>
            <strong><?php esc_html_e( 'ShelterKit Donations:', 'shelterkit-donations' ); ?></strong>
            <?php esc_html_e( 'Some donation products need to be created.', 'shelterkit-donations' ); ?>
            <a href="<?php echo esc_url( $setup_url ); ?>"><?php esc_html_e( 'Set up products', 'shelterkit-donations' ); ?></a>
        </p>
    </div>
    <?php
}
add_action( 'admin_notices', 'starter_shelter_product_setup_notice' );

/**
 * Plugin deactivation.
 *
 * @since 1.0.0
 */
function starter_shelter_deactivate(): void {
    // The cleanup event has no callback while the plugin is inactive, and
    // used to outlive deactivation and uninstall alike (#22).
    Starter_Shelter\Admin\Activity_Log::unschedule_cleanup();

    // Statements still being sent: with the plugin inactive, nothing would
    // run their batches.
    Starter_Shelter\Cron\Statement_Run::unschedule();

    flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'starter_shelter_deactivate' );

// The shelter profile is a SHARED class, carried by every ShelterKit plugin
// and identical in each except for its text domain — the Action Scheduler
// pattern. Registering at file scope (not on a hook) is what lets the registry
// see every plugin's copy before it picks the highest on plugins_loaded.
// Nothing here depends on a sibling plugin being installed: alone, this copy
// simply wins.
//
// The version string must equal ShelterKit_Profile::VERSION, because it is
// what the negotiation compares. It cannot reference the constant (the class
// is not loaded yet), so bin/check-versions.sh checks the two agree (#24).
require_once STARTER_SHELTER_PATH . 'includes/shelterkit/class-shelterkit-profile-versions.php';
ShelterKit_Profile_Versions::register( '1.3.0', STARTER_SHELTER_PATH . 'includes/shelterkit/class-shelterkit-profile.php' );

// Register the WP-CLI `wp shelterkit-donations validate` contract-checker.
// Loaded only when WP-CLI is active to keep production overhead at zero.
if ( defined( 'WP_CLI' ) && WP_CLI ) {
    \WP_CLI::add_command(
        'shelterkit-donations validate',
        \Starter_Shelter\Cli\Validate_Command::class
    );
}
