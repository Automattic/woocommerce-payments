/**
 * External dependencies
 */
import React from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import { speak } from '@wordpress/a11y';
import { check, copy } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { AccountDetails } from '../account-details';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

const accountId = 'acct_123456';

/** The path of an icon from `@wordpress/icons`, to tell which one a button shows. */
const iconPath = ( icon: React.ReactElement ) =>
	( icon.props as { children: React.ReactElement< { d: string } > } ).children
		.props.d;

const shownIconPath = ( button: HTMLElement ) =>
	button.querySelector( 'path' )?.getAttribute( 'd' );

describe( 'AccountDetails', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;
	const originalExecCommand = document.execCommand;
	const originalClipboard = navigator.clipboard;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
		document.execCommand = originalExecCommand;
		Object.defineProperty( navigator, 'clipboard', {
			value: originalClipboard,
			configurable: true,
		} );
		jest.useRealTimers();
		jest.clearAllMocks();
	} );

	it( 'renders Account ID, Business name, and Country with copy and edit actions', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				accountId: accountId,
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
		const editLinks = screen.getAllByRole( 'link', {
			name: 'Edit (opens in a new tab)',
		} );
		expect( editLinks ).toHaveLength( 2 );
		editLinks.forEach( ( link ) =>
			expect( link ).toHaveAttribute(
				'href',
				'https://dashboard.stripe.com/express'
			)
		);
	} );

	it( 'announces a copy and shows the check until 2 seconds after the latest copy', async () => {
		jest.useFakeTimers();
		// jsdom has no clipboard, so both browser copy routes report success.
		document.execCommand = jest.fn( () => true );
		Object.defineProperty( navigator, 'clipboard', {
			value: { writeText: jest.fn( () => Promise.resolve() ) },
			configurable: true,
		} );
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { accountId: accountId },
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			accountCountryName: '',
		};

		render( <AccountDetails /> );
		const button = screen.getByRole( 'button', {
			name: 'Copy Account ID',
		} );
		expect( shownIconPath( button ) ).toBe( iconPath( copy ) );

		// The copy can finish asynchronously, as it does in WordPress 7.2.
		const copyWith = async ( target: HTMLElement ) =>
			act( async () => {
				fireEvent.click( target );
			} );

		await copyWith( button );
		expect( speak ).toHaveBeenCalledWith( 'Copied to clipboard' );
		expect( shownIconPath( button ) ).toBe( iconPath( check ) );

		act( () => jest.advanceTimersByTime( 1000 ) );
		await copyWith( button );
		act( () => jest.advanceTimersByTime( 1500 ) );
		expect( shownIconPath( button ) ).toBe( iconPath( check ) );
		expect( button ).toHaveAccessibleName( 'Copy Account ID' );

		act( () => jest.advanceTimersByTime( 500 ) );
		expect( shownIconPath( button ) ).toBe( iconPath( copy ) );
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
