<?php
/**
 * Field manifest for `skdon_membership`.
 *
 * Source of truth for every place a skdon_membership field name appears.
 * Loaded by Field_Manifest; merged into the entities config by
 * Config::get('entities') so existing Entity_Hydrator consumers
 * transparently see this content.
 *
 * Per-layer extension points (form, ability_io, products_input, etc.)
 * are introduced incrementally — see Field_Manifest::SCHEMA_VERSION.
 *
 * @package Starter_Shelter
 * @subpackage Manifests
 * @since 1.1.2
 *
 * @see Starter_Shelter\Core\Field_Manifest
 */

declare( strict_types = 1 );

return [
	'entity'      => 'skdon_membership',
	'meta_prefix' => '_skdon_',
	'fields'      => [
		'donor_id' => [
			'type'        => 'integer',
			'description' => 'ID of the associated donor',
			'form'        => [
				'label'      => 'Member',
				'input_type' => 'post_select',
				'post_type'  => 'skdon_donor',
			],
		],
		'tier' => [
			'type'        => 'string',
			'description' => 'Membership tier slug',
			'form'        => [
				'label'      => 'Tier',
				'input_type' => 'tier_select',
			],
		],
		'membership_type' => [
			'type'        => 'string',
			'enum'        => [ 'individual', 'business' ],
			'default'     => 'individual',
			'description' => 'Type of membership. "family" was previously listed in this enum but is conceptually a TIER within individual memberships (see config/tiers.json individual.family), not a separate type.',
			'form'        => [
				'label'      => 'Type',
				'input_type' => 'select',
				'options'    => [ 'individual' => 'Individual', 'business' => 'Business' ],
			],
		],
		'amount' => [
			'type'        => 'number',
			'minimum'     => 0,
			'description' => 'Membership amount',
			'form'        => [
				'label'      => 'Amount Paid',
				'input_type' => 'currency',
			],
		],
		'start_date' => [
			'type'        => 'string',
			'format'      => 'date',
			'description' => 'Membership start date',
			'form'        => [
				'label'      => 'Start Date',
				'input_type' => 'date',
			],
		],
		'end_date' => [
			'type'        => 'string',
			'format'      => 'date',
			'description' => 'Membership expiration date: the last day it is current. 9999-12-31 when it doesn\'t expire (#99).',
			'form'        => [
				'label'      => 'End Date',
				'input_type' => 'date',
			],
		],
		'wc_order_id' => [
			'type'        => 'integer',
			'description' => 'Associated WooCommerce order ID',
		],
		'auto_renew' => [
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Whether membership auto-renews',
		],
		'business_name' => [
			'type'        => 'string',
			'description' => 'Business name (business memberships only)',
			'form'        => [
				'label'      => 'Business Name',
				'input_type' => 'text',
			],
		],
		'business_website' => [
			'type'        => 'string',
			'format'      => 'uri',
			'description' => 'Business website URL (business memberships only)',
			'form'        => [
				'label'      => 'Website',
				'input_type' => 'url',
			],
		],
		'business_description' => [
			'type'        => 'string',
			'description' => 'Business description (business memberships only)',
			'form'        => [
				'label'      => 'Description',
				'input_type' => 'textarea',
				'rows'       => 3,
			],
		],
		'logo_attachment_id' => [
			'type'        => 'integer',
			'description' => 'WordPress attachment ID of the business logo',
			'form'        => [
				'label'      => 'Business Logo',
				'input_type' => 'image',
			],
		],
		'logo_status' => [
			'type'        => 'string',
			'enum'        => [ 'pending', 'approved', 'rejected' ],
			'description' => 'Moderation status of the business logo',
			'form'        => [
				'label'      => 'Logo Status',
				'input_type' => 'status_badge',
				'readonly'   => true,
			],
		],
		'logo_rejection_reason' => [
			'type'        => 'string',
			'description' => 'Reason given when a business logo is rejected',
		],
		'status' => [
			'type'        => 'string',
			'enum'        => [ 'active', 'cancelled', 'expired' ],
			'default'     => 'active',
			'description' => 'Lifecycle status of the membership',
		],
		'replaced_by' => [
			'type'        => 'integer',
			'description' => 'The membership that replaced this one, when neither expires and the member bought another (#99)',
		],
		'renews' => [
			'type'        => 'integer',
			'description' => 'The membership this one renews: bought before that one ended, it starts the day after (#87)',
		],
		// Only a renewal has it. Giving statements and reports count a
		// membership on the day it was paid, which for any other is the day
		// it began.
		'paid_date' => [
			'type'        => 'string',
			'format'      => 'date',
			'description' => 'The day a renewal was paid, before it starts (#87)',
		],
		'cancelled_at' => [
			'type'        => 'string',
			'format'      => 'date-time',
			'description' => 'When the membership was cancelled (if applicable)',
		],
		// Declared on the entity (not only in _shared) so it
		// hydrates and is persisted by create() — required for the public
		// recognition wall to honor a member's opt-out. Mirrors skdon_memorial.
		'is_anonymous' => [
			'type'         => 'boolean',
			'default'      => false,
			'show_in_rest' => true,
			'description'  => 'Whether the member opted out of public recognition',
			'form'         => [
				'label'      => 'Anonymous',
				'input_type' => 'checkbox',
			],
		],
	],
	'computed' => [
		// By type: individual and business levels share slugs (#77).
		'tier_label' => [
			'function' => 'get_tier_label',
			'args'     => [ 'tier', 'membership_type' ],
		],
		'is_active' => [
			'function' => 'is_membership_active',
			'args'     => [ 'end_date' ],
		],
		// The day it counts as given: a renewal's paid_date, or the day it
		// began (#87).
		'gift_date' => [
			'function' => 'membership_gift_date',
			'args'     => [ 'paid_date', 'start_date' ],
		],
		'is_expiring_soon' => [
			'function' => 'is_membership_expiring_soon',
			'args'     => [ 'end_date' ],
		],
		'days_remaining' => [
			'function' => 'get_days_until',
			'args'     => [ 'end_date' ],
		],
		'amount_formatted' => [
			'function' => 'format_currency',
			'args'     => [ 'amount' ],
		],
		// Surfaces the tier's benefits list on every hydrated membership
		// so consumers (e.g., templates/emails/membership-welcome.php)
		// read real data instead of empty fallback. Previously only the
		// create() ability return value included this; entity hydration
		// didn't.
		'benefits' => [
			'function' => 'get_tier_benefits',
			'args'     => [ 'tier', 'membership_type' ],
		],
		// Resolved business-logo URL (empty when no/invalid attachment).
		// Mirrors skdon_memorial's photo_url; consumed by the business-member
		// slideshow block.
		'logo_url' => [
			'function' => 'get_attachment_url',
			'args'     => [ 'logo_attachment_id', 'medium' ],
		],
	],
	'relations' => [
		'donor' => [
			'type'        => 'skdon_donor',
			'foreign_key' => 'donor_id',
		],
	],

	/*
	 * Abilities owned by this entity. Each property uses one of two forms:
	 *
	 *  - `[ '$entity' => 'field_name', ...overrides ]` — pull the field's
	 *    shape from `fields` above; sibling keys override entity values.
	 *  - `[ 'type' => ..., ... ]` — ability-local declaration (no $entity ref).
	 *
	 * Refs target `fields` only, not `computed`. The validator catches
	 * dangling $entity refs and required-not-in-properties typos.
	 *
	 * Prefer $entity refs over local declarations whenever the property
	 * refers to a real entity field — that's the manifest's whole point:
	 * one source of truth for each field's shape. Use local declarations
	 * only for ability-specific parameters (e.g., `reason` on cancel,
	 * `page`/`per_page` on list) or for computed-field-derived output
	 * (since refs don't target `computed`).
	 */
	'abilities' => [
		'shelter-memberships/create' => [
			'label'       => 'Create Membership',
			'description' => 'Creates a new membership record',
			'permission'  => 'internal',
			'meta'        => [
				'annotations'  => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
				'show_in_rest' => false,
			],
			'input' => [
				'required' => [ 'tier', 'amount' ],
				'oneOf' => [
					[ 'required' => [ 'donor_id' ] ],
					[ 'required' => [ 'donor_email' ] ],
				],
				'properties' => [
					'donor_id' => [
						'$entity'     => 'donor_id',
						'description' => 'Pre-resolved donor post ID. If provided, donor_email lookup is skipped.',
					],
					'donor_email' => [
						'type'   => 'string',
						'format' => 'email',
					],
					'donor_name' => [
						'type' => 'string',
					],
					'tier'            => [ '$entity' => 'tier' ],
					'membership_type' => [ '$entity' => 'membership_type' ],
					'amount'          => [ '$entity' => 'amount' ],
					'order_id' => [
						'type' => 'integer',
					],
					'business_name' => [
						'$entity'     => 'business_name',
						'description' => 'Business name for business memberships',
					],
					'logo_attachment_id' => [
						'$entity'     => 'logo_attachment_id',
						'description' => 'WordPress attachment ID of the business logo (business memberships)',
					],
					'is_anonymous' => [
						'type'    => 'boolean',
						'default' => false,
					],
					'campaign_id' => [
						'type'        => 'integer',
						'description' => 'Optional skdon_campaign term ID. When set, the new membership is attached to the campaign and counts toward its progress (membership_drive type).',
					],
					'date' => [
						'type'        => 'string',
						'description' => 'When the membership was paid, in the site\'s time zone ("Y-m-d H:i:s" or "Y-m-d"). It starts that day unless start_date says otherwise, or the member then has a membership of the same type that hasn\'t ended: it renews that one and starts the day after it ends. Defaults to now.',
					],
					'start_date' => [
						'$entity'     => 'start_date',
						'description' => 'The day it starts (Y-m-d), as an import gives it. Defaults to the day of date, or for a renewal, the day after the membership it renews ends.',
					],
					'end_date' => [
						'$entity'     => 'end_date',
						'description' => 'The day it ends (Y-m-d); 9999-12-31 when it doesn\'t expire. Defaults to the Membership Length setting: a year after it starts, or no end.',
					],
				],
			],
			'output' => [
				'properties' => [
					'membership_id' => [ 'type' => 'integer' ],
					'donor_id'      => [ '$entity' => 'donor_id' ],
					'tier'          => [ '$entity' => 'tier' ],
					'tier_label'    => [ 'type' => 'string' ],
					'start_date'    => [ '$entity' => 'start_date' ],
					'end_date'      => [ '$entity' => 'end_date' ],
					'renews'        => [ '$entity' => 'renews' ],
					'benefits'      => [ 'type' => 'array' ],
					'status'        => [ '$entity' => 'status' ],
				],
			],
		],

		'shelter-memberships/renew' => [
			'label'       => 'Renew Membership',
			'description' => 'Renews an existing membership',
			'permission'  => 'internal',
			'meta'        => [
				'annotations'  => [ 'readonly' => false, 'destructive' => false, 'idempotent' => false ],
				'show_in_rest' => false,
			],
			'input' => [
				'required'   => [ 'membership_id', 'amount', 'order_id' ],
				'properties' => [
					'membership_id' => [ 'type' => 'integer' ],
					'amount'        => [ '$entity' => 'amount' ],
					'order_id'      => [ 'type' => 'integer' ],
				],
			],
			'output' => [
				'properties' => [
					'membership_id' => [ 'type' => 'integer' ],
					'donor_id'      => [ '$entity' => 'donor_id' ],
					'tier'          => [ '$entity' => 'tier' ],
					'tier_label'    => [ 'type' => 'string' ],
					// new_end_date is the renewed end_date value reported by
					// the ability response; not stored under that name on
					// the entity, but shares the entity's date shape.
					'new_end_date'  => [ '$entity' => 'end_date', 'description' => 'New end date after renewal' ],
					'status'        => [ '$entity' => 'status' ],
				],
			],
		],

		'shelter-memberships/get-status' => [
			'label'       => 'Get Membership Status',
			'description' => 'Retrieves current membership status for a donor',
			'permission'  => 'owner_or_admin',
			'meta'        => [
				'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
				'show_in_rest' => true,
			],
			'input' => [
				'required'   => [ 'donor_id' ],
				'properties' => [
					'donor_id' => [ 'type' => 'integer' ],
				],
			],
			'output' => [
				'properties' => [
					// is_active / tier_label / is_expiring_soon / days_remaining
					// derive from `computed`; $entity refs target `fields` only.
					'has_membership'   => [ 'type' => 'boolean' ],
					'donor_id'         => [ '$entity' => 'donor_id' ],
					'is_active'        => [ 'type' => 'boolean' ],
					'tier'             => [ '$entity' => 'tier' ],
					'tier_label'       => [ 'type' => 'string' ],
					'end_date'         => [ '$entity' => 'end_date' ],
					'is_expiring_soon' => [ 'type' => 'boolean' ],
					'days_remaining'   => [ 'type' => 'integer' ],
					'status'           => [ '$entity' => 'status' ],
				],
			],
		],

		'shelter-memberships/list' => [
			'label'       => 'List Memberships',
			'description' => 'Retrieves a paginated list of memberships',
			'callback'    => 'Starter_Shelter\\Abilities\\Memberships\\list_memberships',
			'permission'  => 'admin',
			'meta'        => [
				'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
				'show_in_rest' => true,
			],
			'input' => [
				'properties' => [
					'status' => [
						'type'    => 'string',
						'enum'    => [ 'active', 'expired', 'expiring_soon', 'all' ],
						'default' => 'all',
					],
					'tier'            => [ 'type' => 'string' ],
					'membership_type' => [ 'type' => 'string' ],
					'campaign_id'     => [
						'type'        => 'integer',
						'description' => 'Filter by skdon_campaign term ID. 0/omitted = no filter.',
					],
					'page'            => [ 'type' => 'integer', 'default' => 1 ],
					'per_page'        => [ 'type' => 'integer', 'default' => 10 ],
				],
			],
			'output' => [
				'properties' => [
					'items'       => [ 'type' => 'array' ],
					'total'       => [ 'type' => 'integer' ],
					'total_pages' => [ 'type' => 'integer' ],
					'page'        => [ 'type' => 'integer' ],
				],
			],
		],

		'shelter-memberships/business-directory' => [
			'label'       => 'Business Member Directory',
			'description' => 'Active business members with an approved logo, for the public business-member slideshow.',
			'callback'    => 'Starter_Shelter\\Abilities\\Memberships\\business_directory',
			'permission'  => 'public',
			'meta'        => [
				'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
				'show_in_rest' => true,
			],
			'input' => [
				'properties' => [
					'limit' => [
						'type'        => 'integer',
						'default'     => 50,
						'description' => 'Maximum number of business members to return.',
					],
				],
			],
			'output' => [
				'properties' => [
					'items' => [ 'type' => 'array' ],
					'total' => [ 'type' => 'integer' ],
				],
			],
		],

		'shelter-memberships/recognition-wall' => [
			'label'       => 'Member Recognition Wall',
			'description' => 'Active members who have not opted out of public recognition, for the tiered Members Wall block. Sorted highest tier first, then by name.',
			'callback'    => 'Starter_Shelter\\Abilities\\Memberships\\recognition_wall',
			'permission'  => 'public',
			'meta'        => [
				'annotations'  => [ 'readonly' => true, 'destructive' => false, 'idempotent' => true ],
				'show_in_rest' => true,
			],
			'input' => [
				'properties' => [
					'limit' => [
						'type'        => 'integer',
						'default'     => 200,
						'description' => 'Maximum number of members to return.',
					],
				],
			],
			'output' => [
				'properties' => [
					'items' => [ 'type' => 'array' ],
					'total' => [ 'type' => 'integer' ],
				],
			],
		],

		'shelter-memberships/cancel' => [
			'label'       => 'Cancel Membership',
			'description' => 'Cancels an active membership',
			'permission'  => 'owner_or_admin',
			'meta'        => [
				'annotations'  => [ 'readonly' => false, 'destructive' => true, 'idempotent' => true ],
				'show_in_rest' => true,
			],
			'input' => [
				'required'   => [ 'membership_id' ],
				'properties' => [
					'membership_id' => [
						'type'        => 'integer',
						'description' => 'Membership post ID',
					],
					'reason' => [
						'type'        => 'string',
						'maxLength'   => 500,
						'description' => 'Optional cancellation reason',
					],
				],
			],
			'output' => [
				'properties' => [
					'membership_id' => [ 'type' => 'integer' ],
					'status'        => [ '$entity' => 'status' ],
					'cancelled_at'  => [ '$entity' => 'cancelled_at' ],
				],
			],
		],
	],

	/*
	 * WooCommerce products owned by this entity. Each entry mirrors the
	 * shape under `products.<sku_prefix>` in products.json: the cart-to-
	 * order-to-ability mapping the Cart_Handler / Product_Mapper /
	 * Order_Handler chain consumes.
	 *
	 * `input_mapping` keys are field names that flow into the ability's
	 * input_schema; the validator's check_product_input_mappings ensures
	 * each one exists in the referenced ability's declared input.
	 *
	 * Install-state data (legacy_products.product_ids[]) and cross-product
	 * configuration (sku_attribute_mapping) stay in
	 * products.json since they're not single-entity definitions.
	 */
	'products' => [
		'shelter-memberships' => [
			'ability'       => 'shelter-memberships/create',
			'product_type'  => 'membership',
			'description'   => 'Individual shelter memberships',
			'input_mapping' => [
				// The level the member chose on the form. Before #86 the
				// line's variation was always the first level's, so it comes
				// first; then the level the variation is linked to; then the
				// variation's name, for an order made on WooCommerce's own
				// product page before the variations were linked.
				'tier' => [
					'source'   => 'item_meta',
					'key'      => '_skdon_membership_tier',
					'fallback' => [
						'source'   => 'product_meta',
						'key'      => '_skdon_membership_level',
						'fallback' => [
							'source'    => 'attribute',
							'key'       => 'membership-level',
							'transform' => 'normalize_tier',
						],
					],
				],
				'membership_type' => [
					'source' => 'static',
					'value'  => 'individual',
				],
				'donor_name' => [
					'source' => 'item_meta',
					'key'    => '_skdon_donor_name',
				],
				'is_anonymous' => [
					'source'    => 'item_meta',
					'key'       => '_skdon_is_anonymous',
					'fallback'  => [
						'source' => 'order_meta',
						'key'    => '_skdon_is_anonymous',
					],
					'transform' => 'boolean',
					'default'   => false,
				],
				'campaign_id' => [
					'source'   => 'item_meta',
					'key'      => '_skdon_campaign_id',
					'fallback' => [
						'source' => 'order_meta',
						'key'    => '_skdon_campaign_id',
					],
				],
			],
		],

		'shelter-memberships-business' => [
			'ability'       => 'shelter-memberships/create',
			'product_type'  => 'membership',
			'description'   => 'Business shelter memberships',
			'input_mapping' => [
				// The level the member chose on the form. Before #86 the
				// line's variation was always the first level's, so it comes
				// first; then the level the variation is linked to; then the
				// variation's name, for an order made on WooCommerce's own
				// product page before the variations were linked.
				'tier' => [
					'source'   => 'item_meta',
					'key'      => '_skdon_membership_tier',
					'fallback' => [
						'source'   => 'product_meta',
						'key'      => '_skdon_membership_level',
						'fallback' => [
							'source'    => 'attribute',
							'key'       => 'membership-level',
							'transform' => 'normalize_tier',
						],
					],
				],
				'membership_type' => [
					'source' => 'static',
					'value'  => 'business',
				],
				'donor_name' => [
					'source' => 'item_meta',
					'key'    => '_skdon_donor_name',
				],
				'business_name' => [
					'source'   => 'item_meta',
					'key'      => '_skdon_business_name',
					'fallback' => [
						'source'   => 'order_meta',
						'key'      => '_skdon_business_name',
						'fallback' => [
							'source' => 'order_field',
							'key'    => 'billing_company',
						],
					],
				],
				'logo_attachment_id' => [
					'source'    => 'item_meta',
					'key'       => '_skdon_logo_attachment_id',
					'transform' => 'integer',
				],
				'is_anonymous' => [
					'source'    => 'item_meta',
					'key'       => '_skdon_is_anonymous',
					'fallback'  => [
						'source' => 'order_meta',
						'key'    => '_skdon_is_anonymous',
					],
					'transform' => 'boolean',
					'default'   => false,
				],
				'campaign_id' => [
					'source'   => 'item_meta',
					'key'      => '_skdon_campaign_id',
					'fallback' => [
						'source' => 'order_meta',
						'key'    => '_skdon_campaign_id',
					],
				],
			],
		],

		'memberships' => [
			'ability'       => 'shelter-memberships/create',
			'product_type'  => 'membership',
			'description'   => 'Legacy membership product (pre-existing SKU)',
			'legacy'        => true,
			'input_mapping' => [
				'tier' => [
					'source'    => 'attribute',
					'key'       => 'membership-level',
					'transform' => 'normalize_tier',
				],
				'membership_type' => [
					'source' => 'static',
					'value'  => 'individual',
				],
			],
		],
	],

	/*
	 * Admin meta boxes for the CPT edit screen. Each box lists fields
	 * by name; the field's UI shape comes from `fields.<name>.form`
	 * above. A `name => overrides` entry in the field list overrides
	 * the intrinsic form attributes per-box.
	 *
	 * Box-level `show_when` hides the entire box conditionally; field-
	 * level `show_when` lives on the field's `form` block (none used
	 * for skdon_membership today). The projector produces a config shape
	 * compatible with Meta_Boxes::render_field's switch on `type`.
	 */
	'meta_boxes' => [
		'membership_details' => [
			'title'    => 'Membership Details',
			'context'  => 'normal',
			'priority' => 'high',
			'fields'   => [
				'donor_id',
				'membership_type',
				'tier',
				'amount',
				'start_date',
				'end_date',
			],
		],
		'business_info' => [
			'title'     => 'Business Information',
			'context'   => 'normal',
			'show_when' => [ 'membership_type' => 'business' ],
			'fields'    => [
				'business_name',
				'business_website',
				'business_description',
				'logo_attachment_id',
				'logo_status',
			],
		],
	],

	/*
	 * WooCommerce email definitions owned by this entity. See
	 * skdon_donation.php for the placeholder validation convention.
	 */
	'emails' => [
		'membership-welcome' => [
			'title'         => 'Membership Welcome',
			'description'   => 'Sent to new members after joining',
			'trigger_hook'  => 'starter_shelter_membership_created',
			// Not for a renewal: membership-renewed thanks them (#87).
			'condition'     => '!membership.renews',
			// Typed trigger_args. `input` $ability_input-refs the
			// shelter-memberships/create input schema for DRY
			// documentation and future placeholder validation.
			'trigger_args'  => [
				'membership_id' => [ 'type' => 'integer' ],
				'donor_id'      => [ 'type' => 'integer' ],
				'input'         => [ '$ability_input' => 'shelter-memberships/create' ],
			],
			'entities'      => [
				'membership' => [ 'entity' => 'skdon_membership', 'id_from' => 'membership_id' ],
				'donor'      => [ 'entity' => 'skdon_donor', 'id_from' => 'donor_id' ],
			],
			'recipient_type' => 'donor',
			'subject'        => 'Welcome to the {site_name} family!',
			'heading'        => 'Welcome, New Member!',
			'template'       => 'emails/membership-welcome.php',
			'placeholders'   => [
				'donor_name'  => 'donor.full_name',
				'tier'        => 'membership.tier_label',
				'expiry_date' => 'membership.end_date',
			],
		],

		// A membership bought before the member's last one ended, which
		// starts the day after (#87). Before, a renewing member got the
		// welcome, as if they had just joined.
		'membership-renewed' => [
			'title'         => 'Membership Renewed',
			'description'   => 'Sent to members who renew before their membership ends',
			'trigger_hook'  => 'starter_shelter_membership_created',
			'condition'     => 'membership.renews',
			'trigger_args'  => [
				'membership_id' => [ 'type' => 'integer' ],
				'donor_id'      => [ 'type' => 'integer' ],
				'input'         => [ '$ability_input' => 'shelter-memberships/create' ],
			],
			'entities'      => [
				'membership' => [ 'entity' => 'skdon_membership', 'id_from' => 'membership_id' ],
				'donor'      => [ 'entity' => 'skdon_donor', 'id_from' => 'donor_id' ],
			],
			'recipient_type' => 'donor',
			'subject'        => 'Thank you for renewing your {site_name} membership',
			'heading'        => 'Thank You for Renewing!',
			'template'       => 'emails/membership-renewed.php',
			'placeholders'   => [
				'donor_name'  => 'donor.full_name',
				'tier'        => 'membership.tier_label',
				'start_date'  => 'membership.start_date',
				'expiry_date' => 'membership.end_date',
			],
		],

		'membership-renewal' => [
			'title'         => 'Membership Renewal Reminder',
			'description'   => 'Sent when membership is expiring soon',
			// No trigger_hook: Cron\Renewal_Reminder::send() sends it, for the
			// daily reminders and the Memberships list alike, so it can say
			// whether it went (#90). It still fires
			// starter_shelter_membership_expiring afterwards, for other code.
			'trigger_args'  => [
				'membership_id' => [ 'type' => 'integer' ],
				'donor_id'      => [ 'type' => 'integer' ],
			],
			'entities'      => [
				'membership' => [ 'entity' => 'skdon_membership', 'id_from' => 'membership_id' ],
				'donor'      => [ 'entity' => 'skdon_donor', 'id_from' => 'donor_id' ],
			],
			'recipient_type' => 'donor',
			'subject'        => 'Your {site_name} membership expires soon',
			'heading'        => 'Time to Renew Your Membership',
			'template'       => 'emails/membership-renewal.php',
			'placeholders'   => [
				'donor_name'     => 'donor.full_name',
				'tier'           => 'membership.tier_label',
				'expiry_date'    => 'membership.end_date',
				'days_remaining' => 'membership.days_remaining',
			],
		],

		'logo-approved' => [
			'title'         => 'Business Logo Approved',
			'description'   => 'Sent when a business membership logo is approved',
			'trigger_hook'  => 'starter_shelter_logo_approved',
			'trigger_args'  => [
				'membership_id' => [ 'type' => 'integer' ],
				'donor_id'      => [ 'type' => 'integer' ],
			],
			'entities'      => [
				'membership' => [ 'entity' => 'skdon_membership', 'id_from' => 'membership_id' ],
				'donor'      => [ 'entity' => 'skdon_donor', 'id_from' => 'donor_id' ],
			],
			'recipient_type' => 'donor',
			'subject'        => 'Your business logo has been approved - {site_name}',
			'heading'        => 'Logo Approved!',
			'template'       => 'emails/logo-approved.php',
			'placeholders'   => [
				'donor_name'    => 'donor.full_name',
				'business_name' => 'membership.business_name',
			],
		],

		'logo-rejected' => [
			'title'         => 'Business Logo Rejected',
			'description'   => 'Sent when a business membership logo is rejected',
			'trigger_hook'  => 'starter_shelter_logo_rejected',
			'trigger_args'  => [
				'membership_id' => [ 'type' => 'integer' ],
				'donor_id'      => [ 'type' => 'integer' ],
				'reason'        => [ 'type' => 'string' ],
			],
			'entities'      => [
				'membership' => [ 'entity' => 'skdon_membership', 'id_from' => 'membership_id' ],
				'donor'      => [ 'entity' => 'skdon_donor', 'id_from' => 'donor_id' ],
			],
			'recipient_type' => 'donor',
			'subject'        => 'Action required: Your business logo needs attention - {site_name}',
			'heading'        => 'Logo Update Required',
			'template'       => 'emails/logo-rejected.php',
			'placeholders'   => [
				'donor_name'       => 'donor.full_name',
				'business_name'    => 'membership.business_name',
				'rejection_reason' => 'args.reason',
			],
		],
	],
];
