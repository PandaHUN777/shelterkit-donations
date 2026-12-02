<?php
/**
 * Classic theme fallback for single memorial.
 *
 * Renders the block template markup through do_blocks() within
 * a standard WordPress page wrapper. Used only when the active
 * theme is not a block theme.
 *
 * @package Starter_Shelter
 * @since 2.2.0
 */

defined( 'ABSPATH' ) || exit;

get_header();

$template_file = __DIR__ . '/single-skdon_memorial.html';

if ( file_exists( $template_file ) ) {
    $content = file_get_contents( $template_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

    // Strip the header/footer template parts — classic themes provide their own.
    $content = preg_replace(
        '/<!-- wp:template-part \{[^}]*"area":"(?:header|footer)"[^}]*\} \/-->/',
        '',
        $content
    );

    // Render the plugin's own block template, single-skdon_memorial.html beside
    // this file: read from the plugin's directory, not from a request. Each block escapes
    // what it prints; escaping the result again as HTML would strip the
    // markup those blocks rely on, such as their Interactivity directives.
    echo do_blocks( $content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered blocks from the plugin's own template; see above.
}

get_footer();
