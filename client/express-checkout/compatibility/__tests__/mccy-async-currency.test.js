/**
 * Internal dependencies
 */
import { installScopedBrowserClock } from 'jest-utils/browser-state';
import { replaceProperties } from '../../__fixtures__/properties';

const FILTER = 'wcpay.express-checkout.resolved-currency';

describe( 'MCCY async-renderer currency resolver', () => {
	let applyFilters, clock, restoreGlobals;

	beforeEach( () => {
		clock = installScopedBrowserClock();
		restoreGlobals = replaceProperties( window, {
			wcpayAsyncPriceConfig: undefined,
			wcpayAsyncCurrency: undefined,
		} );
		jest.isolateModules( () => {
			( { applyFilters } = require( '@wordpress/hooks' ) );
			require( '../mccy-async-currency' );
		} );
	} );

	afterEach( () => {
		try {
			clock.restore();
		} finally {
			restoreGlobals();
		}
	} );

	test( 'returns the upstream value when async mode is not active', async () => {
		const result = await applyFilters(
			FILTER,
			Promise.resolve( 'usd' ),
			{}
		);

		expect( result ).toBe( 'usd' );
	} );

	test( 'returns the upstream value when wcpayAsyncCurrency global is missing', async () => {
		global.wcpayAsyncPriceConfig = {};

		const result = await applyFilters(
			FILTER,
			Promise.resolve( 'usd' ),
			{}
		);

		expect( result ).toBe( 'usd' );
	} );

	test( 'resolves with the renderer-reported currency code', async () => {
		global.wcpayAsyncPriceConfig = {};
		window.wcpayAsyncCurrency = { ready: Promise.resolve( 'EUR' ) };

		const timerCount = clock.getTimerCount();
		const piped = applyFilters( FILTER, Promise.resolve( 'usd' ), {} );

		await expect( piped ).resolves.toBe( 'eur' );
		expect( clock.getTimerCount() ).toBe( timerCount );
	} );

	test( 'falls back to upstream when the renderer reports an empty value', async () => {
		global.wcpayAsyncPriceConfig = {};
		window.wcpayAsyncCurrency = { ready: Promise.resolve( '' ) };

		const piped = applyFilters( FILTER, Promise.resolve( 'usd' ), {} );

		await expect( piped ).resolves.toBe( 'usd' );
	} );

	test( 'hard watchdog falls back to upstream if the renderer never resolves', async () => {
		global.wcpayAsyncPriceConfig = {};
		const renderer = Promise.withResolvers();
		window.wcpayAsyncCurrency = { ready: renderer.promise };
		const report = jest.fn();
		const piped = applyFilters( FILTER, Promise.resolve( 'usd' ), {} ).then(
			report
		);
		try {
			await clock.advanceByAsync( 6000 );
			expect( report ).toHaveBeenCalledWith( 'usd' );
		} finally {
			renderer.resolve( '' );
			await piped;
		}
	} );
} );
