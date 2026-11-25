/**
 * Opens a group's subscription options in a dialog.
 *
 * Only the plugin's own buttons are handled, and the dialog is never built from
 * HTML strings, so that attributes can't be used to inject markup.
 *
 * IDs and classes match those of van11y-accessible-modal-tooltip-aria, which was
 * used in earlier versions of the plugin, since themes may depend on them.
 */
( function () {
	'use strict';

	var BUTTON_SELECTOR  = 'button.ges-change[data-tooltip-content-id]',
		CONTENT_ID       = /^ges-panel-\d+$/,
		FOCUSABLE        = 'a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [tabindex]',
		ACTIVE_CLASS     = 'is-active',
		current          = null;

	function createElement( tag, className, id ) {
		var el = document.createElement( tag );

		if ( className ) {
			el.className = className;
		}

		if ( id ) {
			el.id = id;
		}

		return el;
	}

	function moveChildren( from, to ) {
		while ( from.firstChild ) {
			to.appendChild( from.firstChild );
		}
	}

	function getAttribute( el, name ) {
		return el.getAttribute( name ) || '';
	}

	function open( button ) {
		var source = document.getElementById( getAttribute( button, 'data-tooltip-content-id' ) ),
			prefix = 'group-email-',
			dialog, wrapper, close, closeText, content, title, body;

		if ( ! source || ! CONTENT_ID.test( source.id ) ) {
			return;
		}

		dialog = createElement( 'dialog', prefix + 'tooltip js-dialogtooltip', 'js-dialogtooltip' );
		dialog.setAttribute( 'role', 'dialog' );
		dialog.setAttribute( 'open', '' );
		dialog.setAttribute( 'aria-labelledby', 'tooltip-title' );

		wrapper = createElement( 'div', prefix + 'tooltip__wrapper' );
		wrapper.setAttribute( 'role', 'document' );

		close       = createElement( 'button', 'js-tooltip-close ' + prefix + 'tooltip__close', 'js-tooltip-close' );
		close.type  = 'button';
		close.title = getAttribute( button, 'data-tooltip-close-title' );

		closeText             = createElement( 'span', 'modal-close__text' );
		closeText.textContent = getAttribute( button, 'data-tooltip-close-text' );

		content           = createElement( 'div', prefix + 'tooltip__content' );
		title             = createElement( 'h1', prefix + 'tooltip__title', 'tooltip-title' );
		title.textContent = getAttribute( button, 'data-tooltip-title' );
		body              = createElement( 'div', '', 'js-tooltip-content' );

		moveChildren( source, body );

		close.appendChild( closeText );
		content.appendChild( title );
		content.appendChild( body );
		wrapper.appendChild( close );
		wrapper.appendChild( content );
		dialog.appendChild( wrapper );

		button.parentNode.insertBefore( dialog, button.nextSibling );
		button.classList.add( ACTIVE_CLASS );

		current = {
			button: button,
			source: source,
			dialog: dialog,
			close: close,
			body: body
		};

		close.focus();
	}

	function closeCurrent() {
		var closing = current;

		if ( ! closing ) {
			return;
		}

		current = null;

		moveChildren( closing.body, closing.source );
		closing.button.classList.remove( ACTIVE_CLASS );

		if ( closing.dialog.parentNode ) {
			closing.dialog.parentNode.removeChild( closing.dialog );
		}

		closing.button.focus();
	}

	function trapFocus( event ) {
		var focusable = current.dialog.querySelectorAll( FOCUSABLE ),
			first     = focusable[0],
			last      = focusable[ focusable.length - 1 ];

		if ( event.shiftKey && event.target === first ) {
			last.focus();
			event.preventDefault();
		} else if ( ! event.shiftKey && event.target === last ) {
			first.focus();
			event.preventDefault();
		}
	}

	// Events are delegated, because groups may be loaded dynamically.
	document.addEventListener(
		'click',
		function ( event ) {
			var button    = event.target.closest ? event.target.closest( BUTTON_SELECTOR ) : null,
				wasActive = current && current.button === button;

			if ( current && ( current.close.contains( event.target ) || ! current.dialog.contains( event.target ) ) ) {
				closeCurrent();
			}

			if ( button ) {
				event.preventDefault();

				if ( ! wasActive ) {
					open( button );
				}
			}
		},
		true
	);

	document.addEventListener(
		'keydown',
		function ( event ) {
			if ( ! current ) {
				return;
			}

			if ( 'Escape' === event.key || 'Esc' === event.key ) {
				closeCurrent();
			} else if ( 'Tab' === event.key && current.dialog.contains( event.target ) ) {
				trapFocus( event );
			}
		},
		true
	);
} )();
