/**
 * External dependencies
 */
import React from 'react';
import { within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { renderRule, sellingLocations } from 'jest-utils/fraud-protection';
import AVSMismatchRuleCard from '../avs-mismatch';

const renderCard = ( mode, countries ) => {
	global.wcSettings = sellingLocations( mode, countries );
	const { container } = renderRule( <AVSMismatchRuleCard />, {
		avs_verification: { enabled: false, block: false },
	} );
	return within( container );
};

describe( 'AVS mismatch card', () => {
	const originalWcSettings = global.wcSettings;
	const originalWcpaySettings = global.wcpaySettings;
	const toggleName = 'Enable AVS Mismatch filter';

	beforeEach( () => {
		global.wcpaySettings = {
			...originalWcpaySettings,
			featureFlags: { isFRTReviewFeatureActive: false },
		};
	} );

	afterEach( () => {
		global.wcSettings = originalWcSettings;
		global.wcpaySettings = originalWcpaySettings;
	} );

	test( 'offers the filter without a warning when selling to all countries', () => {
		const card = renderCard( 'all' );
		const toggle = card.getByRole( 'checkbox', { name: toggleName } );
		expect(
			card.getByRole( 'heading', { name: 'AVS Mismatch' } )
		).toBeVisible();
		expect( toggle ).not.toBeChecked();
		expect( toggle ).toHaveAccessibleDescription(
			/The payment will be blocked if the two post codes do not match/
		);
		expect( card.queryByText( 'Warning notice' ) ).not.toBeInTheDocument();
	} );

	test( 'does not warn when a specific selling location supports AVS', () => {
		const card = renderCard( 'specific', [ 'US', 'DE' ] );
		expect( card.queryByText( 'Warning notice' ) ).not.toBeInTheDocument();
	} );

	test( 'warns when no specific selling location supports AVS', () => {
		const card = renderCard( 'specific', [ 'DE' ] );
		expect( card.getByText( 'Warning notice' ) ).toBeInTheDocument();
		expect(
			card.getByRole( 'link', { name: 'selling locations' } )
		).toHaveAttribute( 'href', 'admin.php?page=wc-settings&tab=general' );
	} );

	test( 'warns when every AVS-supported country is excluded', () => {
		const card = renderCard( 'all_except', [ 'US', 'CA', 'GB' ] );
		expect( card.getByText( 'Warning notice' ) ).toBeInTheDocument();
	} );

	test( 'does not warn when only some AVS-supported countries are excluded', () => {
		const card = renderCard( 'all_except', [ 'US', 'CA' ] );
		expect( card.queryByText( 'Warning notice' ) ).not.toBeInTheDocument();
	} );
} );
