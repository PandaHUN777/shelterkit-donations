<?php
/**
 * Core REST controller for the plugin's private post types.
 *
 * @package Starter_Shelter
 * @since 3.2.1
 */

declare( strict_types = 1 );

namespace Starter_Shelter\REST;

use Starter_Shelter\Core\Record_Privacy;
use WP_Error;
use WP_REST_Request;

/**
 * `/wp/v2/skdon_donor`, `/wp/v2/skdon_donation` and `/wp/v2/skdon_membership`,
 * for administrators only.
 *
 * Core lets anyone read a published post of any type shown in REST, whatever
 * the type's `public` flag says. Donors, donations and memberships are
 * published posts whose titles are donors' names, so every donor and every
 * gift was listed to anyone who asked.
 *
 * @since 3.2.1
 */
final class Private_Records_Controller extends \WP_REST_Posts_Controller {

	/**
	 * Listing requires the plugin's capability.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->require_capability() ?? parent::get_items_permissions_check( $request );
	}

	/**
	 * Reading one requires the plugin's capability.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->require_capability() ?? parent::get_item_permissions_check( $request );
	}

	/**
	 * Null when the current user may read these records, an error otherwise.
	 */
	private function require_capability(): ?WP_Error {
		if ( current_user_can( Record_Privacy::CAPABILITY ) ) {
			return null;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view these records.', 'shelterkit-donations' ),
			[ 'status' => rest_authorization_required_code() ]
		);
	}
}
