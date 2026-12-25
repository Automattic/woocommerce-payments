/**
 * External dependencies
 */
import React, { useState } from 'react';
import { speak } from '@wordpress/a11y';
import { ExternalLink } from '@wordpress/components';
import { useCopyToClipboard, useDebounce } from '@wordpress/compose';
import { IconButton, Stack, Text } from '@wordpress/ui';
import { check, copy } from '@wordpress/icons';
import { __ } from '@wordpress/i18n';

const DetailRow = ( {
	label,
	value,
	gap = 'sm',
	action,
}: {
	label: string;
	value: string;
	gap?: 'xs' | 'sm';
	action?: React.ReactNode;
} ) => (
	<li className="wcpay-settings-screen__item-group-row">
		<Stack
			direction="row"
			justify="space-between"
			align="center"
			gap="md"
			className="wcpay-settings-screen__item-group-row-content"
		>
			<Text variant="heading-md">{ label }</Text>
			<Stack
				direction="row"
				align="center"
				gap={ gap }
				className="wcpay-settings-screen__item-group-value"
			>
				<Text
					variant="body-sm"
					className="wcpay-settings-screen__item-muted"
				>
					{ value }
				</Text>
				{ action }
			</Stack>
		</Stack>
	</li>
);

/**
 * Read-only account summary rows (Account ID, Business name, Country) rendered at the top of the
 * `Account details` card. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup`
 * ships in `@wordpress/ui` (WordPress/gutenberg#86676).
 */
export const AccountDetails = () => {
	const [ copied, setCopied ] = useState( false );
	// Each copy restarts the time the check icon shows.
	const resetCopied = useDebounce( setCopied, 2000 );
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
		setCopied( true );
		resetCopied( false );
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
				<DetailRow
					label={ __( 'Account ID', 'woocommerce-payments' ) }
					value={ accountId }
					gap="xs"
					action={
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
					}
				/>
			) }
			{ businessName && (
				<DetailRow
					label={ __( 'Business name', 'woocommerce-payments' ) }
					value={ businessName }
					action={
						accountLink && (
							<ExternalLink
								href={ accountLink }
								aria-label={ __(
									'Edit business name',
									'woocommerce-payments'
								) }
							>
								{ __( 'Edit', 'woocommerce-payments' ) }
							</ExternalLink>
						)
					}
				/>
			) }
			{ country && (
				<DetailRow
					label={ __( 'Country', 'woocommerce-payments' ) }
					value={ country }
					action={
						accountLink && (
							<ExternalLink
								href={ accountLink }
								aria-label={ __(
									'Edit country',
									'woocommerce-payments'
								) }
							>
								{ __( 'Edit', 'woocommerce-payments' ) }
							</ExternalLink>
						)
					}
				/>
			) }
		</ul>
	);
};
