/** @format */
/**
 * External dependencies
 */
import React, { useState } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import SettingsSection from '../settings-section';
import LoadableSettingsSection from '../loadable-settings-section';
import ErrorBoundary from '../../components/error-boundary';
import {
	useGetAvailablePaymentMethodIds,
	useManualCapture,
} from 'wcpay/data/settings';
import CardBody from 'wcpay/settings/card-body';
import PaymentMethodsList from '../payment-methods-list';
import methodsConfiguration from 'wcpay/payment-methods-map';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import BannerNotice from 'wcpay/components/banner-notice';

const PaymentMethodsDescription = () => (
	<>
		<h2>
			{ __( 'Payments accepted on checkout', 'woocommerce-payments' ) }
		</h2>
		<p>
			{ __(
				'Add and edit payments available to customers at checkout. ' +
					'Based on their device type, location, and purchase history, ' +
					'your customers will only see the most relevant payment methods.',
				'woocommerce-payments'
			) }
		</p>
	</>
);

const PaymentMethodsContent = () => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();
	const [ isNoticeDismissed, setIsNoticeDismissed ] = useState( false );

	const availableNonBuyNowPayLaterMethodIds = availablePaymentMethodIds
		.filter(
			( id ) =>
				methodsConfiguration[ id ] &&
				! methodsConfiguration[ id ].allows_pay_later &&
				// methods displayed in the Express Checkout section
				PAYMENT_METHOD_IDS.AMAZON_PAY !== id &&
				PAYMENT_METHOD_IDS.LINK !== id &&
				PAYMENT_METHOD_IDS.APPLE_PAY !== id &&
				PAYMENT_METHOD_IDS.GOOGLE_PAY !== id
		)
		.reduce( ( acc, methodId ) => {
			// Ensuring that card is at the top of the list
			if ( methodId === PAYMENT_METHOD_IDS.CARD ) {
				return [ methodId, ...acc ];
			}

			return [ ...acc, methodId ];
		}, [] );

	return (
		<>
			{ isManualCaptureEnabled && ! isNoticeDismissed && (
				<BannerNotice
					status="warning"
					isDismissible={ true }
					icon={ true }
					className="manual-capture-notice"
					onRemove={ () => setIsNoticeDismissed( true ) }
				>
					{ __(
						'Manual capture is enabled, so any payment methods that ' +
							"don't support it have been automatically disabled.",
						'woocommerce-payments'
					) }
				</BannerNotice>
			) }
			<PaymentMethodsList
				methodIds={ availableNonBuyNowPayLaterMethodIds }
			/>
		</>
	);
};

export const PaymentMethodsControl = () => (
	<LoadableSettingsSection numLines={ 60 }>
		<ErrorBoundary>
			<div className="payment-methods">
				<PaymentMethodsContent />
			</div>
		</ErrorBoundary>
	</LoadableSettingsSection>
);

const PaymentMethodsSection = () => (
	<SettingsSection
		description={ PaymentMethodsDescription }
		id="payment-methods"
	>
		<LoadableSettingsSection numLines={ 60 }>
			<ErrorBoundary>
				<Card className="payment-methods">
					<CardBody size={ null }>
						<div className="payment-methods__header">
							<h3 className="payment-methods__heading">
								{ __(
									'Payment methods',
									'woocommerce-payments'
								) }
							</h3>
						</div>
						<PaymentMethodsContent />
					</CardBody>
				</Card>
			</ErrorBoundary>
		</LoadableSettingsSection>
	</SettingsSection>
);

export default PaymentMethodsSection;
