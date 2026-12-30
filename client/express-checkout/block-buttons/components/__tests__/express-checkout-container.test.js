/**
 * External dependencies
 */
import { cleanup, render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import ExpressCheckoutContainer from '../express-checkout-container';
import {
	getElementCurrency,
	rememberElementCurrency,
} from '../../../utils/element-currency-cache';
import { replaceProperties } from '../../../__fixtures__/properties';

let mockCartData;
let mockElementsProps;

jest.mock( '@stripe/react-stripe-js', () => ( {
	Elements: jest.fn( ( props ) => {
		mockElementsProps = props;
		return props.children;
	} ),
} ) );

jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useSelect: ( callback ) =>
			callback( () => ( {
				getCartData: () => mockCartData,
			} ) ),
	} )
);

let mockComponentMounts;

jest.mock( '../express-checkout-component', () => {
	const { useEffect } = jest.requireActual( 'react' );
	return () => {
		useEffect( () => {
			mockComponentMounts++;
		}, [] );
		return <div data-testid="express-checkout-component" />;
	};
} );

const getBaseProps = () => ( {
	api: {
		loadStripeForExpressCheckout: jest.fn().mockResolvedValue( {} ),
	},
	billing: {
		cartTotal: {
			value: 2399,
		},
		currency: {
			code: 'USD',
			minorUnit: 2,
		},
	},
	buttonAttributes: {},
} );

describe( 'ExpressCheckoutContainer', () => {
	let restoreSettings, previousCurrency;

	beforeEach( () => {
		previousCurrency = getElementCurrency();
		mockElementsProps = undefined;
		mockComponentMounts = 0;
		mockCartData = {
			items: [],
			extensions: {},
		};
		restoreSettings = replaceProperties( window, {
			wcpayExpressCheckoutParams: {
				checkout: {
					stripe_minor_unit: 2,
				},
				flags: {
					isEceUsingConfirmationTokens: true,
				},
				enabled_methods: [ 'payment_request' ],
				stripe: {
					locale: 'en',
				},
			},
		} );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			rememberElementCurrency( previousCurrency );
			restoreSettings();
		}
	} );

	it( 'defaults setupFutureUsage to null when the cart has no declaration', () => {
		render( <ExpressCheckoutContainer { ...getBaseProps() } /> );

		expect( mockElementsProps.options ).toEqual(
			expect.objectContaining( {
				setupFutureUsage: null,
			} )
		);
	} );

	it( 'passes off_session setupFutureUsage when the server declared it', () => {
		mockCartData = {
			items: [],
			extensions: {
				wcpay: { setup_future_usage: 'off_session' },
			},
		};

		render( <ExpressCheckoutContainer { ...getBaseProps() } /> );

		expect( mockElementsProps.options ).toEqual(
			expect.objectContaining( {
				setupFutureUsage: 'off_session',
			} )
		);
	} );

	it( 'keeps the same options reference across an unrelated re-render', () => {
		const props = getBaseProps();
		const { rerender } = render(
			<ExpressCheckoutContainer { ...props } />
		);
		const firstOptions = mockElementsProps.options;

		// Blocks passes new `billing` and `buttonAttributes` objects on every
		// render, even when their values don't change.
		rerender(
			<ExpressCheckoutContainer
				{ ...props }
				billing={ {
					cartTotal: { value: 2399 },
					currency: { code: 'USD', minorUnit: 2 },
				} }
				buttonAttributes={ {} }
			/>
		);

		expect( mockElementsProps.options ).toBe( firstOptions );
	} );

	it( 'keeps the same Elements group when only the amount changes', () => {
		const props = getBaseProps();
		const { rerender } = render(
			<ExpressCheckoutContainer { ...props } />
		);

		rerender(
			<ExpressCheckoutContainer
				{ ...props }
				billing={ { ...props.billing, cartTotal: { value: 4599 } } }
			/>
		);

		expect( mockComponentMounts ).toBe( 1 );
		expect( mockElementsProps.options.amount ).toBe( 4599 );
	} );

	it( 'starts a new Elements group when the currency changes', () => {
		const props = getBaseProps();
		const { rerender } = render(
			<ExpressCheckoutContainer { ...props } />
		);
		const firstOptions = mockElementsProps.options;

		rerender(
			<ExpressCheckoutContainer
				{ ...props }
				billing={ {
					...props.billing,
					currency: { code: 'EUR', minorUnit: 2 },
				} }
			/>
		);

		expect( mockComponentMounts ).toBe( 2 );
		expect( mockElementsProps.options ).not.toBe( firstOptions );
		expect( mockElementsProps.options.currency ).toBe( 'eur' );
	} );
} );
