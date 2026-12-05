<?php
/**
 * Send Statement on the Donors list sends the year that has ended, and says
 * what it did (#94).
 *
 * It used to send the current calendar year. Shelters send statements in
 * January, so the donor got "Your 2027 Giving Summary" showing $0.00 rather
 * than the year they gave in. It also reported "Annual statement sent."
 * whether or not an email went.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Admin\List_Columns;
use Starter_Shelter\Admin\Quick_Actions;
use Starter_Shelter\Emails\Email_Factory;
use Starter_Shelter\Helpers;
use WP_UnitTestCase;

final class SendStatementTest extends WP_UnitTestCase {

	/** @var array<int, array{to: string, subject: string, message: string}> */
	private array $sent = [];

	private int $donor;

	/** The year that has ended, and the one in progress. */
	private int $ended;
	private int $current;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = [ 'to' => (string) $atts['to'], 'subject' => (string) $atts['subject'], 'message' => (string) $atts['message'] ];
			return true;
		}, 10, 2 );
		WC()->mailer();

		$this->ended   = Helpers\statement_year();
		$this->current = $this->ended + 1;

		$this->donor = Helpers\get_or_create_donor( 'robin@example.test', 'Robin Gifford' );
		$this->gift( 40, "{$this->ended}-03-01 12:00:00" );
		$this->gift( 60, "{$this->current}-01-02 12:00:00" );

		// Creating the gifts may have sent their receipts.
		$this->sent = [];
	}

	public function tear_down(): void {
		unset( $_GET['id'], $_GET['year'], $_REQUEST['_wpnonce'] );
		parent::tear_down();
	}

	/** A donation as checkout records one: through the ability. */
	private function gift( float $amount, string $date ): void {
		$result = wp_get_ability( 'shelter-donations/create' )->execute( [
			'donor_id'      => $this->donor,
			'amount'        => $amount,
			'allocation'    => 'general-fund',
			'donation_date' => $date,
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	/**
	 * Follow the Donors list's Send Statement link, and return the query of
	 * the page it redirects to.
	 *
	 * @param int|null $year The year the link names, or null for none.
	 * @return array<string, string>
	 */
	private function send_statement( ?int $year ): array {
		$_GET['id']           = (string) $this->donor;
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'sd_send_statement_' . $this->donor );
		if ( null !== $year ) {
			$_GET['year'] = (string) $year;
		}

		$redirect = static function ( $location ) {
			throw new \RuntimeException( (string) $location );
		};
		add_filter( 'wp_redirect', $redirect );
		try {
			Quick_Actions::handle_send_statement();
			$this->fail( 'Send Statement should redirect.' );
		} catch ( \RuntimeException $e ) {
			wp_parse_str( (string) wp_parse_url( $e->getMessage(), PHP_URL_QUERY ), $query );
			return $query;
		} finally {
			remove_filter( 'wp_redirect', $redirect );
		}
		return [];
	}

	/**
	 * The notice the Donors list shows after the redirect.
	 *
	 * @param array<string, string> $query The redirect's query.
	 */
	private function notice( array $query ): string {
		$before = $_GET;
		$_GET   = $query;
		ob_start();
		Quick_Actions::display_action_notices();
		$_GET = $before;
		return (string) ob_get_clean();
	}

	public function test_send_statement_sends_the_year_that_has_ended(): void {
		$query = $this->send_statement( null );

		$this->assertSame( 'statement_sent', $query['sd_action'] ?? '' );
		$this->assertSame( (string) $this->ended, $query['skdon_year'] ?? '' );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'robin@example.test', $this->sent[0]['to'] );
		$this->assertStringContainsString( "Your {$this->ended} Giving Summary", $this->sent[0]['subject'] );
		$this->assertStringContainsString( Helpers\format_currency( 40 ), $this->sent[0]['message'] );
		$this->assertStringContainsString( "The {$this->ended} giving statement was sent to Robin Gifford.", $this->notice( $query ) );
	}

	/**
	 * The breakdown by fund: the email used to read the summary's rows as
	 * fund => amount, and a year with any donation stopped it with a
	 * TypeError, so no statement with a donation in it ever went out.
	 */
	public function test_the_statement_lists_each_fund_given_to(): void {
		$fund = Helpers\get_allocation_label( 'general-fund' );

		$this->assertTrue( Helpers\send_annual_statement( $this->donor, $this->ended ) );
		$this->assertMatchesRegularExpression( '#' . preg_quote( esc_html( $fund ), '#' ) . '</td>\s*<td[^>]*>' . preg_quote( Helpers\format_currency( 40 ), '#' ) . '#', $this->sent[0]['message'] );

		// Plain text, as a shop can choose under WooCommerce → Settings → Emails.
		add_filter( 'woocommerce_email_get_option', static function ( $value, $email, $raw, $key ) {
			return 'email_type' === $key && $email instanceof \Starter_Shelter\Emails\Config_Email ? 'plain' : $value;
		}, 10, 4 );
		$this->assertTrue( Helpers\send_annual_statement( $this->donor, $this->ended ) );
		$this->assertStringContainsString( $fund . ': ' . Helpers\format_currency( 40 ), $this->sent[1]['message'] );
	}

	public function test_the_row_action_names_the_year_it_sends(): void {
		$actions = List_Columns::add_row_actions( [ 'edit' => '' ], get_post( $this->donor ) );

		$this->assertStringContainsString( "Send {$this->ended} Statement", $actions['send_statement'] ?? '' );
		$this->assertStringContainsString( 'year=' . $this->ended, html_entity_decode( $actions['send_statement'] ?? '' ) );
	}

	public function test_the_year_the_link_names_is_the_one_sent(): void {
		$query = $this->send_statement( $this->current );

		$this->assertSame( (string) $this->current, $query['skdon_year'] ?? '' );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( Helpers\format_currency( 60 ), $this->sent[0]['message'] );
	}

	public function test_a_year_that_has_not_begun_is_not_sent(): void {
		$query = $this->send_statement( $this->current + 1 );

		$this->assertSame( (string) $this->ended, $query['skdon_year'] ?? '', 'A future year falls back to the one that has ended.' );
	}

	public function test_a_year_without_gifts_sends_nothing_and_says_so(): void {
		$empty = $this->ended - 5;
		$query = $this->send_statement( $empty );

		$this->assertSame( 'statement_not_sent', $query['sd_action'] ?? '' );
		$this->assertSame( 'no_gifts', $query['skdon_reason'] ?? '' );
		$this->assertSame( [], $this->sent, 'No donor is emailed a statement of nothing.' );
		$this->assertStringContainsString( "Robin Gifford has no gifts recorded in {$empty}, so no statement was sent.", $this->notice( $query ) );
	}

	public function test_a_donor_without_an_email_address_is_not_sent_one(): void {
		update_post_meta( $this->donor, '_skdon_email', '' );

		$query = $this->send_statement( null );

		$this->assertSame( 'no_donor_email', $query['skdon_reason'] ?? '' );
		$this->assertSame( [], $this->sent );
	}

	public function test_the_email_turned_off_is_reported(): void {
		$email = Email_Factory::get_email( 'donor-annual-summary' );
		$this->assertNotNull( $email );
		$was            = $email->enabled;
		$email->enabled = 'no';
		try {
			$query = $this->send_statement( null );
		} finally {
			$email->enabled = $was;
		}

		$this->assertSame( 'email_disabled', $query['skdon_reason'] ?? '' );
		$this->assertSame( [], $this->sent );
		$this->assertStringContainsString( 'the Annual Giving Summary email is turned off', $this->notice( $query ) );
	}
}
