/**
 * External dependencies
 */
import React, { useState } from 'react';
import { ExternalLink } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { IconButton, Stack, Text } from '@wordpress/ui';
import { check, copy } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

/**
 * Read-only account summary rows (Account ID, Business name, Country) rendered at the top of the
 * `Account details` card. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup`
 * ships in `@wordpress/ui` (WordPress/gutenberg#86676), and `@wordpress/components` `ExternalLink`
 * because `@wordpress/ui` `Link` has no external-link indicator.
 */
export const AccountDetails = () => {
	const [ copied, setCopied ] = useState( false );
	const accountStatus = wcpaySettings.accountStatus as
		| ( typeof wcpaySettings.accountStatus & {
				accountId?: string;
				businessName?: string;
				country?: string;
		  } )
		| undefined;
	const accountId = accountStatus?.accountId ?? '';
	const businessName = accountStatus?.businessName ?? '';
	const country =
		wcpaySettingsScreenConfig.accountCountryName ||
		accountStatus?.country ||
		'';
	const accountLink =
		typeof accountStatus?.accountLink === 'string' &&
		accountStatus.accountLink !== ''
			? accountStatus.accountLink
			: undefined;

	const copyRef = useCopyToClipboard< HTMLButtonElement >( accountId, () => {
		setCopied( true );
		window.setTimeout( () => setCopied( false ), 2000 );
	} );

	if ( ! accountId && ! businessName && ! country ) {
		return null;
	}

	return (
		<ul className="wcpay-settings-screen__item-group wcpay-settings-screen__item-group--account">
			{ accountId && (
				<li className="wcpay-settings-screen__item-group-row">
					<Stack
						direction="row"
						justify="space-between"
						align="center"
						gap="md"
					>
						<Text className="wcpay-settings-screen__item-label">
							{ __( 'Account ID', 'woocommerce-payments' ) }
						</Text>
						<Stack direction="row" align="center" gap="xs">
							<Text
								variant="body-sm"
								className="wcpay-settings-screen__item-muted"
							>
								{ accountId }
							</Text>
							<IconButton
								ref={ copyRef }
								icon={ copied ? check : copy }
								label={
									copied
										? __(
												'Account ID copied',
												'woocommerce-payments'
											)
										: __(
												'Copy Account ID',
												'woocommerce-payments'
											)
								}
								variant="minimal"
								size="compact"
							/>
						</Stack>
					</Stack>
				</li>
			) }
			{ businessName && (
				<li className="wcpay-settings-screen__item-group-row">
					<Stack
						direction="row"
						justify="space-between"
						align="center"
						gap="md"
					>
						<Text className="wcpay-settings-screen__item-label">
							{ __( 'Business name', 'woocommerce-payments' ) }
						</Text>
						<Stack direction="row" align="center" gap="sm">
							<Text
								variant="body-sm"
								className="wcpay-settings-screen__item-muted"
							>
								{ businessName }
							</Text>
							{ accountLink && (
								<ExternalLink href={ accountLink }>
									{ __( 'Edit', 'woocommerce-payments' ) }
								</ExternalLink>
							) }
						</Stack>
					</Stack>
				</li>
			) }
			{ country && (
				<li className="wcpay-settings-screen__item-group-row">
					<Stack
						direction="row"
						justify="space-between"
						align="center"
						gap="md"
					>
						<Text className="wcpay-settings-screen__item-label">
							{ __( 'Country', 'woocommerce-payments' ) }
						</Text>
						<Stack direction="row" align="center" gap="sm">
							<Text
								variant="body-sm"
								className="wcpay-settings-screen__item-muted"
							>
								{ country }
							</Text>
							{ accountLink && (
								<ExternalLink href={ accountLink }>
									{ __( 'Edit', 'woocommerce-payments' ) }
								</ExternalLink>
							) }
						</Stack>
					</Stack>
				</li>
			) }
		</ul>
	);
};
