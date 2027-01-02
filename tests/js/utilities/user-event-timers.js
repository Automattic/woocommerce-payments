/**
 * External dependencies
 */
import { act, cleanup } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

export function setupUserWithFakeTimers() {
	// React Testing Library also advances Jest's clock after each interaction.
	jest.useFakeTimers();
	return userEvent.setup( { advanceTimers: jest.advanceTimersByTime } );
}

export async function cleanupUserWithFakeTimers( restoreFixtures ) {
	try {
		try {
			// Let floating UI finish its queued work before removing its elements.
			await act( async () => jest.advanceTimersByTime( 0 ) );
		} finally {
			try {
				cleanup();
			} finally {
				restoreFixtures?.();
			}
		}
		// Unmount cancels component timers, and history restoration queues work.
		await act( async () => jest.runOnlyPendingTimers() );
	} finally {
		jest.useRealTimers();
	}
}
