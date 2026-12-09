/**
 * External dependencies
 */
import { createRequire } from 'node:module';
import { act, cleanup } from '@testing-library/react';

// Use the clock bundled with the declared Jest environment.
const requireFromJestEnvironment = createRequire(
	require.resolve( '@jest/environment-jsdom-abstract' )
);
const { ModernFakeTimers } = requireFromJestEnvironment( '@jest/fake-timers' );
const nativeTimers = {
	Date,
	performance,
	setTimeout,
	clearTimeout,
	setInterval,
	clearInterval,
	queueMicrotask,
	requestAnimationFrame,
	cancelAnimationFrame,
};

export function overrideProperty( owner, name, value ) {
	const descriptor = Object.getOwnPropertyDescriptor( owner, name );
	Object.defineProperty( owner, name, {
		configurable: true,
		writable: true,
		enumerable: descriptor?.enumerable ?? true,
		value,
	} );

	return () => {
		if ( descriptor ) {
			Object.defineProperty( owner, name, descriptor );
		} else {
			Reflect.deleteProperty( owner, name );
		}
	};
}

export function overrideWindowMethod( name, value ) {
	return overrideProperty( window, name, value );
}

export function shareReactRuntime() {
	// Isolate application state while keeping one real React event system for
	// the document. Call once at suite setup, before isolating the application.
	const react = jest.requireActual( 'react' );
	const reactDom = jest.requireActual( 'react-dom' );
	const renderer = jest.requireActual( 'react-dom/client' );
	jest.doMock( 'react', () => react );
	jest.doMock( 'react-dom', () => reactDom );
	jest.doMock( 'react-dom/client', () => renderer );
	return renderer;
}

export function captureExpectedConsoleError( message, error ) {
	const calls = [];
	const incomingError = Reflect.get( console, 'error' );
	const restore = overrideProperty(
		console,
		'error',
		new Proxy( incomingError, {
			apply( target, thisArg, args ) {
				if (
					args.length === 2 &&
					args[ 0 ] === message &&
					args[ 1 ] === error
				) {
					calls.push( args );
					return;
				}
				return Reflect.apply( target, thisArg, args );
			},
		} )
	);
	return { calls, restore };
}

export function installScopedBrowserClock( {
	now = Date.now(),
	dateOnly = false,
} = {} ) {
	// Give navigation, focus and UI stores a queue separate from the caller's clock.
	const target = { ...nativeTimers, Promise };
	const clock = new ModernFakeTimers( { config: {}, global: target } );
	clock.useFakeTimers( { now } );
	const methods = dateOnly ? [ 'Date' ] : Object.keys( nativeTimers );
	const restoreMethods = methods.map( ( name ) =>
		overrideWindowMethod( name, target[ name ] )
	);
	const restore = () => {
		try {
			clock.dispose();
		} finally {
			restoreMethods.forEach( ( restoreMethod ) => restoreMethod() );
		}
	};

	return {
		advanceBy: ( milliseconds ) =>
			clock.advanceTimersByTime( milliseconds ),
		advanceByAsync: ( milliseconds ) =>
			clock.advanceTimersByTimeAsync( milliseconds ),
		runAllTimersAsync: () => clock.runAllTimersAsync(),
		getTimerCount: () => clock.getTimerCount(),
		restore,
		finish: async ( restoreFixtures ) => {
			try {
				try {
					// Let floating UI finish its queued work before removing its elements.
					await act( async () => clock.advanceTimersByTime( 0 ) );
				} finally {
					try {
						cleanup();
					} finally {
						restoreFixtures?.();
					}
				}
				// Unmount cancels component timers, and history restoration queues work.
				await act( async () => clock.runOnlyPendingTimers() );
			} finally {
				restore();
			}
		},
	};
}
