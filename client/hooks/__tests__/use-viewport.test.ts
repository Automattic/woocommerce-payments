/**
 * External dependencies
 */
import { act, cleanup, renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useViewport } from '../use-viewport';
import {
	installScopedBrowserClock,
	overrideProperty,
	overrideWindowMethod,
} from 'jest-utils/browser-state';

describe( 'useViewport', () => {
	let restoreWidth: () => void;
	let restoreHeight: () => void;
	let clock: ReturnType< typeof installScopedBrowserClock >;

	beforeEach( () => {
		restoreWidth = overrideProperty( window, 'innerWidth', 1024 );
		restoreHeight = overrideProperty( window, 'innerHeight', 768 );
		clock = installScopedBrowserClock();
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			clock.restore();
			restoreWidth();
			restoreHeight();
		}
	} );

	it( 'reports the size and desktop classification at first render', () => {
		const { result } = renderHook( useViewport );

		expect( result.current ).toStrictEqual( {
			viewportSize: { width: 1024, height: 768 },
			isVerySmallMobile: false,
			isMobile: false,
			isTablet: false,
			isDesktop: true,
		} );
	} );

	it( 'updates the dimensions and switches from desktop to tablet on resize', () => {
		const { result } = renderHook( useViewport );
		expect( result.current.isDesktop ).toBe( true );

		act( () => {
			window.innerWidth = 720;
			window.innerHeight = 600;
			window.dispatchEvent( new Event( 'resize' ) );
		} );

		expect( result.current ).toStrictEqual( {
			viewportSize: { width: 720, height: 600 },
			isVerySmallMobile: false,
			isMobile: false,
			isTablet: true,
			isDesktop: false,
		} );
	} );

	it( 'identifies very small mobile screens', () => {
		window.innerWidth = 300;
		window.innerHeight = 600;
		const { result } = renderHook( useViewport );

		expect( result.current ).toStrictEqual( {
			viewportSize: { width: 300, height: 600 },
			isVerySmallMobile: true,
			isMobile: true,
			isTablet: false,
			isDesktop: false,
		} );
	} );

	it( 'removes the registered resize listener on unmount', () => {
		const incomingAdd = window.addEventListener;
		const incomingRemove = window.removeEventListener;
		const added: Parameters< typeof incomingAdd >[] = [];
		const removed: Parameters< typeof incomingRemove >[] = [];
		const restoreAdd = overrideWindowMethod(
			'addEventListener',
			( ...args: Parameters< typeof incomingAdd > ) => {
				incomingAdd.apply( window, args );
				if ( args[ 0 ] === 'resize' ) {
					added.push( args );
				}
			}
		);
		const restoreRemove = overrideWindowMethod(
			'removeEventListener',
			( ...args: Parameters< typeof incomingRemove > ) => {
				incomingRemove.apply( window, args );
				if ( args[ 0 ] === 'resize' ) {
					removed.push( args );
				}
			}
		);

		try {
			const { unmount } = renderHook( useViewport );
			expect( added ).toHaveLength( 1 );
			const [ , listener ] = added[ 0 ];
			expect( listener ).toEqual( expect.any( Function ) );
			unmount();
			expect( removed.map( ( [ , callback ] ) => callback ) ).toContain(
				listener
			);
		} finally {
			restoreAdd();
			restoreRemove();
			for ( const args of added ) {
				incomingRemove.apply( window, args );
			}
		}
	} );
} );
