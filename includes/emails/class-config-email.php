<?php
/**
 * Config Email - WooCommerce email class driven by configuration.
 *
 * @package Starter_Shelter
 * @subpackage Emails
 * @since 1.0.0
 */

declare( strict_types = 1 );

namespace Starter_Shelter\Emails;

use Starter_Shelter\Core\{ Config, Entity_Hydrator };
use Starter_Shelter\Helpers;
use WC_Email;

/**
 * Generic WooCommerce email class that uses configuration for behavior.
 *
 * @since 1.0.0
 */
class Config_Email extends WC_Email {

    /**
     * Email ID (slug from config).
     *
     * @since 1.0.0
     * @var string
     */
    protected string $email_id;

    /**
     * Email configuration from JSON.
     *
     * @since 1.0.0
     * @var array
     */
    protected array $config;

    /**
     * Hydrated entity data for template.
     *
     * @since 1.0.0
     * @var array
     */
    protected array $entity_data = [];

    /**
     * Raw trigger arguments.
     *
     * @since 1.0.0
     * @var array
     */
    protected array $trigger_args = [];

    /**
     * Constructor.
     *
     * @since 1.0.0
     *
     * @param string $email_id The email ID.
     * @param array  $config   The email configuration.
     */
    public function __construct( string $email_id, array $config ) {
        $this->email_id = $email_id;
        $this->config = $config;

        // Set WC_Email properties.
        $this->id = 'skdon_' . str_replace( '-', '_', $email_id );
        $this->title = $config['title'] ?? ucwords( str_replace( '-', ' ', $email_id ) );
        $this->description = $config['description'] ?? '';

        // Template paths.
        $this->template_html = $config['template'] ?? "emails/{$email_id}.php";
        $this->template_plain = str_replace( '.php', '-plain.php', $this->template_html );
        $this->template_base = STARTER_SHELTER_PATH . 'templates/';

        // Customer email by default.
        $this->customer_email = true;

        // Default placeholders.
        $this->placeholders = [
            '{site_name}'  => $this->get_blogname(),
            '{site_url}'   => home_url(),
            '{admin_email}' => get_option( 'admin_email' ),
        ];

        // Hook to trigger event.
        $trigger_hook = $config['trigger_hook'] ?? '';
        if ( $trigger_hook ) {
            $arg_count = count( $config['trigger_args'] ?? [] );
            add_action( $trigger_hook, [ $this, 'trigger' ], 10, $arg_count );
        }

        // Call parent constructor.
        parent::__construct();

        // WooCommerce turns a plain-text email's HTML entities back into
        // characters from a fixed list, and deletes any entity not on it.
        // esc_html() writes an apostrophe as &#039;, which isn't on it, so
        // "Max O'Brien" arrived as "Max OBrien". Map it first.
        array_unshift( $this->plain_search, '/&#0*39;/' );
        array_unshift( $this->plain_replace, "'" );

        // Set default enabled state.
        $this->enabled = 'yes';
    }

    /**
     * Trigger the email.
     *
     * @since 1.0.0
     *
     * @param mixed ...$args Trigger arguments matching trigger_args config.
     */
    public function trigger( ...$args ): void {
        // Records an admin tool creates from history are not new gifts.
        // Legacy Order Sync, CSV import and the merge repair all run as
        // internal processing, and every *_created email used to go out for
        // them: a donor got "Your memorial … has been created" or a welcome
        // for a gift made years ago. Checkout never sets the flag.
        if ( Helpers\is_internal_processing() ) {
            return;
        }

        // Map positional args to named keys. trigger_args supports two
        // shapes: a flat list `['donor_id', 'year', ...]` (legacy) or a
        // typed associative map `['donor_id' => [type: int], ...]` (new).
        // For both, names come from the *keys* (assoc) or *values* (list).
        $names = self::trigger_arg_names( $this->config['trigger_args'] ?? [] );
        $this->trigger_args = [];

        foreach ( $names as $index => $name ) {
            $this->trigger_args[ $name ] = $args[ $index ] ?? null;
        }

        // Hydrate entities.
        $this->hydrate_entities();

        // Store args for placeholder access.
        $this->entity_data['args'] = $this->trigger_args;

        if ( ! $this->condition_met() ) {
            return;
        }

        // Resolve placeholders.
        $this->resolve_placeholders();

        // Get recipient.
        $this->recipient = $this->get_recipient_email();

        if ( ! $this->recipient ) {
            return;
        }

        // Check if enabled.
        if ( ! $this->is_enabled() ) {
            return;
        }

        // Send the email.
        $this->send(
            $this->get_recipient(),
            $this->get_subject(),
            $this->get_content(),
            $this->get_headers(),
            $this->get_attachments()
        );

        $this->fire_sent_event();
    }

