/**
 * External dependencies
 */
import { useCallback, useEffect, useState } from 'react';

/**
 * Internal dependencies
 */
import { registerPlaceOrderCheck } from './guard-place-order';

interface PlaceOrderCheckOptions {
	/** Whether the component registers the observer. Turning it off drops the check. */
	isEnabled?: boolean;
	/** Whether the check only refuses the press until Stripe.js loads. */
	waitsForStripeJs?: boolean;
}

/**
 * Tells the Place Order guard about a WooPayments Place Order check once Blocks
 * has taken up the check's onPaymentSetup observer.
 *
 * Blocks keeps the observers in state and only hands them to the emitter in an
 * effect once its provider re-renders. Registering the check in the same
 * effect as the observer lets the guard go a render early, and a press in that
 * render submits without the observer. The state this hook sets where the
 * observer is registered is batched with Blocks' update, so the check
 * registers in the commit where Blocks takes up the observer, in the same pass
 * as Blocks' effect and before the next press.
 *
 * @param gatewayId The gateway ID of the method the check is for.
 * @param options   See PlaceOrderCheckOptions.
 * @return Call it right after registering the observer.
 */
export const usePlaceOrderCheck = (
	gatewayId: string,
	{ isEnabled = true, waitsForStripeJs = false }: PlaceOrderCheckOptions = {}
): ( () => void ) => {
	const [ hasObserver, setHasObserver ] = useState( false );
	// Once turned off, wait for the observer to be registered again, or turning
	// it back on would tell the guard before Blocks takes up the new observer.
	// useStripeJsLoadGuard never turns it back on, but the option allows it.
	if ( ! isEnabled && hasObserver ) {
		setHasObserver( false );
	}
	const isInPlace = isEnabled && hasObserver;

	// Marking again as the observer's effect re-runs keeps the same state, so
	// it commits nothing and doesn't re-register the check.
	const markObserverRegistered = useCallback(
		() => setHasObserver( true ),
		[]
	);

	useEffect( () => {
		if ( ! isInPlace ) {
			return;
		}
		return registerPlaceOrderCheck( gatewayId, { waitsForStripeJs } );
	}, [ isInPlace, gatewayId, waitsForStripeJs ] );

	return markObserverRegistered;
};
