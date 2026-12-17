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

/**
 * Renders the Content component for a cart total.
 *
 * @param {Object} settings  The liddie_data settings.
 * @param {number} cartTotal Cart total in the cart's minor units (WooCommerce sends it so).
 * @param {Object} currency  The cart currency { code, minorUnit }.
 * @return {Object} Element tree.
 */
const tree = ( settings, cartTotal, currency = { code: 'EUR', minorUnit: 2 } ) => {
	const method = load( settings );
	const props = {
		billing: { cartTotal: { value: cartTotal }, currency },
		eventRegistration: { onPaymentSetup: () => () => {} },
		emitResponse: { responseTypes: { SUCCESS: 'success', ERROR: 'error' } },
	};
	return method.content.type( props );
};

const render = ( settings, cartTotal, currency ) => texts( tree( settings, cartTotal, currency ) );

/**
 * Every element of a type, expanding nested components.
 *
 * @param {Object} node Element tree.
 * @param {string} type Element type, for example 'label'.
 * @return {Object[]} Elements.
 */
const find = ( node, type ) => {
	if ( node === null || node === undefined || node === false || typeof node !== 'object' ) {
		return [];
	}
	if ( Array.isArray( node ) ) {
		return node.flatMap( ( child ) => find( child, type ) );
	}
	if ( typeof node.type === 'function' ) {
		return find( node.type( { ...node.props, children: node.children } ), type );
	}
	return ( node.type === type ? [ node ] : [] ).concat( node.children.flatMap( ( child ) => find( child, type ) ) );
};

/**
 * What each coin tile shows: whether it is disabled and the line under its name.
 *
 * @param {Object} settings  The liddie_data settings.
 * @param {number} cartTotal Cart total in minor units.
 * @param {Object} currency  The cart currency.
 * @return {Object} Ticker => { disabled, hint }.
 */
const tiles = ( settings, cartTotal, currency ) => {
	const out = {};
	for ( const label of find( tree( settings, cartTotal, currency ), 'label' ) ) {
		const input = find( label, 'input' )[ 0 ];
		const hint = find( label, 'span' ).find( ( span ) => span.props.className === 'liddie-currency__minimum' );
		out[ input.props.value ] = { disabled: input.props.disabled === true, hint: hint ? texts( hint ).join( '' ) : null };
	}
	return out;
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

/**
 * A coin with explicit thresholds, so each status band can be reached.
 *
 * @param {string}      ticker  Ticker.
 * @param {Object}      minimum The threshold fields.
 * @return {Object} Choice.
 */
const custom = ( ticker, minimum ) => ( { ticker, label: ticker, icon: '', minimum: { currency: 'EUR', decimals: 2, ...minimum } } );

test( 'minimumStatus: below disables, uncertain only names the minimum, met shows nothing', () => {
	const settings = {
		currencies: [
			custom( 'BTC', { amount: '23.00', belowUnits: 2254, hintUnits: 2346 } ),
			custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ),
		],
	};

	assert.deepEqual( tiles( settings, 2253 ).BTC, { disabled: true, hint: 'Minimum 23.00\u00A0EUR' }, 'one cent under the below line' );
	assert.deepEqual( tiles( settings, 2254 ).BTC, { disabled: false, hint: 'Minimum 23.00\u00A0EUR' }, 'uncertain: shown, not disabled' );
	assert.deepEqual( tiles( settings, 2345 ).BTC, { disabled: false, hint: 'Minimum 23.00\u00A0EUR' } );
	assert.deepEqual( tiles( settings, 2346 ).BTC, { disabled: false, hint: null }, 'met at the hint line exactly' );
	assert.deepEqual( tiles( settings, 459 ).LTC, { disabled: true, hint: 'Minimum 4.60\u00A0EUR' } );
	assert.deepEqual( tiles( settings, 460 ).LTC, { disabled: false, hint: null } );
} );

