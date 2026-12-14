/**
 * External dependencies
 */
import { useCallback, useEffect, useRef } from 'react';
import { createRoot } from 'react-dom/client';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { WoopayExpressCheckoutButton } from './woopay-express-checkout-button';
import { getConfig } from '../../../utils/checkout';
import WCPayAPI from '../../api';
import request from '../../utils/request';
import usePreferredCard from './use-preferred-card';

export const PAYMENT_METHOD_NAME_WOOPAY_EXPRESS_CHECKOUT =
	'woocommerce_payments_woopay_express_checkout';

// Create an API object, which will be used throughout the checkout.
const api = new WCPayAPI(
	{
		publishableKey: getConfig( 'publishableKey' ),
		accountId: getConfig( 'accountId' ),
		forceNetworkSavedCards: getConfig( 'forceNetworkSavedCards' ),
		locale: getConfig( 'locale' ),
	},
	request
);

const WooPayExpressCheckoutButtonContainer = ( { buttonAttributes } ) => {
	const preferredCard = usePreferredCard();

	const rootRef = useRef( null );

	useEffect( () => {
		return () => {
			const root = rootRef.current;
			rootRef.current = null;
			// Defer unmount to avoid race with React's own unmount cycle.
			setTimeout( () => root?.unmount(), 0 );
		};
	}, [] );

	const onRefChange = useCallback( ( node ) => {
		if ( node && ! rootRef.current ) {
			rootRef.current = createRoot( node );
		}
	}, [] );

	useEffect( () => {
		if ( rootRef.current ) {
			rootRef.current.render(
				<WoopayExpressCheckoutButton
					buttonSettings={ getConfig( 'woopayButton' ) }
					api={ api }
					emailSelector="#email"
					buttonAttributes={ buttonAttributes }
					preferredCard={ preferredCard }
				/>
			);
		}
	}, [ buttonAttributes, preferredCard ] );

	return <div ref={ onRefChange } />;
};

const hasConfig = () => typeof wcpayConfig !== 'undefined';

const wooPayExpressCheckoutPaymentMethod = () => ( {
	name: PAYMENT_METHOD_NAME_WOOPAY_EXPRESS_CHECKOUT,
	title: 'WooPayments - WooPay',
	description: __(
		'A one-click, high-converting, secure checkout built for Woo — themed to your brand.',
		'woocommerce-payments'
	),
	gatewayId: 'woocommerce_payments',
	content: <WooPayExpressCheckoutButtonContainer />,
	edit: (
		<WoopayExpressCheckoutButton
			buttonSettings={ getConfig( 'woopayButton' ) }
			isPreview={ true }
			emailSelector="#email"
		/>
	),
	canMakePayment: () => {
		const isSettled = () =>
			hasConfig() || document.readyState !== 'loading';
		if ( isSettled() ) {
			return hasConfig();
		}
		// Block themes print `wcpayConfig` after this script, and Blocks asks
		// again only when the cart changes, so wait for it until the page is
		// parsed. Blocks asks the express methods one at a time, and the
		// regular methods after them: answering as soon as it is there keeps
		// them all from waiting for the parser.
		return new Promise( function check( resolve ) {
			if ( isSettled() ) {
				resolve( hasConfig() );
			} else {
				setTimeout( () => check( resolve ), 20 );
			}
		} );
	},
	paymentMethodId: PAYMENT_METHOD_NAME_WOOPAY_EXPRESS_CHECKOUT,
	supports: {
		features: getConfig( 'features' ),
		style: [ 'height', 'borderRadius' ],
	},
} );

export default wooPayExpressCheckoutPaymentMethod;
