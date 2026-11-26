/**
 * Settings > Avoonta: copy the recommended consent wording, and prefill a
 * form's consent wording from the chosen checkbox's label when it is empty.
 * Plain script, no build step.
 */
( function () {
	'use strict';

	var strings = window.avoontaAdmin || { copied: 'Copied', copy: 'Copy' };

	function copyText( button ) {
		var target = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! target ) {
			return;
		}
		var done = function () {
			button.textContent = strings.copied;
			window.setTimeout( function () {
				button.textContent = strings.copy;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( target.value ).then( done, function () {
				target.select();
			} );
		} else {
			target.select();
			try {
				document.execCommand( 'copy' );
				done();
			} catch ( e ) {
				// The text stays selected so it can be copied by hand.
			}
		}
	}

	function prefillConsent( select ) {
		var text = document.getElementById( select.getAttribute( 'data-text' ) );
		var option = select.options[ select.selectedIndex ];
		if ( ! text || ! option || ! option.value || text.value.trim() !== '' ) {
			return;
		}
		var label = option.getAttribute( 'data-label' ) || '';
		// Only prefill real sentences, not short field names like "consent".
		if ( label.length >= 20 ) {
			text.value = label;
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.avoonta-copy' ) : null;
		if ( button ) {
			event.preventDefault();
			copyText( button );
		}
	} );

	document.addEventListener( 'change', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'avoonta-consent-field' ) ) {
			prefillConsent( event.target );
		}
	} );

	// Open the form that was just saved.
	if ( window.location.hash && window.location.hash.indexOf( '#avoonta-' ) === 0 ) {
		var open = document.getElementById( decodeURIComponent( window.location.hash.slice( 1 ) ) );
		if ( open && open.tagName === 'DETAILS' ) {
			open.open = true;
		}
	}
} )();
