/**
 * External dependencies
 */
import { act, renderHook, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import usePreferredCard from '../use-preferred-card';
import { fetchPreferredCard } from '../preferred-card-fetch';

jest.mock( '../preferred-card-fetch', () => ( {
	fetchPreferredCard: jest.fn().mockResolvedValue( null ),
} ) );

const CACHE_KEY = 'woopay_preferred_card';
const CACHED_CARD = { brand: 'visa', last4: '4242' };

describe( 'usePreferredCard', () => {
	let savedCard;

	beforeEach( () => {
		savedCard = localStorage.getItem( CACHE_KEY );
		localStorage.removeItem( CACHE_KEY );
		fetchPreferredCard.mockResolvedValue( null );
	} );

	afterEach( () => {
		fetchPreferredCard.mockReset();
		if ( savedCard === null ) {
			localStorage.removeItem( CACHE_KEY );
		} else {
			localStorage.setItem( CACHE_KEY, savedCard );
		}
	} );

	test( 'initializes from localStorage cache', async () => {
		localStorage.setItem( CACHE_KEY, JSON.stringify( CACHED_CARD ) );
		const lookup = Promise.resolve( CACHED_CARD );
		fetchPreferredCard.mockReturnValue( lookup );

		const { result } = renderHook( () => usePreferredCard() );

		try {
			expect( result.current ).toStrictEqual( {
				brand: 'visa',
				last4: '4242',
			} );
		} finally {
			await act( async () => {
				await lookup;
			} );
		}
	} );

	test( 'updates state and cache when fetch succeeds', async () => {
		const card = { brand: 'mastercard', last4: '5555' };
		fetchPreferredCard.mockResolvedValue( card );

		const { result } = renderHook( () => usePreferredCard() );

		await waitFor( () => {
			expect( result.current ).toStrictEqual( {
				brand: 'mastercard',
				last4: '5555',
			} );
		} );
		expect( JSON.parse( localStorage.getItem( CACHE_KEY ) ) ).toStrictEqual(
			{ brand: 'mastercard', last4: '5555' }
		);
	} );

	test( 'keeps cached state when fetch fails', async () => {
		localStorage.setItem( CACHE_KEY, JSON.stringify( CACHED_CARD ) );
		const lookup = Promise.reject( new Error( 'timeout' ) );
		fetchPreferredCard.mockReturnValue( lookup );

		const { result } = renderHook( () => usePreferredCard() );
		await act( async () => {
			await lookup.catch( () => {} );
		} );

		expect( result.current ).toStrictEqual( {
			brand: 'visa',
			last4: '4242',
		} );
		expect( JSON.parse( localStorage.getItem( CACHE_KEY ) ) ).toStrictEqual(
			{ brand: 'visa', last4: '4242' }
		);
	} );
} );
