# ShelterKit Donations

Animal shelter donations, memberships, and memorials management for WordPress 6.9+ using the Abilities API, Block Bindings, and the Interactivity API.

## Requirements

- WordPress 6.9+
- PHP 8.1+
- WooCommerce 9.0+

## Installation

1. Clone or download this repository into `wp-content/plugins/shelterkit-donations/`. The directory name must match the `shelterkit-donations` slug and text domain.
2. The plugin has no runtime Composer dependencies, so it runs without a Composer step. Run `composer install` to add the development tools (PHPCS, PHPCompatibility, PHPUnit).
3. Activate the plugin in **Plugins → Installed Plugins**.
4. Activate WooCommerce if not already active.
5. Visit **ShelterKit Donations → Settings → Products** to set up donation products.

## Development Setup

This plugin uses [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) for local development (`.wp-env.json` is in the repo root):

```bash
# Start the environment (WP 6.9 + WooCommerce pre-installed)
npx wp-env start

# Run PHPCS (PHPCompatibilityWP, testVersion 8.1-)
composer lint

# Auto-fix what PHPCS can
composer lint:fix

# Run the config/code contract validator (12 checks; see "Validator" below)
wp shelterkit-donations validate
```

CI runs on every pull request and every push to `main`: version consistency, PHPCS, a PHP 8.1/8.2/8.3 syntax check, unit and integration tests on each of those versions, WooCommerce integration tests, a check that the translation template is up to date, and Plugin Check.

## Architecture

The plugin follows a **config-driven, layered architecture**:

- **Manifest Layer** — Per-entity PHP-array files in `config/manifests/` (`skdon_donation.php`, `skdon_membership.php`, `skdon_memorial.php`, `skdon_donor.php`, plus `_shared.php`) are the single source of truth for each entity's field declarations, abilities, products, meta-boxes, and emails. `Field_Manifest` merges them into the runtime config before consumers see it.
- **Legacy JSON Layer** — A few cross-cutting files remain in `config/` for things that aren't entity-owned by design: `products.json` (cross-product blocks like `legacy_products` and `sku_attribute_mapping`), `abilities.json` (cross-entity `shelter-reports/*` aggregations), `post-types.json`, `taxonomies.json`, and shared `schemas/`.
- **Infrastructure Layer** — Reusable PHP classes (`Config`, `Field_Manifest`, `Entity_Hydrator`, `Query`, `CPT_Registry`) read config and do the heavy lifting.
- **Abilities Layer** — Discrete operations registered via the WordPress 6.9+ Abilities API with JSON Schema validation.
- **Consumer Layer** — Thin integrations (WooCommerce, blocks, admin pages) that delegate to abilities.

### Field Manifests

A manifest is a PHP file returning an array; it owns *every* layer-mention of every field for one entity. Excerpt:

```php
// config/manifests/skdon_donation.php
return [
    'entity' => [
        'post_type'   => 'skdon_donation',
        'meta_prefix' => '_skdon_',
        'fields'      => [
            'amount' => [ 'type' => 'number', 'show_in_rest' => true ],
            // …
        ],
    ],
    'abilities' => [
        'shelter-donations/create' => [
            'input_schema'  => [ 'properties' => [
                'amount' => [ '$entity' => 'amount' ],   // pull from entity, override siblings
            ] ],
            // …
        ],
    ],
    'meta_boxes'      => [ /* admin meta-box layout */ ],
    'products'        => [ /* product → ability input mapping */ ],
    'emails'          => [ /* email triggers + trigger_args schema */ ],
];
```

The `$entity` ref convention lets ability/product/email schemas reuse entity field declarations without duplication (no schema-vs-schema drift). External `$ref` resolution, composite-save directives on meta-boxes, and typed `trigger_args` for emails are all supported. See `config/manifests/*.php` for working examples.

### Validator

