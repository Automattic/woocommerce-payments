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

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
		document.execCommand = originalExecCommand;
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
		expect( screen.getAllByRole( 'link', { name: /Edit/ } ) ).toHaveLength(
			2
		);
	} );

	it( 'announces a copy and shows the check until 2 seconds after the latest copy', () => {
		jest.useFakeTimers();
		// jsdom has no clipboard, so the browser's copy command reports success.
		document.execCommand = jest.fn( () => true );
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

		fireEvent.click( button );
		expect( document.execCommand ).toHaveBeenCalledWith( 'copy' );
		expect( speak ).toHaveBeenCalledWith( 'Copied to clipboard' );
		expect( shownIconPath( button ) ).toBe( iconPath( check ) );

		act( () => jest.advanceTimersByTime( 1000 ) );
		fireEvent.click( button );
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
