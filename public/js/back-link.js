/* QueryPress - "Back to results" link on the record page.
 * If the visitor came from another page of this site (for example a search with its filters),
 * the link takes them back there. Otherwise it keeps the results page chosen in the settings,
 * or stays hidden if there is none. */
( function () {
	'use strict';

	var link = document.querySelector( '.qp-back a[data-qp-back]' );

	if ( ! link || ! window.URL ) {
		return;
	}

	var from = '';

	try {
		if ( document.referrer ) {
			var ref  = new URL( document.referrer );
			var here = window.location;

			if ( ref.origin === here.origin && ref.pathname !== here.pathname && 0 !== ref.pathname.indexOf( '/wp-admin' ) ) {
				from = ref.href;
			}
		}
	} catch ( error ) {
		from = '';
	}

	if ( ! from ) {
		return;
	}

	link.setAttribute( 'href', from );
	link.parentNode.hidden = false;

	link.addEventListener( 'click', function ( event ) {
		if ( 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
			return;
		}

		// Going back in the history keeps the scroll position and the search the visitor had.
		if ( window.history.length > 1 ) {
			event.preventDefault();
			window.history.back();
		}
	} );
}() );