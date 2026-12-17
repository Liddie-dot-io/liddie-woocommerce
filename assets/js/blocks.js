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
	 * Minimum in USD ("25.00") to integer cents, or null.
	 *
	 * @param {string|null} value Decimal string.
	 * @return {number|null} Cents.
	 */
	const toCents = ( value ) => {
		if ( typeof value !== 'string' || ! /^\d{1,9}(\.\d{1,2})?$/.test( value ) ) {
			return null;
		}
		const parts = value.split( '.' );
		return parseInt( parts[ 0 ], 10 ) * 100 + parseInt( ( parts[ 1 ] || '0' ).padEnd( 2, '0' ), 10 );
	};

	/**
	 * Where a cart total stands against a currency's minimum (in USD), mirroring the plugin
	 * core's MinimumAmountChecker::compare(): a USD total is compared exactly; a EUR total
	 * through a deliberately wide band (1 EUR = 0.8 to 1.6 USD), so 'below' is only claimed
	 * when it is certain. Unknown minimums or currencies never disable a choice.
	 *
	 * @param {Object}      choice Currency choice.
	 * @param {Object|null} total  { cents, code }.
	 * @return {string} 'below', 'uncertain', 'met' or 'unknown'.
	 */
	const minimumStatus = ( choice, total ) => {
		const minimum = toCents( choice.minimumUsd );
		if ( minimum === null || total === null || ! Number.isFinite( total.cents ) ) {
			return 'unknown';
		}
		if ( total.code === 'USD' ) {
			return total.cents < minimum ? 'below' : 'met';
		}
		if ( total.code !== 'EUR' ) {
			return 'unknown';
		}
		if ( total.cents * 16 < minimum * 10 ) {
			return 'below';
		}
		return total.cents * 8 >= minimum * 10 ? 'met' : 'uncertain';
	};

	const isBelow = ( choice, total ) => minimumStatus( choice, total ) === 'below';
	const showsMinimum = ( choice, total ) => {
		const status = minimumStatus( choice, total );
		return status === 'below' || status === 'uncertain';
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
				choice.network ? el( 'span', { className: 'liddie-currency__network' }, choice.network ) : null
			),
			props.hint && choice.minimumUsd
				? el(
					'span',
					{ className: 'liddie-currency__minimum' },
					/* translators: %s: minimum amount in US dollars, for example 25.00 */
					sprintf( __( 'Minimum %s USD', 'liddie-for-woocommerce' ), choice.minimumUsd )
				)
				: null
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
			[ onPaymentSetup, current, responseTypes ]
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
							hint: showsMinimum( choice, total ),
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
			if ( enabled.length === 1 && showsMinimum( currencies[ 0 ], total ) ) {
				children.push(
					el(
						'p',
						{ key: 'm', className: 'liddie-currency__minimum' },
						/* translators: %s: minimum amount in US dollars, for example 25.00 */
						sprintf( __( 'Minimum %s USD', 'liddie-for-woocommerce' ), currencies[ 0 ].minimumUsd )
					)
				);
			}
		}
		if ( currencies.length > 0 && enabled.length === 0 ) {
			const only = currencies.length === 1 ? currencies[ 0 ].minimumUsd : null;
			children.push(
				el(
					'p',
					{ key: 'n', className: 'liddie-checkout__notice', role: 'alert' },
					only
						? /* translators: %s: the minimum amount in US dollars, for example 25.00 */
						sprintf( __( 'This amount is below the minimum for the selected payment method (%s USD). Choose another payment method or add items to your order.', 'liddie-for-woocommerce' ), only )
						: __( 'This amount is below the minimum for the selected payment method. Choose another payment method or add items to your order.', 'liddie-for-woocommerce' )
				)
			);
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
