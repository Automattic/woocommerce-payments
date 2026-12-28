/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { ExternalLink } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import PaymentMethodsList from '../payment-methods-list';
import SettingsSection from '../settings-section';
import LoadableSettingsSection from '../loadable-settings-section';
import ErrorBoundary from '../../components/error-boundary';
import { useGetAvailablePaymentMethodIds } from 'wcpay/data/settings';
import methodsConfiguration from 'wcpay/payment-methods-map';
import CardBody from 'wcpay/settings/card-body';

export const BuyNowPayLaterMethodsDescription = () => (
	<>
		<h2>{ __( 'Buy now, pay later', 'woocommerce-payments' ) }</h2>
		<p>
			{ __(
				'Boost sales by offering customers additional buying power and flexible payment options.',
				'woocommerce-payments'
			) }
		</p>

		<ExternalLink href="https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/">
			{ __( 'Learn more', 'woocommerce-payments' ) }
		</ExternalLink>
	</>
);

const useAvailableBuyNowPayLaterMethodIds = () => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();

	return availablePaymentMethodIds.filter(
		( id ) => methodsConfiguration[ id ]?.allows_pay_later
	);
};

export const BuyNowPayLaterControl = ( { children } ) => {
	const availableBuyNowPayLaterMethodIds =
		useAvailableBuyNowPayLaterMethodIds();

	if ( availableBuyNowPayLaterMethodIds.length === 0 ) {
		return null;
	}

	return (
		<>
			{ children }
			<LoadableSettingsSection numLines={ 30 }>
				<ErrorBoundary>
					<div className="payment-methods">
						<PaymentMethodsList
							methodIds={ availableBuyNowPayLaterMethodIds }
						/>
					</div>
				</ErrorBoundary>
			</LoadableSettingsSection>
		</>
	);
};

const BuyNowPayLaterSection = () => {
	const availableBuyNowPayLaterMethodIds =
		useAvailableBuyNowPayLaterMethodIds();

	if ( availableBuyNowPayLaterMethodIds.length === 0 ) {
		return null;
	}

	return (
		<SettingsSection
			description={ BuyNowPayLaterMethodsDescription }
			id="buy-now-pay-later-methods"
		>
			<LoadableSettingsSection numLines={ 30 }>
				<ErrorBoundary>
					<Card className="payment-methods">
						<CardBody size={ null }>
							<PaymentMethodsList
								methodIds={ availableBuyNowPayLaterMethodIds }
							/>
						</CardBody>
					</Card>
				</ErrorBoundary>
			</LoadableSettingsSection>
		</SettingsSection>
	);
};

export default BuyNowPayLaterSection;
