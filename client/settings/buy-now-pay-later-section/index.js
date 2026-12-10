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

/** The IDs of the available buy now, pay later payment methods. */
export const useBuyNowPayLaterMethodIds = () =>
	useGetAvailablePaymentMethodIds().filter(
		( id ) => methodsConfiguration[ id ]?.allows_pay_later
	);

/** The buy now, pay later methods, after `children`. Callers render it only when there are methods. */
export const BuyNowPayLaterControl = ( { methodIds, children } ) => {
	return (
		<>
			{ children }
			<LoadableSettingsSection numLines={ 30 }>
				<ErrorBoundary>
					<div className="payment-methods">
						<PaymentMethodsList methodIds={ methodIds } />
					</div>
				</ErrorBoundary>
			</LoadableSettingsSection>
		</>
	);
};

const BuyNowPayLaterSection = () => {
	const methodIds = useBuyNowPayLaterMethodIds();
	if ( methodIds.length === 0 ) {
		return null;
	}
	return (
		<SettingsSection
			description={ BuyNowPayLaterMethodsDescription }
			id="buy-now-pay-later-methods"
		>
			<Card className="payment-methods">
				<CardBody size={ null }>
					<BuyNowPayLaterControl methodIds={ methodIds } />
				</CardBody>
			</Card>
		</SettingsSection>
	);
};

export default BuyNowPayLaterSection;
