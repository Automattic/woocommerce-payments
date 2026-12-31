/**
 * External dependencies
 */
import { useCallback, useSyncExternalStore } from 'react';
import { dispatch } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { saveOption } from 'wcpay/data/settings/actions';
import { getAdminUrl } from 'wcpay/utils';

/**
 * Opens the WooPayments settings page scrolled to Klarna's row.
 */
export const klarnaSettingsUrl = getAdminUrl( {
	page: 'wc-settings',
	tab: 'checkout',
	section: 'woocommerce_payments',
	anchor: '#payment-method-klarna',
} );

/**
 * Explains the change to merchants whose store had Klarna turned on automatically.
 */
export const klarnaLearnMoreUrl =
	'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/klarna-existing-stores-2027/';

export const getKlarnaAutoEnablementNoticeMessage = ( pluginVersion: string ) =>
	sprintf(
		/* translators: %s: WooPayments version, e.g. 11.4.0. */
		__(
			'Klarna was turned on automatically when your store updated to WooPayments %s.',
			'woocommerce-payments'
		),
		pluginVersion
	);

/**
 * Re-renders the mounted notices once they are dismissed, e.g. the settings page's top notice when Klarna is
 * unchecked in its row.
 */
const dismissalListeners = new Set< () => void >();
const subscribeToDismissal = ( listener: () => void ) => {
	dismissalListeners.add( listener );
	return () => {
		dismissalListeners.delete( listener );
	};
};

// The server decides whether the notices show.
const getNotice = () => wcpaySettings.klarnaAutoEnablementNotice ?? null;

/**
 * Dismisses the notices telling merchants that Klarna was turned on automatically, for good, without confirming it.
 * Every mounted notice hides.
 *
 * @return The dismissed notice data, or null when no notice was showing.
 */
export const dismissKlarnaAutoEnablementNotices = () => {
	const notice = getNotice();
	if ( notice ) {
		wcpaySettings.klarnaAutoEnablementNotice = null;
		void saveOption( 'wcpay_klarna_auto_enablement_promo_dismissed', true );
		dismissalListeners.forEach( ( listener ) => listener() );
	}
	return notice;
};

/**
 * Returns the notice data, or null when no notice should show, and a function dismissing every notice for good and
 * confirming it with a snackbar.
 */
export const useKlarnaAutoEnablementNotice = () => {
	const notice = useSyncExternalStore( subscribeToDismissal, getNotice );

	const dismiss = useCallback( () => {
		const dismissed = dismissKlarnaAutoEnablementNotices();
		if ( ! dismissed ) {
			return;
		}
		void dispatch( 'core/notices' ).createSuccessNotice(
			__( 'Klarna will stay on.', 'woocommerce-payments' ),
			{
				id: 'wcpay-klarna-auto-enablement-dismissed',
				type: 'snackbar',
				explicitDismiss: true,
				actions: [
					{
						label: __(
							'View Klarna settings',
							'woocommerce-payments'
						),
						url: klarnaSettingsUrl,
					},
				],
			}
		);
	}, [] );

	return { notice, dismiss };
};
