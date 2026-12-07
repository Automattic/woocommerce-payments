/**
 * External dependencies
 */
import { act, cleanup, renderHook } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useViewport } from '../use-viewport';

describe( 'useViewport', () => {
	let width: jest.ReplaceProperty< typeof window.innerWidth >;
	let height: jest.ReplaceProperty< typeof window.innerHeight >;

	beforeEach( () => {
		width = jest.replaceProperty( window, 'innerWidth', 1024 );
		height = jest.replaceProperty( window, 'innerHeight', 768 );
		jest.useFakeTimers();
	} );

	afterEach( () => {
		cleanup();
		jest.clearAllTimers();
		jest.useRealTimers();
		width.restore();
		height.restore();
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
			width.replaceValue( 720 );
			height.replaceValue( 600 );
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
		width.replaceValue( 300 );
		height.replaceValue( 600 );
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
		const addListener = jest.spyOn( window, 'addEventListener' );
		const removeListener = jest.spyOn( window, 'removeEventListener' );
		const getResizeListener = () =>
			addListener.mock.calls.find(
				( [ event ] ) => event === 'resize'
			)?.[ 1 ];

		try {
			const { unmount } = renderHook( useViewport );
			const resizeListener = getResizeListener();
			expect( resizeListener ).toEqual( expect.any( Function ) );
			unmount();
			expect( removeListener ).toHaveBeenCalledWith(
				'resize',
				resizeListener
			);
		} finally {
			const resizeListener = getResizeListener();
			addListener.mockRestore();
			removeListener.mockRestore();
			if ( resizeListener ) {
				window.removeEventListener( 'resize', resizeListener );
			}
		}
	} );
} );
