<?php
/**
 * The plain-text emails say what the HTML ones say.
 *
 * WooCommerce turns the HTML entities of a plain-text email back into
 * characters, from a fixed list, and deletes any entity not on it. esc_html()
 * writes an apostrophe as &#039;, which isn't on it, so every apostrophe a
 * template escaped was deleted: "Max O'Brien" arrived as "Max OBrien", in
 * the donor's confirmation and in the family's notification.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use WP_UnitTestCase;

final class PlainTextEmailTest extends WP_UnitTestCase {

	/** @var array<int, array{to: string, subject: string, message: string}> */
	private array $sent = [];

	private int $pat;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->sent = [];
		add_filter( 'pre_wp_mail', function ( $null, $atts ) {
			$this->sent[] = [ 'to' => (string) $atts['to'], 'subject' => (string) $atts['subject'], 'message' => (string) $atts['message'] ];
			return true;
		}, 10, 2 );
		$this->hook_emails();

		$this->pat = self::factory()->post->create( [ 'post_type' => 'skdon_donor', 'post_status' => 'publish', 'post_title' => 'Pat Alpha' ] );
		update_post_meta( $this->pat, '_skdon_display_name', 'Pat Alpha' );
		update_post_meta( $this->pat, '_skdon_first_name', 'Pat' );
		update_post_meta( $this->pat, '_skdon_email', 'pat@example.test' );
	}

	/** As FamilyNotificationTest: hook the plugin's emails exactly once. */
	private function hook_emails(): void {
		WC()->mailer();
		global $wp_filter;
		foreach ( $wp_filter['starter_shelter_memorial_created']->callbacks ?? [] as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof \Starter_Shelter\Emails\Config_Email ) {
					remove_action( 'starter_shelter_memorial_created', $callback['function'], $priority );
				}
			}
		}
		\Starter_Shelter\Emails\Email_Factory::register_emails( [] );
	}

	/** Send the plugin's emails as plain text, as a shop can choose in WooCommerce → Settings → Emails. */
	private function plain(): void {
		add_filter( 'woocommerce_email_get_option', static function ( $value, $email, $raw, $key ) {
			return 'email_type' === $key && $email instanceof \Starter_Shelter\Emails\Config_Email ? 'plain' : $value;
		}, 10, 4 );
	}

	private function memorial( array $input ): void {
		$result = wp_get_ability( 'shelter-memorials/create' )->execute( $input + [
			'donor_id'      => $this->pat,
			'memorial_type' => 'person',
			'amount'        => 25,
		] );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
	}

	private function to( string $address ): string {
		foreach ( $this->sent as $mail ) {
			if ( $mail['to'] === $address ) {
				return $mail['message'];
			}
		}
		$this->fail( "Nothing was sent to $address." );
	}

	public function test_an_apostrophe_survives_a_plain_text_email(): void {
		$this->plain();
		$this->memorial( [
			'honoree_name'    => "Max O'Brien",
			'tribute_message' => "We'll always miss you.",
			'notify_family'   => [ 'enabled' => true, 'name' => "The O'Briens", 'email' => 'obriens@example.test' ],
		] );

		$confirmation = $this->to( 'pat@example.test' );
		$this->assertStringNotContainsString( '<p>', $confirmation, 'It is the plain-text version.' );
		$this->assertStringContainsString( "Max O'Brien", $confirmation );
		$this->assertStringContainsString( "We'll always miss you.", $confirmation );

		$family = $this->to( 'obriens@example.test' );
		$this->assertStringContainsString( "Dear The O'Briens,", $family );
		$this->assertStringContainsString( "Max O'Brien", $family );
	}

	public function test_the_footer_reads_as_in_woocommerces_own_plain_emails(): void {
		update_option( 'woocommerce_email_footer_text', 'Paws & Claws <a href="https://example.test/">example.test</a>' );
		$this->plain();
		$this->memorial( [ 'honoree_name' => 'Rex' ] );

		$this->assertStringContainsString( 'Paws & Claws example.test', $this->to( 'pat@example.test' ) );
	}
}
