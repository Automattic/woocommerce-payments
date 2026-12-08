/**
 * External dependencies
 */
import React from 'react';
import { within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { renderRule } from 'jest-utils/fraud-protection';
import IPAddressMismatchRuleCard from '../ip-address-mismatch';

describe( 'IP address mismatch card', () => {
	const originalWcpaySettings = global.wcpaySettings;

	beforeEach( () => {
		global.wcpaySettings = {
			...originalWcpaySettings,
			featureFlags: { isFRTReviewFeatureActive: false },
		};
	} );

	afterEach( () => {
		global.wcpaySettings = originalWcpaySettings;
	} );

	test.each( [
		[ 'disabled', false ],
		[ 'enabled', true ],
	] )(
		'shows the %s rule with its matching help and IP address link',
		( status, enabled ) => {
			const { container } = renderRule( <IPAddressMismatchRuleCard />, {
				ip_address_mismatch: { enabled, block: false },
			} );
			const card = within( container );
			expect(
				card.getByRole( 'heading', { name: 'IP Address Mismatch' } )
			).toBeVisible();

			const toggle = card.getByRole( 'checkbox', {
				name: 'Enable IP Address Mismatch filter',
				checked: enabled,
			} );
			expect( toggle ).toHaveAccessibleDescription(
				/This filter screens for customer's IP address .*in a different country than indicated in their billing address/
			);
			expect(
				card.getByRole( 'link', { name: /^IP address\b/ } )
			).toHaveAttribute(
				'href',
				'https://simple.wikipedia.org/wiki/IP_address'
			);
		}
	);
} );
