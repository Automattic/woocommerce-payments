/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen } from '@testing-library/react';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { AccountDetails } from '../account-details';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

// jsdom has no clipboard, so the test reports a successful copy itself.
let reportCopied: () => void;
jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useCopyToClipboard: ( text: string, onSuccess: () => void ) => {
		reportCopied = onSuccess;
		return jest.fn();
	},
} ) );

describe( 'AccountDetails', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'renders Account ID, Business name, and Country with copy and edit actions', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				accountId: 'acct_123456',
				businessName: 'WooTesting Store',
				country: 'US',
				accountLink: 'https://dashboard.stripe.com/express',
			},
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			accountCountryName: 'United States',
		};

		render( <AccountDetails /> );

		expect( screen.getByText( 'acct_123456' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Copy Account ID' } )
		).toBeInTheDocument();
		expect( screen.getByText( 'WooTesting Store' ) ).toBeInTheDocument();
		expect( screen.getByText( 'United States' ) ).toBeInTheDocument();
		expect( screen.getAllByRole( 'link', { name: /Edit/ } ) ).toHaveLength(
			2
		);
	} );

	it( 'announces a copied Account ID and keeps the copy button name', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { accountId: 'acct_123456' },
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			accountCountryName: '',
		};

		render( <AccountDetails /> );
		act( () => reportCopied() );

		expect( speak ).toHaveBeenCalledWith( 'Copied to clipboard' );
		expect(
			screen.getByRole( 'button', { name: 'Copy Account ID' } )
		).toBeInTheDocument();
	} );

	it( 'renders nothing when no account details are available', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {},
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			accountCountryName: '',
		};

		const { container } = render( <AccountDetails /> );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
