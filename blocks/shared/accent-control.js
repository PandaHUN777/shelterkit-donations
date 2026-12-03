/**
 * The Accent control the form and wall blocks share.
 *
 * skdonWithAccent( Edit ) wraps a block's edit component: the block keeps its
 * own settings, and the Styles tab gains an Accent panel. withColors() stores
 * a palette color as its slug (accentColor), so the block follows the theme
 * when the palette changes, and any other color as customAccentColor. The
 * block's render.php turns either into --sd-accent with
 * Helpers\accent_style(), and the preview is rendered by the server, so it
 * shows the result.
 *
 * Buttons and badges print white text on the accent, and a few amounts
 * print the accent on white, so the panel checks the accent against white.
 *
 * @package Starter_Shelter
 * @since 4.1.0
 */
( function( wp ) {
    const { createElement: el, Fragment } = wp.element;
    const { InspectorControls, PanelColorSettings, ContrastChecker, withColors } = wp.blockEditor;
    const { __ } = wp.i18n;

    window.skdonWithAccent = function( Edit ) {
        return withColors( { accentColor: 'color' } )( function( props ) {
            const accent = props.accentColor && props.accentColor.color;

            return el( Fragment, {},
                el( Edit, props ),
                el( InspectorControls, { group: 'styles' },
                    el( PanelColorSettings, {
                        title: __( 'Accent', 'shelterkit-donations' ),
                        colorSettings: [ {
                            value: accent,
                            onChange: props.setAccentColor,
                            label: __( 'Accent', 'shelterkit-donations' ),
                        } ],
                    },
                        el( 'p', { className: 'components-base-control__help' },
                            __( 'Buttons, selected options and highlights. With none chosen, the block keeps its own colors.', 'shelterkit-donations' )
                        ),
                        accent ? el( ContrastChecker, { backgroundColor: accent, textColor: '#ffffff' } ) : null
                    )
                )
            );
        } );
    };
} )( window.wp );
