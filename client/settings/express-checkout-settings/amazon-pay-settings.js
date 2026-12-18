/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { Card } from 'wcpay/components/card';
import CardBody from '../card-body';
import {
	CheckboxControl,
	BaseControl,
	RadioControl,
} from '@wordpress/components';
import {
	usePaymentRequestButtonSize,
	useAmazonPayEnabledSettings,
	useAmazonPayLocations,
	useExpressCheckoutInPaymentMethodsEnabledSettings,
} from 'wcpay/data/settings';
import interpolateComponents from '@automattic/interpolate-components';
import ExpressCheckoutSettingsNotices from './express-checkout-settings-notices';
import ExpressCheckoutButtonsPreview from './express-checkout-buttons-preview';

const makeButtonSizeText = ( string ) =>
	interpolateComponents( {
		mixedString: string,
		components: {
			helpText: (
				<span className="payment-method-settings__option-muted-text" />
			),
		},
	} );

const buttonSizeOptions = [
	{
		label: makeButtonSizeText(
			__(
				'Small {{helpText}}(40 px){{/helpText}}',
				'woocommerce-payments'
			)
		),
		value: 'small',
	},
	{
		label: makeButtonSizeText(
			__(
				'Medium {{helpText}}(48 px){{/helpText}}',
				'woocommerce-payments'
			)
		),
		value: 'medium',
	},
	{
		label: makeButtonSizeText(
			__(
				'Large {{helpText}}(55 px){{/helpText}}',
				'woocommerce-payments'
			)
		),
		value: 'large',
	},
];

const GeneralSettings = () => {
	const [ size, setSize ] = usePaymentRequestButtonSize();

	return (
		<CardBody className="wcpay-card-body">
			<ExpressCheckoutSettingsNotices currentMethod="amazon_pay" />
			<RadioControl
				label={ __( 'Button size', 'woocommerce-payments' ) }
				selected={ size }
				options={ buttonSizeOptions }
				onChange={ setSize }
			/>
			<ExpressCheckoutButtonsPreview />
		</CardBody>
	);
};

const AmazonPaySettings = ( { section } ) => {
	const [ isAmazonPayEnabled, updateIsAmazonPayEnabled ] =
		useAmazonPayEnabledSettings();
	const [ amazonPayLocations, updateAmazonPayLocations ] =
		useAmazonPayLocations();
	const [
		isExpressCheckoutInPaymentMethodsEnabled,
		updateIsExpressCheckoutInPaymentMethodsEnabled,
	] = useExpressCheckoutInPaymentMethodsEnabledSettings();

	const makeLocationChangeHandler = ( location ) => ( isChecked ) => {
		updateAmazonPayLocations( location, isChecked );
	};

	return (
		<Card>
			{ section === 'enable' && (
				<CardBody className="wcpay-card-body">
					<div className="wcpay-payment-request-settings__enable">
						<CheckboxControl
							className="wcpay-payment-request-settings__enable__checkbox"
							checked={ isAmazonPayEnabled }
							onChange={ updateIsAmazonPayEnabled }
							label={ __(
								'Enable Amazon Pay as an express payment button',
								'woocommerce-payments'
							) }
							help={ __(
								'Show Amazon Pay buttons on store pages for faster purchases. ' +
									'Customers with Amazon accounts can use their stored payment information.',
								'woocommerce-payments'
							) }
							__nextHasNoMarginBottom
						/>
						{ wcpaySettings.featureFlags
							.isDynamicCheckoutPlaceOrderButtonEnabled && (
							<CheckboxControl
								className="wcpay-payment-request-settings__enable__checkbox"
								checked={
									isExpressCheckoutInPaymentMethodsEnabled
								}
								onChange={
									updateIsExpressCheckoutInPaymentMethodsEnabled
								}
								label={ __(
									'Enable express checkout methods as options in the payment methods list',
									'woocommerce-payments'
								) }
								help={ __(
									// Amazon Pay settings page always has Amazon Pay available.
									'Apple Pay, Google Pay, and Amazon Pay will appear as options in the payment methods list ' +
										'instead of as separate express checkout buttons.',
									'woocommerce-payments'
								) }
								__nextHasNoMarginBottom
							/>
						) }
						{ /* eslint-disable-next-line @wordpress/no-base-control-with-label-without-id */ }
						<BaseControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						>
							<ul className="payment-request-settings__location">
								<li>
									<CheckboxControl
										disabled={
											! isAmazonPayEnabled ||
											isExpressCheckoutInPaymentMethodsEnabled
										}
										checked={
											isExpressCheckoutInPaymentMethodsEnabled
												? false
												: isAmazonPayEnabled &&
													amazonPayLocations.includes(
														'product'
													)
										}
										onChange={ makeLocationChangeHandler(
											'product'
										) }
										label={ __(
											'Show on product page',
											'woocommerce-payments'
										) }
										__nextHasNoMarginBottom
									/>
								</li>
								<li>
									<CheckboxControl
										disabled={
											! isAmazonPayEnabled ||
											isExpressCheckoutInPaymentMethodsEnabled
										}
										checked={
											isExpressCheckoutInPaymentMethodsEnabled
												? false
												: isAmazonPayEnabled &&
													amazonPayLocations.includes(
														'cart'
													)
										}
										onChange={ makeLocationChangeHandler(
											'cart'
										) }
										label={ __(
											'Show on cart page',
											'woocommerce-payments'
										) }
										__nextHasNoMarginBottom
									/>
								</li>
								<li>
									<CheckboxControl
										disabled={
											! isAmazonPayEnabled ||
											isExpressCheckoutInPaymentMethodsEnabled
										}
										checked={
											isExpressCheckoutInPaymentMethodsEnabled
												? true
												: isAmazonPayEnabled &&
													amazonPayLocations.includes(
														'checkout'
													)
										}
										onChange={ makeLocationChangeHandler(
											'checkout'
										) }
										label={ __(
											'Show on checkout page',
											'woocommerce-payments'
										) }
										__nextHasNoMarginBottom
									/>
								</li>
							</ul>
						</BaseControl>
					</div>
				</CardBody>
			) }

			{ section === 'general' && <GeneralSettings /> }
		</Card>
	);
};

export default AmazonPaySettings;