    /**
     * Return the positional list of trigger-arg names from a config's
     * `trigger_args` declaration, regardless of which form it uses.
     *
     *  - Legacy list form (`['donor_id', 'year']`) → values are the names.
     *  - Typed assoc form (`['donor_id' => [type: int], ...]`) → keys
     *    are the names; types are validator-only metadata.
     *
     * @since 1.1.2
     *
     * @param array $trigger_args Email config's `trigger_args` value.
     * @return string[] Positional list of names.
     */
    protected static function trigger_arg_names( array $trigger_args ): array {
        if ( empty( $trigger_args ) ) {
            return [];
        }
        $first = array_key_first( $trigger_args );
        return is_string( $first ) ? array_keys( $trigger_args ) : array_values( $trigger_args );
    }

    /**
     * Manual trigger with pre-built arguments.
     *
     * @since 1.0.0
     *
     * @param array $args Named arguments.
     * @return bool True if email was sent.
     */
    public function manual_trigger( array $args ): bool {
        $this->trigger_args = $args;
        $this->hydrate_entities();
        $this->entity_data['args'] = $this->trigger_args;

        if ( ! $this->condition_met() ) {
            return false;
        }

        $this->resolve_placeholders();
        $this->recipient = $this->get_recipient_email();

        if ( ! $this->recipient || ! $this->is_enabled() ) {
            return false;
        }

        $sent = $this->send(
            $this->get_recipient(),
            $this->get_subject(),
            $this->get_content(),
            $this->get_headers(),
            $this->get_attachments()
        );

        $this->fire_sent_event();

        return $sent;
    }

    /**
     * Fire the `starter_shelter_email_sent` action for activity-log and
     * third-party listeners. Primary object_id is derived from the email's
     * first trigger_arg (always an entity id by convention); object_type is
     * derived from the matching entity declaration.
     *
     * @since 1.1.2
     */
    protected function fire_sent_event(): void {
        $names       = self::trigger_arg_names( $this->config['trigger_args'] ?? [] );
        $primary_arg = $names[0] ?? null;
        $object_id   = $primary_arg ? (int) ( $this->trigger_args[ $primary_arg ] ?? 0 ) : 0;

        $object_type = null;
        foreach ( $this->config['entities'] ?? [] as $entity_cfg ) {
            if ( ( $entity_cfg['id_from'] ?? null ) === $primary_arg ) {
                $object_type = $entity_cfg['entity'] ?? null;
                break;
            }
        }

        do_action(
            'starter_shelter_email_sent',
            $this->email_id,
            (string) $this->recipient,
            $object_id,
            [ 'object_type' => $object_type ]
        );
    }

    /**
     * Hydrate entities from configuration.
     *
     * @since 1.0.0
     */
    protected function hydrate_entities(): void {
        $this->entity_data = [];

        foreach ( $this->config['entities'] ?? [] as $name => $entity_config ) {
            $id_field = $entity_config['id_from'] ?? '';
            $entity_type = $entity_config['entity'] ?? '';

            if ( ! $id_field || ! $entity_type ) {
                continue;
            }

            // Get ID from trigger args.
            $entity_id = $this->trigger_args[ $id_field ] ?? null;

            if ( ! $entity_id ) {
                continue;
            }

            // Hydrate the entity.
            $entity = Entity_Hydrator::get( $entity_type, (int) $entity_id );

            if ( $entity ) {
                $this->entity_data[ $name ] = $entity;
            }
        }
    }

