/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { getAdminUrl } from 'wcpay/utils';
import StripeBillingSection from './stripe-billing-section';

/**
 * Renders the Subscriptions section shown when WooCommerce Subscriptions is active.
 *
 * WooCommerce Subscriptions is what handles subscriptions, so the section says
 * so first. Stripe Billing is an optional alternative billing engine for US
 * stores only, and is shown below that status, never on its own.
 *
 * @return {JSX.Element} Rendered subscriptions section.
 */
const SubscriptionsSection: React.FC = () => (
	<>
		<h4>{ __( 'Subscriptions', 'woocommerce-payments' ) }</h4>
		<p>
			{ interpolateComponents( {
				mixedString: __(
					'WooCommerce Subscriptions is active and manages your subscriptions. {{settingsLink}}Manage subscription settings{{/settingsLink}}',
					'woocommerce-payments'
				),
				components: {
					settingsLink: (
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- children injected by interpolateComponents
						<a
							href={ getAdminUrl( {
								page: 'wc-settings',
								tab: 'subscriptions',
							} ) }
						/>
					),
				},
			} ) }
		</p>
		{ wcpaySettings.isStripeBillingEligible && (
			<>
				<p className="advanced-settings__stripe-billing-lead-in">
					{ __(
						'Optionally, US stores can use Stripe Billing instead for future subscriptions.',
						'woocommerce-payments'
					) }
				</p>
				<StripeBillingSection />
			</>
		) }
	</>
);

export default SubscriptionsSection;
