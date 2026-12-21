/** @format */

/**
 * External dependencies
 */
import { apiFetch } from '@wordpress/data-controls';
import { controls } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { acceptDispute, updateDispute } from '../actions';

describe( 'acceptDispute action', () => {
	const mockDispute = {
		id: 'dp_mock1',
		reason: 'product_unacceptable',
		status: 'lost',
		payment_intent: 'payment_intent',
	};

	test( 'should close dispute and update state with dispute data', () => {
		const generator = acceptDispute( mockDispute );

		expect( generator.next().value ).toEqual(
			controls.dispatch(
				'wc/payments/disputes',
				'startResolution',
				'getDispute',
				[ 'dp_mock1' ]
			)
		);
		expect( generator.next().value ).toEqual(
			apiFetch( {
				path: '/wc/v3/payments/disputes/dp_mock1/close',
				method: 'post',
			} )
		);
		expect( generator.next( mockDispute ).value ).toEqual(
			updateDispute( mockDispute )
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
				'wc/payments/disputes',
				'finishResolution',
				'getDispute',
				[ 'dp_mock1' ]
			)
		);

		const noticeAction = generator.next().value;
		expect( noticeAction ).toEqual(
			controls.dispatch(
				'core/notices',
				'createSuccessNotice',
				expect.any( String )
			)
		);
		expect( generator.next().done ).toStrictEqual( true );
	} );

	test( 'reports a rejected close request and releases the dispute', () => {
		const generator = acceptDispute( mockDispute );

		expect( generator.next().value ).toStrictEqual(
			controls.dispatch(
				'wc/payments/disputes',
				'startResolution',
				'getDispute',
				[ 'dp_mock1' ]
			)
		);
		expect( generator.next() ).toStrictEqual( {
			done: false,
			value: apiFetch( {
				path: '/wc/v3/payments/disputes/dp_mock1/close',
				method: 'post',
			} ),
		} );
		expect( generator.throw( { code: 'error' } ).value ).toStrictEqual(
			controls.dispatch(
				'core/notices',
				'createErrorNotice',
				'There has been an error accepting the dispute. Please try again later.'
			)
		);
		expect( generator.next().value ).toStrictEqual(
			controls.dispatch(
				'wc/payments/disputes',
				'finishResolution',
				'getDispute',
				[ 'dp_mock1' ]
			)
		);
		expect( generator.next().done ).toBe( true );
	} );

	const traversalId = '../x?y';
	const invalidId = '..';

	test( 'encodes the dispute ID in the close path', () => {
		const generator = acceptDispute( { ...mockDispute, id: traversalId } );

		generator.next();
		expect( generator.next().value ).toEqual(
			apiFetch( {
				path: '/wc/v3/payments/disputes/..%2Fx%3Fy/close',
				method: 'post',
			} )
		);
	} );

	test( 'does not close a dispute with an invalid ID', () => {
		const generator = acceptDispute( { ...mockDispute, id: invalidId } );

		generator.next();
		expect( generator.next().value ).toEqual(
			controls.dispatch(
				'core/notices',
				'createErrorNotice',
				expect.any( String )
			)
		);
		expect( generator.next().value ).toEqual(
			controls.dispatch(
				'wc/payments/disputes',
				'finishResolution',
				'getDispute',
				[ '..' ]
			)
		);
	} );
} );
