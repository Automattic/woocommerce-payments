/**
 * Internal dependencies
 */
import { createSiteTimezoneSetter } from 'jest-utils/site-timezone';
import { overrideProperty } from 'jest-utils/browser-state';

describe( 'Date/Time Formatting', () => {
	let dateFormatter: typeof import( 'wcpay/utils/date-time' );
	let restoreSettings: () => void;

	beforeAll( () => {
		// Configure the same WordPress date and Moment instances the formatter uses.
		jest.isolateModules( () => {
			const setSiteTimezone = createSiteTimezoneSetter();
			setSiteTimezone( {
				string: 'Africa/Johannesburg',
				offset: '2',
				abbr: 'SAST',
			} );
			dateFormatter = jest.requireActual( 'wcpay/utils/date-time' );
		} );
	} );

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			dateFormat: 'Y-m-d',
			timeFormat: 'H:i',
		} );
	} );

	afterEach( () => restoreSettings() );

	describe( 'formatDateTimeFromString', () => {
		it( 'should format using default WordPress settings', () => {
			const dateTime = '2024-10-23 15:28:26';
			const formatted = dateFormatter.formatDateTimeFromString(
				dateTime,
				{
					includeTime: true,
				}
			);

			expect( formatted ).toBe( '2024-10-23 / 17:28' );
		} );

		it( 'should use custom format if provided', () => {
			const dateTime = '2024-10-23 15:28:26';
			const options = { customFormat: 'd-m-Y H:i:s' };
			const formatted = dateFormatter.formatDateTimeFromString(
				dateTime,
				options
			);

			expect( formatted ).toBe( '23-10-2024 17:28:26' );
		} );

		it( 'should exclude time if includeTime is set to false', () => {
			const dateTime = '2024-10-23 15:28:26';
			const formatted =
				dateFormatter.formatDateTimeFromString( dateTime );

			expect( formatted ).toBe( '2024-10-23' );
		} );

		it( 'should use custom separator when provided', () => {
			const dateTime = '2024-10-23 15:28:26';
			const options = { separator: ' - ', includeTime: true };
			const formatted = dateFormatter.formatDateTimeFromString(
				dateTime,
				options
			);

			expect( formatted ).toBe( '2024-10-23 - 17:28' );
		} );

		it( 'uses the site default when a UTC string crosses the local day boundary', () => {
			const dateTime = '2024-10-23 23:28:26';
			const formatted = dateFormatter.formatDateTimeFromString(
				dateTime,
				{
					includeTime: true,
				}
			);

			expect( formatted ).toBe( '2024-10-24 / 01:28' );
		} );

		it( 'should respect explicitly provided timezone', () => {
			const dateTime = '2024-10-23 15:28:26';

			// Test with UTC timezone
			const formattedUTC = dateFormatter.formatDateTimeFromString(
				dateTime,
				{
					includeTime: true,
					timezone: 'UTC',
				}
			);
			expect( formattedUTC ).toBe( '2024-10-23 / 15:28' );

			// Test with New York timezone
			const formattedNY = dateFormatter.formatDateTimeFromString(
				dateTime,
				{
					includeTime: true,
					timezone: 'America/New_York',
				}
			);
			expect( formattedNY ).toBe( '2024-10-23 / 11:28' );
		} );
	} );

	describe( 'formatDateTimeFromTimestamp', () => {
		it( 'should format using default WordPress settings', () => {
			const timestamp = 1729766906; // 2024-10-24 10:48:26 UTC
			const formatted = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				{
					includeTime: true,
				}
			);

			expect( formatted ).toBe( '2024-10-24 / 12:48' );
		} );

		it( 'should use custom format if provided', () => {
			const timestamp = 1729766906; // 2024-10-24 10:48:26 UTC
			const options = { customFormat: 'd-m-Y H:i:s' };
			const formatted = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				options
			);

			expect( formatted ).toBe( '24-10-2024 12:48:26' );
		} );

		it( 'should exclude time if includeTime is set to false', () => {
			const timestamp = 1729766906; // 2024-10-24 10:48:26 UTC
			const formatted =
				dateFormatter.formatDateTimeFromTimestamp( timestamp );

			expect( formatted ).toBe( '2024-10-24' );
		} );

		it( 'should use custom separator when provided', () => {
			const timestamp = 1729766906; // 2024-10-24 10:48:26 UTC
			const options = {
				separator: ' - ',
				includeTime: true,
			};
			const formatted = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				options
			);

			expect( formatted ).toBe( '2024-10-24 - 12:48' );
		} );

		it( 'uses the site default when a Unix timestamp crosses the local day boundary', () => {
			const timestamp = 1729813706; // October 24 at 23:48:26 UTC.
			const formatted = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				{
					includeTime: true,
				}
			);

			expect( formatted ).toBe( '2024-10-25 / 01:48' );
		} );

		it( 'should respect explicitly provided timezone', () => {
			const timestamp = 1729766906; // 2024-10-24 10:48:26 UTC

			// Test with UTC timezone
			const formattedUTC = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				{
					includeTime: true,
					timezone: 'UTC',
				}
			);
			expect( formattedUTC ).toBe( '2024-10-24 / 10:48' );

			// Test with New York timezone
			const formattedNY = dateFormatter.formatDateTimeFromTimestamp(
				timestamp,
				{
					includeTime: true,
					timezone: 'America/New_York',
				}
			);
			expect( formattedNY ).toBe( '2024-10-24 / 06:48' );
		} );
	} );
} );

