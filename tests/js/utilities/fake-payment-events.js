/**
 * External dependencies
 */
import { useCallback, useLayoutEffect, useReducer } from 'react';

const observersReducer = ( observers, { type, observer } ) =>
	type === 'add'
		? [ ...observers, observer ]
		: observers.filter( ( current ) => current !== observer );

/**
 * A stand-in for the part of Blocks' PaymentEventsProvider that keeps the
 * onPaymentSetup observers. Like Blocks, it holds them in reducer state, so an
 * observer registered in an effect only reaches the provider in a later
 * commit. Blocks hands them to the emitter in a passive effect of that commit,
 * which runs in the same pass as the commit's other effects, before the
 * browser handles another press. So an observer counts as in use once the
 * provider has committed it.
 *
 * @return {{ PaymentEvents: Function, getCommittedObservers: Function }}
 * Render PaymentEvents with a function child that gets onPaymentSetup, and
 * read the observers Blocks has taken up with getCommittedObservers.
 */
export const createFakePaymentEvents = () => {
	let committedObservers = [];

	const PaymentEvents = ( { children } ) => {
		const [ observers, dispatchObservers ] = useReducer(
			observersReducer,
			[]
		);

		// Runs as the commit lands, before any of its passive effects.
		useLayoutEffect( () => {
			committedObservers = observers;
		}, [ observers ] );

		const onPaymentSetup = useCallback( ( observer ) => {
			dispatchObservers( { type: 'add', observer } );
			return () => dispatchObservers( { type: 'remove', observer } );
		}, [] );

		return children( onPaymentSetup );
	};

	return {
		PaymentEvents,
		getCommittedObservers: () => committedObservers,
	};
};
