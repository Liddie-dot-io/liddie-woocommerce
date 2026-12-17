/**
 * Runs assets/js/blocks.js against minimal WordPress and WooCommerce globals and reads what
 * the Checkout block would render. Run with: node --test tests/js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const source = readFileSync( fileURLToPath( new URL( '../../assets/js/blocks.js', import.meta.url ) ), 'utf8' );

const sprintf = ( format, ...args ) => format.replace( /%(\d)\$s/g, ( _, n ) => String( args[ Number( n ) - 1 ] ) );

/**
 * Loads the script with the given settings and returns the registered payment method.
 *
 * @param {Object} settings The liddie_data settings.
 * @return {Object} The registration.
 */
const load = ( settings ) => {
	let registered = null;
	const window = {
		wc: {
			wcBlocksRegistry: { registerPaymentMethod: ( config ) => { registered = config; } },
			wcSettings: { getSetting: () => settings },
		},
		wp: {
			element: {
				createElement: ( type, props, ...children ) => ( { type, props: props || {}, children: children.flat() } ),
				useState: ( initial ) => [ initial, () => {} ],
				useEffect: () => {},
			},
			htmlEntities: { decodeEntities: ( text ) => text },
			i18n: { __: ( text ) => text, sprintf },
		},
	};
	vm.runInNewContext( source, { window } );
	assert.ok( registered, 'the payment method registers' );
	return registered;
};

/**
 * Renders the Content component and collects every text node, expanding nested components.
 *
 * @param {Object} node Element tree.
 * @return {string[]} Texts.
 */
const texts = ( node ) => {
	if ( node === null || node === undefined || node === false ) {
		return [];
	}
	if ( typeof node === 'string' || typeof node === 'number' ) {
		return [ String( node ) ];
	}
	if ( Array.isArray( node ) ) {
		return node.flatMap( texts );
	}
	if ( typeof node.type === 'function' ) {
		return texts( node.type( { ...node.props, children: node.children } ) );
	}
	return node.children.flatMap( texts );
};

const render = ( settings, cartTotal ) => {
	const method = load( settings );
	const props = {
		billing: { cartTotal: { value: cartTotal }, currency: { code: 'EUR', minorUnit: 2 } },
		eventRegistration: { onPaymentSetup: () => () => {} },
		emitResponse: { responseTypes: { SUCCESS: 'success', ERROR: 'error' } },
	};
	return texts( method.content.type( props ) );
};

const coin = ( ticker, label, amount ) => ( {
	ticker,
	label,
	icon: '',
	minimum: { amount, currency: 'EUR', decimals: 2, belowUnits: Number( amount.replace( '.', '' ) ), hintUnits: Number( amount.replace( '.', '' ) ) },
} );

test( 'a coin tile keeps the minimum figure next to its currency', () => {
	const out = render( { title: 'Pay with crypto', currencies: [ coin( 'LTC', 'LTC (Litecoin)', '4.60' ), coin( 'BTC', 'BTC (Bitcoin)', '23.00' ) ] }, 2200 );

	assert.ok( out.includes( 'Minimum 23.00\u00A0EUR' ), out.join( ' | ' ) );
	assert.ok( ! out.some( ( text ) => text.includes( '23.00 EUR' ) ), 'no breakable space inside the figure' );
	assert.ok( out.includes( 'LTC (Litecoin)' ), 'coin names are untouched' );
} );

test( 'the nothing-payable notice keeps the lowest minimum together', () => {
	const out = render( { title: 'Pay with crypto', currencies: [ coin( 'LTC', 'LTC (Litecoin)', '4.60' ), coin( 'BTC', 'BTC (Bitcoin)', '23.00' ) ] }, 300 );

	const notice = out.find( ( text ) => text.startsWith( 'This amount is below the minimum' ) );
	assert.ok( notice, out.join( ' | ' ) );
	assert.ok( notice.includes( '(minimum 4.60\u00A0EUR)' ), notice );
} );
