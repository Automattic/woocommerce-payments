/**
 * Internal dependencies
 */
import {
	getCachedAppearance,
	setCachedAppearance,
	getCachedTheme,
	dispatchAppearanceEvent,
	isAppearanceValid,
} from '../appearance-cache';

const cacheKeys = [
	'wcpay_appearance_blocks_checkout',
	'wcpay_appearance_bnpl_product_page',
];

const DARK_BACKGROUND = '#121212';
const LIGHT_BACKGROUND = '#ffffff';
const TRANSPARENT_BACKGROUND = 'transparent';
const SEMI_TRANSPARENT_BACKGROUND = 'rgba(0, 0, 0, 0.3)';
const LIGHT_TEXT = '#f0f0f0';
const DARK_TEXT = '#1e1e1e';

function setPageColors( backgroundColor, color ) {
	document.body.style.backgroundColor = backgroundColor;
	document.body.style.color = color;
}

function withDeniedStorage( method, check ) {
	const original = Object.getOwnPropertyDescriptor(
		Storage.prototype,
		method
	);
	Object.defineProperty( Storage.prototype, method, {
		configurable: true,
		enumerable: original.enumerable,
		value: () => {
			throw new Error( 'Storage unavailable' );
		},
	} );
	try {
		check();
	} finally {
		Object.defineProperty( Storage.prototype, method, original );
	}
}

