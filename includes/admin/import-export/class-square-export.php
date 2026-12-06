<?php
/**
 * Square Export - Turns Square's Item Detail export into a donations import.
 *
 * Square's Item Detail export (Reports → Item sales → Export → Item Detail
 * CSV) has one line per item sold: merchandise, admissions and donations
 * alike, with Square's own column names. This reads that file and writes
 * the donation lines as a file the donations import reads, so the import's
 * preview, validation, donor matching and duplicate check run on it
 * unchanged (#80).
 *
 * @package Starter_Shelter
 * @subpackage Admin\Import_Export
 * @since 4.2.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Admin\Import_Export;

use Starter_Shelter\Core\Allocations;
use Starter_Shelter\Core\Config;
use Starter_Shelter\Helpers;

/**
 * Converts a Square Item Detail export into donation import rows.
 *
 * @since 4.2.0
 */
class Square_Export {

	/**
	 * The settings the Square card sends, with their defaults.
	 *
	 * - square_category: the Square category that holds donation items. Empty
	 *   means no category marks a donation.
	 * - square_custom_amounts: whether a custom amount (a price typed in at the
	 *   register, not an item) is a donation.
	 * - square_campaign: a campaign every gift in the file is added to.
	 *
	 * @var array<string, string|bool>
	 */
	public const DEFAULTS = [
		'square_category'       => 'Donations',
		'square_custom_amounts' => false,
		'square_campaign'       => '',
	];

	/**
	 * Words that name a gift, not a fund: "Spay / Neuter Clinic Donation".
	 *
	 * @var string
	 */
	private const GIFT_WORDS = '/\b(?:donations?|donate|gifts?)\b/i';

	/**
	 * Square's time zone names, for the countries Square sells in.
	 *
	 * Square names a seller's time zone as Rails does, "Pacific Time (US &
	 * Canada)", not as PHP does. A name PHP knows is read as it is.
	 *
	 * @var array<string, string>
	 */
	private const ZONES = [
		'Hawaii'                      => 'Pacific/Honolulu',
		'Alaska'                      => 'America/Juneau',
		'Pacific Time (US & Canada)'  => 'America/Los_Angeles',
		'Arizona'                     => 'America/Phoenix',
		'Mountain Time (US & Canada)' => 'America/Denver',
		'Central Time (US & Canada)'  => 'America/Chicago',
		'Saskatchewan'                => 'America/Regina',
		'Eastern Time (US & Canada)'  => 'America/New_York',
		'Indiana (East)'              => 'America/Indiana/Indianapolis',
		'Atlantic Time (Canada)'      => 'America/Halifax',
		'Newfoundland'                => 'America/St_Johns',
		'Puerto Rico'                 => 'America/Puerto_Rico',
		'Guam'                        => 'Pacific/Guam',
		'American Samoa'              => 'Pacific/Pago_Pago',
		'UTC'                         => 'UTC',
		'London'                      => 'Europe/London',
		'Edinburgh'                   => 'Europe/London',
		'Dublin'                      => 'Europe/Dublin',
		'Paris'                       => 'Europe/Paris',
		'Madrid'                      => 'Europe/Madrid',
		'Tokyo'                       => 'Asia/Tokyo',
		'Osaka'                       => 'Asia/Tokyo',
		'Sapporo'                     => 'Asia/Tokyo',
		'Perth'                       => 'Australia/Perth',
		'Darwin'                      => 'Australia/Darwin',
		'Adelaide'                    => 'Australia/Adelaide',
		'Brisbane'                    => 'Australia/Brisbane',
		'Sydney'                      => 'Australia/Sydney',
		'Canberra'                    => 'Australia/Sydney',
		'Melbourne'                   => 'Australia/Melbourne',
		'Hobart'                      => 'Australia/Hobart',
	];

	/**
	 * The settings in an import request, with defaults for those it lacks.
	 *
	 * The card always sends all three; a request without them is an older
	 * screen or a script, and gets the defaults.
	 *
	 * @param array $post The request's fields ($_POST, unslashed).
	 * @return array{square_category: string, square_custom_amounts: bool, square_campaign: string}
	 */
	public static function settings_from_request( array $post ): array {
		$settings = self::DEFAULTS;
		if ( isset( $post['square_category'] ) ) {
			$settings['square_category'] = sanitize_text_field( (string) $post['square_category'] );
		}
		if ( isset( $post['square_custom_amounts'] ) ) {
			$settings['square_custom_amounts'] = ! empty( $post['square_custom_amounts'] );
		}
		if ( isset( $post['square_campaign'] ) ) {
			$settings['square_campaign'] = sanitize_text_field( (string) $post['square_campaign'] );
		}
		return $settings;
	}

