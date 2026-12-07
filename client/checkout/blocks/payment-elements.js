/**
 * External dependencies
 */
import { useEffect, useState, RawHTML, useRef } from '@wordpress/element';
import { Elements } from '@stripe/react-stripe-js';
// eslint-disable-next-line import/no-unresolved
import { StoreNotice } from '@woocommerce/blocks-checkout';

/**
 * Internal dependencies
 */
import './style.scss';
import { getAppearance, getFontRulesFromPage } from 'wcpay/checkout/upe-styles';
import {
	getCachedAppearance,
	setCachedAppearance,
	dispatchAppearanceEvent,
	isAppearanceValid,
} from 'wcpay/utils/appearance-cache';
import { useStripeForUPE } from 'wcpay/hooks/use-stripe-async';
import { getUPEConfig } from 'wcpay/utils/checkout';
import { useFingerprint, useStripeJsLoadGuard } from './hooks';
import { registerMountedPaymentFields } from './guard-place-order';
import { getStripeJsUnavailableMessage } from 'wcpay/checkout/utils/stripe-js-load';
import { LoadableBlock } from 'wcpay/components/loadable';
import PaymentProcessor from './payment-processor';
import { getPaymentMethodTypes } from 'wcpay/checkout/utils/upe';

const PaymentElements = ( { api, ...props } ) => {
	const stripeForUPE = useStripeForUPE( api, props.paymentMethodId );
	const gatewayId = props.upeMethods[ props.paymentMethodId ].gatewayId;
	const isStripeJsSlow = useStripeJsLoadGuard( stripeForUPE, {
		isActive: props.activePaymentMethod === gatewayId,
		onPaymentSetup: props.eventRegistration.onPaymentSetup,
	} );
	const containerRef = useRef( null );

	const [ errorMessage, setErrorMessage ] = useState( null );
	const [
		paymentProcessorLoadErrorMessage,
		setPaymentProcessorLoadErrorMessage,
	] = useState( undefined );
	const [ appearance, setAppearance ] = useState( () =>
		getCachedAppearance(
			'blocks_checkout',
			getUPEConfig( 'stylesCacheVersion' )
		)
	);
	const [ fontRules, setFontRules ] = useState( [] );

	// Until here, the guard started in index.js holds Place Order. While Stripe
	// is missing, useStripeJsLoadGuard refuses it; with Stripe, PaymentProcessor
	// does once the LoadableBlock below mounts it. Its effects run before this
	// one, so its check is registered first.
	const isProcessorMounted = !! stripeForUPE && !! appearance;
	const arePlaceOrderChecksInPlace = ! stripeForUPE || isProcessorMounted;
	useEffect( () => {
		if ( ! arePlaceOrderChecksInPlace ) {
			return;
		}
		return registerMountedPaymentFields( gatewayId );
	}, [ arePlaceOrderChecksInPlace, gatewayId ] );

	const [ fingerprint, fingerprintErrorMessage ] = useFingerprint();
	const amount = Number( getUPEConfig( 'cartTotal' ) );
	const currency = getUPEConfig( 'currency' ).toLowerCase();
	const paymentMethodTypes = getPaymentMethodTypes( props.paymentMethodId );

	useEffect( () => {
		if ( ! appearance && containerRef.current ) {
			setFontRules(
				getFontRulesFromPage( containerRef.current.ownerDocument )
			);
			// Generate UPE input styles.
			const upeAppearance = getAppearance(
				'blocks_checkout',
				false,
				containerRef.current.ownerDocument
			);
			dispatchAppearanceEvent( upeAppearance, 'blocks_checkout' );

			// Only cache if extraction produced meaningful rules.
			// Empty results (e.g. non-standard theme markup) should not be cached
			// so the next page load can retry extraction.
			if ( isAppearanceValid( upeAppearance ) ) {
				setCachedAppearance(
					'blocks_checkout',
					getUPEConfig( 'stylesCacheVersion' ),
					upeAppearance
				);
			}
			setAppearance( upeAppearance );
			// Defer dispatch so all payment method label listeners are attached first.
			setTimeout( () => {
				window.dispatchEvent( new Event( 'wcpay-appearance-cached' ) );
			}, 0 );
		}

		if ( fingerprintErrorMessage ) {
			setErrorMessage( fingerprintErrorMessage );
		}
	}, [
		appearance,
		fingerprint,
		fingerprintErrorMessage,
		props.paymentMethodId,
	] );

	if ( isStripeJsSlow ) {
		return (
			<div className="wc-block-components-notices">
				<StoreNotice status="error" isDismissible={ false }>
					{ getStripeJsUnavailableMessage() }
				</StoreNotice>
			</div>
		);
	}

	return (
		<>
			<LoadableBlock isLoading={ ! isProcessorMounted } numLines={ 3 }>
				<Elements
					stripe={ stripeForUPE }
					options={ {
						mode: amount < 1 ? 'setup' : 'payment',
						loader: 'never',
						amount: amount,
						currency: currency,
						paymentMethodCreation: 'manual',
						paymentMethodTypes: paymentMethodTypes,
						appearance: appearance,
						fonts: fontRules,
					} }
				>
					{ paymentProcessorLoadErrorMessage?.error?.message && (
						<div className="wc-block-components-notices">
							<StoreNotice status="error" isDismissible={ false }>
								<RawHTML>
									{
										paymentProcessorLoadErrorMessage.error
											.message
									}
								</RawHTML>
							</StoreNotice>
						</div>
					) }
					<PaymentProcessor
						api={ api }
						errorMessage={ errorMessage }
						fingerprint={ fingerprint }
						onLoadError={ setPaymentProcessorLoadErrorMessage }
						theme={ appearance?.theme }
						{ ...props }
					/>
				</Elements>
			</LoadableBlock>
			<div ref={ containerRef } />
		</>
	);
};

export const getDeferredIntentCreationUPEFields = (
	upeName,
	upeMethods,
	api,
	testingInstructions
) => {
	return (
		<PaymentElements
			paymentMethodId={ upeName }
			upeMethods={ upeMethods }
			api={ api }
			testingInstructions={ testingInstructions }
		/>
	);
};
