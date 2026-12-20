/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { ExternalLink } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import PaymentMethodsList from '../payment-methods-list';
import {
	filterBuyNowPayLaterMethodIds,
	getPaymentMethodsSectionCopy,
} from '../payment-methods-list/payment-method-data';
import SettingsSection from '../settings-section';
import LoadableSettingsSection from '../loadable-settings-section';
import ErrorBoundary from '../../components/error-boundary';
import { useGetAvailablePaymentMethodIds } from 'wcpay/data/settings';
import CardBody from 'wcpay/settings/card-body';

export const BuyNowPayLaterMethodsDescription = () => {
	const copy = getPaymentMethodsSectionCopy();

	return (
		<>
			<h2>{ copy.buyNowPayLaterTitle }</h2>
			<p>{ copy.buyNowPayLaterDescription }</p>

			<ExternalLink href={ copy.buyNowPayLaterDocsUrl }>
				{ copy.learnMoreLabel }
			</ExternalLink>
		</>
	);
};

/** The IDs of the available buy now, pay later payment methods. */
export const useBuyNowPayLaterMethodIds = () =>
	filterBuyNowPayLaterMethodIds( useGetAvailablePaymentMethodIds() );

/** The list of buy now, pay later methods. Callers render it only when there are methods. */
export const BuyNowPayLaterControl = ( { methodIds } ) => {
	return (
		<LoadableSettingsSection numLines={ 30 }>
			<ErrorBoundary>
				<div className="payment-methods">
					<PaymentMethodsList methodIds={ methodIds } />
				</div>
			</ErrorBoundary>
		</LoadableSettingsSection>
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
