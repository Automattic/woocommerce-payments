/**
 * Internal dependencies
 */
import { useEffect } from 'react';
import { usePaymentCompleteHandler, usePaymentFailHandler } from './hooks';
import { useSelect } from '@wordpress/data';
import { usePlaceOrderCheck } from './use-place-order-check';

export const SavedTokenHandler = ( {
	api,
	gatewayId,
	eventRegistration: { onPaymentSetup, onCheckoutSuccess, onCheckoutFail },
	emitResponse,
} ) => {
	const paymentMethodData = useSelect( ( select ) => {
		const store = select( 'wc/store/payment' );
		return store.getPaymentMethodData();
	} );
	const markCheckObserverRegistered = usePlaceOrderCheck( gatewayId );

	useEffect( () => {
		const removeObserver = onPaymentSetup( () => {
			const fraudPreventionToken = window.wcpayFraudPreventionToken;

			return {
				type: 'success',
				meta: {
					paymentMethodData: {
						...paymentMethodData,
						'wcpay-fraud-prevention-token':
							fraudPreventionToken ?? '',
					},
				},
			};
		} );
		// Without the observer above, the order would go out with no fraud
		// prevention token, so the Place Order guard holds until it's there.
		markCheckObserverRegistered();
		return removeObserver;
	}, [ onPaymentSetup, paymentMethodData, markCheckObserverRegistered ] );

	// Once the server has completed payment processing, confirm the intent of necessary.
	usePaymentCompleteHandler(
		api,
		onCheckoutSuccess,
		emitResponse,
		false // No need to save a payment that has already been saved.
	);

	usePaymentFailHandler( onCheckoutFail, emitResponse );

	return <></>;
};