describe( 'Appearance cache', () => {
	const mockAppearance = {
		variables: { colorBackground: '#fff' },
		theme: 'stripe',
		labels: 'floating',
		rules: {},
	};

	let originalCache;

	beforeEach( () => {
		originalCache = cacheKeys.map( ( key ) => localStorage.getItem( key ) );
		cacheKeys.forEach( ( key ) => localStorage.removeItem( key ) );
	} );

	afterEach( () => {
		setPageColors( '', '' );
		document.documentElement.style.backgroundColor = '';
		document.body.classList.remove( 'wp-admin' );
		cacheKeys.forEach( ( key, index ) => {
			const stored = originalCache[ index ];
			if ( stored === null ) {
				localStorage.removeItem( key );
			} else {
				localStorage.setItem( key, stored );
			}
		} );
	} );

	describe( 'getCachedAppearance', () => {
		test( 'returns null when no cached value exists', () => {
			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns appearance when version and page colors match', () => {
			setPageColors( DARK_BACKGROUND, LIGHT_TEXT );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toEqual(
				mockAppearance
			);
		} );

		test( 'returns null when version does not match', () => {
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			expect( getCachedAppearance( 'blocks_checkout', 'v2' ) ).toBeNull();
		} );

		test( 'returns null when the page colors changed since caching', () => {
			setPageColors( DARK_BACKGROUND, LIGHT_TEXT );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			setPageColors( LIGHT_BACKGROUND, DARK_TEXT );

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns null when only the page text color changed', () => {
			setPageColors( TRANSPARENT_BACKGROUND, LIGHT_TEXT );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			setPageColors( TRANSPARENT_BACKGROUND, DARK_TEXT );

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test.each( [
			[ 'transparent', TRANSPARENT_BACKGROUND ],
			[ 'semi-transparent', SEMI_TRANSPARENT_BACKGROUND ],
		] )(
			'returns null when only the root background changed behind a %s body',
			( _, bodyBackground ) => {
				setPageColors( bodyBackground, LIGHT_TEXT );
				document.documentElement.style.backgroundColor =
					DARK_BACKGROUND;
				setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

				document.documentElement.style.backgroundColor =
					LIGHT_BACKGROUND;

				expect(
					getCachedAppearance( 'blocks_checkout', 'v1' )
				).toBeNull();
			}
		);

		test( 'ignores the root background behind an opaque body', () => {
			setPageColors( DARK_BACKGROUND, LIGHT_TEXT );
			document.documentElement.style.backgroundColor = DARK_BACKGROUND;
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			document.documentElement.style.backgroundColor = LIGHT_BACKGROUND;

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toEqual(
				mockAppearance
			);
		} );

		test( 'returns null on the storefront for an entry cached in wp-admin with the same colors', () => {
			setPageColors( LIGHT_BACKGROUND, DARK_TEXT );
			document.body.classList.add( 'wp-admin' );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			document.body.classList.remove( 'wp-admin' );

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns the entry in wp-admin when it was cached there', () => {
			setPageColors( LIGHT_BACKGROUND, DARK_TEXT );
			document.body.classList.add( 'wp-admin' );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toEqual(
				mockAppearance
			);
		} );

		test( 'returns null for an entry cached without page colors', () => {
			localStorage.setItem(
				'wcpay_appearance_blocks_checkout',
				JSON.stringify( {
					version: 'v1',
					appearance: mockAppearance,
				} )
			);

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns null when stored data is corrupt', () => {
			localStorage.setItem(
				'wcpay_appearance_blocks_checkout',
				'not-valid-json'
			);

			expect( getCachedAppearance( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns null when localStorage throws', () => {
			withDeniedStorage( 'getItem', () => {
				expect(
					getCachedAppearance( 'blocks_checkout', 'v1' )
				).toBeNull();
			} );
		} );
	} );

	describe( 'setCachedAppearance', () => {
		test( 'stores appearance with version and page colors in localStorage', () => {
			setPageColors( DARK_BACKGROUND, LIGHT_TEXT );
			setCachedAppearance( 'blocks_checkout', 'v1', mockAppearance );

			const stored = JSON.parse(
				localStorage.getItem( 'wcpay_appearance_blocks_checkout' )
			);
			expect( stored ).toEqual( {
				version: 'v1',
				pageColors: 'rgb(18, 18, 18)|rgb(240, 240, 240)',
				appearance: mockAppearance,
			} );
		} );

		test( 'uses location-specific cache keys', () => {
			const productAppearance = {
				variables: { colorBackground: '#121212' },
				theme: 'night',
				labels: 'above',
				rules: {},
			};
			setCachedAppearance(
				'blocks_checkout',
				'blocks-v1',
				mockAppearance
			);
			setCachedAppearance(
				'bnpl_product_page',
				'product-v2',
				productAppearance
			);

			expect(
				JSON.parse(
					localStorage.getItem( 'wcpay_appearance_blocks_checkout' )
				)
			).toStrictEqual( {
				version: 'blocks-v1',
				pageColors: expect.any( String ),
				appearance: {
					variables: { colorBackground: '#fff' },
					theme: 'stripe',
					labels: 'floating',
					rules: {},
				},
			} );
			expect(
				JSON.parse(
					localStorage.getItem( 'wcpay_appearance_bnpl_product_page' )
				)
			).toStrictEqual( {
				version: 'product-v2',
				pageColors: expect.any( String ),
				appearance: {
					variables: { colorBackground: '#121212' },
					theme: 'night',
					labels: 'above',
					rules: {},
				},
			} );
		} );

		test( 'does not throw when localStorage is unavailable', () => {
			withDeniedStorage( 'setItem', () => {
				expect( () => {
					setCachedAppearance(
						'blocks_checkout',
						'v1',
						mockAppearance
					);
				} ).not.toThrow();
			} );
		} );
	} );

	describe( 'getCachedTheme', () => {
		test( 'returns theme from cached appearance', () => {
			setCachedAppearance( 'blocks_checkout', 'v1', {
				variables: {},
				theme: 'night',
				labels: 'floating',
				rules: {},
			} );
			setCachedAppearance( 'bnpl_product_page', 'v1', mockAppearance );

			expect( getCachedTheme( 'blocks_checkout', 'v1' ) ).toBe( 'night' );
			expect( getCachedTheme( 'bnpl_product_page', 'v1' ) ).toBe(
				'stripe'
			);
		} );

		test( 'returns null when no cached value exists', () => {
			expect( getCachedTheme( 'blocks_checkout', 'v1' ) ).toBeNull();
		} );

		test( 'returns null when version does not match', () => {
			setCachedAppearance( 'blocks_checkout', 'v1', {
				variables: {},
				theme: 'night',
				labels: 'floating',
				rules: {},
			} );

			expect( getCachedTheme( 'blocks_checkout', 'v2' ) ).toBeNull();
		} );
	} );

	describe( 'dispatchAppearanceEvent', () => {
		let listeners;

		beforeEach( () => {
			listeners = new AbortController();
		} );

		afterEach( () => {
			listeners.abort();
		} );

		test( 'dispatches a CustomEvent with appearance and elementsLocation', () => {
			const handler = jest.fn();
			document.addEventListener( 'wcpay_elements_appearance', handler, {
				signal: listeners.signal,
			} );

			const appearance = { theme: 'stripe', rules: {} };
			dispatchAppearanceEvent( appearance, 'blocks_checkout' );

			expect( handler ).toHaveBeenCalledTimes( 1 );
			const event = handler.mock.calls[ 0 ][ 0 ];
			expect( event.detail.appearance ).toBe( appearance );
			expect( event.detail.elementsLocation ).toBe( 'blocks_checkout' );
		} );

		test( 'allows listeners to mutate the appearance object', () => {
			const handler = ( event ) => {
				event.detail.appearance.theme = 'night';
			};
			document.addEventListener( 'wcpay_elements_appearance', handler, {
				signal: listeners.signal,
			} );

			const appearance = { theme: 'stripe', rules: {} };
			dispatchAppearanceEvent( appearance, 'blocks_checkout' );

			expect( appearance.theme ).toBe( 'night' );
		} );
	} );

	describe( 'isAppearanceValid', () => {
		test( 'returns false for null appearance', () => {
			expect( isAppearanceValid( null ) ).toBe( false );
		} );

		test( 'returns false for appearance without rules', () => {
			expect( isAppearanceValid( { variables: {} } ) ).toBe( false );
		} );

		test( 'returns false when .Input rules are empty', () => {
			const appearance = {
				variables: { colorBackground: '#ffffff' },
				rules: { '.Input': {}, '.Label': {} },
			};
			expect( isAppearanceValid( appearance ) ).toBe( false );
		} );

		test( 'returns true when .Input rules have properties', () => {
			const appearance = {
				variables: { colorBackground: '#ffffff' },
				rules: {
					'.Input': {
						color: 'rgb(0, 0, 0)',
						fontFamily: 'Arial',
						fontSize: '16px',
					},
				},
			};
			expect( isAppearanceValid( appearance ) ).toBe( true );
		} );
	} );
} );
