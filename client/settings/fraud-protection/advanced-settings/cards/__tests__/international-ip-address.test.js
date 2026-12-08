/**
 * External dependencies
 */
import React from 'react';
import { getDefaultNormalizer, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import InternationalIPAddressRuleCard from '../international-ip-address';
import { renderRule, sellingLocations } from 'jest-utils/fraud-protection';

const renderCard = ( mode, { enabled, block }, countryCodes ) => {
	global.wcSettings = sellingLocations( mode, countryCodes );
	const { container } = renderRule( <InternationalIPAddressRuleCard />, {
		international_ip_address: { enabled, block },
	} );
	return within( container );
};

describe( 'International IP address card', () => {
	const originalWcSettings = global.wcSettings;
	const originalWcpaySettings = global.wcpaySettings;
	const toggleName = 'Enable International IP Address filter';
	const disabledMessage =
		"This filter is disabled because you're currently selling to all countries.";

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

	test( 'explains why the filter is unavailable when selling to all countries', () => {
		const card = renderCard( 'all', { enabled: false, block: false } );

		expect(
			card.getByRole( 'heading', { name: 'International IP Address' } )
		).toBeVisible();
		expect( card.getByText( disabledMessage ) ).toBeVisible();
		expect(
			card.queryByRole( 'checkbox', { name: toggleName } )
		).not.toBeInTheDocument();
		expect(
			card.queryByText( 'Information notice' )
		).not.toBeInTheDocument();
	} );

	test.each( [
		[
			'specific',
			false,
			false,
			'Orders from outside of the following countries will be screened by the filter:',
		],
		[
			'all_except',
			false,
			false,
			'Orders from the following countries will be screened by the filter:',
		],
		[
			'specific',
			true,
			false,
			'Orders from outside of the following countries will be screened by the filter:',
		],
		[
			'specific',
			true,
			true,
			'Orders from outside of the following countries will be blocked by the filter:',
		],
		[
			'specific',
			false,
			true,
			'Orders from outside of the following countries will be blocked by the filter:',
		],
	] )(
		'shows the %s rule with enabled set to %s and block set to %s',
		( mode, enabled, block, message ) => {
			const card = renderCard( mode, { enabled, block }, [ 'CA', 'US' ] );
			const toggle = card.getByRole( 'checkbox', { name: toggleName } );

			if ( enabled ) {
				expect( toggle ).toBeChecked();
			} else {
				expect( toggle ).not.toBeChecked();
			}
			expect( toggle ).toHaveAccessibleDescription(
				/This filter screens for IP addresses .*outside of your supported countries/
			);
			expect(
				card.getByRole( 'link', { name: /^IP addresses\b/ } )
			).toHaveAttribute(
				'href',
				'https://simple.wikipedia.org/wiki/IP_address'
			);
			expect(
				card.getByRole( 'link', { name: 'supported countries' } )
			).toHaveAttribute(
				'href',
				'admin.php?page=wc-settings&tab=general'
			);
			const noticeText = card.getByText( message ).textContent;
			expect( getDefaultNormalizer()( noticeText ) ).toBe(
				`${ message } Canada, United States`
			);
			expect(
				card.queryByText( disabledMessage )
			).not.toBeInTheDocument();
		}
	);
} );
