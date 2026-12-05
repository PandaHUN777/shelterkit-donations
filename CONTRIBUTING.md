# Contributing to ShelterKit Donations

Part of [ShelterKit](README.md#part-of-shelterkit). Bug reports and pull
requests are welcome. Support questions belong on the WordPress.org forum —
see `.github/ISSUE_TEMPLATE/config.yml`.

## Requirements

- PHP 8.1 or newer (8.1 is the floor the plugin's header promises, and CI pins
  a job to it deliberately — see below)
- WordPress 6.9+ and WooCommerce 9.0+
- Composer

## Setup

```sh
composer install
```

There is no npm step. The blocks are server-rendered with no build, so what is
in the repository is what runs.

## Quality gates

Run the whole chain before opening a PR:

```sh
bin/check-versions.sh     # version metadata agrees with itself
composer lint             # WordPress coding standards
composer test             # unit suite
bin/build-dist.sh build   # packaging, with its leak guard
```

`RELEASING.md` explains what each gate exists to catch and how to publish.

### Coding standards

`phpcs.xml.dist` is the full `WordPress` ruleset. Every `WordPress.Security.*`
sniff is enabled; the exclusions are style-only and each carries a comment
saying why.

**Errors fail the build; warnings do not.** Warnings here are advisory sniffs —
object-cache hints, `meta_query` cost, callback parameters a hook signature
requires but the body does not use. Errors are treated as real.

Where a security sniff cannot see a guard that exists, the code carries a
`phpcs:disable` with the reason on the same line, and `RELEASING.md` records the
pattern. **Do not add one without checking the guard actually exists.** If you
are annotating rather than fixing, say which guard covers the code and where it
is.

Two placement traps, both of which have bitten this repository:

- A `phpcs:disable` on a line that is *inside* a multi-line string or an inline
  HTML block is not a comment — it is content. It ends up in the SQL, or on the
  rendered page. `php -l` still passes.
- A `phpcs:ignore` applies to the **next** line. Inserting anything between it
  and the code it guards silently moves the exemption.

### Indentation

Four spaces, not tabs. `Generic.WhiteSpace.DisallowSpaceIndent` is excluded for
that reason. Please match the file you are editing.

### Unit tests

```sh
composer test              # pure functions, no WordPress bootstrap
composer test:integration  # needs the WP test library
composer test:wc           # needs WooCommerce too
```

`bin/install-wp-tests.sh` needs an explicit WordPress version — `latest` is not
a tag in the `wordpress-develop` repository and returns a 404.

### Translations

Every user-facing string uses the `shelterkit-donations` text domain. CI
regenerates the template and fails if it drifts:

```sh
wp i18n make-pot . languages/shelterkit-donations.pot \
  --domain=shelterkit-donations \
  --exclude=tests,vendor,node_modules,build,migration-scripts
```

Regenerate and commit whenever you add, move, or remove a translatable string —
line references count.

### Plugin Check

The gate WordPress.org actually applies. Run it against the **built** package,
never the repository:

```sh
bin/build-dist.sh build
wp plugin check build/shelterkit-donations --slug=shelterkit-donations
```

Checking the repository reports errors on dev files users never receive, and
misses whatever packaging actually produced.

## What must not change

Renaming any of these breaks existing installs, because they are persisted in
the database or in post content rather than being code:

- Post types `skdon_donation`, `skdon_donor`, `skdon_membership`, `skdon_memorial`
- The taxonomies `skdon_campaign`, `skdon_memorial_year` and
  `skdon_donation_allocation`, and every `_skdon_*` meta key
- `starter_shelter_options` and the `skdon_*` option keys
- The WooCommerce email IDs (`skdon_donation_receipt` and the rest).
  WooCommerce saves each email's settings under its ID.
- The cron hook `skdon_cleanup_activity_log` and the `skdon_activity_log` table
- The Action Scheduler hook `skdon_send_statements`. A send of year-end
  statements under way is a queue of batches stored under that name, and a
  renamed hook would leave them with nothing to run them.
- Names that live outside the database, where no migration can reach them:
  - The `skdon_candles` cookie. 4.0 renamed it from `sd_candles`, and the
    candles visitors had already lit showed as unlit to them until they lit
    them again. Don't rename it a second time.
  - The `sd_amount`, `sd_allocation` and `sd_campaign` add-to-cart URL
    parameters, which can sit in links on a shelter's own pages. They kept
    their `sd_` names through the prefix change.
  - The `skdon_reminders` and `skdon_key` arguments of the "Stop renewal
    reminders" link, which sit in reminders already sent. So does how the
    key is made (`Emails\Reminder_Opt_Out::key()`): changing it breaks every
    link sent before.
- **The 12 `shelter-donations/*` block names** and the 9 Interactivity store
  namespaces — these appear in saved post content
- The `shelter-donations/v1` REST namespace
- The WooCommerce product SKUs `shelter-donations`,
  `shelter-donations-in-memoriam`, `shelter-memberships` and
  `shelter-memberships-business`. Every existing product keeps the SKU it was
  created with, and order items are recognised by SKU prefix, so renaming one
  silently stops its orders being recorded. 3.0.0 did exactly that (#16).
- The **shipped donation-fund slugs** in `config/settings.json` →
  `allocations`: `general-fund`, `medical-care`, `food-supplies`, `facility`,
  `rescue-operations`, `emergency-fund`, `spay-neuter-clinic`, and the
  `allocation_aliases` that map old slugs onto them. Every donation stores
  its fund's slug in `_skdon_allocation`. Labels may change; slugs may not. A
  shelter's own funds are its data: the settings screen makes a saved slug
  read-only and retires a removed fund instead of deleting it. All code reads
  the list through `Core\Allocations`, never the raw config (#21).
- Anything core **derives** from a block name follows the frozen name: script
  and style handles (`shelter-donations-<block>-editor-script`, `-style`,
  `-view-script-module`) and the `wp-block-shelter-donations-<block>` class.
  A rename regex that spares `shelter-donations/` still catches these, and the
  ones built by concatenation (`'shelter-donations-' . $block`) as well.

The `Starter_Shelter\` namespace, `STARTER_SHELTER_*` constants and
`starter_shelter_*` hooks are internal and deliberately do **not** track the
plugin's public name. That decoupling is what made the ShelterKit rename a
day's work rather than a week's.

The stored-data prefix changed once, from `sd_` to `skdon_`, because
WordPress.org asks for prefixes of at least four characters (#30). Releases
3.1 to 3.2.1 moved a site's data on its first request; 4.0 dropped that
move, and on a site whose data is still under the old names it stays inert
and says to install 3.2.1 first.

`Core\Stored_Names` lists every name the plugin stores data under, and
uninstall reads it. `StoredNamesTest` fails when the code writes an option
or transient that class doesn't list, so add a new one there. A new stored
name uses `skdon_`. `PrefixGuardTest` fails on any `sd_` name in the code
that is not on its list of deliberate exceptions (markup, nonce actions and
URL parameters).

## The shared ShelterKit files

`includes/shelterkit/` is carried by every ShelterKit plugin and is
single-sourced. Copy it unchanged **except for the text domain**, which must be
this plugin's slug — Plugin Check treats a foreign domain as an error, and
`make-pot` extracts by domain. `RELEASING.md` has the details.
