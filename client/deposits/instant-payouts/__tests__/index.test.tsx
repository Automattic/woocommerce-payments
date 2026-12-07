/**
 * External dependencies
 */
import { screen, within } from '@testing-library/react';
import { rest } from 'msw';

/**
 * Internal dependencies
 */
import {
	overrideProperty,
	trackIsolatedReactDocument,
} from 'jest-utils/browser-state';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';
import { server } from 'jest-utils/msw-server';

const ENDPOINT = '/wc/v3/payments/deposits';
const CONFIRMATION = 'Instant payout';
const USD = 'usd';
const EUR = 'eur';
const CAD = 'cad';
const BALANCE = 12345;
const euroFee = 185;
const euroNet = 12160;
const addWindowListener = window.addEventListener;
const completedPayout = {
	id: 'po_instant_123',
	currency: EUR,
	amount: euroNet,
	status: 'in_transit',
};

const currencyFormat = {
	symbolPosition: 'left',
	thousandSeparator: ',',
	decimalSeparator: '.',
	precision: 2,
};

const balancesResponse = ( payoutAmount: number ) => ( {
	account: { default_currency: CAD, deposits_schedule: { delay_days: 2 } },
	deposit: { last_paid: [] },
	balance: {
		pending: [],
		available: [
			{ amount: 22700, currency: CAD, source_types: [] },
			{ amount: 18000, currency: USD, source_types: [] },
			{
				amount: payoutAmount === 0 ? 4211 : 17000,
				currency: EUR,
				source_types: [],
			},
		],
		instant: [ USD, EUR ].map( ( currency ) => {
			// Retain the USD presentation fixture from the original modal test.
			const amounts =
				currency === EUR
					? { fee: euroFee, net: euroNet }
					: { fee: 123, net: 12222 };
			return {
				amount: payoutAmount,
				currency,
				...( payoutAmount ? amounts : { fee: 0, net: 0 } ),
				fee_percentage: 1.5,
			};
		} ),
	},
} );

function createBalances( container: HTMLElement ) {
	const React = jest.requireActual< typeof import( 'react' ) >( 'react' );
	const { act, cleanup, fireEvent, render, waitFor } = jest.requireActual<
		typeof import( '@testing-library/react/pure' )
	>( '@testing-library/react/pure' );
	const { register, select, subscribe } =
		jest.requireActual< typeof import( '@wordpress/data' ) >(
			'@wordpress/data'
		);
	const { getHistory } = jest.requireActual<
		typeof import( '@woocommerce/navigation' )
	>( '@woocommerce/navigation' );
	const { store } = jest.requireActual( 'wcpay/data/deposits' );
	const { store: noticesStore } = jest.requireActual(
		require.resolve( '@wordpress/notices', {
			paths: [ require.resolve( '@wordpress/core-data' ) ],
		} )
	);
	register( noticesStore );
	const { default: AccountBalances } = jest.requireActual<
		typeof import( 'wcpay/components/account-balances' )
	>( 'wcpay/components/account-balances' );
	const balances = React.createElement( AccountBalances );
	let view;
	try {
		view = render( balances, { container } );
	} catch ( error ) {
		cleanup();
		throw error;
	}

	return {
		act,
		fireEvent,
		waitFor,
		unmount: view.unmount,
		changeCurrency: ( url: URL ) => {
			getHistory().replace( {
				pathname: url.pathname,
				search: url.search,
				hash: url.hash,
			} );
			view.rerender( React.createElement( AccountBalances ) );
		},
		deposits: select( store ),
		notices: select( noticesStore ),
		subscribe,
	};
}

function mountBalances( container: HTMLElement ) {
	// Both the deposits hook and its action use the default registry. Load
	// the consumer and the real admin notices store into the same local registry.
	let application!: ReturnType< typeof createBalances >;
	jest.isolateModules( () => {
		application = createBalances( container );
	} );
	return application;
}

