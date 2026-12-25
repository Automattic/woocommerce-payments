/**
 * External dependencies
 */
import React, { useEffect, useId, useMemo, useState } from 'react';
import { SlotFillProvider } from '@wordpress/components';
import { Checkbox, Field, Stack, Tabs } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';
import { RegistryProvider, useRegistry } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { PaymentMethodsControl } from '../settings/payment-methods-section';
import {
	BuyNowPayLaterControl,
	useBuyNowPayLaterMethodIds,
} from '../settings/buy-now-pay-later-section';
import { ExpressCheckoutControl } from '../settings/express-checkout';
import WCPaySettingsContext from '../settings/wcpay-settings-context';
import DuplicatedPaymentMethodsContext from '../settings/settings-manager/duplicated-payment-methods-context';
import {
	useGetDuplicatedPaymentMethodIds,
	useSettings,
} from '../data/settings';
import FormBusyState from '../components/form-busy-state';
import {
	PaymentMethodItemSettingsScreenContext,
	type PaymentMethodItemSettingsScreen,
} from '../components/payment-method-item';
import {
	createSettingsRegistry,
	getCurrentEntityName,
} from './settings-registry';
import { CardDescription } from './card-description';
import ExpressCheckoutButtonsPreview from '../settings/express-checkout-settings/express-checkout-buttons-preview';
import ExpressCheckoutSettingsNotices from '../settings/express-checkout-settings/express-checkout-settings-notices';
import { EditProps, Settings } from './shared';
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

/** The method lists show each method's name beside its checkbox, so the name labels it. */
const settingsScreenParts: PaymentMethodItemSettingsScreen = {
	Checkbox: ( {
		label,
		checked,
		disabled,
		onChange,
		'data-testid': dataTestId,
	} ) => (
		<Checkbox
			aria-label={ label }
			checked={ checked }
			disabled={ disabled }
			onCheckedChange={ ( isChecked ) => onChange( isChecked ) }
			data-testid={ dataTestId }
		/>
	),
};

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
		if ( ! onChange ) {
			return;
		}
		registry.setOnChange( onChange );
		return () => registry.setOnChange( undefined );
	}, [ registry, onChange ] );
	return (
		<RegistryProvider value={ registry }>
			<SlotFillProvider>
				<PaymentMethodItemSettingsScreenContext.Provider
					value={ settingsScreenParts }
				>
					<div className="wcpay-settings-screen__controls">
						<AccountContext>{ children }</AccountContext>
					</div>
				</PaymentMethodItemSettingsScreenContext.Provider>
			</SlotFillProvider>
		</RegistryProvider>
	);
};

const getMethodTabs = ( hasBuyNowPayLater: boolean ) => [
	{
		name: 'checkout',
		title: __( 'Payments accepted on checkout', 'woocommerce-payments' ),
	},
	...( hasBuyNowPayLater
		? [
				{
					name: 'buy-now-pay-later',
					title: __( 'Buy now, pay later', 'woocommerce-payments' ),
				},
			]
		: [] ),
	{
		name: 'express-checkouts',
		title: __( 'Express checkouts', 'woocommerce-payments' ),
	},
];

const learnMore = () => __( 'Learn more', 'woocommerce-payments' );

/** The method lists, in tabs. The buy now, pay later tab shows only when one of those methods is available. */
const MethodTabs = ( {
	handleLinkClick,
}: {
	handleLinkClick: React.MouseEventHandler< HTMLDivElement >;
} ) => {
	const buyNowPayLaterMethodIds = useBuyNowPayLaterMethodIds();
	const hasBuyNowPayLater = buyNowPayLaterMethodIds.length > 0;
	return (
		<Tabs.Root
			defaultValue="checkout"
			render={ <Stack direction="column" gap="lg" /> }
		>
			<Tabs.List
				aria-label={ __( 'Payment methods', 'woocommerce-payments' ) }
			>
				{ getMethodTabs( hasBuyNowPayLater ).map( ( tab ) => (
					<Tabs.Tab key={ tab.name } value={ tab.name }>
						{ tab.title }
					</Tabs.Tab>
				) ) }
			</Tabs.List>
			<Tabs.Panel value="checkout">
				<Stack
					direction="column"
					gap="sm"
					className="wcpay-settings-screen__payment-methods-tab"
				>
					<CardDescription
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
				</Stack>
			</Tabs.Panel>
			{ hasBuyNowPayLater && (
				<Tabs.Panel value="buy-now-pay-later">
					<Stack direction="column" gap="sm">
						<CardDescription
							text={ __(
								'Boost sales by offering customers additional buying power and flexible payment options.',
								'woocommerce-payments'
							) }
							link={ {
								href: 'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/',
								label: learnMore(),
							} }
						/>
						<BuyNowPayLaterControl
							methodIds={ buyNowPayLaterMethodIds }
						/>
					</Stack>
				</Tabs.Panel>
			) }
			<Tabs.Panel value="express-checkouts">
				<Stack direction="column" gap="sm">
					<CardDescription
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
				</Stack>
			</Tabs.Panel>
		</Tabs.Root>
	);
};

/** The payment method, buy now pay later and express checkout lists, in tabs inside the Payment methods card. */
export const PaymentMethods = ( { onChange }: EditProps ) => {
	const { handleLinkClick, dialog } = useMainPageNavigation();
	return (
		<ExistingSettings onChange={ onChange }>
			<MethodTabs handleLinkClick={ handleLinkClick } />
			{ dialog }
		</ExistingSettings>
	);
};

/** A preview of the express checkout buttons with the style being edited. */
export const ButtonPreview = () => {
	const labelId = useId();
	return (
		<ExistingSettings>
			<Stack direction="column" gap="sm">
				<Field.VisualLabel id={ labelId }>
					{ __( 'Preview', 'woocommerce-payments' ) }
				</Field.VisualLabel>
				<div role="group" aria-labelledby={ labelId }>
					<ExpressCheckoutButtonsPreview />
				</div>
			</Stack>
		</ExistingSettings>
	);
};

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
