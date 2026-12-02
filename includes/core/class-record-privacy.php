<?php
/**
 * Who may see and change the plugin's records.
 *
 * Donors, donations, memberships and memorials hold personal data: names,
 * email and postal addresses, amounts, and the details of a family the donor
 * asked to be told about a memorial. Only a memorial's tribute is public.
 * Everything here keeps the rest to the site's administrators.
 *
 * @package Starter_Shelter
 * @since 3.2.1
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Core;

/**
 * The plugin's privacy rules for its records, in one place.
 *
 * @since 3.2.1
 */
final class Record_Privacy {

	/**
	 * The capability that can see and change every record.
	 *
	 * The plugin's screens and handlers all require it.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * A memorial's fields anyone may see: what the Memorial Wall and a
	 * memorial's own page show. `donor_name` already reads "Anonymous" for an
	 * anonymous gift.
	 *
	 * Left out: the donor's ID and the name stored for them, the amount, the
	 * order, and the family's name, email and address.
	 */
	public const PUBLIC_MEMORIAL_FIELDS = [
		'id',
		'honoree_name',
		'memorial_type',
		'memorial_type_label',
		'pet_species',
		'dedication_type',
		'dedication_type_label',
		'tribute_message',
		'donor_name',
		'donation_date',
		'date_formatted',
		'photo_id',
		'photo_url',
		'candle_count',
		'permalink',
	];

	/**
	 * Register the filters.
	 */
	public static function init(): void {
		add_filter( 'rest_prepare_skdon_memorial', [ self::class, 'filter_memorial_rest_response' ], 10, 2 );
	}

	/**
	 * Whether the current user may see every field of every record.
	 */
	public static function can_see_private(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * A memorial as the public may see it.
	 *
	 * @param array<string, mixed> $memorial    A hydrated memorial.
	 * @param string[]             $extra_fields Further public fields a caller computed, such as an excerpt.
	 * @return array<string, mixed>
	 */
	public static function public_memorial( array $memorial, array $extra_fields = [] ): array {
		return array_intersect_key( $memorial, array_flip( array_merge( self::PUBLIC_MEMORIAL_FIELDS, $extra_fields ) ) );
	}

	/**
	 * A memorial for the current user: every field for an administrator, the
	 * public ones for anyone else.
	 *
	 * @param array<string, mixed> $memorial A hydrated memorial.
	 * @return array<string, mixed>
	 */
	public static function memorial_for_current_user( array $memorial ): array {
		return self::can_see_private() ? $memorial : self::public_memorial( $memorial );
	}

	/**
	 * Whether a memorial is on the site for anyone to see: published, and
	 * not behind a password.
	 *
	 * @param int $memorial_id Memorial post ID.
	 */
	public static function is_public_memorial( int $memorial_id ): bool {
		$post = get_post( $memorial_id );
		return $post instanceof \WP_Post
			&& 'skdon_memorial' === $post->post_type
			&& 'publish' === $post->post_status
			&& '' === $post->post_password;
	}

	/**
	 * Primitive capabilities for the plugin's post types.
	 *
	 * They used to be the post type "post" ones, so an Editor could change or
	 * delete any donor, donation, membership or memorial through the REST
	 * API, and a Contributor's edit_posts passed the meta auth check. Reading
	 * a published memorial still needs only `read`.
	 *
	 * @return array<string, string>
	 */
	public static function post_type_capabilities(): array {
		$caps = [];
		foreach ( [
			'edit_posts',
			'edit_others_posts',
			'edit_private_posts',
			'edit_published_posts',
			'publish_posts',
			'read_private_posts',
			'delete_posts',
			'delete_private_posts',
			'delete_published_posts',
			'delete_others_posts',
			'create_posts',
		] as $cap ) {
			$caps[ $cap ] = self::CAPABILITY;
		}
		return $caps;
	}

	/**
	 * Keep a memorial's private meta out of the core REST API
	 * (`/wp/v2/skdon_memorial`) for anyone who can't edit it.
	 *
	 * The meta is registered with show_in_rest so the editor can use it, and
	 * core returns it to anyone who can read the post.
	 *
	 * @param \WP_REST_Response $response The response.
	 * @param \WP_Post          $post     The memorial.
	 * @return \WP_REST_Response
	 */
	public static function filter_memorial_rest_response( \WP_REST_Response $response, \WP_Post $post ): \WP_REST_Response {
		if ( current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( isset( $data['meta'] ) && is_array( $data['meta'] ) ) {
			$public_keys  = array_map( static fn ( string $field ): string => '_skdon_' . $field, self::PUBLIC_MEMORIAL_FIELDS );
			$data['meta'] = array_intersect_key( $data['meta'], array_flip( $public_keys ) );
			$response->set_data( $data );
		}
		return $response;
	}
}
