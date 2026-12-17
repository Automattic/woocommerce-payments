/**
 * External dependencies
 */
import React from 'react';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useMainPageNavigation } from './unsaved-changes-navigation';

/**
 * Navigates to the fraud protection sub-page via `@wordpress/route`, prompting to save first when
 * the main settings page has unsaved edits.
 */
export const FraudRulesLink = () => {
	const { handleLinkClick, dialog } = useMainPageNavigation();

	return (
		<>
			<Button
				variant="secondary"
				className="wcpay-settings-screen__fraud-rules-link"
				href={ wcpaySettingsScreenConfig.fraudRulesUrl }
				onClick={ handleLinkClick }
			>
				{ __( 'Configure', 'woocommerce-payments' ) }
			</Button>
			{ dialog }
		</>
	);
};
