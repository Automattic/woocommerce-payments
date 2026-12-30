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
import {
	filterCheckoutMethodIds,
	getPaymentMethodsSectionCopy,
} from '../payment-methods-list/payment-method-data';
import BannerNotice from 'wcpay/components/banner-notice';

const PaymentMethodsDescription = () => {
	const copy = getPaymentMethodsSectionCopy();

	return (
		<>
			<h2>{ copy.checkoutTitle }</h2>
			<p>{ copy.checkoutDescription }</p>
		</>
	);
};

const PaymentMethodsContent = () => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();
	const [ isNoticeDismissed, setIsNoticeDismissed ] = useState( false );
	const copy = getPaymentMethodsSectionCopy();

	const availableNonBuyNowPayLaterMethodIds = filterCheckoutMethodIds(
		availablePaymentMethodIds
	);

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
					{ copy.manualCaptureNotice }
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
