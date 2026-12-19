/**
 * External dependencies
 */
import React, { useId, useMemo } from 'react';
import { Field, Stack } from '@wordpress/ui';
import { Elements } from '@stripe/react-stripe-js';
import { loadStripe } from '@stripe/stripe-js';
import { __ } from '@wordpress/i18n';
import { RegistryProvider, useRegistry } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	createSettingsRegistry,
	getCurrentEntityName,
} from './settings-registry';
import { PaymentMethodsTabs } from './payment-methods';
import PaymentRequestButtonPreview from '../settings/express-checkout-settings/payment-request-button-preview';
import { getExpressCheckoutConfig } from 'utils/express-checkout';

const SettingsRegistryProvider = ( { children }: React.PropsWithChildren ) => {
	const parent = useRegistry();
	const name = getCurrentEntityName();
	const registry = useMemo(
		() => createSettingsRegistry( parent, name ),
		[ parent, name ]
	);
	return <RegistryProvider value={ registry }>{ children }</RegistryProvider>;
};

/** The payment method, buy now pay later and express checkout lists, in tabs inside the Payment methods card. */
export const PaymentMethods = () => (
	<SettingsRegistryProvider>
		<PaymentMethodsTabs />
	</SettingsRegistryProvider>
);

/** A preview of the express checkout buttons with the style being edited. */
export const ButtonPreview = () => {
	const labelId = useId();
	const stripePromise = useMemo( () => {
		const stripeSettings = getExpressCheckoutConfig( 'stripe' );
		return loadStripe( stripeSettings.publishableKey, {
			stripeAccount: stripeSettings.accountId,
			locale: stripeSettings.locale,
		} );
	}, [] );
	return (
		<SettingsRegistryProvider>
			<Stack direction="column" gap="sm">
				<Field.VisualLabel id={ labelId }>
					{ __( 'Preview', 'woocommerce-payments' ) }
				</Field.VisualLabel>
				<div role="group" aria-labelledby={ labelId }>
					<Elements stripe={ stripePromise }>
						<PaymentRequestButtonPreview />
					</Elements>
				</div>
			</Stack>
		</SettingsRegistryProvider>
	);
};