	/**
	 * Write the donations in a Square export as a donations import file.
	 *
	 * A line is a donation when its Category is the donation category, when
	 * its item or variation (Price Point Name) is named after a fund, or, with
	 * square_custom_amounts on, when it is a custom amount. The lines of one
	 * sale that go to the same fund become one gift, so the Transaction ID,
	 * amount and fund that the duplicate check matches on are the same each
	 * time the sale is exported. Refunds are left out.
	 *
	 * @param string $source   Path to the Square export.
	 * @param string $dest     Path to write the import file to.
	 * @param array  $settings As settings_from_request() returns them.
	 * @return array{lines: int, donation_lines: int, gifts: int, other: int, refunds: int, default_fund: int}|\WP_Error
	 */
	public static function convert( string $source, string $dest, array $settings ): array|\WP_Error {
		$settings = array_merge( self::DEFAULTS, $settings );

		$in = fopen( $source, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading an uploaded CSV for import.
		if ( ! $in ) {
			return new \WP_Error( 'file_error', __( 'Could not open file.', 'shelterkit-donations' ) );
		}

		$raw = fgetcsv( $in, null, ',', '"', '\\' );
		if ( ! $raw ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.
			return new \WP_Error( 'empty_file', __( 'Empty file or invalid CSV.', 'shelterkit-donations' ) );
		}
		$headers = array_map( static fn( ?string $h ): string => self::column_key( $h ), $raw );

		foreach ( self::columns( 'required' ) as $column ) {
			if ( ! in_array( self::column_key( $column ), $headers, true ) ) {
				fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.
				return new \WP_Error(
					'not_square_export',
					sprintf(
						/* translators: %s: a column name in Square's export, such as "Transaction ID". */
						__( 'This isn\'t Square\'s Item Detail export: it has no "%s" column. In Square, export it from Reports → Item sales → Export → Item Detail CSV.', 'shelterkit-donations' ),
						$column
					)
				);
			}
		}

		$category = self::folded( (string) $settings['square_category'] );
		$campaign = trim( (string) $settings['square_campaign'] );
		$default  = self::default_fund();

		// zone: Square's time zone, when its times were converted to the
		// site's. unknown_zone: one this can't read, whose times were read
		// in the site's time zone.
		$counts = [ 'lines' => 0, 'donation_lines' => 0, 'gifts' => 0, 'other' => 0, 'refunds' => 0, 'default_fund' => 0, 'zone' => '', 'unknown_zone' => '' ];
		$gifts  = [];

		while ( ( $data = fgetcsv( $in, null, ',', '"', '\\' ) ) !== false ) {
			if ( [ null ] === $data ) {
				continue; // A blank line.
			}
			++$counts['lines'];
			$line = array_combine( $headers, array_slice( array_pad( $data, count( $headers ), '' ), 0, count( $headers ) ) );
			$get  = static fn( string $key ): string => trim( (string) ( $line[ $key ] ?? '' ) );

			$fund = self::fund_named_in( $get( 'price_point_name' ) );
			if ( '' === $fund ) {
				$fund = self::fund_named_in( $get( 'item' ) );
			}
			$custom = 'custom amount' === self::folded( $get( 'itemization_type' ) ) || 'custom amount' === self::folded( $get( 'item' ) );

			$is_donation = ( '' !== $category && self::folded( $get( 'category' ) ) === $category )
				|| '' !== $fund
				|| ( $settings['square_custom_amounts'] && $custom );

			if ( ! $is_donation ) {
				++$counts['other'];
				continue;
			}

			$amount = Helpers\parse_amount( $get( 'net_sales' ) ) ?? 0.0;
			if ( 'refund' === self::folded( $get( 'event_type' ) ) || $amount < 0 ) {
				++$counts['refunds'];
				continue;
			}
			++$counts['donation_lines'];

			$transaction = $get( 'transaction_id' );
			if ( '' === $transaction ) {
				$transaction = $get( 'payment_id' );
			}

			$key = $transaction . "\0" . $fund;
			if ( '' === $transaction ) {
				$key .= "\0" . $counts['lines']; // Nothing ties it to another line.
			}

			if ( isset( $gifts[ $key ] ) ) {
				$gifts[ $key ]['amount'] += $amount;
				continue;
			}

			$gifts[ $key ] = [
				'date'           => self::sale_time( $get( 'date' ), $get( 'time' ), $get( 'time_zone' ), $counts ),
				'amount'         => $amount,
				'donor_name'     => $get( 'customer_name' ),
				'allocation'     => '' !== $fund ? $fund : $default,
				'transaction_id' => $transaction,
				'unnamed_fund'   => '' === $fund,
			];
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- reading an uploaded CSV for import.

		$out = fopen( $dest, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- writing the converted file for the import to read.
		if ( ! $out ) {
			return new \WP_Error( 'file_error', __( 'Could not save uploaded file.', 'shelterkit-donations' ) );
		}

		// The preview shows a file's first five columns: a campaign set on
		// the card is shown before the transaction ID.
		$columns = [ 'date', 'amount', 'donor_name', 'allocation' ];
		if ( '' !== $campaign ) {
			$columns[] = 'campaign';
		}
		$columns[] = 'transaction_id';

		// Plain fputcsv(), not Helpers\fputcsv_safe(): the importer reads this
		// file back, and the spreadsheet formula guard would store its quote
		// mark in the donor's name. The escape character is the one the
		// importer's fgetcsv() reads with.
		\fputcsv( $out, $columns, ',', '"', '\\' );
		foreach ( $gifts as $gift ) {
			++$counts['gifts'];
			if ( $gift['unnamed_fund'] ) {
				++$counts['default_fund'];
			}
			$row = [
				$gift['date'],
				number_format( $gift['amount'], 2, '.', '' ),
				$gift['donor_name'],
				$gift['allocation'],
			];
			if ( '' !== $campaign ) {
				$row[] = $campaign;
			}
			$row[] = $gift['transaction_id'];
			\fputcsv( $out, $row, ',', '"', '\\' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- writing the converted file for the import to read.

		return $counts;
	}

	/**
	 * What the conversion found, for the preview to show above the rows.
	 *
	 * @param array $counts   As convert() returns them.
	 * @param array $settings As settings_from_request() returns them.
	 * @return string
	 */
	public static function summary( array $counts, array $settings ): string {
		$settings = array_merge( self::DEFAULTS, $settings );

		if ( 0 === (int) $counts['donation_lines'] && 0 === (int) $counts['refunds'] ) {
			$category = trim( (string) $settings['square_category'] );
			if ( '' !== $category ) {
				return sprintf(
					/* translators: 1: number of lines in the file, 2: a Square category name, such as "Donations". */
					_n(
						'None of the %1$s line in this export is a donation. A donation is an item in the "%2$s" category, an item or variation named after one of your funds, or a custom amount when that box is checked.',
						'None of the %1$s lines in this export is a donation. A donation is an item in the "%2$s" category, an item or variation named after one of your funds, or a custom amount when that box is checked.',
						(int) $counts['lines'],
						'shelterkit-donations'
					),
					number_format_i18n( (int) $counts['lines'] ),
					$category
				);
			}
			return sprintf(
				/* translators: %s: number of lines in the file. */
				_n(
					'None of the %s line in this export is a donation. A donation is an item or variation named after one of your funds, or a custom amount when that box is checked.',
					'None of the %s lines in this export is a donation. A donation is an item or variation named after one of your funds, or a custom amount when that box is checked.',
					(int) $counts['lines'],
					'shelterkit-donations'
				),
				number_format_i18n( (int) $counts['lines'] )
			);
		}

		$parts   = [];
		$parts[] = sprintf(
			/* translators: %s: number of gifts found in Square's export. */
			_n(
				'Found %s gift to import.',
				'Found %s gifts to import.',
				(int) $counts['gifts'],
				'shelterkit-donations'
			),
			number_format_i18n( (int) $counts['gifts'] )
		);

		if ( (int) $counts['donation_lines'] > (int) $counts['gifts'] ) {
			$parts[] = __( 'Donation lines of one sale that go to the same fund are added together as one gift.', 'shelterkit-donations' );
		}

		if ( (int) $counts['other'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of lines that are not donations. */
				_n(
					'%s other sale was left out.',
					'%s other sales were left out.',
					(int) $counts['other'],
					'shelterkit-donations'
				),
				number_format_i18n( (int) $counts['other'] )
			);
		}

		if ( (int) $counts['refunds'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of refunded donation lines. */
				_n(
					'%s refund was left out. If that gift was imported before, remove it on the Donations screen.',
					'%s refunds were left out. If those gifts were imported before, remove them on the Donations screen.',
					(int) $counts['refunds'],
					'shelterkit-donations'
				),
				number_format_i18n( (int) $counts['refunds'] )
			);
		}

		if ( (int) $counts['default_fund'] > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: number of gifts, 2: a fund's name, such as "General Fund". */
				_n(
					'%1$s gift doesn\'t name a fund, so it goes to %2$s.',
					'%1$s gifts don\'t name a fund, so they go to %2$s.',
					(int) $counts['default_fund'],
					'shelterkit-donations'
				),
				number_format_i18n( (int) $counts['default_fund'] ),
				Allocations::label( self::default_fund() )
			);
		}

		// Times shown in the preview differ from Square's when the zones
		// differ, so say why (#89).
		if ( '' !== (string) ( $counts['unknown_zone'] ?? '' ) ) {
			$parts[] = sprintf(
				/* translators: %s: a time zone as Square's export names it. */
				__( 'This import doesn\'t recognise Square\'s time zone, "%s", so the sales\' times are read in the site\'s time zone. Check the dates before importing.', 'shelterkit-donations' ),
				(string) $counts['unknown_zone']
			);
		} elseif ( '' !== (string) ( $counts['zone'] ?? '' ) ) {
			$parts[] = sprintf(
				/* translators: %s: a time zone as Square's export names it, such as "Pacific Time (US & Canada)". */
				__( 'Square\'s times are in %s. They are converted to the site\'s time zone.', 'shelterkit-donations' ),
				(string) $counts['zone']
			);
		}

		return implode( ' ', $parts );
	}

	/**
	 * Square's column names, as config/import-export.json lists them.
	 *
	 * @param string $which 'required' or 'optional'.
	 * @return string[]
	 */
	public static function columns( string $which ): array {
		return (array) Config::get_path( 'import-export', "sources.square.{$which}", [] );
	}

	/**
	 * A column name as the importer reads headers: "Net Sales" → net_sales.
	 *
	 * @param string|null $header A header cell.
	 * @return string
	 */
	private static function column_key( ?string $header ): string {
		$header = (string) preg_replace( '/^\x{FEFF}/u', '', (string) $header );
		return str_replace( ' ', '_', strtolower( trim( $header ) ) );
	}

	/**
	 * A name to compare with another, ignoring case and spacing.
	 *
	 * @param string $value A category, item or type name.
	 * @return string
	 */
	private static function folded( string $value ): string {
		return strtolower( (string) preg_replace( '/\s+/u', ' ', trim( $value ) ) );
	}

	/**
	 * The fund an item or variation name names, or '' for none.
	 *
	 * Takes the fund's name or slug, with or without a word for a gift:
	 * "Spay / Neuter Clinic", "Spay / Neuter Clinic Donation" and
	 * "Donation - spay-neuter-clinic" all name the clinic's fund.
	 *
	 * @param string $name An item name or Price Point Name.
	 * @return string The fund's slug.
	 */
	private static function fund_named_in( string $name ): string {
		if ( '' === trim( $name ) ) {
			return '';
		}
		$fund = Allocations::canonical( $name );
		if ( '' !== $fund ) {
			return $fund;
		}
		$bare = trim( (string) preg_replace( self::GIFT_WORDS, ' ', $name ), " \t-–—:|/" );
		if ( '' === $bare ) {
			return '';
		}
		return Allocations::canonical( $bare );
	}

	/**
	 * When a sale was made, in the site's time zone, as Y-m-d H:i:s.
	 *
	 * Square writes each sale's date and time in the seller's time zone,
	 * named in its Time Zone column. They were read in the site's time zone,
	 * so when the two differ every gift was placed hours off, and a late
	 * sale on the wrong day (#89).
	 *
	 * @param string $date      The Date column.
	 * @param string $time      The Time column.
	 * @param string $zone_name The Time Zone column.
	 * @param array  $counts    The conversion's counts, which note the zone.
	 * @return string The date as read, if it can't be read.
	 */
	private static function sale_time( string $date, string $time, string $zone_name, array &$counts ): string {
		$wall = Helpers\local_date( trim( $date . ' ' . $time ) );
		if ( ! $wall ) {
			return $date;
		}
		$wall = $wall->format( 'Y-m-d H:i:s' );
		if ( '' === $zone_name ) {
			return $wall;
		}

		$zone = self::zone( $zone_name );
		if ( ! $zone ) {
			if ( '' === $counts['unknown_zone'] ) {
				$counts['unknown_zone'] = $zone_name;
			}
			return $wall;
		}

		$site = ( new \DateTimeImmutable( $wall, $zone ) )->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
		if ( $site !== $wall && '' === $counts['zone'] ) {
			$counts['zone'] = $zone_name;
		}
		return $site;
	}

	/**
	 * A time zone as Square names it, or null when it names none PHP knows.
	 *
	 * @param string $name "Pacific Time (US & Canada)", or a name such as "America/Los_Angeles".
	 */
	public static function zone( string $name ): ?\DateTimeZone {
		$name = self::ZONES[ $name ] ?? $name;
		if ( ! in_array( $name, \DateTimeZone::listIdentifiers( \DateTimeZone::ALL_WITH_BC ), true ) ) {
			return null;
		}
		return new \DateTimeZone( $name );
	}

	/**
	 * The fund a gift goes to when nothing in its line names one.
	 *
	 * @return string The General Fund when it is active, else the first active fund.
	 */
	private static function default_fund(): string {
		$active = Allocations::active();
		if ( isset( $active['general-fund'] ) || empty( $active ) ) {
			return 'general-fund';
		}
		return (string) array_key_first( $active );
	}
}
