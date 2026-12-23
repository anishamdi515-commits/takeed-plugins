/* Takeed Order Sheet Sync: copy buttons, column order, confirmations, backfill progress. No dependency. */
( function () {
	'use strict';
	var cfg = window.takeosAdmin || {};

	function copy( button ) {
		var field = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! field ) {
			return;
		}
		var done = function () {
			button.textContent = cfg.copied || 'Copied';
			window.setTimeout( function () {
				button.textContent = cfg.copy || 'Copy';
			}, 2000 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( field.value ).then( done, function () {
				field.select();
				document.execCommand( 'copy' );
				done();
			} );
		} else {
			field.select();
			document.execCommand( 'copy' );
			done();
		}
	}

	function move( button, up ) {
		var item = button.closest( 'li' );
		var list = item && item.parentNode;
		if ( ! list ) {
			return;
		}
		if ( up ) {
			var prev = item.previousElementSibling;
			// The order ID stays first.
			if ( prev && ! prev.classList.contains( 'takeos-fixed' ) ) {
				list.insertBefore( item, prev );
			}
		} else if ( item.nextElementSibling ) {
			list.insertBefore( item.nextElementSibling, item );
		}
		button.focus();
	}

	document.addEventListener( 'click', function ( e ) {
		var t = e.target;
		if ( ! t || ! t.closest ) {
			return;
		}
		var b = t.closest( '.takeos-copy' );
		if ( b ) {
			e.preventDefault();
			copy( b );
			return;
		}
		b = t.closest( '.takeos-up, .takeos-down' );
		if ( b ) {
			e.preventDefault();
			move( b, b.classList.contains( 'takeos-up' ) );
		}
	} );

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		var text = form && form.getAttribute && form.getAttribute( 'data-confirm' );
		if ( text && ! window.confirm( text ) ) {
			e.preventDefault();
		}
	} );

	var progress = document.getElementById( 'takeos-progress' );
	if ( progress && 'running' === progress.getAttribute( 'data-status' ) && cfg.ajaxUrl ) {
		var poll = function () {
			var body = new window.FormData();
			body.append( 'action', 'takeos_backfill_status' );
			body.append( '_ajax_nonce', cfg.nonce );
			window.fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.json();
				} )
				.then( function ( json ) {
					if ( ! json || ! json.success ) {
						return;
					}
					var bar = progress.querySelector( 'progress' );
					bar.value = json.data.percent;
					bar.textContent = json.data.percent + '%';
					progress.querySelector( '.takeos-progress-text' ).textContent = json.data.text;
					progress.querySelector( '.takeos-progress-status' ).textContent = json.data.label;
					if ( 'running' === json.data.status ) {
						window.setTimeout( poll, 3000 );
					} else {
						window.location.reload();
					}
				} )
				.catch( function () {
					window.setTimeout( poll, 10000 );
				} );
		};
		window.setTimeout( poll, 3000 );
	}
}() );
