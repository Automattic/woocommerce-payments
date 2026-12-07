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

export function trackIsolatedReactDocument( owner ) {
	// React DOM installs one document listener and marks the document for its
	// lifetime. A module isolated for one test has a shorter lifetime.
	const registrationKeys = () =>
		Object.getOwnPropertyNames( owner ).filter( ( key ) =>
			key.startsWith( '_reactListening' )
		);
	const incomingKeys = new Set( registrationKeys() );
	const knownKeys = new Set( incomingKeys );
	const listeners = [];
	const restoreAdd = overrideProperty(
		owner,
		'addEventListener',
		( type, listener, options ) => {
			if ( type === 'selectionchange' ) {
				const marker = registrationKeys().find(
					( key ) => ! knownKeys.has( key )
				);
				if ( marker ) {
					knownKeys.add( marker );
					listeners.push( {
						listener,
						capture:
							typeof options === 'boolean'
								? options
								: Boolean( options?.capture ),
					} );
				}
			}
			EventTarget.prototype.addEventListener.call(
				owner,
				type,
				listener,
				options
			);
		}
	);
	const restoreRemove = overrideProperty(
		owner,
		'removeEventListener',
		( ...args ) =>
			EventTarget.prototype.removeEventListener.apply( owner, args )
	);
	return () => {
		try {
			for ( const { listener, capture } of listeners ) {
				EventTarget.prototype.removeEventListener.call(
					owner,
					'selectionchange',
					listener,
					capture
				);
			}
			for ( const marker of registrationKeys().filter(
				( key ) => ! incomingKeys.has( key )
			) ) {
				Reflect.deleteProperty( owner, marker );
			}
		} finally {
			restoreAdd();
			restoreRemove();
		}
	};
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
						restoreFixtures();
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
