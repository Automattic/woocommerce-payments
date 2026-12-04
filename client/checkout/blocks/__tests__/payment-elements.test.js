/**
 * External dependencies
 */
import { cloneElement } from 'react';
import { act, render, screen } from '@testing-library/react';
import { speak } from '@wordpress/a11y';
import { dispatch, select } from '@wordpress/data';
import { registerFakeNoticesStore } from 'jest-utils/fake-notices-store';

/**
 * Internal dependencies
 */
import { getDeferredIntentCreationUPEFields } from '../payment-elements';
import { useStripeForUPE } from 'wcpay/hooks/use-stripe-async';
import { getCachedAppearance } from 'wcpay/utils/appearance-cache';
import { getAppearance } from 'wcpay/checkout/upe-styles';

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

jest.mock( 'wcpay/hooks/use-stripe-async', () => ( {
	useStripeForUPE: jest.fn(),
} ) );

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn( ( key ) => {
		if ( key === 'cartTotal' ) {
			return 1000;
		}
		if ( key === 'currency' ) {
			return 'EUR';
		}
		return null;
	} ),
} ) );

jest.mock( 'wcpay/utils/appearance-cache', () => ( {
	getCachedAppearance: jest.fn( () => ( { theme: 'stripe' } ) ),
	setCachedAppearance: jest.fn(),
	dispatchAppearanceEvent: jest.fn(),
	isAppearanceValid: jest.fn( () => true ),
} ) );

jest.mock( 'wcpay/checkout/upe-styles', () => ( {
	getAppearance: jest.fn(),
	getFontRulesFromPage: jest.fn( () => [] ),
} ) );

jest.mock( 'wcpay/checkout/utils/upe', () => ( {
	getPaymentMethodTypes: jest.fn( () => [ 'card' ] ),
} ) );

jest.mock( '../hooks', () => ( {
	...jest.requireActual( '../hooks' ),
	useFingerprint: jest.fn( () => [ 'fingerprint', null ] ),
} ) );

jest.mock( '@stripe/react-stripe-js', () => ( {
	Elements: ( { children } ) => <>{ children }</>,
} ) );

jest.mock( '../payment-processor', () => () => <div>processor</div> );

jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		// The real notice renders a Dismiss button unless told not to.
		StoreNotice: ( { children, isDismissible = true } ) => (
			<div role="alert">
				{ children }
				{ isDismissible && <button>Dismiss</button> }
			</div>
		),
	} ),
	{ virtual: true }
);

const UNAVAILABLE_COPY =
	"This payment method isn't available right now. " +
	"The payment form couldn't load, which can happen when an ad blocker or privacy extension is active. " +
	'Please choose another payment method or refresh the page.';