`wp shelterkit-donations validate` runs 12 static checks against the manifests + PHP source: ability references, manifest coverage of every layer, producer arg-counts vs declared `trigger_args`, ability return-shape vs `output_schema`, template field references through the entity walker, and more. The validator never executes plugin code — it's pure JSON + PHP-token analysis, fast enough to run on every change. Expect 0 findings on a healthy tree.

### Key Directories

```
config/manifests/    → Per-entity manifests (the source of truth for everything entity-owned)
config/              → Cross-cutting JSON (products legacy/SKU blocks, post-types, taxonomies, schemas)
includes/abilities/  → Ability callbacks and registration
includes/admin/      → Admin pages, meta boxes, reports
includes/blocks/     → Block bindings, interactivity stores, editor registration
includes/cli/        → wp-cli commands (validator)
includes/core/       → Config loader, Field_Manifest, entity hydrator, query builder, CPT registry
includes/emails/     → Config-driven WooCommerce email integration
includes/woocommerce/→ Order handler, product mapper, cart, My Account
blocks/              → Block definitions (block.json, render.php, edit.js, style.css)
templates/           → Email templates (HTML and plain text)
```

### Custom Post Types

| Post Type | Slug | Visibility |
|-----------|------|------------|
| Donation | `skdon_donation` | Private |
| Membership | `skdon_membership` | Private |
| Memorial | `skdon_memorial` | Public |
| Donor | `skdon_donor` | Private |

### WooCommerce Products

When it is activated with WooCommerce, the plugin creates four variable products, defined in `Core\Activator::$products`. Each manifest's `products` section maps a product to the ability its orders call. The plugin recognises its order items by SKU, so the SKUs never change:

- **Shelter Donations** (`shelter-donations`), a variation per fund
- **In Memoriam Donations** (`shelter-donations-in-memoriam`), for a person or a pet
- **Shelter Memberships** (`shelter-memberships`), with variations for the default individual levels
- **Shelter Business Memberships** (`shelter-memberships-business`), with variations for the default business levels

## Extending the Plugin

### Adding a new entity

1. Add a post type to `config/post-types.json` (and any taxonomies to `config/taxonomies.json`).
2. Create `config/manifests/<post_type>.php` returning an array with `entity`, `abilities`, `products`, `meta_boxes` and `emails` sections as needed. A gift's details are collected by its form block onto the cart item, which works with the classic and the block checkout alike; there are no checkout fields (#57). Use `$entity` refs in ability/product schemas to reuse field declarations.
3. Write the ability callbacks (typically ~50 lines per entity) in `includes/abilities/<entity>.php`.
4. Run `wp shelterkit-donations validate` — fix any findings before considering the entity done.

### Adding a new email

1. Add the email definition under the owning entity's manifest `emails` block. Use `$ability_input` refs in `trigger_args` to reuse the producing ability's input schema.
2. Create HTML and plain-text templates in `templates/emails/`.
3. The producer (the code that does `do_action( 'starter_shelter_…' )`) must pass exactly the args declared in `trigger_args` — the validator's `check_producer_arg_counts` will catch mismatches.

For cross-cutting patterns (autoloader, security, REST routes, block development, etc.) the family of plugins this one belongs to shares a common style guide. In a full development site checkout it lives at `PLUGIN-DEVELOPMENT-GUIDE.md` next to `wp-content/`.

## Part of ShelterKit

ShelterKit is a family of plugins for animal shelters — Pets, Donations, and
Events. Each works standalone. They share the shelter's own identity (name,
address, contact details, tax ID) through `includes/shelterkit/`, a small class
copied into each plugin and loaded by highest version. See
[RELEASING.md](RELEASING.md) for the rules that govern those copies.

## Releasing

See [RELEASING.md](RELEASING.md) for the WordPress.org release process, the
gate scripts, and the hand-checked security-sniff baseline.

## License

GPL-2.0-or-later. See WordPress [license](https://wordpress.org/about/license/) for details.
