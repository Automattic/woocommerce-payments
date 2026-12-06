/**
 * External dependencies
 */
import { createRequire } from 'node:module';

// Use the clock bundled with the declared Jest environment.
const requireFromJestEnvironment = createRequire(
	require.resolve( '@jest/environment-jsdom-abstract' )
);
const { ModernFakeTimers } = requireFromJestEnvironment( '@jest/fake-timers' );
const nativeTimers = {
	Date,
	setTimeout,
	clearTimeout,
	setInterval,
	clearInterval,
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

export function installScopedTimeouts() {
	// Advance only work scheduled by this test, even under another fake clock.
	const target = { ...nativeTimers };
	const clock = new ModernFakeTimers( { config: {}, global: target } );
	clock.useFakeTimers( {
		doNotFake: [ 'Date', 'setInterval', 'clearInterval' ],
	} );
	const restoreSet = overrideWindowMethod( 'setTimeout', target.setTimeout );
	const restoreClear = overrideWindowMethod(
		'clearTimeout',
		target.clearTimeout
	);

	return {
		advanceBy: ( milliseconds ) =>
			clock.advanceTimersByTime( milliseconds ),
		restore: () => {
			restoreSet();
			restoreClear();
			clock.clearAllTimers();
			clock.dispose();
		},
	};
}
