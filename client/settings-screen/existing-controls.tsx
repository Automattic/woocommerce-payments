/**
 * External dependencies
 */
import React, { useEffect, useId, useMemo } from 'react';
import { Field, Stack } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';
import { RegistryProvider, useRegistry } from '@wordpress/data';

/**
 * Internal dependencies
 */
import FormBusyState from 'wcpay/components/form-busy-state';
import { useSettings } from 'wcpay/data/settings';
import WCPaySettingsContext from '../settings/wcpay-settings-context';
import {
	createSettingsRegistry,
	getCurrentEntityName,
} from './settings-registry';
import { PaymentMethodsTabs } from './payment-methods';
import ExpressCheckoutButtonsPreview from '../settings/express-checkout-settings/express-checkout-buttons-preview';
import ExpressCheckoutSettingsNotices from '../settings/express-checkout-settings/express-checkout-settings-notices';
import { EditProps, Settings } from './shared';
import { useMainPageNavigation } from './unsaved-changes-navigation';

const SettingsContext = ( { children }: React.PropsWithChildren ) => {
	const { isSaving } = useSettings();
	return (
		<WCPaySettingsContext.Provider
			value={ {
				...wcpaySettings,
				featureFlags: wcpaySettings?.featureFlags ?? {},
			} }
		>
			<FormBusyState isBusy={ isSaving }>{ children }</FormBusyState>
		</WCPaySettingsContext.Provider>
	);
};

const SettingsRegistryProvider = ( {
	children,
	onChange,
}: React.PropsWithChildren< { onChange?: ( edits: Settings ) => void } > ) => {
	const parent = useRegistry();
	const name = getCurrentEntityName();
	const registry = useMemo(
		() =>
			createSettingsRegistry( parent, name ) as ReturnType<
				typeof createSettingsRegistry
			> & {
				setOnChange?: ( fn?: ( edits: Settings ) => void ) => void;
			},
		[ parent, name ]
	);
	useEffect( () => {
		if ( ! onChange || ! registry?.setOnChange ) {
			return;
		}
		registry.setOnChange( onChange );
		return () => registry.setOnChange?.( undefined );
	}, [ registry, onChange ] );
	return (
		<RegistryProvider value={ registry }>
			<SettingsContext>{ children }</SettingsContext>
		</RegistryProvider>
	);
};

/** The payment method, buy now pay later and express checkout lists, in tabs inside the Payment methods card. */
export const PaymentMethods = ( { onChange }: Partial< EditProps > ) => {
	const { handleLinkClick, dialog } = useMainPageNavigation();
	return (
		<SettingsRegistryProvider onChange={ onChange }>
			<PaymentMethodsTabs handleLinkClick={ handleLinkClick } />
			{ dialog }
		</SettingsRegistryProvider>
	);
};

/** A preview of the express checkout buttons with the style being edited. */
export const ButtonPreview = () => {
	const labelId = useId();
	return (
		<SettingsRegistryProvider>
			<Stack direction="column" gap="sm">
				<Field.VisualLabel id={ labelId }>
					{ __( 'Preview', 'woocommerce-payments' ) }
				</Field.VisualLabel>
				<div role="group" aria-labelledby={ labelId }>
					<ExpressCheckoutButtonsPreview />
				</div>
			</Stack>
		</SettingsRegistryProvider>
	);
};

/** Warnings when button style settings also affect other enabled express checkouts. */
export const ButtonStyleNotices = ( {
	currentMethod,
}: {
	currentMethod: 'woopay' | 'google/apple' | 'amazon_pay';
} ) => (
	<div className="wcpay-settings-screen__button-style-notices">
		<SettingsRegistryProvider>
			<ExpressCheckoutSettingsNotices currentMethod={ currentMethod } />
		</SettingsRegistryProvider>
	</div>
);
