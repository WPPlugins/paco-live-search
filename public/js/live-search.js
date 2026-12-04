/* QueryPress - live search.
 * Progressive enhancement: without this file the form still works as a normal GET form. */
( function () {
	'use strict';

	var config = window.QueryPressLive || {};

	if ( ! config.endpoint || ! window.fetch || ! window.URL || ! window.URLSearchParams || ! window.FormData ) {
		return;
	}

	var DELAY        = parseInt( config.delay, 10 ) || 250;
	var REDUCE_MOTION = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	// Shortcode attributes that the server needs to answer exactly like the page does.
	var CONFIG_ATTS = {
		per_page: 'data-qp-per-page',
		category: 'data-qp-category',
		show_filters: 'data-qp-show-filters',
		show_category_filter: 'data-qp-show-category-filter'
	};

	function each( list, callback ) {
		Array.prototype.forEach.call( list, callback );
	}

	function pageFromHref( href ) {
		try {
			var page = parseInt( new URL( href, window.location.href ).searchParams.get( 'qp_page' ), 10 );
			return page > 0 ? page : 1;
		} catch ( error ) {
			return 1;
		}
	}

	function init( container ) {
		var form      = container.querySelector( '.qp-search-form' );
		var results   = container.querySelector( '.qp-results' );
		var status    = container.querySelector( '[data-qp-status]' );
		var clearWrap = container.querySelector( '[data-qp-clear]' );

		if ( ! form || ! results ) {
			return;
		}

		var timer      = null;
		var controller = null;
		var sequence   = 0;

		function isLive() {
			return container.getAttribute( 'data-qp-live' ) !== 'off';
		}

		/* Non-empty form values as [name, value] pairs. */
		function formPairs() {
			var pairs = [];

			new FormData( form ).forEach( function ( value, key ) {
				if ( typeof value !== 'string' ) {
					return;
				}

				value = value.trim();

				// Empty values and the "All categories" option (0) are left out of the URL.
				if ( '' === value || ( 'qp_cat' === key && '0' === value ) ) {
					return;
				}

				pairs.push( [ key, value ] );
			} );

			return pairs;
		}

		/* URL of the page itself for a given state. Keeps unrelated query args (utm, lang...). */
		function pageUrl( pairs, page ) {
			var qs   = new URLSearchParams( window.location.search );
			var drop = [];

			qs.forEach( function ( value, key ) {
				if ( 0 === key.indexOf( 'qp_' ) ) {
					drop.push( key );
				}
			} );
			drop.forEach( function ( key ) {
				qs.delete( key );
			} );

			pairs.forEach( function ( pair ) {
				if ( 0 === pair[ 0 ].indexOf( 'qp_' ) ) {
					qs.append( pair[ 0 ], pair[ 1 ] );
				} else {
					qs.set( pair[ 0 ], pair[ 1 ] ); // e.g. page_id with plain permalinks
				}
			} );

			if ( page > 1 ) {
				qs.set( 'qp_page', String( page ) );
			}

			var query = qs.toString();

			return window.location.pathname + ( query ? '?' + query : '' ) + window.location.hash;
		}

		/* URL of the REST endpoint for a given state. */
		function apiUrl( pairs, page ) {
			var url = new URL( config.endpoint, window.location.href );

			pairs.forEach( function ( pair ) {
				if ( 0 === pair[ 0 ].indexOf( 'qp_' ) ) {
					url.searchParams.append( pair[ 0 ], pair[ 1 ] );
				}
			} );

			if ( page > 1 ) {
				url.searchParams.set( 'qp_page', String( page ) );
			}

			Object.keys( CONFIG_ATTS ).forEach( function ( name ) {
				var value = container.getAttribute( CONFIG_ATTS[ name ] );

				if ( null !== value && '' !== value ) {
					url.searchParams.set( name, value );
				}
			} );

			return url.toString();
		}

		/* The server builds pagination links for the REST URL: point them to the page itself,
		 * so opening one in a new tab or copying it works. */
		function fixPagination( pairs ) {
			each( results.querySelectorAll( '.qp-pagination a' ), function ( link ) {
				link.setAttribute( 'href', pageUrl( pairs, pageFromHref( link.getAttribute( 'href' ) ) ) );
			} );
		}

		function setHistory( mode, url ) {
			if ( ! window.history || ! window.history.pushState ) {
				return;
			}

			var current = window.location.pathname + window.location.search + window.location.hash;

			if ( 'push' === mode && url !== current ) {
				window.history.pushState( null, '', url );
			} else if ( 'replace' === mode && url !== current ) {
				window.history.replaceState( null, '', url );
			}
		}

		function finish() {
			container.classList.remove( 'qp-loading' );
			results.removeAttribute( 'aria-busy' );
		}

		function scrollToTop() {
			if ( container.getBoundingClientRect().top < 0 ) {
				container.scrollIntoView( { behavior: REDUCE_MOTION ? 'auto' : 'smooth', block: 'start' } );
			}
		}

		function run( options ) {
			options = options || {};

			var page  = options.page || 1;
			var pairs = formPairs();
			var mine  = ++sequence;

			// A newer request makes the previous one useless.
			if ( controller ) {
				controller.abort();
			}
			controller = 'undefined' !== typeof AbortController ? new AbortController() : null;

			container.classList.add( 'qp-loading' );
			results.setAttribute( 'aria-busy', 'true' );

			var request = {
				headers: { Accept: 'application/json' },
				credentials: 'same-origin'
			};

			if ( controller ) {
				request.signal = controller.signal;
			}

			fetch( apiUrl( pairs, page ), request )
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( 'HTTP ' + response.status );
					}
					return response.json();
				} )
				.then( function ( data ) {
					if ( mine !== sequence ) {
						return;
					}

					if ( ! data || 'string' !== typeof data.html ) {
						throw new Error( 'Unexpected response' );
					}

					results.innerHTML = data.html; // HTML built and escaped by the plugin on the server.
					fixPagination( pairs );

					if ( status ) {
						status.textContent = data.status || '';
					}
					if ( clearWrap ) {
						clearWrap.hidden = ! data.active;
					}

					setHistory( options.history, pageUrl( pairs, page ) );
					finish();

					if ( options.scroll ) {
						scrollToTop();
					}
				} )
				.catch( function ( error ) {
					if ( error && 'AbortError' === error.name ) {
						return;
					}
					if ( mine !== sequence ) {
						return;
					}

					// Live search is not available (REST API blocked, no connection...):
					// switch it off and let the form work as a normal one.
					container.setAttribute( 'data-qp-live', 'off' );
					finish();
				} );
		}

		function schedule( historyMode ) {
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				run( { history: historyMode } );
			}, DELAY );
		}

		function resetForm() {
			each( form.elements, function ( el ) {
				if ( ! el.name || 'hidden' === el.type || 'submit' === el.type || 'button' === el.type ) {
					return;
				}

				if ( 'SELECT' === el.tagName ) {
					el.selectedIndex = 0;
				} else {
					el.value = '';
				}
			} );
		}

		function restoreForm() {
			var qs = new URLSearchParams( window.location.search );

			each( form.elements, function ( el ) {
				if ( ! el.name || 'hidden' === el.type || 'submit' === el.type || 'button' === el.type ) {
					return;
				}

				var value = qs.get( el.name );
				el.value  = null === value ? '' : value;

				if ( 'SELECT' === el.tagName && -1 === el.selectedIndex ) {
					el.selectedIndex = 0;
				}
			} );
		}

		/* Typing: wait a moment after the last key, and do not fill the browser history. */
		form.addEventListener( 'input', function ( event ) {
			if ( ! isLive() || 'SELECT' === event.target.tagName ) {
				return;
			}
			schedule( 'replace' );
		} );

		/* Dropdowns: search right away. */
		form.addEventListener( 'change', function ( event ) {
			if ( ! isLive() || 'SELECT' !== event.target.tagName ) {
				return;
			}
			window.clearTimeout( timer );
			run( { history: 'push' } );
		} );

		/* Button or Enter. */
		form.addEventListener( 'submit', function ( event ) {
			if ( ! isLive() ) {
				return;
			}

			event.preventDefault();
			window.clearTimeout( timer );

			// Closes the keyboard on mobile, so the results are visible.
			if ( document.activeElement && form.contains( document.activeElement ) && document.activeElement.blur ) {
				document.activeElement.blur();
			}

			run( { history: 'push' } );
		} );

		/* "Clear search". */
		if ( clearWrap ) {
			clearWrap.addEventListener( 'click', function ( event ) {
				if ( ! isLive() || ! event.target.closest || ! event.target.closest( 'a' ) ) {
					return;
				}

				event.preventDefault();
				resetForm();
				window.clearTimeout( timer );
				run( { history: 'push' } );
			} );
		}

		/* Pagination links. */
		results.addEventListener( 'click', function ( event ) {
			if ( ! isLive() || event.defaultPrevented || 0 !== event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
				return;
			}

			var link = event.target.closest ? event.target.closest( '.qp-pagination a' ) : null;

			if ( ! link ) {
				return;
			}

			event.preventDefault();
			window.clearTimeout( timer );
			run( { page: pageFromHref( link.getAttribute( 'href' ) ), history: 'push', scroll: true } );
		} );

		/* Back and forward buttons. */
		window.addEventListener( 'popstate', function () {
			if ( ! isLive() ) {
				return;
			}

			restoreForm();
			window.clearTimeout( timer );
			run( { page: pageFromHref( window.location.href ), history: 'none' } );
		} );
	}

	function ready() {
		each( document.querySelectorAll( '.qp-container[data-qp-live]' ), init );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', ready );
	} else {
		ready();
	}
}() );