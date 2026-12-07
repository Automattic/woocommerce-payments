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
jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn( () => mockPaymentMethodData ),
} ) );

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

	it( 'tells the Place Order guard once the fraud prevention token observer is in place', () => {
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

		expect( registerPlaceOrderCheck ).toHaveBeenCalledWith(
			'woocommerce_payments',
			{ waitsForStripeJs: false }
		);
		expect( onPaymentSetup.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			registerPlaceOrderCheck.mock.invocationCallOrder[ 0 ]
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
