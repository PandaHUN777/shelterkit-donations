<?php
/**
 * Pages served from a cache, with a nonce that has died (#88).
 *
 * The forms and the Memorial Wall write nonces into the page. A page cache
 * keeps the page, nonce and all, long after the nonce dies (a day): every
 * gift was then refused with a bare -1 and "Could not add to cart.", and
 * the wall's filters, search and Load More were refused too, because
 * WordPress refuses a dead REST nonce even from a visitor who isn't logged
 * in.
 *
 * Now the add-to-cart handler says why it refused, the form fetches a
 * fresh nonce from an endpoint that is never cached and tries again, and
 * only logged-in visitors are given a REST nonce. The scripts' side is
 * covered end to end on the demo site; these pin the server's.
 *
 * @package Starter_Shelter
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Tests\WC;

use Starter_Shelter\Core\Activator;
use Starter_Shelter\WooCommerce\Cart_Handler;
use WP_Ajax_UnitTestCase;
use WPAjaxDieContinueException;
use WPAjaxDieStopException;

use function Starter_Shelter\Blocks\register_interactivity_config;

final class StalePageNonceTest extends WP_Ajax_UnitTestCase {

	public function tear_down(): void {
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		$_POST    = [];
		$_REQUEST = [];
		parent::tear_down();
	}

	// ─── Helpers ───────────────────────────────────────────────────

	/**
	 * The add-to-cart nonce a page built $ticks half-days ago carries, as
	 * wp_create_nonce() made it then.
	 */
	private function nonce_from( int $ticks_ago ): string {
		$action = Cart_Handler::NONCE_ACTION;
		$uid    = get_current_user_id();
		if ( ! $uid ) {
			$uid = (int) apply_filters( 'nonce_user_logged_out', $uid, $action );
		}
		$tick = wp_nonce_tick( $action ) - $ticks_ago;
		return substr( wp_hash( $tick . '|' . $action . '|' . $uid . '|' . wp_get_session_token(), 'nonce' ), -12, 10 );
	}

	/**
	 * Run an AJAX handler and return its JSON reply.
	 *
	 * @param array<string, mixed> $post The request.
	 * @return mixed
	 */
	private function ajax( callable $handler, array $post ) {
		$_POST                = $post;
		$_REQUEST             = $post;
		$this->_last_response = '';
		ob_start();
		try {
			$handler();
		} catch ( WPAjaxDieContinueException | WPAjaxDieStopException $e ) {
			// wp_send_json_*() and wp_die() end here.
			unset( $e );
		}
		if ( ob_get_level() > 0 && '' === $this->_last_response ) {
			$this->_last_response = (string) ob_get_clean();
		}
		return json_decode( $this->_last_response, true );
	}

	/** @return array<string, string> A gift, as the donation form posts it. */
	private function gift( string $nonce ): array {
		return [
			'action'       => 'skdon_add_to_cart',
			'nonce'        => $nonce,
			'product_type' => 'donation',
			'amount'       => '25',
			'allocation'   => 'general-fund',
		];
	}

	// ─── Tests ─────────────────────────────────────────────────────

	public function test_the_nonce_builder_matches_wordpress(): void {
		$this->assertSame( wp_create_nonce( Cart_Handler::NONCE_ACTION ), $this->nonce_from( 0 ) );
		$this->assertFalse( wp_verify_nonce( $this->nonce_from( 4 ), Cart_Handler::NONCE_ACTION ), 'Two days old: dead.' );
	}

	public function test_a_dead_nonce_is_refused_with_a_reason_the_form_can_act_on(): void {
		wp_set_current_user( 0 );

		$reply = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], $this->gift( $this->nonce_from( 4 ) ) );

		$this->assertIsArray( $reply, 'A bare -1, before.' );
		$this->assertFalse( $reply['success'] );
		$this->assertSame( 'stale_nonce', $reply['data']['code'] );
		$this->assertSame( 'This page is out of date. Please reload it and try again.', $reply['data']['message'] );
	}

	public function test_a_visitor_on_a_stale_page_gets_a_fresh_nonce_and_the_gift_is_added(): void {
		delete_option( 'skdon_products_created' );
		Activator::maybe_create_products();
		wp_set_current_user( 0 );
		wc_load_cart();

		$refused = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], $this->gift( $this->nonce_from( 4 ) ) );
		$this->assertSame( 'stale_nonce', $refused['data']['code'] );

		// What the form does next.
		$fresh = $this->ajax( [ Cart_Handler::class, 'ajax_cart_nonce' ], [ 'action' => 'skdon_cart_nonce' ] );
		$this->assertTrue( $fresh['success'] );
		$this->assertNotFalse( wp_verify_nonce( $fresh['data']['nonce'], Cart_Handler::NONCE_ACTION ) );

		$added = $this->ajax( [ Cart_Handler::class, 'ajax_add_to_cart' ], $this->gift( $fresh['data']['nonce'] ) );
		$this->assertTrue( $added['success'], (string) ( $added['data']['message'] ?? '' ) );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_both_endpoints_answer_visitors_who_are_not_logged_in(): void {
		$this->assertNotFalse( has_action( 'wp_ajax_nopriv_skdon_cart_nonce' ) );
		$this->assertNotFalse( has_action( 'wp_ajax_skdon_cart_nonce' ) );
		$this->assertNotFalse( has_action( 'wp_ajax_nopriv_skdon_add_to_cart' ) );
	}

	public function test_only_a_logged_in_visitors_page_carries_a_rest_nonce(): void {
		wp_set_current_user( 0 );
		register_interactivity_config();
		$config = wp_interactivity_config( 'shelterkit-donations' );
		$this->assertSame( '', $config['nonce'], 'A cached copy of this page then has none to go stale.' );
		$this->assertNotSame( '', $config['cartNonce'], 'The forms still need theirs.' );
		$this->assertSame( '', $this->wall_rest_nonce() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		register_interactivity_config();
		$this->assertNotFalse( wp_verify_nonce( wp_interactivity_config( 'shelterkit-donations' )['nonce'], 'wp_rest' ) );
		$this->assertNotFalse( wp_verify_nonce( $this->wall_rest_nonce(), 'wp_rest' ) );
	}

	/** The REST nonce the Memorial Wall block writes into its context. */
	private function wall_rest_nonce(): string {
		$html = render_block( [ 'blockName' => 'shelter-donations/memorial-wall', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => [] ] );
		$tags = new \WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$context = json_decode( (string) $tags->get_attribute( 'data-wp-context' ), true );
			if ( is_array( $context ) && isset( $context['config']['restNonce'] ) ) {
				return (string) $context['config']['restNonce'];
			}
		}
		$this->fail( 'The wall wrote no REST nonce into its context.' );
	}
}
