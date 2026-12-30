/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	useGetSavingError,
	useAccountStatementDescriptor,
	useAccountStatementDescriptorKanji,
	useAccountStatementDescriptorKana,
	useAccountBusinessSupportEmail,
	useAccountBusinessSupportPhone,
	useManualCapture,
	useSavedCards,
	useCardPresentEligible,
	useStripeBilling,
} from 'wcpay/data/settings';
import { select } from '@wordpress/data';
import Transactions from '..';

jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		select: jest.fn(),
	} )
);

// Render the phone input synchronously here so the page-level tests don't trip
// over its Suspense boundary resolving after the test finishes.
jest.mock( 'wcpay/settings/phone-input/lazy', () =>
	jest.requireActual( 'wcpay/settings/phone-input' )
);
const settingsMock = {
	account_country: 'US',
};

select.mockReturnValue( {
	getSettings: () => settingsMock,
} );

jest.mock( 'wcpay/data/settings', () => ( {
	useAccountStatementDescriptor: jest.fn(),
	useAccountStatementDescriptorKanji: jest.fn(),
	useAccountStatementDescriptorKana: jest.fn(),
	useAccountBusinessSupportEmail: jest.fn(),
	useAccountBusinessSupportPhone: jest.fn(),
	useManualCapture: jest.fn(),
	useGetSavingError: jest.fn(),
	useSavedCards: jest.fn(),
	useDevMode: jest.fn(),
	useTestModeOnboarding: jest.fn(),
	useCardPresentEligible: jest.fn(),
	useStripeBilling: jest.fn(),
} ) );

describe( 'Settings - Transactions', () => {
	beforeEach( () => {
		useAccountStatementDescriptor.mockReturnValue( [ '', jest.fn() ] );
		useAccountStatementDescriptorKanji.mockReturnValue( [ '', jest.fn() ] );
		useAccountStatementDescriptorKana.mockReturnValue( [ '', jest.fn() ] );
		useAccountBusinessSupportEmail.mockReturnValue( [
			'test@test.com',
			jest.fn(),
		] );
		useAccountBusinessSupportPhone.mockReturnValue( [
			'+12345678901',
			jest.fn(),
		] );
		useManualCapture.mockReturnValue( [ false, jest.fn() ] );
		useGetSavingError.mockReturnValue( null );
		useSavedCards.mockReturnValue( [ false, jest.fn() ] );
		useCardPresentEligible.mockReturnValue( [ false ] );
		useStripeBilling.mockReturnValue( [ false, jest.fn() ] );
		window.wcpaySettings = {
			accountStatus: {
				country: 'US',
			},
		};
	} );

	it( 'displays the length of the bank statement input', async () => {
		const updateAccountStatementDescriptor = jest.fn();
		useAccountStatementDescriptor.mockReturnValue( [
			'Statement Name',
			updateAccountStatementDescriptor,
		] );

		render( <Transactions /> );

		expect( screen.getByText( '14 / 22' ) ).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Customer bank statement' ), {
			target: { value: 'New Statement Name' },
		} );

		expect( updateAccountStatementDescriptor ).toHaveBeenCalledWith(
			'New Statement Name'
		);
	} );

	it( 'displays the error message for the statement input', async () => {
		useAccountStatementDescriptor.mockReturnValue( [ '111', jest.fn() ] );
		useGetSavingError.mockReturnValue( {
			code: 'rest_invalid_param',
			message: 'Invalid parameter(s): account_statement_descriptor',
			data: {
				status: 400,
				params: {
					account_statement_descriptor:
						'Customer bank statement is invalid. It should not contain special characters: \' " * &lt; &gt;',
				},
				details: {
					account_statement_descriptor: {
						code: 'rest_invalid_pattern',
						message:
							'Customer bank statement is invalid. It should not contain special characters: \' " * &lt; &gt;',
						data: null,
					},
				},
			},
		} );

		render( <Transactions /> );

		expect( screen.getByText( '3 / 22' ) ).toBeInTheDocument();
		expect(
			screen.getByText(
				`Customer bank statement is invalid. It should not contain special characters: ' " * < >`
			)
		).toBeInTheDocument();
	} );

	it( 'display manual capture conflict notice', async () => {
		useStripeBilling.mockReturnValue( [ true, jest.fn() ] );

		render( <Transactions /> );
		expect(
			screen.getAllByText(
				/Manual capture is not available when Stripe Billing is active/i
			)[ 0 ]
		).toBeInTheDocument();
	} );

	it( 'display ipp payment notice', async () => {
		useCardPresentEligible.mockReturnValue( [ true ] );

		render( <Transactions /> );

		expect(
			screen.getByRole( 'link', { name: /In-Person Payments/i } )
		).toBeInTheDocument();

		expect(
			screen.getByText( new RegExp( 'The setting is not applied to' ) )
		).toBeInTheDocument();
	} );

	it( "shouldn't display ipp payment notice when it is not eligible for card present", async () => {
		useCardPresentEligible.mockReturnValue( [ false ] );

		render( <Transactions /> );

		expect(
			screen.queryByRole( 'link', { name: /In-Person Payments/i } )
		).not.toBeInTheDocument();

		expect(
			screen.queryByText( new RegExp( 'The setting is not applied to' ) )
		).not.toBeInTheDocument();
	} );

	it( 'display support email and phone inputs', async () => {
		render( <Transactions /> );
		expect(
			screen.getByLabelText( 'Support phone number (required)' )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Support email' ) ).toBeInTheDocument();
	} );

	it( 'display customer bank statements for JP', async () => {
		const settingsMockCountryJP = {
			account_country: 'JP',
		};

		select.mockReturnValue( {
			getSettings: () => settingsMockCountryJP,
		} );
		render( <Transactions /> );

		expect(
			await screen.findByText( 'Use only latin characters.' )
		).toBeInTheDocument();
		expect(
			await screen.findByText( 'Use only kanji characters.' )
		).toBeInTheDocument();
		expect(
			await screen.findByText( 'Use only kana characters.' )
		).toBeInTheDocument();
	} );
} );