    /**
     * Resolve all configured placeholders.
     *
     * @since 1.0.0
     */
    protected function resolve_placeholders(): void {
        foreach ( $this->config['placeholders'] ?? [] as $key => $path ) {
            $value = $this->resolve_path( $path );
            $this->placeholders[ '{' . $key . '}' ] = $this->format_placeholder_value( $value );
        }
    }

    /**
     * Whether the email's `condition`, if it has one, holds: the value at a
     * dot path is truthy, or with a leading "!", falsy. The welcome goes to
     * a membership that renews nothing, the renewal thanks to one that
     * renews another (#87).
     *
     * @return bool
     */
    protected function condition_met(): bool {
        $condition = (string) ( $this->config['condition'] ?? '' );
        if ( '' === $condition ) {
            return true;
        }
        if ( str_starts_with( $condition, '!' ) ) {
            return ! $this->resolve_path( substr( $condition, 1 ) );
        }
        return (bool) $this->resolve_path( $condition );
    }

    /**
     * Resolve a dot-notation path to a value.
     *
     * @since 1.0.0
     *
     * @param string $path The path (e.g., "donor.full_name").
     * @return mixed The resolved value.
     */
    protected function resolve_path( string $path ) {
        $parts = explode( '.', $path );
        $value = $this->entity_data;

        foreach ( $parts as $part ) {
            if ( is_array( $value ) && isset( $value[ $part ] ) ) {
                $value = $value[ $part ];
            } elseif ( is_object( $value ) && isset( $value->$part ) ) {
                $value = $value->$part;
            } else {
                return null;
            }
        }

        return $value;
    }

    /**
     * Format a placeholder value for display.
     *
     * @since 1.0.0
     *
     * @param mixed $value The value to format.
     * @return string Formatted string.
     */
    protected function format_placeholder_value( $value ): string {
        if ( null === $value ) {
            return '';
        }

        if ( is_bool( $value ) ) {
            return $value ? __( 'Yes', 'shelterkit-donations' ) : __( 'No', 'shelterkit-donations' );
        }

        if ( is_array( $value ) ) {
            return implode( ', ', array_filter( $value, 'is_string' ) );
        }

        return (string) $value;
    }

    /**
     * Get recipient email address.
     *
     * @since 1.0.0
     *
     * @return string|null Email address or null.
     */
    protected function get_recipient_email(): ?string {
        $recipient_type = $this->config['recipient_type'] ?? 'donor';

        switch ( $recipient_type ) {
            case 'donor':
                return $this->entity_data['donor']['email'] ?? null;

            case 'admin':
                return get_option( 'admin_email' );

            case 'custom':
                $field = $this->config['recipient_field'] ?? '';
                return $field ? $this->resolve_path( $field ) : null;

            default:
                return null;
        }
    }

    /**
     * Get email subject.
     *
     * @since 1.0.0
     *
     * @return string Email subject.
     */
    public function get_default_subject(): string {
        return $this->config['subject'] ?? __( 'Notification from {site_name}', 'shelterkit-donations' );
    }

    /**
     * Get email heading.
     *
     * @since 1.0.0
     *
     * @return string Email heading.
     */
    public function get_default_heading(): string {
        return $this->config['heading'] ?? $this->title;
    }

    /**
     * Get HTML content.
     *
     * @since 1.0.0
     *
     * @return string HTML content.
     */
    public function get_content_html(): string {
        return wc_get_template_html(
            $this->template_html,
            [
                'email'       => $this,
                'email_id'    => $this->email_id,
                'heading'     => $this->get_heading(),
                'data'        => $this->entity_data,
                'args'        => $this->trigger_args,
                'sent_to_admin' => false,
                'plain_text'  => false,
            ],
            '',
            $this->template_base
        );
    }

