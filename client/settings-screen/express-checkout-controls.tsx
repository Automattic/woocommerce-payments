/**
 * External dependencies
 */
import React, { useId } from 'react';
import {
	BaseControl,
	RangeControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalNumberControl as NumberControl,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { Badge, CheckboxControl, Field, Link, Stack } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import WooPayFileUpload from '../settings/express-checkout-settings/file-upload';
import WooPayPreview from '../settings/express-checkout-settings/woopay-preview';
import type { EditProps, Settings } from './shared';

export const isWooPayGlobalThemeSupportEligible = () =>
	Boolean( wcpaySettings.isWooPayGlobalThemeSupportEligible );

/**
 * Checkbox with a `Beta` badge beside it. DataForm field labels are plain strings, so a custom Edit
 * control is needed to show the badge.
 */
export const WooPayGlobalThemeSupportControl = ( {
	data,
	onChange,
}: EditProps ) => {
	const isWooPayEnabled = data.is_woopay_enabled === true;
	const description = isWooPayEnabled
		? __(
				'When enabled, WooPay checkout will be themed with your store’s brand colors and fonts.',
				'woocommerce-payments'
			)
		: `${ __(
				'When enabled, WooPay checkout will be themed with your store’s brand colors and fonts.',
				'woocommerce-payments'
			) } ${ __(
				'Enable WooPay in WooPayments settings to change this setting.',
				'woocommerce-payments'
			) }`;

	return (
		<Stack direction="row" align="start" gap="sm">
			<CheckboxControl
				disabled={ ! isWooPayEnabled }
				checked={ data.is_woopay_global_theme_support_enabled === true }
				onCheckedChange={ ( checked ) =>
					onChange( {
						is_woopay_global_theme_support_enabled: checked,
					} )
				}
				label={ __(
					'Enable global theme support',
					'woocommerce-payments'
				) }
				description={ description }
				details={
					<Link
						href="https://woocommerce.com/document/woopay-merchant-documentation/#checkout-appearance"
						openInNewTab
					>
						{ __( 'Learn more', 'woocommerce-payments' ) }
					</Link>
				}
			/>
			<Badge intent="informational">
				{ __( 'Beta', 'woocommerce-payments' ) }
			</Badge>
		</Stack>
	);
};

const maxRadius = 30;
const borderRadiusControlId = 'wcpay-settings-screen-border-radius';
const borderRadiusHelpId = `${ borderRadiusControlId }__help`;

/** The corner radius of the express checkout buttons, as a slider with a number input. */
export const BorderRadiusControl = ( { data, onChange }: EditProps ) => {
	const radius = Number( data.payment_request_button_border_radius ?? 0 );
	const setRadius = ( value: unknown ) => {
		const number = parseInt( String( value ), 10 );
		onChange( {
			payment_request_button_border_radius: Number.isNaN( number )
				? 0
				: Math.min( Math.max( number, 0 ), maxRadius ),
		} );
	};
	return (
		<BaseControl
			id={ borderRadiusControlId }
			label={ __( 'Corner radius', 'woocommerce-payments' ) }
			help={ __(
				'Controls the corner roundness of express payment buttons.',
				'woocommerce-payments'
			) }
			__nextHasNoMarginBottom
		>
			<div
				className="wcpay-settings-screen__border-radius"
				role="group"
				aria-label={ __( 'Corner radius', 'woocommerce-payments' ) }
				aria-describedby={ borderRadiusHelpId }
			>
				<RangeControl
					label={ __(
						/* translators: Label for an input slider, hidden from view. Intended for accessibility. */
						'Corner radius, slider',
						'woocommerce-payments'
					) }
					hideLabelFromVision
					value={ radius }
					min={ 0 }
					max={ maxRadius }
					withInputField={ false }
					onChange={ setRadius }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<NumberControl
					id={ borderRadiusControlId }
					label={ __(
						/* translators: Label for a number input, hidden from view. Intended for accessibility. */
						'Corner radius, number input',
						'woocommerce-payments'
					) }
					hideLabelFromVision
					aria-describedby={ borderRadiusHelpId }
					value={ radius }
					min={ 0 }
					max={ maxRadius }
					spinControls="none"
					suffix={
						<span className="wcpay-settings-screen__border-radius-suffix">
							px
						</span>
					}
					onChange={ setRadius }
					__next40pxDefaultSize
				/>
			</div>
		</BaseControl>
	);
};

/** The WooPay checkout logo upload. */
export const StoreLogoControl = ( { data, onChange }: EditProps ) => {
	const isSaving = useSelect( ( select ) => {
		const config = (
			globalThis as {
				wcpaySettingsScreenConfig?: { kind: string; recordId: string };
			}
		 ).wcpaySettingsScreenConfig;
		if ( ! config ) {
			return false;
		}
		const core = select( 'core' ) as
			| { isSavingEntityRecord?: ( ...args: string[] ) => boolean }
			| undefined;
		return Boolean(
			core?.isSavingEntityRecord?.(
				config.kind,
				`${ config.recordId }/woopay`,
				config.recordId
			)
		);
	}, [] );

	return (
		<WooPayFileUpload
			fieldKey="woopay-store-logo"
			label={ __( 'Checkout logo', 'woocommerce-payments' ) }
			accept="image/png, image/jpeg"
			disabled={ isSaving }
			help={ __(
				'Upload a custom logo. Upload a horizontal image with a white' +
					' or transparent background for best results. Use a PNG or JPG' +
					' image format. Recommended width: 512 pixels minimum.',
				'woocommerce-payments'
			) }
			purpose="business_logo"
			fileID={ String( data.woopay_store_logo ?? '' ) }
			updateFileID={ ( id ) => onChange( { woopay_store_logo: id } ) }
		/>
	);
};

/** A preview of WooPay checkout with the logo, policies and theme being edited. */
export const WooPayCheckoutPreview = ( { item }: { item: Settings } ) => {
	const labelId = useId();
	const isThemed = item.is_woopay_global_theme_support_enabled === true;
	return (
		<Stack direction="column" gap="sm">
			<Field.VisualLabel id={ labelId }>
				{ __( 'Preview of checkout', 'woocommerce-payments' ) }
			</Field.VisualLabel>
			<div
				role="group"
				aria-labelledby={ labelId }
				className="woopay-settings__preview"
			>
				<WooPayPreview
					storeName={ wcSettings.siteTitle }
					storeLogo={ item.woopay_store_logo }
					customMessage={ item.woopay_custom_message }
					appearance={
						isThemed ? wcpaySettings.woopayAppearance : null
					}
					fontRules={
						isThemed ? wcpaySettings.woopayFontRules : null
					}
				/>
			</div>
		</Stack>
	);
};
