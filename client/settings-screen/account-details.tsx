/**
 * External dependencies
 */
import React, { useEffect, useState } from 'react';
import { speak } from '@wordpress/a11y';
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
	// A new object for every copy, so a repeated copy restarts the time the check icon shows.
	const [ copied, setCopied ] = useState< object | null >( null );
	useEffect( () => {
		if ( ! copied ) {
			return;
		}
		const timeout = window.setTimeout( () => setCopied( null ), 2000 );
		return () => window.clearTimeout( timeout );
	}, [ copied ] );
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

	// Follows the WordPress Design System copy to clipboard pattern: the name stays the same and the result is announced.
	const copyRef = useCopyToClipboard< HTMLButtonElement >( accountId, () => {
		setCopied( {} );
		speak( __( 'Copied to clipboard', 'woocommerce-payments' ) );
	} );

	if ( ! accountId && ! businessName && ! country ) {
		return null;
	}

	return (
		// `role="list"` keeps the list semantics that Safari drops from unstyled lists.
		// eslint-disable-next-line jsx-a11y/no-redundant-roles
		<ul
			role="list"
			className="wcpay-settings-screen__item-group wcpay-settings-screen__item-group--account"
		>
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
								label={ __(
									'Copy Account ID',
									'woocommerce-payments'
								) }
								variant="minimal"
								tone="neutral"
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
