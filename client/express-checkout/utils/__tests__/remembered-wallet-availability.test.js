/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';

const STORAGE_KEY = 'wcpay_express_wallet_availability';
const PUBLISHABLE_KEY = 'pk_test_123';
const ACCOUNT_ID = 'acct_123';
const CHECK_KEY = 'priced-usd-payment-undefined-card';
const CONTEXT = `${ PUBLISHABLE_KEY }|${ ACCOUNT_ID }|${ CHECK_KEY }`;
const OTHER_CONTEXT = `${ PUBLISHABLE_KEY }|${ ACCOUNT_ID }|priced-eur-payment-undefined-card`;
const NOW = Date.UTC( 2026, 11, 15, 9, 0, 0 );
const MINUTE_MS = 60 * 1000;
const HOUR_MS = 60 * MINUTE_MS;
const DAY_MS = 24 * HOUR_MS;
const STORED_METHODS = { applePay: true, googlePay: false, amazonPay: true };

describe( 'remembered wallet availability', () => {
	let getRememberedAvailabilityContext,
		readRememberedAvailability,
		rememberAvailability;
	let restoreSettings;

	const setParams = ( params ) => {
		restoreSettings = replaceProperties( window, {
			wcpayExpressCheckoutParams: params,
		} );
	};

	const seed = ( entries ) =>
		localStorage.setItem( STORAGE_KEY, JSON.stringify( entries ) );

	const readStored = () =>
		JSON.parse(
			localStorage.getItem( 'wcpay_express_wallet_availability' )
		);

	beforeEach( () => {
		jest.useFakeTimers( { now: NOW } );
		localStorage.clear();
		restoreSettings = () => undefined;
		jest.isolateModules( () => {
			( {
				getRememberedAvailabilityContext,
				readRememberedAvailability,
				rememberAvailability,
			} = require( '../remembered-wallet-availability' ) );
		} );
	} );

	afterEach( () => {
		restoreSettings();
		localStorage.clear();
		jest.useRealTimers();
	} );

	describe( 'getRememberedAvailabilityContext', () => {
		it( 'keys the context on the account and the check', () => {
			setParams( {
				flags: { isWalletAvailabilityRemembered: true },
				stripe: {
					publishableKey: PUBLISHABLE_KEY,
					accountId: ACCOUNT_ID,
				},
			} );

			expect( getRememberedAvailabilityContext( CHECK_KEY ) ).toBe(
				'pk_test_123|acct_123|priced-usd-payment-undefined-card|{"useConfirmationToken":true,"isManualCaptureEnabled":false}'
			);
		} );

		// Both change the options the hidden check gives Stripe.
		it.each( [
			[
				'manual capture',
				{ isWalletAvailabilityRemembered: true },
				true,
				'pk_test_123|acct_123|priced-usd-payment-undefined-card|{"useConfirmationToken":true,"isManualCaptureEnabled":true}',
			],
			[
				'confirmation tokens off',
				{
					isWalletAvailabilityRemembered: true,
					isEceUsingConfirmationTokens: false,
				},
				false,
				'pk_test_123|acct_123|priced-usd-payment-undefined-card|{"useConfirmationToken":false,"isManualCaptureEnabled":false}',
			],
		] )(
			'keys the context on %s',
			( _, flags, isManualCapture, expectedContext ) => {
				setParams( {
					flags,
					is_manual_capture: isManualCapture,
					stripe: {
						publishableKey: PUBLISHABLE_KEY,
						accountId: ACCOUNT_ID,
					},
				} );

				expect( getRememberedAvailabilityContext( CHECK_KEY ) ).toBe(
					expectedContext
				);
			}
		);

		it.each( [
			[
				'the store turns it off',
				{ isWalletAvailabilityRemembered: false },
				{ publishableKey: PUBLISHABLE_KEY, accountId: ACCOUNT_ID },
			],
			[
				'the flag is missing',
				{},
				{ publishableKey: PUBLISHABLE_KEY, accountId: ACCOUNT_ID },
			],
			[
				'the flag is not exactly true',
				{ isWalletAvailabilityRemembered: '1' },
				{ publishableKey: PUBLISHABLE_KEY, accountId: ACCOUNT_ID },
			],
			[
				'the publishable key is empty',
				{ isWalletAvailabilityRemembered: true },
				{ publishableKey: '', accountId: ACCOUNT_ID },
			],
			[
				'the account ID is missing',
				{ isWalletAvailabilityRemembered: true },
				{ publishableKey: PUBLISHABLE_KEY },
			],
		] )( 'returns null when %s', ( _, flags, stripe ) => {
			setParams( { flags, stripe } );

			expect( getRememberedAvailabilityContext( CHECK_KEY ) ).toBeNull();
		} );
	} );

	describe( 'readRememberedAvailability', () => {
		it( 'returns an answer stored an hour ago', () => {
			seed( {
				[ CONTEXT ]: { at: NOW - HOUR_MS, methods: STORED_METHODS },
			} );

			expect( readRememberedAvailability( CONTEXT ) ).toEqual( {
				applePay: true,
				googlePay: false,
				amazonPay: true,
			} );
		} );

		it.each( [
			[ 'nothing is stored', () => undefined ],
			[
				'the item is not JSON',
				() => localStorage.setItem( STORAGE_KEY, '{not json' ),
			],
			[
				'the item is a JSON array',
				() =>
					localStorage.setItem(
						STORAGE_KEY,
						JSON.stringify( [ STORED_METHODS ] )
					),
			],
			[
				'a wallet is missing from the entry',
				() =>
					seed( {
						[ CONTEXT ]: {
							at: NOW - HOUR_MS,
							methods: { applePay: true, amazonPay: true },
						},
					} ),
			],
			[
				'the entry is older than 24 hours',
				() =>
					seed( {
						[ CONTEXT ]: {
							at: NOW - DAY_MS - 1,
							methods: STORED_METHODS,
						},
					} ),
			],
			[
				'the entry is dated in the future',
				() =>
					seed( {
						[ CONTEXT ]: {
							at: NOW + MINUTE_MS,
							methods: STORED_METHODS,
						},
					} ),
			],
			[
				'only another context has an entry',
				() =>
					seed( {
						[ OTHER_CONTEXT ]: {
							at: NOW - HOUR_MS,
							methods: STORED_METHODS,
						},
					} ),
			],
		] )( 'returns null when %s', ( _, arrange ) => {
			arrange();

			expect( readRememberedAvailability( CONTEXT ) ).toBeNull();
		} );

		it( 'returns null when storage cannot be read', () => {
			const getItem = jest
				.spyOn( Storage.prototype, 'getItem' )
				.mockImplementation( () => {
					throw new Error( 'SecurityError' );
				} );
			try {
				expect( readRememberedAvailability( CONTEXT ) ).toBeNull();
			} finally {
				getItem.mockRestore();
			}
		} );
	} );

	describe( 'rememberAvailability', () => {
		it( 'stores exactly the three wallets, dated now', () => {
			rememberAvailability( CONTEXT, { applePay: true, link: true } );

			expect( readStored() ).toEqual( {
				'pk_test_123|acct_123|priced-usd-payment-undefined-card': {
					at: NOW,
					methods: {
						applePay: true,
						googlePay: false,
						amazonPay: false,
					},
				},
			} );
		} );

		it( "keeps another context's fresh entry and drops an expired one", () => {
			const EXPIRED_CONTEXT = `${ PUBLISHABLE_KEY }|${ ACCOUNT_ID }|priced-gbp-payment-undefined-card`;
			seed( {
				[ OTHER_CONTEXT ]: {
					at: NOW - HOUR_MS,
					methods: STORED_METHODS,
				},
				[ EXPIRED_CONTEXT ]: {
					at: NOW - DAY_MS - 1,
					methods: STORED_METHODS,
				},
			} );

			rememberAvailability( CONTEXT, STORED_METHODS );

			expect( Object.keys( readStored() ).sort() ).toEqual( [
				'pk_test_123|acct_123|priced-eur-payment-undefined-card',
				'pk_test_123|acct_123|priced-usd-payment-undefined-card',
			] );
			expect(
				readStored()[
					'pk_test_123|acct_123|priced-eur-payment-undefined-card'
				]
			).toEqual( {
				at: NOW - HOUR_MS,
				methods: { applePay: true, googlePay: false, amazonPay: true },
			} );
		} );

		it( 'does not throw when storage cannot be written', () => {
			const setItem = jest
				.spyOn( Storage.prototype, 'setItem' )
				.mockImplementation( () => {
					throw new Error( 'QuotaExceededError' );
				} );
			try {
				expect( () =>
					rememberAvailability( CONTEXT, STORED_METHODS )
				).not.toThrow();
			} finally {
				setItem.mockRestore();
			}
		} );

		it( 'writes the same answer once per page view, and again when it changes', () => {
			const setItem = jest.spyOn( Storage.prototype, 'setItem' );
			try {
				rememberAvailability( CONTEXT, STORED_METHODS );
				rememberAvailability( CONTEXT, STORED_METHODS );
				expect( setItem ).toHaveBeenCalledTimes( 1 );

				rememberAvailability( CONTEXT, {
					...STORED_METHODS,
					googlePay: true,
				} );
				expect( setItem ).toHaveBeenCalledTimes( 2 );
			} finally {
				setItem.mockRestore();
			}
		} );
	} );
} );
