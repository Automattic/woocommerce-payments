/** @format */

/**
 * External dependencies
 */
import { apiFetch } from '@wordpress/data-controls';
import { controls } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	submitCancelAuthorization,
	submitCaptureAuthorization,
} from '../actions';
import authorizationsFixture from './authorizations.fixture.json';

declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		connect: {
			country: string;
		};
		currencyData: {
			[ key: string ]: {
				code: string;
				symbol: string;
				symbolPosition: string;
				thousandSeparator: string;
				decimalSeparator: string;
				precision: number;
			};
		};
	};
};

const expectRejectedRequest = (
	generator: Generator,
	operation: 'capture' | 'cancel',
	paymentIntentId: string,
	orderId: number,
	apiError: object,
	expectedMessage: string
) => {
	expect( generator.next().value ).toStrictEqual(
		controls.dispatch(
			'wc/payments/authorizations',
			'startResolution',
			'getAuthorization',
			[ paymentIntentId ]
		)
	);
	expect( generator.next().value ).toStrictEqual(
		controls.dispatch(
			'wc/payments/authorizations',
			'setIsRequestingAuthorization',
			true
		)
	);
	expect( generator.next() ).toStrictEqual( {
		done: false,
		value: apiFetch( {
			path: `/wc/v3/payments/orders/${ orderId }/${ operation }_authorization`,
			method: 'post',
			data: { payment_intent_id: paymentIntentId },
		} ),
	} );

	expect( generator.throw( apiError ).value ).toStrictEqual(
		controls.dispatch(
			'core/notices',
			'createErrorNotice',
			expectedMessage
		)
	);
	expect( generator.next().value ).toStrictEqual(
		controls.dispatch(
			'wc/payments/authorizations',
			'finishResolution',
			'getAuthorization',
			[ paymentIntentId ]
		)
	);
	expect( generator.next().value ).toStrictEqual(
		controls.dispatch(
			'wc/payments/authorizations',
			'setIsRequestingAuthorization',
			false
		)
	);
	expect( generator.next().done ).toBe( true );
};