test( 'confirms the selected currency and records the instant payout', async () => {
	const restoreSettings = overrideProperty( globalThis, 'wcpaySettings', {
		accountDefaultCurrency: CAD,
		zeroDecimalCurrencies: [],
		connect: { country: 'US' },
		currencyData: {
			US: { ...currencyFormat, code: 'USD', symbol: '$' },
			CA: { ...currencyFormat, code: 'CAD', symbol: 'CA$' },
			FR: { ...currencyFormat, code: 'EUR', symbol: '€' },
		},
	} );
	const previousUrl = window.location.href;
	const previousHistoryState = window.history.state;
	const bodyClass = document.body.getAttribute( 'class' );
	const balanceUrl = ( currency: string ) => {
		const url = new URL( previousUrl );
		url.searchParams.set( 'selected_currency', currency );
		return url;
	};

	let respond!: () => void;
	const response = new Promise< void >( ( resolve ) => {
		respond = resolve;
	} );
	const posts: unknown[] = [];
	let overviews = 0;
	const restoreAnnouncements = preserveWordPressAnnouncements();
	const liveRegions = '#a11y-speak-intro-text, .a11y-speak-region';
	const originalRegions = new Set( document.querySelectorAll( liveRegions ) );
	const originalStyles = new Set(
		document.head.querySelectorAll( 'style[data-emotion]' )
	);
	const historyListeners: EventListenerOrEventListenerObject[] = [];
	let restoreDocument:
		ReturnType< typeof trackIsolatedReactDocument > | undefined;
	const container = document.body.appendChild(
		document.createElement( 'div' )
	);
	server.use(
		rest.get( `${ ENDPOINT }/overview-all`, ( request, reply, context ) => {
			overviews += 1;
			return reply(
				context.json(
					balancesResponse( overviews === 1 ? BALANCE : 0 )
				)
			);
		} ),
		rest.post( ENDPOINT, async ( request, reply, context ) => {
			posts.push( {
				method: request.method,
				path: request.url.pathname,
				body: await request.json(),
			} );
			await response;
			return reply( context.json( completedPayout ) );
		} )
	);

	const dialog = () =>
		within( screen.getByRole( 'dialog', { name: CONFIRMATION } ) );
	const queryDialog = () =>
		screen.queryByRole( 'dialog', { name: CONFIRMATION } );
	let app: ReturnType< typeof mountBalances > | undefined;

	const resolving = ( currency: string ) =>
		app?.deposits.isResolving( 'getInstantDeposit', [ currency ] );
	const hasPendingPayout = () => [ USD, EUR, CAD ].some( resolving );
	const settleRequest = async (
		application: ReturnType< typeof mountBalances >
	) => {
		await application.act( async () => {
			respond();
			if ( ! hasPendingPayout() ) {
				return;
			}

			let unsubscribe!: () => void;
			let deadline!: ReturnType< typeof setTimeout >;
			try {
				await new Promise< void >( ( resolve, reject ) => {
					unsubscribe = application.subscribe( () => {
						if ( ! hasPendingPayout() ) {
							resolve();
						}
					} );
					deadline = setTimeout(
						() =>
							reject(
								new Error(
									'The payout is still in progress after the response.'
								)
							),
						1000
					);
				} );
			} finally {
				clearTimeout( deadline );
				unsubscribe?.();
			}
		} );
	};

	try {
		window.history.replaceState(
			previousHistoryState,
			'',
			balanceUrl( USD )
		);
		// WooCommerce caches its browser history and keeps its popstate listener.
		// This mount has its own module instance, so tear down that listener too.
		const restoreAddListener = overrideProperty(
			window,
			'addEventListener',
			( ...args: Parameters< typeof addWindowListener > ) => {
				addWindowListener.apply( window, args );
				if ( args[ 0 ] === 'popstate' && args[ 1 ] ) {
					historyListeners.push( args[ 1 ] );
				}
			}
		);
		try {
			restoreDocument = trackIsolatedReactDocument( document );
			app = mountBalances( container );
		} finally {
			restoreAddListener();
		}
		const openUsd = await screen.findByRole( 'button', {
			name: 'Get $123.45 now',
		} );
		expect( openUsd ).toBeEnabled();
		expect( openUsd ).toHaveAttribute( 'type', 'button' );
		expect( queryDialog() ).not.toBeInTheDocument();
		app.fireEvent.click( openUsd );

		const usdConfirmation = dialog();
		expect(
			usdConfirmation.getByRole( 'heading', { name: CONFIRMATION } )
		).toBeVisible();
		expect(
			usdConfirmation
				.getAllByRole( 'listitem' )
				.map( ( item ) => item.textContent )
		).toStrictEqual( [
			'Balance available for instant payout: $123.45',
			'1.5% service fee: -$1.23',
			'Net payout amount: $122.22',
		] );
		expect(
			usdConfirmation.getByText(
				/within 30 minutes for a nominal 1.5% service fee/
			)
		).toBeVisible();
		const help = usdConfirmation.getByRole< HTMLAnchorElement >( 'link', {
			name: 'Learn more',
		} );
		expect( help ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/instant-payouts/'
		);
		expect( help ).toHaveAttribute( 'target', '_blank' );
		expect( help.relList.contains( 'noopener' ) ).toBe( true );
		expect( help.relList.contains( 'noreferrer' ) ).toBe( true );
		expect(
			usdConfirmation.getByRole( 'button', { name: 'Close' } )
		).toBeEnabled();
		expect(
			usdConfirmation.getByRole( 'button', {
				name: 'Pay out $122.22 now',
			} )
		).toBeEnabled();
		app.fireEvent.click(
			usdConfirmation.getByRole( 'button', { name: 'Cancel' } )
		);
		expect( queryDialog() ).not.toBeInTheDocument();
		expect( posts ).toStrictEqual( [] );

		app.changeCurrency( balanceUrl( EUR ) );
		const eurButton = await screen.findByRole( 'button', {
			name: 'Get €123.45 now',
		} );
		app.fireEvent.click( eurButton );
		expect(
			dialog()
				.getAllByRole( 'listitem' )
				.map( ( item ) => item.textContent )
		).toStrictEqual( [
			expect.stringMatching(
				/^Balance available for instant payout: .+123\.45$/
			),
			expect.stringMatching( /^1\.5% service fee: -.+1\.85$/ ),
			expect.stringMatching( /^Net payout amount: .+121\.60$/ ),
		] );
		const confirmEur = () =>
			dialog().getByRole( 'button', { name: /^Pay out .+121\.60 now$/ } );
		expect( confirmEur() ).toBeEnabled();
		app.fireEvent.click( confirmEur() );
		await app.waitFor( () => expect( posts ).toHaveLength( 1 ) );
		expect( posts ).toStrictEqual( [
			{
				method: 'POST',
				path: '/wc/v3/payments/deposits',
				body: { type: 'instant', currency: 'eur' },
			},
		] );
		expect( resolving( EUR ) ).toBe( true );
		expect( confirmEur() ).toBeDisabled();
		app.fireEvent.click( confirmEur() );
		expect( app.deposits.getInstantDeposit() ).toBeUndefined();
		expect( app.notices.getNotices() ).toStrictEqual( [] );

		await settleRequest( app );
		expect( resolving( EUR ) ).toBe( false );
		expect( queryDialog() ).not.toBeInTheDocument();
		expect( posts ).toHaveLength( 1 );
		expect( app.deposits.getInstantDeposit() ).toStrictEqual( {
			id: 'po_instant_123',
			currency: 'eur',
			amount: 12160,
			status: 'in_transit',
		} );
		expect( app.notices.getNotices() ).toStrictEqual( [
			expect.objectContaining( {
				status: 'success',
				content: expect.stringMatching(
					/^Instant payout for .+121\.60 in transit\.$/
				),
				actions: [
					{
						label: 'View details',
						url: 'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_instant_123',
					},
				],
			} ),
		] );
		expect( await screen.findAllByText( '€42.11' ) ).toHaveLength( 2 );
		expect(
			screen.queryByRole( 'button', { name: 'Get €123.45 now' } )
		).not.toBeInTheDocument();
		expect( overviews ).toBe( 2 );
	} finally {
		try {
			if ( app ) {
				if ( hasPendingPayout() ) {
					await settleRequest( app );
				}
				// The payout invalidates the displayed balances. Let that read
				// complete before removing its request handler or mounted consumer.
				await app.waitFor( () => {
					if (
						! app?.deposits.hasFinishedResolution(
							'getAllDepositsOverviews',
							[]
						)
					) {
						throw new Error(
							'The refreshed balances request is still in progress.'
						);
					}
				} );
			}
		} finally {
			respond();
			try {
				app?.unmount();
			} finally {
				container.remove();
				restoreDocument?.();
				if ( bodyClass === null ) {
					document.body.removeAttribute( 'class' );
				} else {
					document.body.setAttribute( 'class', bodyClass );
				}
				restoreAnnouncements();
				for ( const region of document.querySelectorAll(
					liveRegions
				) ) {
					if ( ! originalRegions.has( region ) ) {
						region.remove();
					}
				}
				for ( const style of document.head.querySelectorAll(
					'style[data-emotion]'
				) ) {
					if ( ! originalStyles.has( style ) ) {
						style.remove();
					}
				}
				for ( const listener of historyListeners ) {
					window.removeEventListener( 'popstate', listener );
				}
				window.history.replaceState(
					previousHistoryState,
					'',
					previousUrl
				);
				restoreSettings();
			}
		}
	}
} );