describe( 'The name of the timezone', () => {
	let dateFormatter: typeof import( 'wcpay/utils/date-time' );
	let setSiteTimezone: ReturnType< typeof createSiteTimezoneSetter >;
	let restoreSettings: () => void;

	beforeAll( () => {
		jest.isolateModules( () => {
			setSiteTimezone = createSiteTimezoneSetter();
			dateFormatter = jest.requireActual( 'wcpay/utils/date-time' );
		} );
	} );

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			dateFormat: 'Y-m-d',
			timeFormat: 'H:i',
		} );
	} );

	afterEach( () => restoreSettings() );

	// The abbreviation in the settings is the one of today, which can be another one than that of the date.
	it.each( [
		[ 'America/New_York', -4, 'EDT', '2026-12-31 / 08:15 EST' ],
		[ 'America/Sao_Paulo', -3, '-03', '2026-12-31 / 10:15 UTC-3' ],
		[ '', 5.5, '', '2026-12-31 / 18:45 UTC+5:30' ],
		[ '', 0, '', '2026-12-31 / 13:15 UTC' ],
	] )(
		'follows the time on a site with the timezone "%s" and the offset %d',
		( string, offset, abbr, expected ) => {
			setSiteTimezone( { string, offset, abbr } );

			expect(
				dateFormatter.formatDateTimeFromString( '2026-12-31 13:15:00', {
					includeTime: true,
					includeTimezone: true,
				} )
			).toBe( expected );
		}
	);

	it( 'is the one of summer for a time in summer', () => {
		setSiteTimezone( {
			string: 'America/New_York',
			offset: -5,
			abbr: 'EST',
		} );

		expect(
			// July 1, 2026, 13:15 UTC.
			dateFormatter.formatDateTimeFromTimestamp( 1782911700, {
				includeTime: true,
				includeTimezone: true,
			} )
		).toBe( '2026-07-01 / 09:15 EDT' );
	} );
} );

describe( 'formatPayoutDate', () => {
	let dateFormatter: typeof import( 'wcpay/utils/date-time' );
	let restoreSettings: () => void;

	beforeAll( () => {
		jest.isolateModules( () => {
			const setSiteTimezone = createSiteTimezoneSetter();
			setSiteTimezone( {
				string: 'America/Los_Angeles',
				offset: '-8',
				abbr: 'PST',
			} );
			dateFormatter = jest.requireActual( 'wcpay/utils/date-time' );
		} );
	} );

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			dateFormat: 'Y-m-d',
		} );
	} );

	afterEach( () => restoreSettings() );

	// The API gives a payout's date as milliseconds or as a UTC date-time.
	it.each( [
		[ 'a bank payout in milliseconds', 1798416000000, '2026-12-28' ],
		[ 'a bank payout as a string', '2026-12-28 00:00:00', '2026-12-28' ],
		[ 'an instant payout in milliseconds', 1798431947000, '2026-12-27' ],
		[
			'an instant payout as a string',
			'2026-12-28 04:25:47',
			'2026-12-27',
		],
	] )( 'gives the day of %s', ( caseName, date, expected ) => {
		expect( dateFormatter.formatPayoutDate( date ) ).toBe( expected );
	} );
} );
