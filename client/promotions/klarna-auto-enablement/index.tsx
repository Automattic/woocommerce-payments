/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import domReady from '@wordpress/dom-ready';
import { useEffect } from '@wordpress/element';
import { Notice } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	klarnaLearnMoreUrl,
	klarnaSettingsUrl,
	useKlarnaAutoEnablementNotice,
} from './hooks';
import './notice.scss';

/**
 * Notice shown at the top of the Overview and settings pages after Klarna was turned on automatically.
 *
 * "Leave Klarna on" and the close button dismiss every notice. "Turn off in Settings" only
 * navigates: the notice stays until Klarna is actually disabled.
 *
 * `Notice.Root` doesn't announce itself, and `Notice.List` skips notices already present when it mounts, as this one
 * usually is. So the title and description are announced with `speak()`, as `BannerNotice` does.
 */
const KlarnaAutoEnablementNotice: React.FC = () => {
	const { notice, dismiss } = useKlarnaAutoEnablementNotice();

	const title = __(
		'Klarna was turned on automatically',
		'woocommerce-payments'
	);
	const description = notice
		? sprintf(
				/* translators: %s: WooPayments version, e.g. 11.4.0. */
				__(
					"Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments %s. You can turn it off anytime.",
					'woocommerce-payments'
				),
				notice.pluginVersion
			)
		: '';

	useEffect( () => {
		if ( description ) {
			// The settings page renders before `wp.a11y` adds its live regions on DOM ready, which would drop the message.
			domReady( () => speak( `${ title }. ${ description }`, 'polite' ) );
		}
	}, [ title, description ] );

	if ( ! notice ) {
		return null;
	}

	return (
		<Notice.Root
			className="wcpay-klarna-auto-enablement-notice"
			intent="info"
		>
			<Notice.Title>{ title }</Notice.Title>
			<Notice.Description>{ description }</Notice.Description>
			<Notice.Actions>
				<Notice.ActionButton variant="solid" onClick={ dismiss }>
					{ __( 'Leave Klarna on', 'woocommerce-payments' ) }
				</Notice.ActionButton>
				<Notice.ActionButtonLink
					variant="outline"
					href={ klarnaSettingsUrl }
				>
					{ __( 'Turn off in Settings', 'woocommerce-payments' ) }
				</Notice.ActionButtonLink>
				<Notice.ActionLink href={ klarnaLearnMoreUrl } openInNewTab>
					{ __( 'Learn more', 'woocommerce-payments' ) }
				</Notice.ActionLink>
			</Notice.Actions>
			<Notice.CloseIconButton
				label={ __( 'Dismiss this notice', 'woocommerce-payments' ) }
				onClick={ dismiss }
			/>
		</Notice.Root>
	);
};

export default KlarnaAutoEnablementNotice;
