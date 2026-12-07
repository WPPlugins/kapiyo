/* Kapiyo – print pages (certificate, name badges, posters): print button, fit to screen, badge paper layout. */
( function () {
	'use strict';

	function ready( fn ) {
		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', fn );
		} else {
			fn();
		}
	}

	ready( function () {
		// Print button in the toolbar.
		document.querySelectorAll( '[data-wpeg-print]' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				window.print();
			} );
		} );

		// Scale a fixed-size page down to the window width on screen (no effect on printing).
		var page = document.querySelector( '[data-fit]' );
		if ( page ) {
			var fit = function () {
				var avail = window.innerWidth - 48,
					w = page.offsetWidth,
					s = Math.min( 1, avail / w );
				page.style.transform = s < 1 ? 'scale(' + s + ')' : '';
				page.style.marginBottom = s < 1 ? page.offsetHeight * ( s - 1 ) + 'px' : '';
				page.style.marginLeft = s < 1 ? '0' : '';
			};
			window.addEventListener( 'resize', fit );
			fit();
		}

		// Name badges: A4 sheet or card printer, remembered in this browser.
		var radios = document.querySelectorAll( '[name=wpeg-layout]' );
		if ( radios.length ) {
			var set = function ( v ) {
				document.body.classList.toggle( 'is-card', v === 'card' );
				try {
					window.localStorage.setItem( 'wpeg_badge_layout', v );
				} catch ( e ) {}
			};
			var saved = 'a4';
			try {
				saved = window.localStorage.getItem( 'wpeg_badge_layout' ) || 'a4';
			} catch ( e ) {}
			radios.forEach( function ( r ) {
				r.checked = r.value === saved;
				r.addEventListener( 'change', function () {
					set( r.value );
				} );
			} );
			set( saved );
		}
	} );
} )();
