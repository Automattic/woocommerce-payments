/**
 * External dependencies
 */
import { useEffect, useState } from 'react';

export function useStripeAsync( api, forceAccountRequest = false ) {
	const [ stripe, setStripe ] = useState( null );

	useEffect( () => {
		( async () => {
			const initializedStripe =
				await api.getStripe( forceAccountRequest );
			setStripe( initializedStripe );
		} )();
	}, [ api, forceAccountRequest ] );

	return stripe;
}

export function useStripeForUPE( api, paymentMethodId ) {
	const [ stripe, setStripe ] = useState( null );

	useEffect( () => {
		( async () => {
			try {
				const stripeForUPE =
					await api.getStripeForUPE( paymentMethodId );
				setStripe( stripeForUPE );
			} catch ( error ) {
				// The shopper sees the unavailable notice; this is for debugging.
				// eslint-disable-next-line no-console
				console.error( error );
			}
		} )();
	}, [ api, paymentMethodId ] );

	return stripe;
}
