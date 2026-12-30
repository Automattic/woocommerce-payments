/**
 * External dependencies
 */
import { render } from '@testing-library/react';
import { createFakePaymentEvents } from 'jest-utils/fake-payment-events';

/**
 * Internal dependencies
 */
import { SavedTokenHandler } from '../saved-token-handler';
import { registerPlaceOrderCheck } from '../guard-place-order';

// Like the real store, the same payment method data on every render.
const mockPaymentMethodData = {};
jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useSelect: jest.fn( () => mockPaymentMethodData ),
	} )
);

jest.mock( '../guard-place-order', () => ( {
	registerPlaceOrderCheck: jest.fn(),
} ) );

const ERROR_MESSAGE = 'Error: Amount must be no more than $999,999.99';
const GATEWAY_ID = 'woocommerce_payments';

describe( 'SavedTokenHandler', () => {
	let unregisterCheck;

	beforeEach( () => {
		unregisterCheck = jest.fn();
		registerPlaceOrderCheck.mockReset().mockReturnValue( unregisterCheck );
	} );

	it( 'takes its check back from the Place Order guard when it unmounts', () => {
		const removeObserver = jest.fn();
		const onPaymentSetup = jest.fn( () => removeObserver );

		const { unmount } = render(
			<SavedTokenHandler
				api={ {} }
				gatewayId={ GATEWAY_ID }
				eventRegistration={ {
					onPaymentSetup,
					onCheckoutSuccess: jest.fn(),
					onCheckoutFail: jest.fn(),
				} }
				emitResponse={ {} }
			/>
		);

		unmount();

		expect( unregisterCheck ).toHaveBeenCalledTimes( 1 );
		expect( removeObserver ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tells the Place Order guard only once Blocks takes up the fraud prevention token observer', () => {
		const { PaymentEvents, getCommittedObservers } =
			createFakePaymentEvents();
		let committedObserversAtRegistration;
		registerPlaceOrderCheck.mockImplementation( () => {
			committedObserversAtRegistration = getCommittedObservers().length;
			return unregisterCheck;
		} );

		render(
			<PaymentEvents>
				{ ( onPaymentSetup ) => (
					<SavedTokenHandler
						api={ {} }
						gatewayId={ GATEWAY_ID }
						eventRegistration={ {
							onPaymentSetup,
							onCheckoutSuccess: jest.fn(),
							onCheckoutFail: jest.fn(),
						} }
						emitResponse={ {} }
					/>
				) }
			</PaymentEvents>
		);

		expect( registerPlaceOrderCheck ).toHaveBeenCalledTimes( 1 );
		expect( registerPlaceOrderCheck ).toHaveBeenCalledWith( GATEWAY_ID, {
			waitsForStripeJs: false,
		} );
		expect( committedObserversAtRegistration ).toBe( 1 );
	} );

	it( 'shows the server error message when the saved card payment fails', () => {
		const onCheckoutFail = jest.fn();

		render(
			<SavedTokenHandler
				api={ {} }
				eventRegistration={ {
					onPaymentSetup: jest.fn( () => () => {} ),
					onCheckoutSuccess: jest.fn(),
					onCheckoutFail,
				} }
				emitResponse={ {
					noticeContexts: { PAYMENTS: 'wc/payment-area' },
				} }
			/>
		);

		expect( onCheckoutFail ).toHaveBeenCalledTimes( 1 );

		const failHandler = onCheckoutFail.mock.calls[ 0 ][ 0 ];

		const response = failHandler( {
			processingResponse: {
				paymentDetails: { errorMessage: ERROR_MESSAGE },
			},
		} );

		expect( response ).toEqual( {
			type: 'failure',
			message: 'Error: Amount must be no more than $999,999.99',
			messageContext: 'wc/payment-area',
		} );
	} );
} );
