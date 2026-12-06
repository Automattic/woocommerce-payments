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

export function overrideWindowMethod( name, value ) {
	const descriptor = Object.getOwnPropertyDescriptor( window, name );
	Object.defineProperty( window, name, {
		configurable: true,
		writable: true,
		enumerable: descriptor?.enumerable ?? true,
		value,
	} );

	return () => {
		if ( descriptor ) {
			Object.defineProperty( window, name, descriptor );
		} else {
			Reflect.deleteProperty( window, name );
		}
	};
}

export function installScopedBrowserClock() {
	// Give navigation, focus and UI stores a queue separate from the caller's clock.
	const target = { ...nativeTimers };
	const clock = new ModernFakeTimers( { config: {}, global: target } );
	clock.useFakeTimers( { now: Date.now() } );
	const restoreMethods = Object.entries( target ).map( ( [ name, value ] ) =>
		overrideWindowMethod( name, value )
	);

	return {
		advanceBy: ( milliseconds ) =>
			clock.advanceTimersByTime( milliseconds ),
		finish: async ( restoreFixtures ) => {
			try {
				try {
					// Let floating UI finish its queued work before removing its elements.
					await act( async () => clock.advanceTimersByTime( 0 ) );
				} finally {
					try {
						cleanup();
					} finally {
						restoreFixtures();
					}
				}
				// Unmount cancels component timers, and history restoration queues work.
				await act( async () => clock.runOnlyPendingTimers() );
			} finally {
				clock.dispose();
				restoreMethods.forEach( ( restore ) => restore() );
			}
		},
	};
}
