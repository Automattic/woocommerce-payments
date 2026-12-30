/** @format */

import { within } from '@testing-library/react';

// The calendar's back arrow is also a button called "Previous month". Only the
// presets have a pressed state.
export const expectPresetButtonBefore = (
	container: HTMLElement,
	firstButtonName: string,
	secondButtonName: string
) => {
	const firstButton = within( container ).getByRole( 'button', {
		name: firstButtonName,
		pressed: false,
	} );
	const secondButton = within( container ).getByRole( 'button', {
		name: secondButtonName,
		pressed: false,
	} );
	const buttons = within( container ).getAllByRole( 'button' );

	expect( buttons.indexOf( firstButton ) ).toBeLessThan(
		buttons.indexOf( secondButton )
	);
};
