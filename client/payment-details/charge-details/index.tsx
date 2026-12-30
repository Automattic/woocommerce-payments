/**
 * External dependencies
 */
import React, { useEffect } from 'react';
import { getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import PaymentDetails from '../payment-details';
import {
	PaymentChargeDetailsProps,
	PaymentChargeDetailsResponse,
	isCharge,
	isPaymentIntent,
} from '../types';
import {
	getIsChargeId,
	usePaymentIntentWithChargeFallback,
} from 'wcpay/data/payment-intents';
import { PaymentIntent } from '../../types/payment-intents';
import { Charge } from '../../types/charges';
import { getAdminUrl } from '../../utils';
import { getUnchargedPayment } from '../utils/get-uncharged-payment';

const PaymentChargeDetails: React.FC< PaymentChargeDetailsProps > = ( {
	id,
} ) => {
	const {
		data,
		error,
		isLoading: isLoadingData,
	} = usePaymentIntentWithChargeFallback(
		id
	) as PaymentChargeDetailsResponse;

	const paymentIntent = isPaymentIntent( data )
		? data
		: ( {} as PaymentIntent );

	const isChargeId = getIsChargeId( id );
	const redirectId =
		isChargeId && isCharge( data ) ? data.payment_intent : null;
	const isLoading = isLoadingData || !! redirectId;

	const charge = isPaymentIntent( data )
		? ( data.charge ?? getUnchargedPayment( data ) )
		: data || ( {} as Charge );
	const metadata = isPaymentIntent( data ) ? data.metadata : {};

	useEffect( () => {
		if ( redirectId ) {
			const url = getAdminUrl( {
				page: 'wc-admin',
				path: '/payments/transactions/details',
				id: redirectId,
			} );

			getHistory().replace( url );
		}
	}, [ redirectId ] );

	return (
		<PaymentDetails
			id={ id }
			error={ error }
			charge={ charge }
			metadata={ metadata }
			isLoading={ isLoading }
			showTimeline={ ! isChargeId }
			paymentIntent={ paymentIntent }
		/>
	);
};

export default PaymentChargeDetails;
