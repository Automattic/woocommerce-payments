/**
 * External dependencies
 */
import momentLib from 'moment';

/**
 * Internal dependencies
 */
import { getDepositDate, getDepositMonthlyAnchorLabel } from '../';

declare const global: {
	wcpaySettings: {
		dateFormat: string;
	};
};

// Mock dateI18n
jest.mock( '@wordpress/date', () => ( {
	dateI18n: jest.fn( ( format, date ) => {
		return jest
			.requireActual( '@wordpress/date' )
			.dateI18n( format, date, 'UTC' ); // Ensure UTC is used
	} ),
} ) );

describe( 'Deposits Overview Utils / getDepositDate', () => {
	let incomingSettings: typeof global.wcpaySettings;

	beforeEach( () => {
		incomingSettings = global.wcpaySettings;
		global.wcpaySettings = {
			...incomingSettings,
			dateFormat: 'F j, Y',
		};
	} );

	afterEach( () => {
		global.wcpaySettings = incomingSettings;
	} );

	test( 'returns a display value without a deposit', () => {
		expect( getDepositDate() ).toEqual( '—' );
	} );

	test( 'Returns a well-formated date', () => {
		const deposit = {
			date: new Date( '2019-04-18' ).getTime(),
		};

		expect( getDepositDate( deposit ) ).toEqual( 'April 18, 2019' );
	} );
} );

describe( 'Deposits Overview Utils / getDepositMonthlyAnchorLabel', () => {
	const legacyEnglishLocale = 'en-wcpay-test';
	let incomingLocale: string;

	beforeEach( () => {
		incomingLocale = momentLib.locale();
		jest.useFakeTimers( { now: new Date( '2024-01-15T12:00:00Z' ) } );
		// Model the older WordPress English locale that omits ordinal suffixes.
		momentLib.defineLocale( legacyEnglishLocale, {
			parentLocale: 'en',
			ordinal: String,
		} );
	} );

	afterEach( () => {
		momentLib.defineLocale( legacyEnglishLocale, null );
		momentLib.locale( incomingLocale );
		jest.useRealTimers();
	} );

	const expectedLabels = [
		{ label: '1st', value: 1 },
		{ label: '2nd', value: 2 },
		{ label: '3rd', value: 3 },
		{ label: '4th', value: 4 },
		{ label: '11th', value: 11 },
		{ label: '12th', value: 12 },
		{ label: '13th', value: 13 },
		{ label: '21st', value: 21 },
		{ label: '22nd', value: 22 },
		{ label: '23rd', value: 23 },
		{
			label: 'Last day of the month',
			value: 31,
		},
	];

	test( 'returns the expected label', () => {
		expectedLabels.forEach( ( expectedLabel ) => {
			expect(
				getDepositMonthlyAnchorLabel( {
					monthlyAnchor: expectedLabel.value,
				} )
			).toBe( expectedLabel.label );
		} );
	} );

	test( 'returns a lowercase value with false capitalize argument', () => {
		expect(
			getDepositMonthlyAnchorLabel( {
				monthlyAnchor: 31,
				capitalize: false,
			} )
		).toBe( 'last day of the month' );
	} );
} );
