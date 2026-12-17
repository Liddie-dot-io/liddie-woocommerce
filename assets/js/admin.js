/**
 * Liddie settings screen: "Test connection" and the copy button.
 * The API key typed in the form is sent once to admin-ajax.php (same origin, nonce
 * protected) for the test; it is never stored by this script or shown back.
 */
( function () {
	'use strict';

	const config = window.liddieWcAdmin;
	const __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : ( text ) => text;
	if ( ! config ) {
		return;
	}

	const field = ( name ) => document.getElementById( config.fieldPrefix + name );

	const showResult = ( box, ok, lines ) => {
		box.hidden = false;
		box.className = 'liddie-connection-result ' + ( ok ? 'is-ok' : 'is-error' );
		box.textContent = '';
		lines.filter( Boolean ).forEach( ( line ) => {
			const p = document.createElement( 'p' );
			p.textContent = line;
			box.appendChild( p );
		} );
	};

	document.addEventListener( 'click', async ( event ) => {
		const target = event.target instanceof Element ? event.target : null;
		if ( ! target ) {
			return;
		}

		const testButton = target.closest( '.liddie-test-connection' );
		if ( testButton ) {
			event.preventDefault();
			const box = testButton.parentElement.querySelector( '.liddie-connection-result' );
			const body = new FormData();
			body.append( 'action', config.action );
			body.append( 'nonce', config.nonce );
			body.append( 'environment', field( 'environment' ) ? field( 'environment' ).value : 'sandbox' );
			body.append( 'api_key', field( 'api_key' ) ? field( 'api_key' ).value : '' );
			body.append( 'webhook_secret', field( 'webhook_secret' ) ? field( 'webhook_secret' ).value : '' );
			testButton.disabled = true;
			testButton.setAttribute( 'aria-busy', 'true' );
			showResult( box, true, [ __( 'Checking the connection...', 'liddie-for-woocommerce' ) ] );
			box.className = 'liddie-connection-result is-pending';
			const controller = new AbortController();
			const timer = setTimeout( () => controller.abort(), 30000 );
			try {
				const response = await fetch( config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal } );
				const json = await response.json();
				if ( json && json.success && json.data ) {
					showResult( box, json.data.ok === true, [ json.data.message, json.data.secret ] );
				} else {
					const message = json && json.data && json.data.message ? json.data.message : __( 'The test could not run. Reload the page and try again.', 'liddie-for-woocommerce' );
					showResult( box, false, [ message ] );
				}
			} catch ( error ) {
				showResult( box, false, [ __( 'The test could not reach this store. Reload the page and try again.', 'liddie-for-woocommerce' ) ] );
			} finally {
				clearTimeout( timer );
				testButton.disabled = false;
				testButton.removeAttribute( 'aria-busy' );
			}
			return;
		}

		const copyButton = target.closest( '[data-liddie-copy]' );
		if ( copyButton ) {
			event.preventDefault();
			const input = document.querySelector( copyButton.getAttribute( 'data-liddie-copy' ) );
			if ( ! input ) {
				return;
			}
			let copied = false;
			try {
				if ( navigator.clipboard && window.isSecureContext ) {
					await navigator.clipboard.writeText( input.value );
					copied = true;
				} else {
					input.focus();
					input.select();
					copied = document.execCommand( 'copy' );
				}
			} catch ( error ) {
				copied = false;
			}
			const original = copyButton.dataset.label || copyButton.textContent;
			copyButton.dataset.label = original;
			copyButton.textContent = copied ? __( 'Copied', 'liddie-for-woocommerce' ) : __( 'Copy failed: select the URL and copy it', 'liddie-for-woocommerce' );
			setTimeout( () => {
				copyButton.textContent = original;
			}, 2500 );
		}
	} );
}() );
