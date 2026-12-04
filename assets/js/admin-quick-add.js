/**
 * Quick Add (donations, memberships, memorials): add and remove rows, search
 * donors on file, and show each row's fields only when they apply.
 *
 * Without this script the screens still work: every field shows, and a new
 * donor can be entered by name and email.
 */
( function ( $ ) {
	'use strict';

	const cfg = window.skdonQuickAdd || { i18n: {} };
	const $rows = $( '#sd-qa-rows' );
	const template = document.getElementById( 'sd-qa-row-template' );
	if ( ! $rows.length || ! template ) {
		return;
	}

	function initDonorSearch( $scope ) {
		if ( typeof $.fn.select2 !== 'function' ) {
			return;
		}
		$scope.find( '.sd-qa-donor' ).each( function () {
			const $select = $( this );
			$select.select2( {
				width: '100%',
				allowClear: true,
				placeholder: $select.data( 'placeholder' ) || '',
				minimumInputLength: 2,
				ajax: {
					url: cfg.ajaxUrl,
					dataType: 'json',
					delay: 250,
					data: ( params ) => ( { action: cfg.searchAction, nonce: cfg.searchNonce, term: params.term } ),
					processResults: ( response ) => ( { results: response && response.success ? response.data : [] } ),
				},
				language: {
					inputTooShort: () => cfg.i18n.typeMore,
					noResults: () => cfg.i18n.noResults,
					searching: () => cfg.i18n.searching,
				},
			} );
		} );
	}

	// Show a row's fields only when they apply.
	function sync( $row ) {
		// A donation with no donor named needs none of the donor's fields.
		const noDonor = $row.find( '.sd-qa-no-donor-toggle' ).is( ':checked' );
		$row.find( '.sd-qa-donor-fields' ).toggleClass( 'sd-qa-hidden', noDonor );

		const onFile = !! $row.find( '.sd-qa-donor' ).val();
		$row.find( '.sd-qa-new-donor' ).toggleClass( 'sd-qa-hidden', onFile ).find( 'input' ).prop( 'disabled', onFile );

		const pet = $row.find( '.sd-qa-type-input:checked' ).val() === 'pet';
		$row.find( '.sd-qa-species' ).toggleClass( 'sd-qa-hidden', ! pet );

		const family = $row.find( '.sd-qa-family-toggle' ).is( ':checked' );
		$row.find( '.sd-qa-family' ).toggleClass( 'sd-qa-hidden', ! family );

		// A membership level: a business's name only for a business level,
		// and the level's price as the amount when none is typed.
		const $level = $row.find( '.sd-qa-level option:selected' );
		if ( $level.length ) {
			const business = $level.data( 'type' ) === 'business';
			$row.find( '.sd-qa-business' ).toggleClass( 'sd-qa-hidden', ! business );
			$row.find( '.sd-qa-business input' ).prop( 'disabled', ! business );
			$row.find( '.sd-qa-amount' ).attr( 'placeholder', String( $level.data( 'price' ) || '' ) );
		}
	}

	function renumber() {
		const $all = $rows.children( '.sd-qa-row' );
		$all.each( function ( n ) {
			$( this ).find( '.sd-qa-number' ).first().text( String( n + 1 ) );
		} );
		$all.find( '.sd-qa-remove' ).prop( 'hidden', $all.length < 2 );
	}

	let next = $rows.children( '.sd-qa-row' ).length;

	$( '.sd-qa-add-row' ).on( 'click', function () {
		const html = template.innerHTML.replace( /__INDEX__/g, String( next++ ) );
		const $row = $( html ).appendTo( $rows );
		initDonorSearch( $row );
		sync( $row );
		renumber();
		$row.find( 'input:visible, select:visible' ).first().trigger( 'focus' );
	} );

	$rows.on( 'click', '.sd-qa-remove', function () {
		$( this ).closest( '.sd-qa-row' ).remove();
		renumber();
	} );

	$rows.on( 'change', 'input, select', function () {
		sync( $( this ).closest( '.sd-qa-row' ) );
	} );

	initDonorSearch( $rows );
	$rows.children( '.sd-qa-row' ).each( function () {
		sync( $( this ) );
	} );
	renumber();
}( jQuery ) );
