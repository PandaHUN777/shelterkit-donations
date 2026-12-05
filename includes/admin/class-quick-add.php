<?php
/**
 * Quick Add: gifts received by mail, in person or at an event, entered one
 * or several at a time from a button beside Add New on the record type's list.
 *
 * What every Quick Add screen shares lives here: the screen and its button,
 * the donor (one on file, found by name or email, or a new one), the
 * all-or-nothing submission, and the summary of what was added. Each record
 * type says what a row holds, how it is checked and how it is created:
 * Memorial_Quick_Add, Donation_Quick_Add and Membership_Quick_Add.
 *
 * Every record is created with the ability checkout uses, so it counts as a
 * gift made online does. No WooCommerce order is created. Records are
 * created as internal processing, as imports are, so their emails don't go
 * out by themselves; each one staff tick is sent afterwards.
 *
 * @package Starter_Shelter
 * @subpackage Admin
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin;

use Starter_Shelter\Admin\Shared\Donor_Lookup;
use Starter_Shelter\Helpers;

/**
 * A Quick Add screen, its donor search and its submission.
 */
abstract class Quick_Add {

	public const SEARCH_ACTION = 'skdon_quick_add_donor_search';
	private const SEARCH_NONCE = 'skdon_quick_add_donor_search';
	protected const CAP        = 'manage_options';
	protected const MAX_ROWS   = 50;

	/** The screen's slug. */
	public const PAGE = '';

	/** The nonce action of the screen's form. */
	protected const NONCE = '';

	/** The post type the screen adds. */
	protected const POST_TYPE = '';

	/** Whether a row may be a gift with no donor named. */
	protected const ALLOWS_NO_DONOR = false;

	/**
	 * Submissions that failed validation, by screen: their rows and errors,
	 * shown again.
	 *
	 * @var array<string, array{rows: array<int, array>, errors: array<int, array<string, string>>, message?: string}>
	 */
	private static array $states = [];

	public static function init(): void {
		add_action( 'admin_menu', [ static::class, 'register_page' ] );
		add_action( 'admin_head', [ static::class, 'hide_menu_entry' ] );
		add_action( 'load-edit.php', [ static::class, 'add_list_button' ] );
		add_filter( 'parent_file', [ static::class, 'parent_file' ] );
		add_filter( 'submenu_file', [ static::class, 'submenu_file' ] );
		// One search serves every screen.
		if ( ! has_action( 'wp_ajax_' . self::SEARCH_ACTION, [ self::class, 'ajax_donor_search' ] ) ) {
			add_action( 'wp_ajax_skdon_quick_add_donor_search', [ self::class, 'ajax_donor_search' ] );
		}
	}

	public static function url( array $args = [] ): string {
		return add_query_arg( array_merge( [ 'page' => static::PAGE ], $args ), admin_url( 'admin.php' ) );
	}

	// ─── What each record type says ────────────────────────────────

	/** The screen's title, e.g. "Quick Add Donations". */
	abstract protected static function title(): string;

	/** The link back to the list, e.g. "All Donations". */
	abstract protected static function list_label(): string;

	/** The line under the title. */
	abstract protected static function intro(): string;

	/** The button that adds a row, e.g. "+ Add another donation". */
	abstract protected static function add_row_label(): string;

	/** The submit button, e.g. "Add donations". */
	abstract protected static function submit_label(): string;

	/** Shown when every row was left empty. */
	abstract protected static function empty_message(): string;

	/** Shown to someone who may not add these records. */
	abstract protected static function no_permission_message(): string;

	/** A row's legend, with %s for its number, e.g. "Donation %s". */
	abstract protected static function row_legend(): string;

	/** "Added 3 donations." */
	abstract protected static function added_message( int $count ): string;

	/**
	 * Why a row that passed the checks wasn't added.
	 *
	 * @param array $result The row's result: what result_base() gave, and the error.
	 */
	abstract protected static function failed_message( array $result ): string;

	/**
	 * One record added, as plain text, with the emails sent for it.
	 *
	 * @param array $result The row's result.
	 */
	abstract protected static function describe( array $result ): string;

	/**
	 * The type's own fields, with nothing entered.
	 *
	 * @return array
	 */
	abstract protected static function blank_fields(): array;

	/**
	 * The type's own fields from a posted row, sanitised.
	 *
	 * @param array $r The posted row.
	 * @return array
	 */
	abstract protected static function parse_fields( array $r ): array;

	/**
	 * Whether anything of the type's own was entered, so a row isn't blank.
	 *
	 * @param array $row A parsed row.
	 */
	abstract protected static function has_entries( array $row ): bool;

	/**
	 * What is wrong with the type's own fields, by field.
	 *
	 * @param array                 $row    A parsed row.
	 * @param array<string, string> $errors What is wrong with the shared fields, the donor's included.
	 * @return array<string, string>
	 */
	abstract protected static function validate_fields( array $row, array $errors ): array;

	/**
	 * What a row's result says about it before it is created, so a failure
	 * can name it.
	 *
	 * @param array $row A valid row.
	 * @return array
	 */
	abstract protected static function result_base( array $row ): array;

