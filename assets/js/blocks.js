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
	 * Where a cart total stands against a currency's minimum. The server computes the
	 * thresholds in the store currency (Minimums::threshold(), the same values the classic
	 * checkout uses); this script only compares integer cents with them.
	 *
	 * @param {Object}      choice Currency choice.
	 * @param {Object|null} total  { cents, code }.
	 * @return {string} 'below', 'uncertain', 'met' or 'unknown'.
	 */
	const minimumStatus = ( choice, total ) => {
		const minimum = choice.minimum || {};
		if ( total === null || ! Number.isFinite( total.cents ) || total.code !== minimum.currency ) {
			return 'unknown';
		}
		if ( Number.isInteger( minimum.belowCents ) && total.cents < minimum.belowCents ) {
			return 'below';
		}
		if ( Number.isInteger( minimum.hintCents ) && total.cents < minimum.hintCents ) {
			return 'uncertain';
		}
		return Number.isInteger( minimum.belowCents ) || Number.isInteger( minimum.hintCents ) ? 'met' : 'unknown';
	};

	const isBelow = ( choice, total ) => minimumStatus( choice, total ) === 'below';

	/**
	 * The minimum line of a choice, or null (mirrors CurrencyPicker::hint_text()).
	 *
	 * @param {Object}      choice Currency choice.
	 * @param {Object|null} total  { cents, code }.
	 * @return {string|null} Text.
	 */
	const hintText = ( choice, total ) => {
		const status = minimumStatus( choice, total );
		if ( status !== 'below' && status !== 'uncertain' ) {
			return null;
		}
		const minimum = choice.minimum || {};
		if ( typeof minimum.amount === 'string' ) {
			/* translators: 1: minimum amount, for example 4.60; 2: store currency, for example EUR */
			return sprintf( __( 'Minimum %1$s %2$s', 'liddie-for-woocommerce' ), minimum.amount, minimum.currency );
		}
		return status === 'below' ? __( 'Below the minimum', 'liddie-for-woocommerce' ) : null;
	};

	/**
	 * What the payer reads when no accepted currency can take the total (mirrors
	 * CurrencyPicker::nothing_payable_message()).
	 *
	 * @return {string} Text.
	 */
	const nothingPayableText = () => {
		if ( currencies.length === 1 ) {
			const only = currencies[ 0 ].minimum || {};
			return typeof only.amount === 'string'
				? /* translators: 1: the minimum amount, for example 4.60; 2: its currency, for example EUR */
				sprintf( __( 'This amount is below the minimum for the selected payment method (minimum %1$s %2$s). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ), only.amount, only.currency )
				: __( 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
		}
		let lowest = null;
		for ( const choice of currencies ) {
			const minimum = choice.minimum || {};
			if ( typeof minimum.amount !== 'string' || ! Number.isInteger( minimum.belowCents ) ) {
				lowest = null;
				break;
			}
			if ( lowest === null || minimum.hintCents < lowest.hintCents ) {
				lowest = minimum;
			}
		}
		return lowest
			? /* translators: 1: the lowest minimum amount, for example 4.60; 2: its currency, for example EUR */
			sprintf( __( 'This order is below the minimum for crypto payments (lowest minimum %1$s %2$s). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ), lowest.amount, lowest.currency )
			: __( 'This order is below the minimum for crypto payments. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' );
	};

	const cartTotal = ( billing ) => {
		if ( ! billing || ! billing.cartTotal || ! billing.currency ) {
			return null;
		}
		const minor = Number( billing.currency.minorUnit );
		const value = Number( billing.cartTotal.value );
		if ( ! Number.isFinite( minor ) || ! Number.isFinite( value ) ) {
			return null;
		}
		const cents = minor >= 2 ? Math.floor( value / Math.pow( 10, minor - 2 ) ) : value * Math.pow( 10, 2 - minor );
		return { cents, code: billing.currency.code };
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
			el( 'img', { className: 'liddie-currency__icon', src: choice.icon, alt: '', width: 24, height: 24 } ),
			el(
				'span',
				{ className: 'liddie-currency__text' },
				el( 'span', { className: 'liddie-currency__name' }, choice.coin ),
				choice.network ? el( 'span', { className: 'liddie-currency__network' }, choice.network ) : null,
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
						return { type: responseTypes.ERROR, message: nothingPayableText() };
					}
					if ( currencies.length > 1 && current === '' ) {
						return {
							type: responseTypes.ERROR,
							message: __( 'Choose the cryptocurrency you want to pay with.', 'liddie-for-woocommerce' ),
						};
					}
					const paymentMethodData = {};
					if ( currencies.length > 1 ) {
						paymentMethodData[ field ] = current;
					}
					return { type: responseTypes.SUCCESS, meta: { paymentMethodData } };
				} ),
			[ onPaymentSetup, current, responseTypes, enabled.length ]
		);

		const children = [];
		if ( data.description ) {
			children.push( el( 'p', { key: 'd', className: 'liddie-checkout__description' }, decodeEntities( data.description ) ) );
		}
		if ( currencies.length > 1 ) {
			children.push(
				el(
					'fieldset',
					{ key: 'p', className: 'liddie-currencies' },
					el( 'legend', { className: 'liddie-currencies__legend' }, __( 'Choose a cryptocurrency', 'liddie-for-woocommerce' ) ),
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
					el( 'img', { className: 'liddie-currency__icon', src: currencies[ 0 ].icon, alt: '', width: 20, height: 20 } ),
					/* translators: %s: currency name, for example USDT (TRON) */
					el( 'span', null, sprintf( __( 'You pay in %s.', 'liddie-for-woocommerce' ), currencies[ 0 ].label ) )
				)
			);
			const singleHint = enabled.length === 1 ? hintText( currencies[ 0 ], total ) : null;
			if ( singleHint ) {
				children.push( el( 'p', { key: 'm', className: 'liddie-currency__minimum' }, singleHint ) );
			}
		}
		if ( currencies.length > 0 && enabled.length === 0 ) {
			children.push( el( 'p', { key: 'n', className: 'liddie-checkout__notice', role: 'alert' }, nothingPayableText() ) );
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
