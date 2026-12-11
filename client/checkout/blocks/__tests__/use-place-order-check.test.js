/**
 * External dependencies
 */
import { useEffect } from 'react';
import { render } from '@testing-library/react';
import { createFakePaymentEvents } from 'jest-utils/fake-payment-events';

/**
 * Internal dependencies
 */
import { usePlaceOrderCheck } from '../use-place-order-check';
import { registerPlaceOrderCheck } from '../guard-place-order';

jest.mock( '../guard-place-order', () => ( {
	registerPlaceOrderCheck: jest.fn(),
} ) );

const GATEWAY_ID = 'woocommerce_payments';

// Registers an observer the way the hook's callers do, and re-registers it
// whenever `observerVersion` or `isEnabled` changes.
const Fields = ( { onPaymentSetup, isEnabled, observerVersion } ) => {
	const markObserverRegistered = usePlaceOrderCheck( GATEWAY_ID, {
		isEnabled,
	} );
	useEffect( () => {
		if ( ! isEnabled ) {
			return;
		}
		const removeObserver = onPaymentSetup( () => observerVersion );
		markObserverRegistered();
		return removeObserver;
	}, [ onPaymentSetup, isEnabled, observerVersion, markObserverRegistered ] );
	return null;
};

describe( 'usePlaceOrderCheck', () => {
	let PaymentEvents;
	let committedObserversAtRegistration;
	let unregisterCheck;

	const renderFields = ( props ) => (
		<PaymentEvents>
			{ ( onPaymentSetup ) => (
				<Fields onPaymentSetup={ onPaymentSetup } { ...props } />
			) }
		</PaymentEvents>
	);

	beforeEach( () => {
		let getCommittedObservers;
		( { PaymentEvents, getCommittedObservers } =
			createFakePaymentEvents() );
		committedObserversAtRegistration = [];
		unregisterCheck = jest.fn();
		registerPlaceOrderCheck.mockReset();
		registerPlaceOrderCheck.mockImplementation( () => {
			committedObserversAtRegistration.push(
				getCommittedObservers().length
			);
			return unregisterCheck;
		} );
	} );

	it( 'keeps the check registered when the observer is registered again', () => {
		const { rerender } = render(
			renderFields( { isEnabled: true, observerVersion: 1 } )
		);

		rerender( renderFields( { isEnabled: true, observerVersion: 2 } ) );

		expect( committedObserversAtRegistration ).toEqual( [ 1 ] );
		expect( unregisterCheck ).not.toHaveBeenCalled();
	} );

	it( 'drops the check when turned off', () => {
		const { rerender } = render(
			renderFields( { isEnabled: true, observerVersion: 1 } )
		);

		rerender( renderFields( { isEnabled: false, observerVersion: 1 } ) );

		expect( unregisterCheck ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'tells the guard again only once Blocks takes up the new observer when turned back on', () => {
		const { rerender } = render(
			renderFields( { isEnabled: true, observerVersion: 1 } )
		);
		rerender( renderFields( { isEnabled: false, observerVersion: 1 } ) );

		rerender( renderFields( { isEnabled: true, observerVersion: 1 } ) );

		expect( committedObserversAtRegistration ).toEqual( [ 1, 1 ] );
	} );

	it( 'takes the check back when unmounted', () => {
		const { unmount } = render(
			renderFields( { isEnabled: true, observerVersion: 1 } )
		);

		unmount();

		expect( unregisterCheck ).toHaveBeenCalledTimes( 1 );
	} );
} );
