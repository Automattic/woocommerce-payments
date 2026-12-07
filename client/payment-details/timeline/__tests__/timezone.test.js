/** @format */
/**
 * External dependencies
 */
import { createRequire } from 'node:module';
import { render, screen, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PaymentDetailsTimeline from '../';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';

jest.mock( 'wcpay/data/timeline', () => ( {
	useTimeline: jest.fn(),
} ) );

const timelineStore = jest.requireMock( 'wcpay/data/timeline' );
// Set the WordPress date instance used by WooCommerce's Timeline.
const { getSettings, setSettings } = jest.requireActual(
	createRequire( require.resolve( '@woocommerce/components' ) ).resolve(
		'@wordpress/date'
	)
);
const authorizationTime = Date.parse( '2026-01-15T23:30:00Z' );

describe( 'PaymentDetailsTimeline timezone', () => {
	test( 'renders timeline dates in the site timezone', () => {
		const incomingDateSettings = getSettings();
		const restoreTimeline = overrideProperty(
			timelineStore,
			'useTimeline',
			() => ( {
				timeline: [
					{
						amount: 7900,
						currency: 'USD',
						datetime: authorizationTime / 1000,
						type: 'authorized',
					},
				],
				timelineError: null,
				isLoading: false,
			} )
		);
		const restorePaymentSettings = overrideProperty(
			window,
			'wcpaySettings',
			{
				zeroDecimalCurrencies: [],
				connect: {
					country: 'US',
				},
				currencyData: {
					US: {
						code: 'USD',
						symbol: '$',
						symbolPosition: 'left',
						thousandSeparator: ',',
						decimalSeparator: '.',
						precision: 2,
					},
				},
				dateFormat: 'M j, Y',
			}
		);
		const clock = installScopedBrowserClock( {
			now: authorizationTime,
			dateOnly: true,
		} );
		try {
			// January 15 in the New York browser is already January 16 in Athens.
			setSettings( {
				...incomingDateSettings,
				timezone: {
					string: 'Europe/Athens',
					offset: '2',
					offsetFormatted: '+02:00',
					abbr: 'EET',
				},
			} );
			render( <PaymentDetailsTimeline paymentIntentId="pi_test" /> );

			const siteDay = screen.getByText( 'January 16, 2026' );
			expect( siteDay ).toBeVisible();
			expect(
				within( siteDay.closest( 'li' ) ).getByText(
					'A payment of $79.00 was successfully authorized.'
				)
			).toBeVisible();
			expect(
				screen.queryByText( 'January 15, 2026' )
			).not.toBeInTheDocument();
		} finally {
			restoreTimeline();
			clock.restore();
			restorePaymentSettings();
			setSettings( incomingDateSettings );
		}
	} );
} );
