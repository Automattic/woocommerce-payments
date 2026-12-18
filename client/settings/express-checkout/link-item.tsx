/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { Button } from '@wordpress/components';
import {
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useWooPayEnabledSettings,
} from 'wcpay/data/settings';
import InlineNotice from 'wcpay/components/inline-notice';
import { LinkWooPayConflictNotice } from '../settings-warnings/incompatibility-notice';
import methodsConfiguration from 'wcpay/payment-methods-map';
import PaymentMethodItem, {
	PaymentMethodItemToggleContext,
} from 'wcpay/components/payment-method-item';

const LinkExpressCheckoutItem = (): React.ReactElement | null => {
	const isSettingsScreen = useContext( PaymentMethodItemToggleContext );
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();

	const [ isWooPayEnabled ] = useWooPayEnabledSettings();

	const [ enabledMethodIds, updateEnabledMethodIds ] =
		useEnabledPaymentMethodIds();

	const updateStripeLinkCheckout = ( isEnabled: boolean ) => {
		if ( isEnabled ) {
			updateEnabledMethodIds( [
				...new Set( [ ...enabledMethodIds, 'link' ] ),
			] );
		} else {
			updateEnabledMethodIds( [
				...enabledMethodIds.filter( ( id ) => id !== 'link' ),
			] );
		}
	};

	const displayLinkPaymentMethod =
		enabledMethodIds.includes( 'card' ) &&
		availablePaymentMethodIds.includes( 'link' );
	const isStripeLinkEnabled = enabledMethodIds.includes( 'link' );
	const isConflicting = isWooPayEnabled && isStripeLinkEnabled;

	if ( ! displayLinkPaymentMethod ) {
		return null;
	}

	const LinkIcon =
		( isSettingsScreen && methodsConfiguration.link.squareIcon ) ||
		methodsConfiguration.link.icon;

	return (
		<PaymentMethodItem
			className="express-checkout"
			id="express-checkouts-link"
		>
			<PaymentMethodItem.Checkbox
				label={ methodsConfiguration.link.label }
				// Only block turning Link on, so a store with both enabled can still turn one off.
				disabled={ isWooPayEnabled && ! isStripeLinkEnabled }
				checked={ isStripeLinkEnabled }
				onChange={ updateStripeLinkCheckout }
			/>
			<PaymentMethodItem.Body>
				<div>
					<PaymentMethodItem.Subgroup
						Icon={ LinkIcon }
						label={ methodsConfiguration.link.label }
					>
						{ methodsConfiguration.link.description }
						{ ! isStripeLinkEnabled && ' ' }
						{
							/* eslint-disable jsx-a11y/anchor-has-content */
							! isStripeLinkEnabled &&
								interpolateComponents( {
									mixedString: sprintf(
										/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
										__(
											'By enabling this feature, you agree to the ' +
												'{{stripeLinkTerms}}%s terms{{/stripeLinkTerms}}, ' +
												'and {{privacyPolicy}}Privacy Policy{{/privacyPolicy}}.',
											'woocommerce-payments'
										),
										methodsConfiguration.link.label
									),
									components: {
										stripeLinkTerms: (
											<a
												target="_blank"
												rel="noreferrer"
												href="https://link.com/terms"
											/>
										),
										privacyPolicy: (
											<a
												target="_blank"
												rel="noreferrer"
												href="https://link.com/privacy"
											/>
										),
									},
								} )
							/* eslint-enable jsx-a11y/anchor-has-content */
						}
					</PaymentMethodItem.Subgroup>
				</div>
				<PaymentMethodItem.Action>
					<Button
						target="_blank"
						rel="noreferrer"
						/* eslint-disable-next-line max-len */
						href="https://woocommerce.com/document/woopayments/payment-methods/link-by-stripe/"
						isSecondary
					>
						{ __( 'Read more', 'woocommerce-payments' ) }
					</Button>
				</PaymentMethodItem.Action>
			</PaymentMethodItem.Body>
			{ isConflicting && <LinkWooPayConflictNotice /> }
			{ isWooPayEnabled && ! isConflicting && (
				<InlineNotice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
						__(
							'To enable %s, you must first disable WooPay.',
							'woocommerce-payments'
						),
						methodsConfiguration.link.label
					) }
				</InlineNotice>
			) }
		</PaymentMethodItem>
	);
};

export default LinkExpressCheckoutItem;