    /**
     * Get plain text content.
     *
     * @since 1.0.0
     *
     * @return string Plain text content.
     */
    public function get_content_plain(): string {
        return wc_get_template_html(
            $this->template_plain,
            [
                'email'       => $this,
                'email_id'    => $this->email_id,
                'heading'     => $this->get_heading(),
                'data'        => $this->entity_data,
                'args'        => $this->trigger_args,
                'sent_to_admin' => false,
                'plain_text'  => true,
            ],
            '',
            $this->template_base
        );
    }

    /**
     * Get entity data for templates.
     *
     * @since 1.0.0
     *
     * @param string|null $key Optional entity key.
     * @return array Entity data.
     */
    public function get_data( ?string $key = null ): array {
        if ( $key ) {
            return $this->entity_data[ $key ] ?? [];
        }
        return $this->entity_data;
    }

    /**
     * Get a specific value from entity data.
     *
     * @since 1.0.0
     *
     * @param string $path    The dot-notation path.
     * @param mixed  $default Default value if not found.
     * @return mixed The value.
     */
    public function get_value( string $path, $default = null ) {
        $value = $this->resolve_path( $path );
        return $value ?? $default;
    }

    /**
     * Initialize form fields for WooCommerce email settings.
     *
     * @since 1.0.0
     */
    public function init_form_fields(): void {
        $placeholder_text = $this->get_placeholder_text();

        $this->form_fields = [
            'enabled' => [
                'title'   => __( 'Enable/Disable', 'shelterkit-donations' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable this email notification', 'shelterkit-donations' ),
                'default' => 'yes',
            ],
            'subject' => [
                'title'       => __( 'Subject', 'shelterkit-donations' ),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => sprintf(
                    /* translators: %s: placeholder list */
                    __( 'Available placeholders: %s', 'shelterkit-donations' ),
                    $placeholder_text
                ),
                'placeholder' => $this->get_default_subject(),
                'default'     => '',
            ],
            'heading' => [
                'title'       => __( 'Email heading', 'shelterkit-donations' ),
                'type'        => 'text',
                'desc_tip'    => true,
                'description' => sprintf(
                    /* translators: %s: placeholder list */
                    __( 'Available placeholders: %s', 'shelterkit-donations' ),
                    $placeholder_text
                ),
                'placeholder' => $this->get_default_heading(),
                'default'     => '',
            ],
            'email_type' => [
                'title'       => __( 'Email type', 'shelterkit-donations' ),
                'type'        => 'select',
                'description' => __( 'Choose which format of email to send.', 'shelterkit-donations' ),
                'default'     => 'html',
                'class'       => 'email_type wc-enhanced-select',
                'options'     => $this->get_email_type_options(),
                'desc_tip'    => true,
            ],
        ];
    }

    /**
     * Get placeholder text for settings description.
     *
     * @since 1.0.0
     *
     * @return string Comma-separated placeholder list.
     */
    protected function get_placeholder_text(): string {
        $placeholders = array_keys( $this->placeholders );
        return '<code>' . implode( '</code>, <code>', $placeholders ) . '</code>';
    }

    /**
     * Get email type.
     *
     * @since 1.0.0
     *
     * @return string Email type.
     */
    public function get_email_type(): string {
        return $this->get_option( 'email_type', 'html' );
    }

    /**
     * Check if email template exists.
     *
     * @since 1.0.0
     *
     * @param string $template Template path.
     * @return bool True if template exists.
     */
    public function template_exists( string $template ): bool {
        $located = wc_locate_template( $template, '', $this->template_base );
        return ! empty( $located ) && file_exists( $located );
    }

    /**
     * Get the email ID.
     *
     * @since 1.0.0
     *
     * @return string Email ID.
     */
    public function get_email_id(): string {
        return $this->email_id;
    }

    /**
     * Get the email configuration.
     *
     * @since 1.0.0
     *
     * @return array Email configuration.
     */
    public function get_config(): array {
        return $this->config;
    }
}