test( 'minimumStatus: an unknown minimum or total never disables a coin', () => {
	const settings = {
		currencies: [
			custom( 'BTC', { amount: null, belowUnits: null, hintUnits: null } ),
			custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ),
			custom( 'ETH', { amount: '9.20', belowUnits: '920', hintUnits: 9.5 } ),
			custom( 'XRP', { amount: '1.00', belowUnits: 100, hintUnits: 100, decimals: '2' } ),
		],
	};

	const low = tiles( settings, 1 );
	assert.deepEqual( low.BTC, { disabled: false, hint: null }, 'no thresholds at all' );
	assert.deepEqual( low.ETH, { disabled: false, hint: null }, 'thresholds that are not integers are ignored' );
	assert.deepEqual( low.XRP, { disabled: false, hint: null }, 'decimals that are not an integer: unknown' );
	assert.deepEqual( low.LTC, { disabled: true, hint: 'Minimum 4.60\u00A0EUR' } );
	assert.deepEqual( tiles( settings, 1, { code: 'USD', minorUnit: 2 } ).LTC, { disabled: false, hint: null }, 'a cart in another currency than the minimum is not compared' );
	assert.deepEqual( tiles( settings, 'abc' ).LTC, { disabled: false, hint: null }, 'an unreadable cart total' );
	assert.deepEqual( tiles( settings, 1, { code: 'EUR', minorUnit: -1 } ).LTC, { disabled: false, hint: null }, 'a negative minor unit' );
	assert.deepEqual( tiles( settings, 1, { code: 'EUR', minorUnit: 1.5 } ).LTC, { disabled: false, hint: null }, 'a fractional minor unit' );
} );

test( 'minimumStatus: below a minimum with no figure in the cart currency reads Unavailable', () => {
	const settings = { currencies: [ custom( 'BTC', { amount: null, belowUnits: 1563, hintUnits: null } ), custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] };

	assert.deepEqual( tiles( settings, 1000 ).BTC, { disabled: true, hint: 'Unavailable' } );
	assert.deepEqual( tiles( settings, 1563 ).BTC, { disabled: false, hint: null }, 'met: the band proves nothing more' );
} );

test( 'totalUnits: the cart total is shifted to the minimum decimals, rounding down', () => {
	const settings = { currencies: [ custom( 'BTC', { amount: '23.00', belowUnits: 2300, hintUnits: 2300 } ), custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] };
	const three = { code: 'EUR', minorUnit: 3 };
	const none = { code: 'EUR', minorUnit: 0 };

	assert.equal( tiles( settings, 22999, three ).BTC.disabled, true, '22.999 rounds down to 22.99, below 23.00' );
	assert.equal( tiles( settings, 23000, three ).BTC.disabled, false, '23.000 is 23.00' );
	assert.equal( tiles( settings, 22, none ).BTC.disabled, true, '22 whole units are 22.00' );
	assert.equal( tiles( settings, 23, none ).BTC.disabled, false, '23 whole units are 23.00' );
	assert.equal( tiles( settings, 2299, { code: 'EUR', minorUnit: 2 } ).BTC.disabled, true );
	assert.equal( tiles( settings, 2300, { code: 'EUR', minorUnit: 2 } ).BTC.disabled, false );
} );

test( 'assessed: a total Liddie refused is disabled like the classic checkout, and so is any smaller total', () => {
	// Thresholds alone keep BTC selectable at 22.00 EUR (belowUnits 1563); the core assessed
	// that total as below because Liddie refused it, without a figure.
	const btc = custom( 'BTC', { amount: null, belowUnits: 1563, hintUnits: null } );
	btc.assessed = { totalUnits: 2200, status: 'below', disabled: true, amount: null };
	const settings = { currencies: [ btc, custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] };

	assert.deepEqual( tiles( settings, 2200 ).BTC, { disabled: true, hint: 'Unavailable' }, 'the refused total' );
	assert.deepEqual( tiles( settings, 2150 ).BTC, { disabled: true, hint: 'Unavailable' }, 'a smaller total is below too' );
	assert.deepEqual( tiles( settings, 2201 ).BTC, { disabled: false, hint: null }, 'a larger total: the thresholds decide, Liddie answers' );
	assert.deepEqual( tiles( settings, 2200 ).LTC, { disabled: false, hint: null }, 'only that coin' );
} );

test( 'assessed: a stated figure of the assessed total is named', () => {
	const btc = custom( 'BTC', { amount: null, belowUnits: 1563, hintUnits: null } );
	btc.assessed = { totalUnits: 2200, status: 'below', disabled: true, amount: '23.00' };
	assert.deepEqual( tiles( { currencies: [ btc, custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] }, 2200 ).BTC, { disabled: true, hint: 'Minimum 23.00\u00A0EUR' } );
} );

