/**
 * External dependencies
 */
import React, { useEffect, useMemo, useState } from 'react';
import { SlotFillProvider } from '@wordpress/components';
import { Tabs } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';
import { RegistryProvider, useRegistry } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { PaymentMethodsControl } from '../settings/payment-methods-section';
import { BuyNowPayLaterControl } from '../settings/buy-now-pay-later-section';
import { ExpressCheckoutControl } from '../settings/express-checkout';
import WCPaySettingsContext from '../settings/wcpay-settings-context';
import DuplicatedPaymentMethodsContext from '../settings/settings-manager/duplicated-payment-methods-context';
import {
	useGetDuplicatedPaymentMethodIds,
	useSettings,
} from '../data/settings';
import FormBusyState from '../components/form-busy-state';
import { PaymentMethodItemToggleContext } from '../components/payment-method-item';
import PaymentMethodFeesContext from '../settings/payment-methods-list/payment-method-fees-context';
import FeeDetailsPopover from './fee-details-popover';
import type { PaymentMethodFeesProps } from '../settings/payment-methods-list/payment-method-fees-context';
import {
	createSettingsRegistry,
	getCurrentEntityName,
} from './settings-registry';
import ExpressCheckoutButtonsPreview from '../settings/express-checkout-settings/express-checkout-buttons-preview';
import ExpressCheckoutSettingsNotices from '../settings/express-checkout-settings/express-checkout-settings-notices';
import { CardDescription, EditProps, Settings } from './shared';
import { useMainPageNavigation } from './unsaved-changes-navigation';

const AccountContext = ( { children }: React.PropsWithChildren ) => {
	const [ dismissedDuplicateNotices, setDismissedDuplicateNotices ] =
		useState( wcpaySettings.dismissedDuplicateNotices || {} );
	const duplicates = useGetDuplicatedPaymentMethodIds();
	const { isSaving } = useSettings();
	return (
		<WCPaySettingsContext.Provider
			value={ {
				...wcpaySettings,
				featureFlags: wcpaySettings.featureFlags ?? {},
			} }
		>
			<DuplicatedPaymentMethodsContext.Provider
				value={ {
					duplicates,
					dismissedDuplicateNotices,
					setDismissedDuplicateNotices,
				} }
			>
				<FormBusyState isBusy={ isSaving }>{ children }</FormBusyState>
			</DuplicatedPaymentMethodsContext.Provider>
		</WCPaySettingsContext.Provider>
	);
};

const renderFeeDetails = ( props: PaymentMethodFeesProps ) => (
	<FeeDetailsPopover { ...props } />
);

const ExistingSettings = ( {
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
				setOnChange: ( fn?: ( edits: Settings ) => void ) => void;
			},
		[ parent, name ]
	);
	useEffect( () => {
		registry.setOnChange( onChange );
		return () => registry.setOnChange( undefined );
	}, [ registry, onChange ] );
	return (
		<RegistryProvider value={ registry }>
			<SlotFillProvider>
				<PaymentMethodItemToggleContext.Provider value={ true }>
					<PaymentMethodFeesContext.Provider
						value={ renderFeeDetails }
					>
						<div className="wcpay-settings-screen__controls">
							<AccountContext>{ children }</AccountContext>
						</div>
					</PaymentMethodFeesContext.Provider>
				</PaymentMethodItemToggleContext.Provider>
			</SlotFillProvider>
		</RegistryProvider>
	);
};

const getMethodTabs = () => [
	{
		name: 'checkout',
		title: __( 'Payments accepted on checkout', 'woocommerce-payments' ),
	},
	{
		name: 'buy-now-pay-later',
		title: __( 'Buy now, pay later', 'woocommerce-payments' ),
	},
	{
		name: 'express-checkouts',
		title: __( 'Express checkouts', 'woocommerce-payments' ),
	},
];

const learnMore = () => __( 'Learn more', 'woocommerce-payments' );

/** The payment method, buy now pay later and express checkout lists, in tabs inside the Payment methods card. */
export const PaymentMethods = ( { onChange }: EditProps ) => {
	const { handleLinkClick, dialog } = useMainPageNavigation();
	return (
		<ExistingSettings onChange={ onChange }>
			<Tabs.Root
				defaultValue="checkout"
				className="wcpay-settings-screen__method-tabs"
			>
				<Tabs.List>
					{ getMethodTabs().map( ( tab ) => (
						<Tabs.Tab key={ tab.name } value={ tab.name }>
							{ tab.title }
						</Tabs.Tab>
					) ) }
				</Tabs.List>
				<Tabs.Panel value="checkout">
					<div className="wcpay-settings-screen__payment-methods-tab">
						<CardDescription
							className="wcpay-settings-screen__tab-description"
							text={ __(
								'Add and edit payments available to customers at checkout. ' +
									'Based on their device type, location, and purchase history, ' +
									'your customers will only see the most relevant payment methods.',
								'woocommerce-payments'
							) }
							link={ {
								href: 'https://woocommerce.com/document/woopayments/fees/',
								label: __(
									'Learn about WooPayments fees in your country',
									'woocommerce-payments'
								),
							} }
						/>
						<PaymentMethodsControl />
					</div>
				</Tabs.Panel>
				<Tabs.Panel value="buy-now-pay-later">
					<BuyNowPayLaterControl>
						<CardDescription
							className="wcpay-settings-screen__tab-description"
							text={ __(
								'Boost sales by offering customers additional buying power and flexible payment options.',
								'woocommerce-payments'
							) }
							link={ {
								href: 'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/',
								label: learnMore(),
							} }
						/>
					</BuyNowPayLaterControl>
				</Tabs.Panel>
				<Tabs.Panel value="express-checkouts">
					<CardDescription
						className="wcpay-settings-screen__tab-description"
						text={ __(
							'Let your customers use their favorite express payment methods and digital wallets ' +
								'for faster, more secure checkouts across different parts of your store.',
							'woocommerce-payments'
						) }
						link={ {
							href: 'https://woocommerce.com/document/woopayments/settings-guide/#express-checkouts',
							label: learnMore(),
						} }
					/>
					{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions -- Delegates clicks from the Customize links inside ExpressCheckoutControl. */ }
					<div onClick={ handleLinkClick }>
						<ExpressCheckoutControl />
					</div>
				</Tabs.Panel>
			</Tabs.Root>
			{ dialog }
		</ExistingSettings>
	);
};

/** A preview of the express checkout buttons with the style being edited. */
export const ButtonPreview = () => (
	<ExistingSettings>
		<ExpressCheckoutButtonsPreview />
	</ExistingSettings>
);

/** Warnings when button style settings also affect other enabled express checkouts. */
export const ButtonStyleNotices = ( {
	currentMethod,
}: {
	currentMethod: 'woopay' | 'google/apple' | 'amazon_pay';
} ) => (
	<div className="wcpay-settings-screen__button-style-notices">
		<ExistingSettings>
			<ExpressCheckoutSettingsNotices currentMethod={ currentMethod } />
		</ExistingSettings>
	</div>
);
