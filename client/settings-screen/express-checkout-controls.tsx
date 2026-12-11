/**
 * External dependencies
 */
import React, { useId } from 'react';
import { Badge, CheckboxControl, Field, Link, Stack } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import WooPayFileUpload from '../settings/express-checkout-settings/file-upload';
import WooPayPreview from '../settings/express-checkout-settings/woopay-preview';

export type Settings = Record< string, unknown >;

/** The props DataForm passes to a field's custom control. */
export type EditProps = {
	data: Settings;
	onChange: ( edits: Settings ) => void;
};

// Set for the existing WooPay settings, but not typed in the globals.
const woopayConfig = wcpaySettings as typeof wcpaySettings & {
	woopayAppearance?: unknown;
	woopayFontRules?: unknown;
	// wp_localize_script passes it to the page as '1' or ''.
	isWooPayGlobalThemeSupportEligible?: boolean | string;
};

export const isWooPayGlobalThemeSupportEligible = () =>
	!! woopayConfig.isWooPayGlobalThemeSupportEligible;

/**
 * Checkbox with a `Beta` badge beside it. DataForm field labels are plain strings, so a custom Edit
 * control is needed to show the badge.
 */
export const WooPayGlobalThemeSupportControl = ( {
	data,
	onChange,
}: EditProps ) => (
	<Stack direction="row" align="start" gap="sm">
		<CheckboxControl
			// As on the classic page: the theme only applies while WooPay is on.
			disabled={ data.is_woopay_enabled !== true }
			checked={ data.is_woopay_global_theme_support_enabled === true }
			onCheckedChange={ ( checked ) =>
				onChange( { is_woopay_global_theme_support_enabled: checked } )
			}
			label={ __(
				'Enable global theme support',
				'woocommerce-payments'
			) }
			description={ __(
				'When enabled, WooPay checkout will be themed with your store’s brand colors and fonts.',
				'woocommerce-payments'
			) }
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

/** The WooPay checkout logo upload. */
export const StoreLogoControl = ( { data, onChange }: EditProps ) => (
	<WooPayFileUpload
		fieldKey="woopay-store-logo"
		label={ __( 'Checkout logo', 'woocommerce-payments' ) }
		accept="image/png, image/jpeg"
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
						isThemed ? woopayConfig.woopayAppearance : null
					}
					fontRules={ isThemed ? woopayConfig.woopayFontRules : null }
				/>
			</div>
		</Stack>
	);
};