	/**
	 * Create the record.
	 *
	 * @param array $row      A valid row.
	 * @param int   $donor_id Its donor.
	 * @return array|\WP_Error At least record_id, the new post's ID.
	 */
	abstract protected static function create_record( array $row, int $donor_id ): array|\WP_Error;

	/**
	 * Send the emails ticked for a record just created.
	 *
	 * @param array $row    The row.
	 * @param array $result Its result.
	 * @return array<string, true|string> Each email: true when sent, or why it wasn't.
	 */
	abstract protected static function send_emails( array $row, array $result ): array;

	/**
	 * The type's own fields, after the donor.
	 *
	 * @param string $i      Row index, or __INDEX__ in the template.
	 * @param array  $row    Its values.
	 * @param array  $errors Its errors, by field.
	 */
	abstract protected static function render_fields( string $i, array $row, array $errors ): void;

	/** The heading over the donor's fields. */
	protected static function donor_heading(): string {
		return __( 'Donor', 'shelterkit-donations' );
	}

	/** The box that keeps the donor's name from public view. */
	abstract protected static function anonymous_label(): string;

	/** A line under the donor's fields, or ''. */
	protected static function donor_hint(): string {
		return '';
	}

	// ─── Screen ────────────────────────────────────────────────────

	/**
	 * A page with no menu entry of its own: the record type's list links to it.
	 *
	 * It is registered under ShelterKit Donations, and hide_menu_entry() takes
	 * its entry out before the menu is drawn. A page registered with no parent
	 * sits in the menu under '', and as the menu is drawn WordPress finds it
	 * there and sets the parent to '', undoing the parent_file filter, so the
	 * ShelterKit Donations menu showed closed on the screen.
	 */
	public static function register_page(): void {
		$hook = add_submenu_page(
			Menu::MENU_SLUG,
			static::title(),
			static::title(),
			self::CAP,
			static::PAGE,
			[ static::class, 'render_page' ]
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, [ static::class, 'load' ] );
		}
	}

	/**
	 * Take the screen's entry out of the menu before the menu is drawn. The
	 * request has already found the screen through it.
	 */
	public static function hide_menu_entry(): void {
		remove_submenu_page( Menu::MENU_SLUG, static::PAGE );
	}

	private static function on_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which screen this is, not an action.
		return isset( $_GET['page'] ) && static::PAGE === $_GET['page'];
	}

	/**
	 * Keep the record type highlighted under ShelterKit Donations in the menu.
	 *
	 * @param mixed $parent_file The parent menu's slug.
	 * @return mixed
	 */
	public static function parent_file( $parent_file ) {
		return self::on_page() ? Menu::MENU_SLUG : $parent_file;
	}

	/**
	 * Keep the record type's own entry highlighted in the submenu.
	 *
	 * @param mixed $submenu_file The submenu entry's slug.
	 * @return mixed
	 */
	public static function submenu_file( $submenu_file ) {
		return self::on_page() ? 'edit.php?post_type=' . static::POST_TYPE : $submenu_file;
	}

	/**
	 * A Quick Add button beside Add New on the record type's list.
	 *
	 * WordPress has no hook for the list's title actions, so a line of script
	 * places it, as core's own screens do for theirs.
	 */
	public static function add_list_button(): void {
		$screen = get_current_screen();
		if ( ! $screen || static::POST_TYPE !== $screen->post_type || 'edit' !== $screen->base || ! current_user_can( self::CAP ) ) {
			return;
		}
		$url = static::url();
		add_action( 'admin_footer', static function () use ( $url ): void {
			wp_print_inline_script_tag( sprintf(
				'(function(){var a=document.querySelector(".wrap .page-title-action");if(!a)return;var b=document.createElement("a");b.href=%s;b.className="page-title-action sd-quick-add-button";b.textContent=%s;a.insertAdjacentElement("afterend",b);})();',
				wp_json_encode( $url ),
				wp_json_encode( __( 'Quick Add', 'shelterkit-donations' ) )
			) );
		} );
	}

	/**
	 * Before the screen renders: its assets, and a submission.
	 */
	public static function load(): void {
		global $title;
		$title = static::title(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a page with no menu entry has no title otherwise.

		add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ], 20 );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked below, before anything is read.
		if ( ! isset( $_POST['skdon_quick_add'] ) ) {
			return;
		}
		check_admin_referer( static::NONCE );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html( static::no_permission_message() ), 403 );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_rows() sanitises each field by its type.
		$raw     = isset( $_POST['qa'] ) && is_array( $_POST['qa'] ) ? wp_unslash( $_POST['qa'] ) : [];
		$outcome = static::submit( $raw );

		if ( isset( $outcome['errors'] ) ) {
			self::$states[ static::class ] = $outcome;
			return;
		}

		$token = wp_generate_password( 12, false );
		set_transient(
			'skdon_quick_add_' . $token,
			[
				'user'    => get_current_user_id(),
				'screen'  => static::PAGE,
				'results' => $outcome['results'],
			],
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( static::url( [ 'added' => $token ] ) );
		exit;
	}

	public static function enqueue(): void {
		$select2 = wp_script_is( 'selectWoo', 'registered' ) ? 'selectWoo' : ( wp_script_is( 'select2', 'registered' ) ? 'select2' : '' );
		if ( $select2 ) {
			wp_enqueue_script( $select2 );
		}
		if ( wp_style_is( 'select2', 'registered' ) ) {
			wp_enqueue_style( 'select2' );
		} elseif ( wp_style_is( 'woocommerce_admin_styles', 'registered' ) ) {
			wp_enqueue_style( 'woocommerce_admin_styles' );
		}

		wp_enqueue_script(
			'skdon-quick-add',
			STARTER_SHELTER_URL . 'assets/js/admin-quick-add.js',
			array_values( array_filter( [ 'jquery', $select2 ] ) ),
			STARTER_SHELTER_VERSION,
			true
		);
		wp_localize_script( 'skdon-quick-add', 'skdonQuickAdd', [
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'searchAction' => self::SEARCH_ACTION,
			'searchNonce'  => wp_create_nonce( self::SEARCH_NONCE ),
			'i18n'         => [
				'typeMore'  => __( 'Type 2 or more letters of a name or email', 'shelterkit-donations' ),
				'noResults' => __( 'No donor found. Enter a new donor below.', 'shelterkit-donations' ),
				'searching' => __( 'Searching…', 'shelterkit-donations' ),
			],
		] );

		wp_register_style( 'skdon-quick-add', false, [], STARTER_SHELTER_VERSION );
		wp_enqueue_style( 'skdon-quick-add' );
		wp_add_inline_style( 'skdon-quick-add', self::css() );
	}

	// ─── Submission ────────────────────────────────────────────────

	/**
	 * Validate every row and, only if all are valid, create them.
	 *
	 * All or nothing, so a stack of checks entered together is never half
	 * entered: one mistake means nothing is added, and the screen comes back
	 * with what was typed and what to fix.
	 *
	 * @param array $raw The posted rows.
	 * @return array{results: array}|array{rows: array, errors: array, message: string}
	 */
	public static function submit( array $raw ): array {
		$rows = static::parse_rows( $raw );
		if ( ! $rows ) {
			return [
				'rows'    => [],
				'errors'  => [],
				'message' => static::empty_message(),
			];
		}

		$errors = [];
		foreach ( $rows as $i => $row ) {
			$row_errors = static::validate( $row );
			if ( $row_errors ) {
				$errors[ $i ] = $row_errors;
			}
		}
		if ( $errors ) {
			return [
				'rows'    => $rows,
				'errors'  => $errors,
				'message' => __( 'Nothing was added. Fix the highlighted fields, then add them again.', 'shelterkit-donations' ),
			];
		}

		return [ 'results' => static::create_all( $rows ) ];
	}

	/**
	 * The posted rows, sanitised, without rows left blank.
	 *
	 * @param array $raw The posted rows.
	 * @return array<int, array> Rows, indexed from 0.
	 */
	public static function parse_rows( array $raw ): array {
		$rows = [];
		foreach ( array_slice( $raw, 0, self::MAX_ROWS ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$row = array_merge(
				[
					'donor_id'            => self::id_field( $r, 'donor_id' ),
					'donor_name'          => Donor_Lookup::sanitize_display_name( self::text_field( $r, 'donor_name' ) ),
					'donor_email'         => sanitize_text_field( self::text_field( $r, 'donor_email' ) ),
					'new_donor_confirmed' => self::flag_field( $r, 'new_donor_confirmed' ),
					'no_donor'            => static::ALLOWS_NO_DONOR && self::flag_field( $r, 'no_donor' ),
					'is_anonymous'        => self::flag_field( $r, 'is_anonymous' ),
					'amount'              => sanitize_text_field( self::text_field( $r, 'amount' ) ),
					'date'                => sanitize_text_field( self::text_field( $r, 'date' ) ),
					'campaign_id'         => self::id_field( $r, 'campaign_id' ),
					'email_donor'         => self::flag_field( $r, 'email_donor' ),
				],
				static::parse_fields( $r )
			);

			// A row added and left empty is not a gift.
			if ( ! $row['no_donor'] && 0 === $row['donor_id'] && '' === $row['donor_name'] && '' === $row['donor_email']
				&& ! static::has_entries( $row ) ) {
				continue;
			}
			if ( '' === $row['date'] ) {
				$row['date'] = wp_date( 'Y-m-d' );
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * A posted field as trimmed text.
	 *
	 * @param array  $r   The posted row.
	 * @param string $key The field.
	 */
	protected static function text_field( array $r, string $key ): string {
		return is_scalar( $r[ $key ] ?? null ) ? trim( (string) $r[ $key ] ) : '';
	}

	/**
	 * A posted checkbox.
	 *
	 * @param array  $r   The posted row.
	 * @param string $key The field.
	 */
	protected static function flag_field( array $r, string $key ): bool {
		return ! empty( $r[ $key ] ) && is_scalar( $r[ $key ] );
	}

	/**
	 * A posted ID, never negative.
	 *
	 * @param array  $r   The posted row.
	 * @param string $key The field.
	 */
	protected static function id_field( array $r, string $key ): int {
		return max( 0, (int) ( is_scalar( $r[ $key ] ?? null ) ? $r[ $key ] : 0 ) );
	}

	/**
	 * What is wrong with a row, by field.
	 *
	 * @param array $row A parsed row.
	 * @return array<string, string> Field => message. Empty when the row is fine.
	 */
	public static function validate( array $row ): array {
		$errors = $row['no_donor'] ? [] : self::validate_donor( $row );

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $row['date'], wp_timezone() );
		if ( ! $date || $date->format( 'Y-m-d' ) !== $row['date'] ) {
			$errors['date'] = __( 'Enter the date the gift was received.', 'shelterkit-donations' );
		} elseif ( $row['date'] > wp_date( 'Y-m-d' ) ) {
			$errors['date'] = __( 'The date can\'t be in the future.', 'shelterkit-donations' );
		}

		if ( $row['campaign_id'] > 0 && ! term_exists( $row['campaign_id'], 'skdon_campaign' ) ) {
			$errors['campaign_id'] = __( 'That campaign no longer exists.', 'shelterkit-donations' );
		}

		return $errors + static::validate_fields( $row, $errors );
	}

	/**
	 * The donor: one chosen in the search, or a new one.
	 *
	 * @param array $row A parsed row.
	 * @return array<string, string>
	 */
	private static function validate_donor( array $row ): array {
		$errors = [];
		if ( $row['donor_id'] > 0 ) {
			$donor = get_post( $row['donor_id'] );
			if ( ! $donor || 'skdon_donor' !== $donor->post_type || 'publish' !== $donor->post_status ) {
				$errors['donor_id'] = __( 'That donor no longer exists. Choose another, or enter a new donor.', 'shelterkit-donations' );
			}
			return $errors;
		}

		if ( '' === $row['donor_name'] ) {
			$errors['donor_name'] = __( 'Choose a donor in the search, or enter a new donor\'s name.', 'shelterkit-donations' );
		}
		if ( '' !== $row['donor_email'] && ! is_email( $row['donor_email'] ) ) {
			$errors['donor_email'] = __( 'Enter a valid email address, or leave it empty.', 'shelterkit-donations' );
		}
		// With no email to tell two people apart, a name already on file
		// is probably the same person: ask rather than make a second record.
		if ( '' !== $row['donor_name'] && '' === $row['donor_email'] && ! $row['new_donor_confirmed']
			&& Donor_Lookup::find_by_name( $row['donor_name'] ) ) {
			$errors['donor_duplicate'] = sprintf(
				/* translators: %s: donor's name. */
				__( 'A donor named “%s” is already on file. Choose them in the search, or tick “This is a different person”.', 'shelterkit-donations' ),
				$row['donor_name']
			);
		}
		return $errors;
	}

	/**
	 * Create each row's record, then send the emails that were asked for.
	 *
	 * Created as internal processing, as imports are, so the records' emails
	 * don't go out by themselves; each one asked for is sent afterwards.
	 *
	 * @param array<int, array> $rows Valid rows.
	 * @return array<int, array> One result per row.
	 */
	private static function create_all( array $rows ): array {
		$results = [];
		$was     = Helpers\is_internal_processing();
		Helpers\set_internal_processing( true );
		try {
			foreach ( $rows as $row ) {
				$results[] = static::create( $row );
			}
		} finally {
			Helpers\set_internal_processing( $was );
		}

		foreach ( $results as $n => $result ) {
			if ( ! empty( $result['record_id'] ) ) {
				$results[ $n ] = array_merge( $result, static::send_emails( $rows[ $n ], $result ) );
			}
		}
		return $results;
	}

	/**
	 * Create one row's record, finding or creating its donor first.
	 *
	 * @param array $row A valid row.
	 * @return array The result: result_base(), then record_id and the donor, or an error.
	 */
	private static function create( array $row ): array {
		$result = static::result_base( $row );

		if ( $row['no_donor'] ) {
			$donor = Donor_Lookup::find_or_create( [ 'is_anonymous' => true, 'import_source' => 'quick_add' ] );
		} elseif ( $row['donor_id'] > 0 ) {
			$donor = [ 'id' => $row['donor_id'], 'created' => false ];
		} else {
			$donor = Donor_Lookup::find_or_create( [
				'email'         => $row['donor_email'],
				'display_name'  => $row['donor_name'],
				'force_new'     => $row['new_donor_confirmed'],
				'import_source' => 'quick_add',
			] );
		}
		if ( is_wp_error( $donor ) ) {
			return $result + [ 'error' => $donor->get_error_message() ];
		}

		$created = static::create_record( $row, (int) $donor['id'] );
		if ( is_wp_error( $created ) ) {
			return $result + [ 'error' => $created->get_error_message() ];
		}

		return $result + $created + [
			'donor_id'      => (int) $donor['id'],
			'donor_name'    => (string) ( get_post_meta( (int) $donor['id'], '_skdon_display_name', true ) ?: get_the_title( (int) $donor['id'] ) ),
			'donor_created' => (bool) $donor['created'],
			'no_donor'      => $row['no_donor'],
		];
	}

	/**
	 * Run one of the plugin's create abilities.
	 *
	 * @param string $name  The ability, e.g. shelter-donations/create.
	 * @param array  $input Its input.
	 * @return array|\WP_Error
	 */
	protected static function run_ability( string $name, array $input ): array|\WP_Error {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return new \WP_Error( 'no_ability', __( 'The ability that creates this record could not be loaded.', 'shelterkit-donations' ) );
		}
		$created = $ability->execute( $input );
		return is_wp_error( $created ) ? $created : (array) $created;
	}

	/**
	 * When a gift was received, as its ability takes it: today's at the time
	 * it was entered, an earlier one at noon, so no timezone moves it to the
	 * day before.
	 *
	 * @param array $row A valid row.
	 */
	protected static function received_at( array $row ): string {
		return $row['date'] === wp_date( 'Y-m-d' ) ? wp_date( 'Y-m-d H:i:s' ) : $row['date'] . ' 12:00:00';
	}

	/**
	 * An amount as typed: "25", "25.00", "$1,250" or, in a store that writes
	 * decimals with a comma, "25,00".
	 *
	 * @param string $raw As typed.
	 * @return float|null
	 */
	public static function parse_amount( string $raw ): ?float {
		return Helpers\parse_amount( $raw );
	}

	/**
	 * The email address an email to the donor would go to.
	 *
	 * @param array $row A parsed row.
	 */
	protected static function donor_email( array $row ): string {
		if ( $row['no_donor'] ) {
			return '';
		}
		if ( $row['donor_id'] > 0 ) {
			return Helpers\donor_can_be_emailed( $row['donor_id'] ) ? (string) get_post_meta( $row['donor_id'], '_skdon_email', true ) : '';
		}
		return $row['donor_email'];
	}

	// ─── Donor search ──────────────────────────────────────────────

	/**
	 * The donor search's AJAX endpoint.
	 */
	public static function ajax_donor_search(): void {
		check_ajax_referer( self::SEARCH_NONCE, 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( null, 403 );
		}
		$term = isset( $_GET['term'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['term'] ) ) : '';
		wp_send_json_success( self::search_donors( $term ) );
	}

	/**
	 * Donors whose name or email contains the term, with their email so two
	 * people with the same name can be told apart.
	 *
	 * @param string $term What was typed.
	 * @return array<int, array{id: int, text: string}>
	 */
	public static function search_donors( string $term ): array {
		if ( mb_strlen( $term ) < 2 ) {
			return [];
		}
		$base = [
			'post_type'      => 'skdon_donor',
			'post_status'    => 'publish',
			'posts_per_page' => 20,
			'fields'         => 'ids',
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		];
		$by_name  = get_posts( $base + [ 's' => $term, 'search_columns' => [ 'post_title' ] ] );
		$by_email = get_posts( $base + [
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- a typed search over donors, at most 20 rows.
			'meta_query' => [ [ 'key' => '_skdon_email', 'value' => $term, 'compare' => 'LIKE' ] ],
		] );

		$ids = array_slice( array_unique( array_merge( $by_name, $by_email ) ), 0, 20 );
		return array_map( static fn( int $id ): array => [ 'id' => $id, 'text' => self::donor_label( $id ) ], $ids );
	}

	/**
	 * "Pat Alpha — pat@example.org", or "Pat Alpha (no email)".
	 *
	 * @param int $donor_id Donor post ID.
	 */
	protected static function donor_label( int $donor_id ): string {
		$name  = (string) ( get_post_meta( $donor_id, '_skdon_display_name', true ) ?: get_the_title( $donor_id ) );
		$email = (string) get_post_meta( $donor_id, '_skdon_email', true );
		if ( '' !== $email ) {
			/* translators: 1: donor's name; 2: donor's email address. */
			return sprintf( __( '%1$s — %2$s', 'shelterkit-donations' ), $name, $email );
		}
		/* translators: %s: donor's name. */
		return sprintf( __( '%s (no email)', 'shelterkit-donations' ), $name );
	}

	// ─── Rendering ─────────────────────────────────────────────────

	/**
	 * The screen: what was just added, then a form with one row or more.
	 */
	public static function render_page(): void {
		$state  = self::$states[ static::class ] ?? null;
		$rows   = $state['rows'] ?? [];
		$errors = $state['errors'] ?? [];
		if ( ! $rows ) {
			$rows = [ static::blank_row() ];
		}
		?>
		<div class="wrap sd-quick-add">
			<h1 class="wp-heading-inline"><?php echo esc_html( static::title() ); ?></h1>
			<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . static::POST_TYPE ) ); ?>" class="page-title-action"><?php echo esc_html( static::list_label() ); ?></a>
			<hr class="wp-header-end">

			<?php static::render_results(); ?>

			<?php if ( ! empty( $state['message'] ) ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $state['message'] ); ?></p></div>
			<?php endif; ?>

			<p class="sd-qa-intro"><?php echo esc_html( static::intro() ); ?></p>

			<form method="post" action="<?php echo esc_url( static::url() ); ?>" novalidate>
				<?php wp_nonce_field( static::NONCE ); ?>
				<input type="hidden" name="skdon_quick_add" value="1">
				<div id="sd-qa-rows">
					<?php
					foreach ( array_values( $rows ) as $i => $row ) {
						static::render_row( (string) $i, $row, $errors[ $i ] ?? [] );
					}
					?>
				</div>
				<p><button type="button" class="button sd-qa-add-row"><?php echo esc_html( static::add_row_label() ); ?></button></p>
				<?php submit_button( static::submit_label() ); ?>
			</form>

			<template id="sd-qa-row-template"><?php static::render_row( '__INDEX__', static::blank_row(), [] ); ?></template>
		</div>
		<?php
	}

	/**
	 * A row with nothing entered.
	 *
	 * @return array
	 */
	protected static function blank_row(): array {
		return array_merge(
			[
				'donor_id'            => 0,
				'donor_name'          => '',
				'donor_email'         => '',
				'new_donor_confirmed' => false,
				'no_donor'            => false,
				'is_anonymous'        => false,
				'amount'              => '',
				'date'                => wp_date( 'Y-m-d' ),
				'campaign_id'         => 0,
				'email_donor'         => false,
			],
			static::blank_fields()
		);
	}

	/**
	 * Closures that print a row's field names, IDs and errors.
	 *
	 * @param string $i      Row index, or __INDEX__ in the template.
	 * @param array  $errors The row's errors, by field.
	 * @return array{0: \Closure, 1: \Closure, 2: \Closure, 3: \Closure} Name, ID, error and invalid.
	 */
	protected static function field_helpers( string $i, array $errors ): array {
		$name    = static fn( string $field ): string => "qa[{$i}][{$field}]";
		$id      = static fn( string $field ): string => "sd-qa-{$i}-{$field}";
		$error   = static function ( string $field ) use ( $errors, $id ): void {
			if ( isset( $errors[ $field ] ) ) {
				printf( '<span class="sd-qa-error" id="%s">%s</span>', esc_attr( $id( $field ) . '-error' ), esc_html( $errors[ $field ] ) );
			}
		};
		$invalid = static function ( string ...$fields ) use ( $errors, $id ): void {
			foreach ( $fields as $field ) {
				if ( isset( $errors[ $field ] ) ) {
					printf( ' aria-invalid="true" aria-describedby="%s"', esc_attr( $id( $field ) . '-error' ) );
					return;
				}
			}
		};
		return [ $name, $id, $error, $invalid ];
	}

	/**
	 * One row: the donor, then the type's own fields.
	 *
	 * @param string $i      Row index, or __INDEX__ in the template.
	 * @param array  $row    Its values.
	 * @param array  $errors Its errors, by field.
	 */
	protected static function render_row( string $i, array $row, array $errors ): void {
		[ $name, , $error, $invalid ] = static::field_helpers( $i, $errors );
		$hint = static::donor_hint();
		?>
		<fieldset class="sd-qa-row<?php echo $errors ? ' sd-qa-row-invalid' : ''; ?>">
			<legend>
				<?php
				printf( esc_html( static::row_legend() ), '<span class="sd-qa-number">' . esc_html( is_numeric( $i ) ? (string) ( (int) $i + 1 ) : '' ) . '</span>' );
				?>
			</legend>
			<button type="button" class="button-link button-link-delete sd-qa-remove"><?php esc_html_e( 'Remove', 'shelterkit-donations' ); ?></button>

			<div class="sd-qa-section">
				<h3><?php echo esc_html( static::donor_heading() ); ?></h3>
				<?php if ( static::ALLOWS_NO_DONOR ) : ?>
					<label class="sd-qa-check"><input type="checkbox" class="sd-qa-no-donor-toggle" name="<?php echo esc_attr( $name( 'no_donor' ) ); ?>" value="1" <?php checked( $row['no_donor'] ); ?>> <?php esc_html_e( 'No name: an anonymous gift, such as cash from a donation jar', 'shelterkit-donations' ); ?></label>
				<?php endif; ?>
				<div class="sd-qa-donor-fields">
					<div class="sd-qa-grid">
						<label class="sd-qa-wide"><?php esc_html_e( 'Donor on file', 'shelterkit-donations' ); ?>
							<select class="sd-qa-donor" name="<?php echo esc_attr( $name( 'donor_id' ) ); ?>" data-placeholder="<?php esc_attr_e( 'Search by name or email', 'shelterkit-donations' ); ?>"<?php $invalid( 'donor_id' ); ?>>
								<option value=""></option>
								<?php if ( $row['donor_id'] > 0 ) : ?>
									<option value="<?php echo esc_attr( (string) $row['donor_id'] ); ?>" selected><?php echo esc_html( self::donor_label( $row['donor_id'] ) ); ?></option>
								<?php endif; ?>
							</select>
							<?php $error( 'donor_id' ); ?>
						</label>
						<label class="sd-qa-new-donor"><?php esc_html_e( 'Or a new donor: name', 'shelterkit-donations' ); ?>
							<input type="text" name="<?php echo esc_attr( $name( 'donor_name' ) ); ?>" value="<?php echo esc_attr( $row['donor_name'] ); ?>" autocomplete="off"<?php $invalid( 'donor_name', 'donor_duplicate' ); ?>>
							<?php $error( 'donor_name' ); ?>
							<?php $error( 'donor_duplicate' ); ?>
						</label>
						<label class="sd-qa-new-donor"><?php esc_html_e( 'Email (optional)', 'shelterkit-donations' ); ?>
							<input type="email" name="<?php echo esc_attr( $name( 'donor_email' ) ); ?>" value="<?php echo esc_attr( $row['donor_email'] ); ?>" autocomplete="off"<?php $invalid( 'donor_email' ); ?>>
							<?php $error( 'donor_email' ); ?>
						</label>
					</div>
					<?php if ( '' !== $hint ) : ?>
						<p class="description sd-qa-hint"><?php echo esc_html( $hint ); ?></p>
					<?php endif; ?>
					<?php if ( isset( $errors['donor_duplicate'] ) || $row['new_donor_confirmed'] ) : ?>
						<label class="sd-qa-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'new_donor_confirmed' ) ); ?>" value="1" <?php checked( $row['new_donor_confirmed'] ); ?>> <?php esc_html_e( 'This is a different person: add a new donor', 'shelterkit-donations' ); ?></label>
					<?php endif; ?>
					<label class="sd-qa-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'is_anonymous' ) ); ?>" value="1" <?php checked( $row['is_anonymous'] ); ?>> <?php echo esc_html( static::anonymous_label() ); ?></label>
				</div>
			</div>

			<?php static::render_fields( $i, $row, $errors ); ?>
		</fieldset>
		<?php
	}

	/**
	 * The amount, the date received and the campaign: a "Gift received" section.
	 *
	 * @param string        $i            Row index, or __INDEX__ in the template.
	 * @param array         $row          Its values.
	 * @param array         $errors       Its errors, by field.
	 * @param string        $amount_label The amount field's label.
	 * @param string        $date_label   The date field's label.
	 * @param callable|null $extra        Prints further fields into the grid.
	 */
	protected static function render_received( string $i, array $row, array $errors, string $amount_label, string $date_label, ?callable $extra = null ): void {
		[ $name, , $error, $invalid ] = static::field_helpers( $i, $errors );
		$campaigns = self::campaigns();
		?>
		<div class="sd-qa-section">
			<h3><?php esc_html_e( 'Gift received', 'shelterkit-donations' ); ?></h3>
			<div class="sd-qa-grid">
				<label><?php echo esc_html( $amount_label ); ?>
					<input type="text" inputmode="decimal" class="sd-qa-amount" name="<?php echo esc_attr( $name( 'amount' ) ); ?>" value="<?php echo esc_attr( $row['amount'] ); ?>"<?php $invalid( 'amount' ); ?>>
					<?php $error( 'amount' ); ?>
				</label>
				<label><?php echo esc_html( $date_label ); ?>
					<input type="date" name="<?php echo esc_attr( $name( 'date' ) ); ?>" value="<?php echo esc_attr( $row['date'] ); ?>" max="<?php echo esc_attr( wp_date( 'Y-m-d' ) ); ?>"<?php $invalid( 'date' ); ?>>
					<?php $error( 'date' ); ?>
				</label>
				<?php
				if ( $extra ) {
					$extra();
				}
				?>
				<?php if ( $campaigns ) : ?>
					<label><?php esc_html_e( 'Campaign (optional)', 'shelterkit-donations' ); ?>
						<select name="<?php echo esc_attr( $name( 'campaign_id' ) ); ?>"<?php $invalid( 'campaign_id' ); ?>>
							<option value="0"><?php esc_html_e( 'None', 'shelterkit-donations' ); ?></option>
							<?php foreach ( $campaigns as $term_id => $label ) : ?>
								<option value="<?php echo esc_attr( (string) $term_id ); ?>" <?php selected( $row['campaign_id'], $term_id ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php $error( 'campaign_id' ); ?>
					</label>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * The box that emails the donor, with its error.
	 *
	 * @param string $i      Row index, or __INDEX__ in the template.
	 * @param array  $row    Its values.
	 * @param array  $errors Its errors, by field.
	 * @param string $label  The box's label.
	 */
	protected static function render_email_donor( string $i, array $row, array $errors, string $label ): void {
		[ $name, , $error, $invalid ] = static::field_helpers( $i, $errors );
		?>
		<div class="sd-qa-section">
			<label class="sd-qa-check"><input type="checkbox" name="<?php echo esc_attr( $name( 'email_donor' ) ); ?>"<?php $invalid( 'email_donor' ); ?> value="1" <?php checked( $row['email_donor'] ); ?>> <?php echo esc_html( $label ); ?></label>
			<?php $error( 'email_donor' ); ?>
		</div>
		<?php
	}

	/**
	 * What the last submission added, once, to the person who added it.
	 */
	protected static function render_results(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a key to this user's own result, shown once.
		$token = isset( $_GET['added'] ) ? sanitize_key( wp_unslash( (string) $_GET['added'] ) ) : '';
		if ( '' === $token ) {
			return;
		}
		$data = get_transient( 'skdon_quick_add_' . $token );
		if ( ! is_array( $data ) || (int) ( $data['user'] ?? 0 ) !== get_current_user_id() ) {
			return;
		}
		// A result from another Quick Add screen belongs to that screen.
		if ( isset( $data['screen'] ) && static::PAGE !== $data['screen'] ) {
			return;
		}
		delete_transient( 'skdon_quick_add_' . $token );

		$results = (array) ( $data['results'] ?? [] );
		$added   = array_filter( $results, static fn( $r ) => ! empty( $r['record_id'] ) );
		$failed  = array_filter( $results, static fn( $r ) => empty( $r['record_id'] ) );
		?>
		<?php if ( $added ) : ?>
			<div class="notice notice-success sd-qa-results">
				<p><strong><?php echo esc_html( static::added_message( count( $added ) ) ); ?></strong></p>
				<ul>
					<?php foreach ( $added as $r ) : ?>
						<li>
							<?php
							echo esc_html( static::describe( $r ) );
							$edit = get_edit_post_link( (int) $r['record_id'], 'raw' );
							if ( $edit ) {
								echo ' <a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'shelterkit-donations' ) . '</a>';
							}
							?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<?php if ( $failed ) : ?>
			<div class="notice notice-error">
				<ul>
					<?php foreach ( $failed as $r ) : ?>
						<li><?php echo esc_html( static::failed_message( $r ) ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
		<?php
	}

	/**
	 * "Confirmation emailed." or "Confirmation not sent: why", for an email
	 * that was asked for; '' for one that wasn't.
	 *
	 * @param array  $result   A row's result.
	 * @param string $key      The email's key in it.
	 * @param string $sent     What to say when it was sent.
	 * @param string $not_sent What to say when it wasn't, with %s for why.
	 */
	protected static function email_outcome( array $result, string $key, string $sent, string $not_sent ): string {
		if ( ! array_key_exists( $key, $result ) ) {
			return '';
		}
		return true === $result[ $key ] ? $sent : sprintf( $not_sent, (string) $result[ $key ] );
	}

	// ─── Choices ───────────────────────────────────────────────────

	/**
	 * The campaigns a gift can count toward.
	 *
	 * @return array<int, string> Campaign term ID => name.
	 */
	protected static function campaigns(): array {
		$terms = get_terms( [ 'taxonomy' => 'skdon_campaign', 'hide_empty' => false ] );
		if ( is_wp_error( $terms ) ) {
			return [];
		}
		$out = [];
		foreach ( $terms as $term ) {
			$out[ (int) $term->term_id ] = $term->name;
		}
		return $out;
	}

	private static function css(): string {
		return '
.sd-quick-add .sd-qa-intro { max-width: 760px; }
.sd-qa-row { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 8px 16px 12px; margin: 0 0 16px; max-width: 980px; position: relative; }
.sd-qa-row > legend { font-size: 14px; font-weight: 600; padding: 0 6px; }
.sd-qa-row-invalid { border-color: #d63638; }
.sd-qa-remove { position: absolute; top: 8px; right: 16px; }
.sd-qa-section { border-top: 1px solid #f0f0f1; padding: 10px 0 4px; }
.sd-qa-section:first-of-type { border-top: 0; }
.sd-qa-section h3 { font-size: 13px; margin: 0 0 8px; }
.sd-qa-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px 16px; align-items: start; }
.sd-qa-grid label, .sd-qa-block { display: flex; flex-direction: column; gap: 4px; font-weight: 500; }
.sd-qa-grid .sd-qa-wide { grid-column: 1 / -1; }
.sd-qa-grid input[type=text], .sd-qa-grid input[type=email], .sd-qa-grid input[type=date], .sd-qa-grid select, .sd-qa-grid textarea, .sd-qa-block textarea { width: 100%; max-width: none; }
.sd-qa-block { margin-top: 10px; }
.sd-qa-type { border: 0; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 4px 14px; align-items: center; }
.sd-qa-type legend { font-weight: 500; padding: 0; margin-bottom: 4px; width: 100%; }
.sd-qa-type label { display: inline-flex; flex-direction: row; gap: 4px; font-weight: 400; }
.sd-qa-check { display: block; margin: 6px 0; }
.sd-qa-hint { margin: 6px 0 0; }
.sd-qa-family { margin: 4px 0 0 24px; }
.sd-qa-error { color: #d63638; font-weight: 400; font-size: 12px; }
.sd-qa-hidden { display: none !important; }
.sd-qa-results ul { list-style: disc; margin-left: 20px; }
';
	}
}
