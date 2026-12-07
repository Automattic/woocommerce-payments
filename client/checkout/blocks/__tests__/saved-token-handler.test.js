/**
 * External dependencies
 */
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { SavedTokenHandler } from '../saved-token-handler';
import { registerPlaceOrderCheck } from '../guard-place-order';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn( () => ( {} ) ),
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
			'woocommerce_payments'
		);
		expect( onPaymentSetup.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			registerPlaceOrderCheck.mock.invocationCallOrder[ 0 ]
		);

		unmount();

		expect( unregisterCheck ).toHaveBeenCalledTimes( 1 );
		expect( removeObserver ).toHaveBeenCalledTimes( 1 );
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