describe( 'Authorizations actions', () => {
	describe( 'submitCaptureAuthorization', () => {
		const {
			order_id: mockOrderId,
			payment_intent_id: mockPaymentIntentId,
		} = authorizationsFixture[ 0 ];

		test( 'should capture authorization and show success notice.', () => {
			const generator = submitCaptureAuthorization(
				mockPaymentIntentId,
				mockOrderId
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'startResolution',
					'getAuthorization',
					[ mockPaymentIntentId ]
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'setIsRequestingAuthorization',
					true
				)
			);

			expect( generator.next().value ).toEqual(
				apiFetch( {
					path: `/wc/v3/payments/orders/${ mockOrderId }/capture_authorization`,
					method: 'post',
					data: {
						payment_intent_id: mockPaymentIntentId,
					},
				} )
			);

			expect(
				generator.next( {
					id: 'pi_capture_response',
					status: 'succeeded',
				} ).value
			).toStrictEqual( {
				type: 'SET_AUTHORIZATION',
				data: {
					payment_intent_id: 'pi_capture_response',
					captured: true,
				},
			} );

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'invalidateResolutionForStoreSelector',
					'getAuthorizations'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'invalidateResolutionForStoreSelector',
					'getAuthorizationsSummary'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/transactions',
					'invalidateResolutionForStoreSelector',
					'getFraudOutcomeTransactions'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/transactions',
					'invalidateResolutionForStoreSelector',
					'getFraudOutcomeTransactionsSummary'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/timeline',
					'invalidateResolutionForStoreSelector',
					'getTimeline'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/paymentIntents',
					'invalidateResolutionForStoreSelector',
					'getPaymentIntent'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/transactions',
					'invalidateResolutionForStoreSelector',
					'getTransactions'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'core/notices',
					'createSuccessNotice',
					'Payment for order #254 captured successfully.'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'finishResolution',
					'getAuthorization',
					[ mockPaymentIntentId ]
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'setIsRequestingAuthorization',
					false
				)
			);

			expect( generator.next().done ).toStrictEqual( true );
		} );

		test.each( [
			{
				name: 'without error data',
				error: { code: 'error' },
				message:
					'Unable to process the payment. Please try again later.',
			},
			{
				name: 'for an already refunded order',
				error: {
					code: 'wcpay_refunded_order_uncapturable',
					message:
						'Payment cannot be captured for partially or fully refunded orders.',
					data: { status: 400 },
				},
				message:
					'Payment cannot be processed for partially or fully refunded orders.',
			},
			{
				name: 'when minimum amount details are missing',
				error: {
					code: 'wcpay_capture_error',
					data: { status: 400, error_type: 'amount_too_small' },
				},
				message: 'The payment amount is too small to be processed.',
			},
			{
				name: 'for an unknown code with an HTTP status',
				error: { code: 'unknown_error', data: { status: 500 } },
				message:
					'Unable to process the payment. Please try again later.',
			},
		] )(
			'reports a rejected capture $name and clears loading',
			( { error, message } ) => {
				expectRejectedRequest(
					submitCaptureAuthorization( 'pi_123', 123 ),
					'capture',
					'pi_123',
					123,
					error,
					`There has been an error capturing the payment for order #123. ${ message }`
				);
			}
		);

		it( 'reports the formatted minimum amount after a rejected capture', () => {
			const settings = jest.replaceProperty( global, 'wcpaySettings', {
				zeroDecimalCurrencies: [],
				connect: { country: 'US' },
				currencyData: {
					USD: {
						code: 'USD',
						symbol: '$',
						symbolPosition: 'left',
						thousandSeparator: ',',
						decimalSeparator: '.',
						precision: 2,
					},
				},
			} );

			try {
				expectRejectedRequest(
					submitCaptureAuthorization( 'pi_123', 123 ),
					'capture',
					'pi_123',
					123,
					{
						code: 'wcpay_capture_error',
						data: {
							status: 400,
							extra_details: {
								minimum_amount: 50,
								minimum_amount_currency: 'USD',
							},
							error_type: 'amount_too_small',
						},
					},
					'There has been an error capturing the payment for order #123. The minimum amount that can be processed is $0.50 USD.'
				);
			} finally {
				settings.restore();
			}
		} );
	} );

	describe( 'submitCancelAuthorization', () => {
		const {
			order_id: mockOrderId,
			payment_intent_id: mockPaymentIntentId,
		} = authorizationsFixture[ 0 ];

		test( 'should cancel authorization and show success notice.', () => {
			const generator = submitCancelAuthorization(
				mockPaymentIntentId,
				mockOrderId
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'startResolution',
					'getAuthorization',
					[ mockPaymentIntentId ]
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'setIsRequestingAuthorization',
					true
				)
			);

			expect( generator.next().value ).toEqual(
				apiFetch( {
					path: `/wc/v3/payments/orders/${ mockOrderId }/cancel_authorization`,
					method: 'post',
					data: {
						payment_intent_id: mockPaymentIntentId,
					},
				} )
			);

			expect(
				generator.next( {
					id: 'pi_cancel_response',
					status: 'canceled',
				} ).value
			).toStrictEqual( {
				type: 'SET_AUTHORIZATION',
				data: {
					payment_intent_id: 'pi_cancel_response',
					captured: false,
				},
			} );

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'invalidateResolutionForStoreSelector',
					'getAuthorizations'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'invalidateResolutionForStoreSelector',
					'getAuthorizationsSummary'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/transactions',
					'invalidateResolutionForStoreSelector',
					'getFraudOutcomeTransactions'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/transactions',
					'invalidateResolutionForStoreSelector',
					'getFraudOutcomeTransactionsSummary'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/timeline',
					'invalidateResolutionForStoreSelector',
					'getTimeline'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/paymentIntents',
					'invalidateResolutionForStoreSelector',
					'getPaymentIntent'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'core/notices',
					'createSuccessNotice',
					'Payment for order #254 canceled successfully.'
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'finishResolution',
					'getAuthorization',
					[ mockPaymentIntentId ]
				)
			);

			expect( generator.next().value ).toEqual(
				controls.dispatch(
					'wc/payments/authorizations',
					'setIsRequestingAuthorization',
					false
				)
			);

			expect( generator.next().done ).toStrictEqual( true );
		} );

		test.each( [
			{
				name: 'without error data',
				error: { code: 'error' },
				message:
					'Unable to process the payment. Please try again later.',
			},
			{
				name: 'for a payment in an ineligible state',
				error: {
					code: 'wcpay_payment_uncapturable',
					message: 'The payment cannot be canceled at this time.',
					data: { status: 400 },
				},
				message:
					'This payment cannot be processed in its current state.',
			},
			{
				name: 'for an unknown code with an HTTP status',
				error: { code: 'unknown_error', data: { status: 500 } },
				message:
					'Unable to process the payment. Please try again later.',
			},
		] )(
			'reports a rejected cancellation $name and clears loading',
			( { error, message } ) => {
				expectRejectedRequest(
					submitCancelAuthorization( 'pi_123', 123 ),
					'cancel',
					'pi_123',
					123,
					error,
					`There has been an error canceling the payment for order #123. ${ message }`
				);
			}
		);
	} );
} );
