/** @format */

/**
 * Internal dependencies
 */
import { feesDownloadEndpoint, getFeesCSVRequestURL } from '../resolvers';

describe( 'Fees report CSV download helpers', () => {
	it( 'exposes the REST endpoint constant', () => {
		expect( feesDownloadEndpoint ).toBe(
			'/wc/v3/payments/reports/fees/download'
		);
	} );

	it( 'serializes a query into the download URL', () => {
		// Plain local-time strings match how date picker filters arrive in
		// `getQuery()`. The forced America/New_York TZ in jest-global-setup
		// makes the start/end-of-day → UTC math deterministic across machines.
		const path = getFeesCSVRequestURL( {
			userEmail: 'merchant@example.com',
			locale: 'en_US',
			dateAfter: '2026-01-15 12:00:00',
			dateBefore: '2026-01-15 12:00:00',
			paymentMethodType: 'card',
			type: 'charge',
			search: [ 'pi_123', 'pi_456' ],
		} );

		const url = new URL( path, 'https://store.example.com' );
		expect( url.origin ).toBe( 'https://store.example.com' );
		expect( url.pathname ).toBe( '/wc/v3/payments/reports/fees/download' );
		expect( [ ...url.searchParams.entries() ].toSorted() ).toStrictEqual( [
			[ 'date_after', '2026-01-15 05:00:00' ],
			[ 'date_before', '2026-01-16 04:59:59' ],
			[ 'locale', 'en_US' ],
			[ 'payment_method_type', 'card' ],
			[ 'search[0]', 'pi_123' ],
			[ 'search[1]', 'pi_456' ],
			[ 'type[0]', 'charge' ],
			[ 'user_email', 'merchant@example.com' ],
		] );
		expect( path ).toContain( 'user_email=merchant%40example.com' );
	} );

	it( 'omits empty filters from the URL', () => {
		const path = getFeesCSVRequestURL( {
			userEmail: 'merchant@example.com',
		} );

		const url = new URL( path, 'https://store.example.com' );
		expect( url.origin ).toBe( 'https://store.example.com' );
		expect( url.pathname ).toBe( '/wc/v3/payments/reports/fees/download' );
		expect( [ ...url.searchParams.entries() ] ).toStrictEqual( [
			[ 'user_email', 'merchant@example.com' ],
		] );
	} );
} );
