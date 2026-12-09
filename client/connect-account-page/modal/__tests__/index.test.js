/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';
import user from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import OnboardingLocationCheckModal from '..';

// Mocks, needed for invoking the modal rendering
const countriesMock = [
	{ title: 'United Kingdom (UK)' },
	{ title: 'United States (US)' },
];
const listDeprecation =
	'List with items prop is deprecated is deprecated and will be removed in version 9.0.0. ' +
	'Note: See ExperimentalList / ExperimentalListItem for the new API that will replace this component in future versions.';

const renderLocationCheck = () => {
	const onConfirmed = jest.fn();
	const onDeclined = jest.fn();
	render(
		<OnboardingLocationCheckModal
			countries={ countriesMock }
			onConfirmed={ onConfirmed }
			onDeclined={ onDeclined }
		/>
	);
	const dialog = screen.getByRole( 'dialog', { name: 'WooPayments' } );
	return { dialog, onConfirmed, onDeclined };
};

describe( 'Onboarding: location check dialog', () => {
	let previousWarningCount;

	beforeEach( () => {
		previousWarningCount = global.console.warn.mock.calls.length;
	} );

	afterEach( () => {
		// WooCommerce logs this warning once per file, regardless of which case renders first.
		const warnings = global.console.warn.mock.calls;
		const warningIndex = warnings.findIndex(
			( args, index ) =>
				index >= previousWarningCount &&
				args.length === 1 &&
				args[ 0 ] === listDeprecation
		);
		if ( warningIndex !== -1 ) {
			warnings.splice( warningIndex, 1 );
		}
	} );

	test( 'shows the supported countries and setup guidance', () => {
		const { dialog } = renderLocationCheck();
		const controls = within( dialog );

		expect(
			controls.getByRole( 'heading', { name: 'WooPayments' } )
		).toBeVisible();
		expect( dialog ).toHaveTextContent(
			'your store is required to have a business entity in one of the following countries'
		);
		expect( dialog ).toHaveTextContent(
			"you're attempting to set up WooPayments from an unsupported country"
		);
		expect(
			controls
				.getAllByRole( 'listitem' )
				.map( ( item ) => item.textContent )
		).toStrictEqual( [ 'United Kingdom (UK)', 'United States (US)' ] );
		const help = controls.getByRole( 'link', {
			name: /Learn more/i,
		} );
		expect( help ).toHaveAccessibleName( /opens in a new tab/i );
		expect( help ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/compatibility/countries/'
		);
		expect( help ).toHaveAttribute( 'target', '_blank' );
		expect( help.getAttribute( 'rel' )?.split( /\s+/ ) ).toEqual(
			expect.arrayContaining( [ 'noopener', 'noreferrer' ] )
		);
		expect( dialog ).toHaveTextContent(
			'about setting up business entities in foreign countries.'
		);
		const continueButton = controls.getByRole( 'button', {
			name: 'Continue',
		} );
		const cancelButton = controls.getByRole( 'button', { name: 'Cancel' } );
		expect( continueButton ).toBeEnabled();
		expect( continueButton ).toHaveClass( 'is-secondary' );
		expect( cancelButton ).toBeEnabled();
		expect( cancelButton ).toHaveClass( 'is-primary' );
		expect(
			controls.getByRole( 'button', { name: 'Close' } )
		).toBeEnabled();
	} );

	test( 'continues with a busy action and prevents cancel while processing', async () => {
		const { dialog, onConfirmed, onDeclined } = renderLocationCheck();
		const controls = within( dialog );
		const continueButton = controls.getByRole( 'button', {
			name: 'Continue',
		} );
		expect( continueButton ).not.toHaveClass( 'is-busy' );
		await user.click( continueButton );

		expect( onConfirmed ).toHaveBeenCalledTimes( 1 );
		const pendingDialog = screen.getByRole( 'dialog', {
			name: 'WooPayments',
		} );
		const pending = within( pendingDialog );
		expect( pendingDialog ).toBeVisible();
		// WordPress Button exposes its visible busy indicator through this class.
		expect(
			pending.getByRole( 'button', { name: 'Continue' } )
		).toHaveClass( 'is-busy' );
		const cancelButton = pending.getByRole( 'button', { name: 'Cancel' } );
		expect( cancelButton ).toBeDisabled();
		await user.click( cancelButton );
		expect( onDeclined ).not.toHaveBeenCalled();
	} );

	test( 'closes the dialog when the merchant cancels', async () => {
		const { dialog, onConfirmed, onDeclined } = renderLocationCheck();
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Cancel' } )
		);

		expect( onDeclined ).toHaveBeenCalledTimes( 1 );
		expect( onConfirmed ).not.toHaveBeenCalled();
		expect(
			screen.queryByRole( 'dialog', { name: 'WooPayments' } )
		).not.toBeInTheDocument();
	} );
} );