test( 'assessed: a met assessment only counts for its own total', () => {
	const btc = custom( 'BTC', { amount: '23.00', belowUnits: 2300, hintUnits: 2300 } );
	btc.assessed = { totalUnits: 2400, status: 'met', disabled: false, amount: null };
	const settings = { currencies: [ btc, custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] };
	assert.deepEqual( tiles( settings, 2400 ).BTC, { disabled: false, hint: null } );
	assert.deepEqual( tiles( settings, 2000 ).BTC, { disabled: true, hint: 'Minimum 23.00\u00A0EUR' }, 'a smaller total falls back to the thresholds' );
} );

test( 'assessed: a malformed or contradictory assessment is ignored', () => {
	const shapes = [
		{ totalUnits: '2200', status: 'below', disabled: true, amount: null },
		{ totalUnits: 22.5, status: 'below', disabled: true, amount: null },
		{ totalUnits: 2200, status: 'below', disabled: 'yes', amount: null },
		{ totalUnits: 2200, status: 'met', disabled: true, amount: null },
		{ totalUnits: 2200, status: '<script>', disabled: true, amount: null },
		'below',
		null,
	];
	for ( const assessed of shapes ) {
		const btc = custom( 'BTC', { amount: '23.00', belowUnits: 1563, hintUnits: 2346 } );
		btc.assessed = assessed;
		const settings = { currencies: [ btc, custom( 'LTC', { amount: '4.60', belowUnits: 460, hintUnits: 460 } ) ] };
		assert.deepEqual( tiles( settings, 2200 ).BTC, { disabled: false, hint: 'Minimum 23.00\u00A0EUR' }, JSON.stringify( assessed ) );
	}
} );

test( 'nothing payable: several coins say "to pay with crypto", one coin says "the selected payment method"', () => {
	const several = render( { currencies: [ coin( 'LTC', 'LTC (Litecoin)', '4.60' ), coin( 'BTC', 'BTC (Bitcoin)', '23.00' ) ] }, 300 );
	assert.ok( several.includes( 'This amount is below the minimum to pay with crypto (minimum 4.60\u00A0EUR). Please choose another payment method or add items to your order.' ), several.join( ' | ' ) );

	const one = render( { currencies: [ coin( 'BTC', 'BTC (Bitcoin)', '23.00' ) ] }, 300 );
	assert.ok( one.includes( 'This amount is below the minimum for the selected payment method (minimum 23.00\u00A0EUR). Please choose another payment method or add items to your order.' ), one.join( ' | ' ) );

	const refused = custom( 'BTC', { amount: null, belowUnits: null, hintUnits: null } );
	refused.assessed = { totalUnits: 2200, status: 'below', disabled: true, amount: null };
	const unknown = render( { currencies: [ refused, { ...refused, ticker: 'LTC', label: 'LTC' } ] }, 2200 );
	assert.ok( unknown.includes( 'This amount is below the minimum to pay with crypto. Please choose another payment method or add items to your order.' ), unknown.join( ' | ' ) );
} );

test( 'the test-mode notice shows only while the sandbox is active', () => {
	const settings = { currencies: [ coin( 'LTC', 'LTC (Litecoin)', '4.60' ), coin( 'BTC', 'BTC (Bitcoin)', '23.00' ) ] };
	assert.ok( render( { ...settings, testMode: true }, 5000 ).includes( 'Test mode: no real money is moved.' ) );
	assert.ok( ! render( { ...settings, testMode: false }, 5000 ).includes( 'Test mode: no real money is moved.' ) );
	assert.ok( ! render( { ...settings, testMode: 'yes' }, 5000 ).includes( 'Test mode: no real money is moved.' ), 'only a real boolean' );
	assert.ok( ! render( settings, 5000 ).includes( 'Test mode: no real money is moved.' ) );
	const notice = find( tree( { ...settings, testMode: true }, 5000 ), 'p' ).find( ( p ) => p.props.className === 'liddie-checkout__test-mode' );
	assert.ok( notice, 'styled as the small test-mode notice' );
	const texts = render( { ...settings, testMode: true }, 5000 );
	assert.ok( texts.indexOf( 'Test mode: no real money is moved.' ) < texts.indexOf( 'Choose a coin' ), 'above the coins: ' + texts.join( ' | ' ) );
	assert.ok( texts.indexOf( 'Choose a coin' ) >= 0 );
} );
