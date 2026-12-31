/** @format */

/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import './style.scss';
import { useEnabledPaymentMethodIds } from 'wcpay/data/settings';
import PaymentMethod from './payment-method';
import methodsConfiguration from '../../payment-methods-map';
import ConfirmPaymentMethodActivationModal from './activation-modal';
import {
	isPaymentMethodLocked,
	usePaymentMethodActivation,
} from './payment-method-data';

const PaymentMethodsList = ( { methodIds } ) => {
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const {
		activationModalParams,
		closeActivationModal,
		completeActivation,
		handleCheckClick,
		handleUncheckClick,
	} = usePaymentMethodActivation();

	const availableMethods = methodIds.map(
		( methodId ) => methodsConfiguration[ methodId ]
	);

	return (
		<>
			<ul className="payment-methods-list payment-methods__available-methods">
				{ availableMethods.map(
					( { id, label, icon: Icon, description } ) => (
						<PaymentMethod
							id={ id }
							key={ id }
							label={ label }
							description={ description }
							// The card payment method is required and it can't be disabled/unchecked.
							locked={ isPaymentMethodLocked(
								id,
								enabledMethodIds
							) }
							Icon={ Icon }
							onUncheckClick={ () => {
								handleUncheckClick( id );
							} }
							onCheckClick={ () => {
								handleCheckClick( id );
							} }
						/>
					)
				) }
			</ul>

			{ activationModalParams && (
				<ConfirmPaymentMethodActivationModal
					onClose={ closeActivationModal }
					onConfirmClose={ () => {
						completeActivation( activationModalParams.id );
					} }
					requirements={ activationModalParams.requirements }
					paymentMethod={ activationModalParams.id }
				/>
			) }
		</>
	);
};

export default PaymentMethodsList;
