/** @format **/

/**
 * External dependencies
 */
import { useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import CardBody from '../card-body';
import './style.scss';
import WooPayExpressCheckoutItem from './woopay-item';
import AppleGooglePayExpressCheckoutItem from './apple-google-pay-item';
import LinkExpressCheckoutItem from './link-item';
import AmazonPayExpressCheckoutItem from './amazon-pay-item';
import WCPaySettingsContext from '../wcpay-settings-context';
import { useGetAvailablePaymentMethodIds } from 'wcpay/data/settings';

const ExpressCheckout = () => {
	const {
		featureFlags: { amazonPay: isAmazonPayEligible },
	} = useContext( WCPaySettingsContext );
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();

	return (
		<Card className="express-checkouts">
			<CardBody size={ 0 }>
				<div className="express-checkouts">
					<ul className="express-checkouts-list">
						<WooPayExpressCheckoutItem />
						<AppleGooglePayExpressCheckoutItem />
						<LinkExpressCheckoutItem />
						{ isAmazonPayEligible &&
							availablePaymentMethodIds.includes(
								'amazon_pay'
							) && <AmazonPayExpressCheckoutItem /> }
					</ul>
				</div>
			</CardBody>
		</Card>
	);
};

export default ExpressCheckout;
