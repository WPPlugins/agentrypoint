/*
 * AgentryPoint admin screen. Two parts, each on its own: reading the progress of a check or a free
 * test that is still going, and the "Copy" buttons beside the lines for a monthly report (at the
 * foot of this file).
 *
 * The progress is read every 5 seconds while the check is queued or running, through admin-ajax
 * (WordPress checks the nonce and the capability). It stops while the tab is hidden and 15 minutes
 * after the check was started. The API key is never given to this script: WordPress holds it and
 * asks the service.
 */
( function () {
	'use strict';

	var config = window.agentrypointAdmin;
	var box = document.getElementById( 'agentrypoint-latest-check' );
	if ( ! config || ! box ) {
		return;
	}

	var note = document.getElementById( 'agentrypoint-poll-note' );
	var form = document.querySelector( '.agentrypoint-refresh' );
	var every = ( parseInt( config.every, 10 ) || 5 ) * 1000;
	var deadline = Date.now() + ( parseInt( box.getAttribute( 'data-seconds-left' ), 10 ) || 0 ) * 1000;
	var timer = null;
	var busy = false;
	var failures = 0;

	// The elements and attributes the check's markup is made of. Anything else is left out.
	var ELEMENTS = { DIV: 1, P: 1, SPAN: 1, STRONG: 1, UL: 1, LI: 1, H3: 1, A: 1 };
	var ATTRIBUTES = [ 'class', 'aria-hidden', 'role' ];

	/*
	 * Copy the known elements, their known attributes and their text from one node into another.
	 * WordPress writes the markup and escapes every value in it; it is still rebuilt here, node by
	 * node, so that nothing but these elements and plain text can reach the page.
	 */
	function copy( source, target ) {
		Array.prototype.forEach.call( source.childNodes, function ( child ) {
			if ( child.nodeType === 3 ) {
				target.appendChild( document.createTextNode( child.nodeValue ) );
				return;
			}
			if ( child.nodeType !== 1 || ! ELEMENTS[ child.tagName ] ) {
				return;
			}
			var element = document.createElement( child.tagName.toLowerCase() );
			ATTRIBUTES.forEach( function ( name ) {
				if ( child.hasAttribute( name ) ) {
					element.setAttribute( name, child.getAttribute( name ) );
				}
			} );
			if ( child.tagName === 'A' ) {
				var href = child.getAttribute( 'href' ) || '';
				if ( /^https?:\/\//i.test( href ) ) {
					element.setAttribute( 'href', href );
					element.setAttribute( 'target', '_blank' );
					element.setAttribute( 'rel', 'noopener noreferrer' );
				}
			}
			copy( child, element );
			target.appendChild( element );
		} );
	}

	function show( html ) {
		var parsed = new window.DOMParser().parseFromString( html, 'text/html' );
		var fresh = document.createDocumentFragment();
		copy( parsed.body, fresh );
		while ( box.firstChild ) {
			box.removeChild( box.firstChild );
		}
		box.appendChild( fresh );
	}

	function isActive() {
		return box.getAttribute( 'data-active' ) === '1';
	}

	function say( text ) {
		if ( note ) {
			note.textContent = text;
		}
	}

	function stop() {
		if ( timer !== null ) {
			window.clearTimeout( timer );
			timer = null;
		}
	}

	function schedule() {
		stop();
		if ( ! isActive() ) {
			return;
		}
		if ( document.hidden ) {
			say( config.i18n.paused );
			return;
		}
		if ( Date.now() >= deadline ) {
			say( config.i18n.stopped );
			return;
		}
		if ( failures >= 3 ) {
			say( config.i18n.failed );
			return;
		}
		say( config.i18n.watching );
		timer = window.setTimeout( read, every );
	}

	function finish() {
		// The check has ended: nothing is left to read, so the button goes.
		if ( form && form.parentNode ) {
			var done = document.createElement( 'p' );
			done.className = 'agentrypoint-muted';
			done.setAttribute( 'role', 'status' );
			done.textContent = config.i18n.done;
			form.parentNode.replaceChild( done, form );
			form = null;
			note = null;
		}
	}

	function read() {
		if ( busy ) {
			return;
		}
		busy = true;
		stop();
		say( config.i18n.reading );

		var body = new URLSearchParams();
		// The box says which progress it shows: an agent test's (the default) or the free test's.
		body.append( 'action', box.getAttribute( 'data-action' ) || 'agentrypoint_poll_check' );
		body.append( '_ajax_nonce', config.nonce );
		body.append( 'check_id', box.getAttribute( 'data-check-id' ) || '' );

		window
			.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString(),
			} )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( answer ) {
				if ( answer && answer.success && answer.data && typeof answer.data.html === 'string' ) {
					failures = 0;
					show( answer.data.html );
					box.setAttribute( 'data-active', answer.data.active ? '1' : '0' );
					if ( ! answer.data.active ) {
						finish();
					}
					return;
				}
				failures += 1;
				say( answer && answer.data && answer.data.message ? String( answer.data.message ) : config.i18n.failed );
			} )
			.catch( function () {
				failures += 1;
			} )
			.then( function () {
				busy = false;
				if ( isActive() ) {
					schedule();
				}
			} );
	}

	document.addEventListener( 'visibilitychange', function () {
		if ( ! isActive() ) {
			return;
		}
		if ( document.hidden ) {
			stop();
			say( config.i18n.paused );
		} else if ( Date.now() < deadline ) {
			failures = 0;
			read();
		} else {
			say( config.i18n.stopped );
		}
	} );

	if ( form ) {
		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			failures = 0;
			// Asking by hand looks once more, whatever the time.
			read();
		} );
	}

	schedule();
} )();

/*
 * The "Copy" buttons beside the lines for a monthly report. Each puts the text of the box it names
 * on the clipboard and says so beside itself. Nothing is sent anywhere.
 */
( function () {
	'use strict';

	var words = ( window.agentrypointAdmin && window.agentrypointAdmin.i18n ) || {};

	// For a browser that keeps the clipboard from a page: select the line and ask the old way.
	function copyBySelecting( field ) {
		field.focus();
		field.select();
		try {
			return document.execCommand( 'copy' );
		} catch ( error ) {
			return false;
		}
	}

	Array.prototype.forEach.call( document.querySelectorAll( '.agentrypoint-copy' ), function ( button ) {
		var field = document.getElementById( button.getAttribute( 'data-copy' ) || '' );
		var note = button.parentNode ? button.parentNode.querySelector( '.agentrypoint-copy__note' ) : null;
		if ( ! field ) {
			return;
		}

		function say( copied ) {
			if ( note ) {
				// When it was not copied the line is left selected, for the keyboard.
				note.textContent = ( copied ? words.copied : words.uncopied ) || '';
			}
		}

		button.addEventListener( 'click', function () {
			if ( window.navigator.clipboard && window.navigator.clipboard.writeText ) {
				window.navigator.clipboard.writeText( field.value ).then(
					function () {
						say( true );
					},
					function () {
						say( copyBySelecting( field ) );
					}
				);
				return;
			}
			say( copyBySelecting( field ) );
		} );

		// The page hides the button until there is a script to work it.
		button.hidden = false;
	} );
} )();
