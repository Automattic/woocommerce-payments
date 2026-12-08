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
