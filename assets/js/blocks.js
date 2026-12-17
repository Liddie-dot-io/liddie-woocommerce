/**
 * Liddie payment method for the WooCommerce Cart and Checkout blocks.
 *
 * No build step: plain ES2017 with the WordPress and WooCommerce globals declared as
 * script dependencies (wc-blocks-registry, wc-settings, wp-element, wp-html-entities,
 * wp-i18n). The payment is created on the server by the same gateway as the classic
 * checkout; this script renders the option and passes the payer's currency choice.
 */
( function () {
	'use strict';

	const wc = window.wc || {};
	const wp = window.wp || {};
	if ( ! wc.wcBlocksRegistry || ! wc.wcSettings || ! wp.element ) {
		return;
	}

	const el = wp.element.createElement;
	const useState = wp.element.useState;
	const useEffect = wp.element.useEffect;
	const decodeEntities = wp.htmlEntities.decodeEntities;
	const __ = wp.i18n.__;
	const sprintf = wp.i18n.sprintf;

	const data = wc.wcSettings.getSetting( 'liddie_data', {} );
	const title = decodeEntities( data.title || __( 'Pay with crypto', 'liddie-for-woocommerce' ) );
	const currencies = Array.isArray( data.currencies ) ? data.currencies : [];
	const field = data.field || 'liddie_currency';

	/**
	 * The cart total in the minor units of a coin's minimum (its ISO 4217 decimals), or null.
	 *
	 * @param {Object|null} total   { value, minorUnit, code } from the cart.
	 * @param {Object}      minimum Threshold of the choice.
	 * @return {number|null} Units, rounded down.
	 */
	const totalUnits = ( total, minimum ) => {
		if ( total === null || total.code !== minimum.currency || ! Number.isInteger( minimum.decimals ) ) {
			return null;
		}
		const shift = total.minorUnit - minimum.decimals;
		return shift >= 0 ? Math.floor( total.value / Math.pow( 10, shift ) ) : total.value * Math.pow( 10, -shift );
	};

	/**
	 * Where a cart total stands against a coin's minimum. The server computes the thresholds
	 * in the store currency (the core's PublishedMinimums, the same values the classic
	 * checkout uses); this script only compares integers with them. The server also sends its
	 * own assessment of the total it rendered ('assessed'), which knows a total Liddie refused:
	 * it is used for that same total, and its 'below' for any smaller total (a minimum above a
	 * total is above every smaller one). Any other total falls back to the thresholds.
	 *
	 * @param {Object}      choice Coin choice.
	 * @param {Object|null} total  Cart total.
	 * @return {string} 'below', 'uncertain', 'met' or 'unknown'.
	 */
	const minimumStatus = ( choice, total ) => {
		const minimum = choice.minimum || {};
		const units = totalUnits( total, minimum );
		if ( units === null || ! Number.isFinite( units ) ) {
			return 'unknown';
		}
		const assessed = assessedFor( choice );
		if ( assessed !== null && ( units === assessed.totalUnits || ( assessed.disabled && units < assessed.totalUnits ) ) ) {
			return assessed.disabled ? 'below' : assessed.status;
		}
		const known = Number.isInteger( minimum.belowUnits ) || Number.isInteger( minimum.hintUnits );
		if ( ! known ) {
			return 'unknown';
		}
		if ( Number.isInteger( minimum.belowUnits ) && units < minimum.belowUnits ) {
			return 'below';
		}
		if ( Number.isInteger( minimum.hintUnits ) && units < minimum.hintUnits ) {
			return 'uncertain';
		}
		return 'met';
	};

	/**
	 * The server's assessment of a choice, or null when it is missing or malformed (then only
	 * the thresholds count).
	 *
	 * @param {Object} choice Coin choice.
	 * @return {Object|null} { totalUnits, status, disabled, amount }.
	 */
	const assessedFor = ( choice ) => {
		const assessed = choice.assessed;
		if ( ! assessed || typeof assessed !== 'object' || ! Number.isInteger( assessed.totalUnits ) || typeof assessed.disabled !== 'boolean' ) {
			return null;
		}
		const status = [ 'below', 'uncertain', 'met', 'unknown' ].includes( assessed.status ) ? assessed.status : 'unknown';
		if ( assessed.disabled !== ( status === 'below' ) ) {
			return null;
		}
		return { totalUnits: assessed.totalUnits, status, disabled: assessed.disabled, amount: typeof assessed.amount === 'string' ? assessed.amount : null };
	};

	/**
	 * The minimum figure to name for a choice at a cart total: the server's assessed figure
	 * for the total it assessed (null when Liddie refused that total without one), otherwise
	 * the threshold's.
	 *
	 * @param {Object}      choice Coin choice.
	 * @param {Object|null} total  Cart total.
	 * @return {string|null} Plain amount.
	 */
	const minimumAmount = ( choice, total ) => {
		const minimum = choice.minimum || {};
		const assessed = assessedFor( choice );
		const units = totalUnits( total, minimum );
		if ( assessed !== null && units !== null && ( units === assessed.totalUnits || ( assessed.disabled && units < assessed.totalUnits ) ) ) {
			return assessed.amount;
		}
		return typeof minimum.amount === 'string' ? minimum.amount : null;
	};

	const isBelow = ( choice, total ) => minimumStatus( choice, total ) === 'below';

	/**
	 * Keeps every amount next to its currency (mirrors Messages::keep_figures_together()):
	 * the space between a figure and the code after it becomes a non-breaking space, so a
	 * narrow tile never shows "23.00" on one line and "EUR" on the next.
	 *
	 * @param {string} text Text that may hold figures.
	 * @return {string} Text.
	 */
	const keepFiguresTogether = ( text ) => text.replace( /(\d) (?=[A-Z][A-Z0-9_]{2,}\b)/g, '$1\u00A0' );

	/**
	 * The line under a coin, or null (mirrors CurrencyPicker::hint_text()).
	 *
	 * @param {Object}      choice Coin choice.
	 * @param {Object|null} total  Cart total.
	 * @return {string|null} Text.
	 */
	const hintText = ( choice, total ) => {
		const status = minimumStatus( choice, total );
		if ( status !== 'below' && status !== 'uncertain' ) {
			return null;
		}
		const minimum = choice.minimum || {};
		const amount = minimumAmount( choice, total );
		if ( amount !== null ) {
			/* translators: 1: minimum amount, for example 23.00; 2: store currency, for example EUR */
			return keepFiguresTogether( sprintf( __( 'Minimum %1$s %2$s', 'liddie-for-woocommerce' ), amount, minimum.currency ) );
		}
		return status === 'below' ? __( 'Unavailable', 'liddie-for-woocommerce' ) : null;
	};

	/**
	 * What the payer reads when no accepted coin can take the total (mirrors
	 * CurrencyPicker::all_below_text()): the lowest minimum when every coin has a figure; the
	 * coin's sentence with one accepted coin, the "to pay with crypto" sentence with several.
	 *
	 * @param {Object|null} total Cart total.
	 * @return {string} Text.
	 */
	const nothingPayableText = ( total ) => {
		let lowest = null;
		for ( const choice of currencies ) {
			const minimum = choice.minimum || {};
			const amount = minimumAmount( choice, total );
			// Every figure is in the cart currency with its ISO decimals, so they compare as numbers.
			if ( amount === null || ! /^\d{1,9}(\.\d{1,6})?$/.test( amount ) ) {
				lowest = null;
				break;
			}
			if ( lowest === null || Number( amount ) < Number( lowest.amount ) ) {
				lowest = { amount, currency: minimum.currency };
			}
		}
		if ( currencies.length === 1 ) {
			return lowest
				? /* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
				keepFiguresTogether( sprintf( __( 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' ), lowest.amount, lowest.currency ) )
				: __( 'This amount is below the minimum for the selected payment method. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
		}
		return lowest
			? /* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
			keepFiguresTogether( sprintf( __( 'This amount is below the minimum to pay with crypto (minimum %1$s %2$s). Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' ), lowest.amount, lowest.currency ) )
			: __( 'This amount is below the minimum to pay with crypto. Please choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
	};

	const cartTotal = ( billing ) => {
		if ( ! billing || ! billing.cartTotal || ! billing.currency ) {
			return null;
		}
		const minorUnit = Number( billing.currency.minorUnit );
		const value = Number( billing.cartTotal.value );
		if ( ! Number.isInteger( minorUnit ) || minorUnit < 0 || ! Number.isFinite( value ) ) {
			return null;
		}
		return { value, minorUnit, code: billing.currency.code };
	};

	const Label = ( props ) => {
		const PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		return el(
			'span',
			{ className: 'liddie-blocks-label' },
			el( 'img', { className: 'liddie-blocks-label__logo', src: data.logo, alt: '', width: 20, height: 16 } ),
			PaymentMethodLabel ? el( PaymentMethodLabel, { text: title } ) : title
		);
	};

	const Choice = ( props ) => {
		const choice = props.choice;
		const id = 'liddie-blocks-currency-' + choice.ticker.toLowerCase();
		const icon = choice.icon ? el( 'img', { className: 'liddie-currency__icon', src: choice.icon, alt: '', width: 24, height: 24 } ) : null;
		return el(
			'label',
			{ className: 'liddie-currency' + ( props.disabled ? ' is-disabled' : '' ), htmlFor: id },
			el( 'input', {
				type: 'radio',
				id,
				name: 'liddie-blocks-currency',
				value: choice.ticker,
				checked: props.checked,
				disabled: props.disabled,
				onChange: () => props.onSelect( choice.ticker ),
			} ),
			icon,
			el(
				'span',
				{ className: 'liddie-currency__text' },
				el( 'span', { className: 'liddie-currency__name' }, choice.label ),
				props.hint ? el( 'span', { className: 'liddie-currency__minimum' }, props.hint ) : null
			)
		);
	};

	const Content = ( props ) => {
		const total = cartTotal( props.billing );
		const enabled = currencies.filter( ( c ) => ! isBelow( c, total ) );
		const [ selected, setSelected ] = useState( enabled.length ? enabled[ 0 ].ticker : '' );
		const current = enabled.some( ( c ) => c.ticker === selected ) ? selected : ( enabled.length ? enabled[ 0 ].ticker : '' );
		const onPaymentSetup = props.eventRegistration.onPaymentSetup;
		const responseTypes = props.emitResponse.responseTypes;

		useEffect(
			() =>
				onPaymentSetup( () => {
					if ( currencies.length > 0 && enabled.length === 0 ) {
						return { type: responseTypes.ERROR, message: nothingPayableText( total ) };
					}
					if ( currencies.length > 1 && current === '' ) {
						return {
							type: responseTypes.ERROR,
							message: __( 'Choose the coin you want to pay with.', 'liddie-for-woocommerce' ),
						};
					}
					const paymentMethodData = {};
					if ( currencies.length > 1 ) {
						paymentMethodData[ field ] = current;
					}
					return { type: responseTypes.SUCCESS, meta: { paymentMethodData } };
				} ),
			[ onPaymentSetup, current, responseTypes, enabled.length, total ? total.value : null ]
		);

		const children = [];
		// Sandbox: the notice comes first, above the coins (as in the other Liddie plugins).
		if ( data.testMode === true ) {
			children.push( el( 'p', { key: 't', className: 'liddie-checkout__test-mode' }, __( 'Test mode: no real money is moved.', 'liddie-for-woocommerce' ) ) );
		}
		if ( data.description ) {
			children.push( el( 'p', { key: 'd', className: 'liddie-checkout__description' }, decodeEntities( data.description ) ) );
		}
		if ( currencies.length > 1 ) {
			children.push(
				el(
					'fieldset',
					{ key: 'p', className: 'liddie-currencies' },
					el( 'legend', { className: 'liddie-currencies__legend' }, __( 'Choose a coin', 'liddie-for-woocommerce' ) ),
					currencies.map( ( choice ) =>
						el( Choice, {
							key: choice.ticker,
							choice,
							checked: choice.ticker === current,
							disabled: isBelow( choice, total ),
							hint: hintText( choice, total ),
							onSelect: setSelected,
						} )
					)
				)
			);
		} else if ( currencies.length === 1 ) {
			children.push(
				el(
					'p',
					{ key: 's', className: 'liddie-single' },
					currencies[ 0 ].icon ? el( 'img', { className: 'liddie-currency__icon', src: currencies[ 0 ].icon, alt: '', width: 20, height: 20 } ) : null,
					/* translators: %s: coin name, for example USDT (Tron) */
					el( 'span', null, sprintf( __( 'You pay in %s.', 'liddie-for-woocommerce' ), currencies[ 0 ].label ) )
				)
			);
			const singleHint = enabled.length === 1 ? hintText( currencies[ 0 ], total ) : null;
			if ( singleHint ) {
				children.push( el( 'p', { key: 'm', className: 'liddie-currency__minimum' }, singleHint ) );
			}
		}
		if ( currencies.length > 0 && enabled.length === 0 ) {
			children.push( el( 'p', { key: 'n', className: 'liddie-checkout__notice', role: 'alert' }, nothingPayableText( total ) ) );
		}
		children.push(
			el(
				'p',
				{ key: 'f', className: 'liddie-checkout__note' },
				__( 'You will complete the payment on a secure Liddie payment page. Your order is confirmed once the payment is received.', 'liddie-for-woocommerce' )
			)
		);
		return el( 'div', { className: 'liddie-checkout' }, children );
	};

	wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'liddie',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: () => true,
		ariaLabel: title,
		supports: { features: Array.isArray( data.supports ) ? data.supports : [ 'products' ] },
	} );
}() );