describe( 'PaymentElements when Stripe.js does not load', () => {
	const GATEWAY_ID = 'woocommerce_payments';
	const OTHER_GATEWAY_ID = 'bacs';
	const UPE_METHODS = { card: { gatewayId: GATEWAY_ID } };
	const STRIPE = { elements: jest.fn() };

	let onPaymentSetup;
	let unsubscribePaymentSetup;

	const renderFields = ( activePaymentMethod = GATEWAY_ID ) => {
		const element = getDeferredIntentCreationUPEFields(
			'card',
			UPE_METHODS,
			{},
			''
		);
		const withProps = ( active ) =>
			cloneElement( element, {
				activePaymentMethod: active,
				eventRegistration: { onPaymentSetup },
				emitResponse: { responseTypes: { ERROR: 'error' } },
			} );
		const view = render( withProps( activePaymentMethod ) );
		return {
			...view,
			rerenderFields: () =>
				view.rerender( withProps( activePaymentMethod ) ),
		};
	};

	const latestPaymentSetupCallback = () =>
		onPaymentSetup.mock.calls[ onPaymentSetup.mock.calls.length - 1 ][ 0 ];

	// Blocks shows an observer's error response as its payment error notice.
	const pressPlaceOrder = () => {
		const response = latestPaymentSetupCallback()();
		if ( response?.type === 'error' ) {
			dispatch( 'core/notices' ).createErrorNotice( response.message, {
				id: 'wc-payment-error',
				context: 'wc/checkout/payments',
			} );
		}
	};

	beforeEach( () => {
		jest.useFakeTimers();
		registerFakeNoticesStore();
		unsubscribePaymentSetup = jest.fn();
		onPaymentSetup = jest.fn( () => unsubscribePaymentSetup );
		useStripeForUPE.mockReturnValue( null );
	} );

	afterEach( () => {
		jest.useRealTimers();
		jest.clearAllMocks();
	} );

	it( 'shows the unavailable notice after 5 s without Stripe', () => {
		renderFields();

		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			UNAVAILABLE_COPY
		);
		expect( screen.queryByText( 'processor' ) ).not.toBeInTheDocument();
	} );

	it( 'gives the unavailable notice no Dismiss button, since it removes itself', () => {
		renderFields();

		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect(
			screen.queryByRole( 'button', { name: 'Dismiss' } )
		).not.toBeInTheDocument();
	} );

	it( 'drops the notice when Stripe arrives late', () => {
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect( screen.queryByRole( 'alert' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'processor' ) ).toBeInTheDocument();
	} );

	it( 'tells screen reader users when the payment form loads after the notice', () => {
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect( speak ).toHaveBeenCalledWith(
			'The payment form has loaded.',
			'polite'
		);
	} );

	it( 'clears the Place Order error left by the slow load once Stripe arrives', () => {
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );
		pressPlaceOrder();

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toEqual( [] );
	} );

	it( 'clears the Place Order error from an early press when Stripe arrives within 5 s', () => {
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 1000 );
		} );
		pressPlaceOrder();

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toEqual( [] );
	} );

	it( "leaves another observer's error from a later press alone when Stripe arrives", () => {
		const { rerenderFields } = renderFields();
		pressPlaceOrder();
		// On the next press, Blocks clears its payment error, and an observer
		// that runs before ours refuses, so ours never runs.
		dispatch( 'core/notices' ).removeNotice(
			'wc-payment-error',
			'wc/checkout/payments'
		);
		dispatch( 'core/notices' ).createErrorNotice(
			'Please accept the gift card terms.',
			{
				id: 'wc-payment-error',
				context: 'wc/checkout/payments',
			}
		);

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toEqual( [
			{
				status: 'error',
				content: 'Please accept the gift card terms.',
				id: 'wc-payment-error',
				context: 'wc/checkout/payments',
			},
		] );
	} );

	it( 'leaves a payment error it did not cause alone when Stripe arrives', () => {
		const { rerenderFields } = renderFields();
		dispatch( 'core/notices' ).createErrorNotice(
			'Your card was declined.',
			{
				id: 'wc-payment-error',
				context: 'wc/checkout/payments',
			}
		);

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toHaveLength( 1 );
	} );

	it( "leaves another payment method's Place Order error alone when Stripe arrives", () => {
		const { rerenderFields } = renderFields( OTHER_GATEWAY_ID );
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );
		dispatch( 'core/notices' ).createErrorNotice( 'Bank error', {
			id: 'wc-payment-error',
			context: 'wc/checkout/payments',
		} );

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toHaveLength( 1 );
	} );

	it( 'announces nothing when Stripe arrives before the notice', () => {
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 1000 );
		} );

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'mounts the fields after a late load even with no cached appearance', () => {
		getCachedAppearance.mockReturnValueOnce( null );
		getAppearance.mockReturnValue( { theme: 'stripe' } );
		const { rerenderFields } = renderFields();
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect( screen.getByText( 'processor' ) ).toBeInTheDocument();
	} );

	it( 'asks the shopper to wait while Stripe is still within its normal load time', () => {
		renderFields( GATEWAY_ID );

		expect( latestPaymentSetupCallback()() ).toEqual( {
			type: 'error',
			message:
				'The payment details are still loading. Please try again in a moment.',
		} );
	} );

	it( 'blocks Place Order with the unavailable copy once Stripe is slow', () => {
		renderFields( GATEWAY_ID );
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect( latestPaymentSetupCallback()() ).toEqual( {
			type: 'error',
			message: UNAVAILABLE_COPY,
		} );
	} );

	it( 'leaves other payment methods alone while Stripe is missing', () => {
		renderFields( OTHER_GATEWAY_ID );

		expect( latestPaymentSetupCallback()() ).toBeUndefined();
	} );

	it( 'stops guarding Place Order once Stripe is there', () => {
		const { rerenderFields } = renderFields();
		const registrationsBeforeStripe = onPaymentSetup.mock.calls.length;

		useStripeForUPE.mockReturnValue( STRIPE );
		rerenderFields();

		expect( unsubscribePaymentSetup ).toHaveBeenCalledTimes( 1 );
		expect( onPaymentSetup ).toHaveBeenCalledTimes(
			registrationsBeforeStripe
		);
	} );
} );
