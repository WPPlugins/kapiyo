/* Kapiyo – door login form: show/hide password and busy state on submit. */
( function () {
	'use strict';

	function init() {
		var b = document.querySelector( '[data-reveal]' ),
			i = document.getElementById( 'wpeg-door-pass' );
		if ( b && i ) {
			b.addEventListener( 'click', function () {
				var show = i.type === 'password';
				i.type = show ? 'text' : 'password';
				b.setAttribute( 'aria-pressed', show ? 'true' : 'false' );
				b.setAttribute( 'aria-label', show ? b.getAttribute( 'data-hide' ) : b.getAttribute( 'data-show' ) );
			} );
		}
		var f = document.querySelector( '.wpeg-auth__form' );
		if ( f ) {
			f.addEventListener( 'submit', function () {
				var s = f.querySelector( '.wpeg-auth__submit' );
				s.disabled = true;
				s.textContent = s.getAttribute( 'data-busy' );
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
