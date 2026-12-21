/**
 * External dependencies
 */
import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { AccountDetails } from '../account-details';

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );

jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useCopyToClipboard:
		( unusedText: string, onSuccess: () => void ) =>
		( node: HTMLElement | null ) => {
			if ( node ) {
				node.onclick = onSuccess;
			}
		},
} ) );

describe( 'AccountDetails', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	afterEach( () => {
		jest.useRealTimers();
		jest.clearAllMocks();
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
		const editLinks = screen.getAllByRole( 'link', { name: /Edit/ } );
		expect( editLinks ).toHaveLength( 2 );
		editLinks.forEach( ( link ) =>
			expect( link ).toHaveAttribute(
				'href',
				'https://dashboard.stripe.com/express'
			)
		);
	} );

	it( 'announces and swaps the copy button label then reverts after two seconds', () => {
		jest.useFakeTimers();
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { accountId: 'acct_123456' },
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			accountCountryName: '',
		};

		render( <AccountDetails /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Copy Account ID' } )
		);
		expect( speak ).toHaveBeenCalledWith( 'Account ID copied' );
		expect(
			screen.getByRole( 'button', { name: 'Account ID copied' } )
		).toBeInTheDocument();

		act( () => {
			jest.advanceTimersByTime( 2000 );
		} );
		expect(
			screen.getByRole( 'button', { name: 'Copy Account ID' } )
		).toBeInTheDocument();
	} );

	it.each( [
		[
			'omits Edit links when accountLink is false',
			{
				accountId: 'acct_123',
				businessName: 'Test Store',
				accountLink: false,
			},
			'United States',
			0,
		],
		[
			'renders only available rows for partial account data',
			{ accountId: 'acct_123', accountLink: 'https://example.com' },
			'',
			0,
		],
	] )(
		'%s',
		(
			unusedLabel,
			accountStatus,
			accountCountryName,
			expectedEditLinks
		) => {
			( global as Record< string, unknown > ).wcpaySettings = {
				accountStatus,
			};
			( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
				{
					accountCountryName,
				};

			render( <AccountDetails /> );
			expect( screen.getByText( 'acct_123' ) ).toBeInTheDocument();
			expect(
				screen.queryAllByRole( 'link', { name: /Edit/ } )
			).toHaveLength( expectedEditLinks );
		}
	);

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
